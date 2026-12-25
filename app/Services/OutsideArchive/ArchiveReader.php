<?php

namespace App\Services\OutsideArchive;

use App\Services\Import\FileCopy;
use App\Services\Import\ImportLedger;
use App\Services\OutsideArchive\Readers\ExportReader;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * W-1114. Reads one export file into the archive, in bounded runs.
 *
 * First the posts: each part of the export is read item by item, and each new post is saved with its
 * key in the import ledger in one transaction. Then the files: each picture, video and sound file
 * that waits is copied out of the export. A file the export does not hold is marked missing, and
 * another part of the same export brings it later, because each read also looks for the missing files
 * of the same platform.
 *
 * The place is saved every few posts and after each file. A run that is killed costs the work since
 * the last save, and nothing is written twice. One run at a time holds a file, by a lease.
 */
class ArchiveReader
{
    /** The kind of the archive in the import ledger. */
    public const LEDGER = 'archive';

    /**
     * new and known: posts. *_left: left out because the owner did not ask for them. empty: items
     * with nothing in them. message_files: files of private messages that were not opened.
     */
    public const COUNTS = ['new' => 0, 'known' => 0, 'refused' => 0, 'empty' => 0, 'messages_left' => 0, 'message_files' => 0, 'others_left' => 0,
        'files_new' => 0, 'files_missing' => 0, 'files_refused' => 0];

    private const MAX_PROBLEMS = 20;

    private const LEASE_SECONDS = 180;

    /** So many runs that were killed at the same place end the read. The owner can order it again. */
    private const MAX_KILLED = 3;

    public function __construct(private readonly ImportLedger $ledger, private readonly OutsideArchive $archive) {}

    /** Reads the files that wait, until the time is up. The one untouched the longest comes first. Returns how many runs were made. */
    public function due(float $seconds): int
    {
        if (! $this->archive->ready() || ! $this->ledger->ready()) {
            return 0;
        }
        $until = microtime(true) + $seconds;
        $runs = 0;
        while (($left = $until - microtime(true)) > 0) {
            // A file already on the box is read by its own command, which goes on by itself.
            $row = DB::table(ArchiveFiles::TABLE)->whereIn('state', ['waiting', 'reading'])->where('origin', 'upload')
                ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()))->orderBy('updated_at')->first(['id']);
            if ($row === null) {
                break;
            }
            $this->work((string) $row->id, $left);
            $runs++;
        }

        return $runs;
    }

    /**
     * Reads one file until it is done or the time is up. Returns the state it is in then, or "busy"
     * when another run holds it.
     *
     * @param  callable(array<string, int>): void|null  $say  called at each save, with the counts
     */
    public function work(string $fileId, float $seconds, ?callable $say = null): string
    {
        // A run that ends gives its lease back. One that still stands past its time belongs to a run that was killed.
        $before = DB::table(ArchiveFiles::TABLE)->where('id', $fileId)->first(['state', 'lease_until']);
        $killed = $before !== null && $before->state === 'reading' && $before->lease_until !== null;
        $claimed = DB::table(ArchiveFiles::TABLE)->where('id', $fileId)->whereIn('state', ['waiting', 'reading'])
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()))
            ->update(['state' => 'reading', 'reason' => null, 'lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now()]);
        $row = DB::table(ArchiveFiles::TABLE)->where('id', $fileId)->first();
        if ($claimed === 0 || $row === null) {
            return 'busy';
        }
        if ($killed) {
            // The number stands in the place, and each save of new work writes the place without it.
            $place = json_decode((string) $row->resume, true) ?: [];
            $place['killed'] = (int) ($place['killed'] ?? 0) + 1;
            $end = $place['killed'] >= self::MAX_KILLED;
            $row->resume = json_encode($end ? array_diff_key($place, ['killed' => 0]) : $place);
            DB::table(ArchiveFiles::TABLE)->where('id', $fileId)->update(['resume' => $row->resume]);
            if ($end) {
                return $this->end($row, 'failed', 'error');
            }
        }
        $source = null;
        try {
            $source = ExportSource::open(ArchiveFiles::pathOf($row));
            $state = $this->read($row, $source, microtime(true) + $seconds, $say);
        } catch (ExportRefused $e) {
            $state = $this->end($row, $e->getMessage() === 'no_space' ? 'stopped' : 'failed', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            $state = $this->end($row, 'failed', 'error');
        } finally {
            $source?->close();
        }

        return $state;
    }

    /**
     * Counts what a read would bring in. Writes nothing.
     *
     * @return array<string, int> the counts, with 'platform' as the key of the platform
     */
    public function look(string $path, ?string $platform, string $holder, bool $messages, bool $others): array
    {
        $source = ExportSource::open($path);
        try {
            [$reader, $parts] = $this->reader($source, $platform);
            $counts = self::COUNTS;
            $seen = [];
            foreach ($this->wanted($parts, $messages, $others, $counts) as $part) {
                foreach ($this->items($source, $part, 0) as [$item, $key]) {
                    foreach ($item !== null ? $reader->read($part, $item, $key) : [] as $post) {
                        $why = $this->leftOut($post, $messages, $others);
                        $id = self::key($reader->platform(), $post->basis);
                        $why ??= isset($seen[$id]) || $this->ledger->has($holder, self::LEDGER, $id) ? 'known' : ($post->at === null ? 'refused' : 'new');
                        $counts[$why]++;
                        foreach ($why === 'new' ? [$post->basis, ...$post->covers] : [] as $basis) {
                            $seen[self::key($reader->platform(), $basis)] = true;
                        }
                    }
                }
            }

            return ['platform' => $reader->platform()] + $counts;
        } finally {
            $source->close();
        }
    }

    /** The key of a post in the ledger and in the archive. */
    public static function key(string $platform, string $basis): string
    {
        return hash('sha256', 'outside-archive'."\0".$platform."\0".$basis);
    }

    /** @return array{0: ExportReader, 1: list<array<string, mixed>>} the reader, ready to read, and the parts */
    private function reader(ExportSource $source, ?string $platform): array
    {
        $reader = $platform !== null ? ExportReaders::make($platform) : null;
        $reader ??= ExportReaders::detect($source);
        $reader->prepare($source);
        $parts = $reader->parts($source);
        if ($parts === [] && $reader->wrongForm($source)) {
            throw new ExportRefused('wrong_form');
        }

        return [$reader, $parts];
    }

    /** The parts the owner asked for. The others are counted, not opened. */
    private function wanted(array $parts, bool $messages, bool $others, array &$counts): array
    {
        return array_values(array_filter($parts, function (array $p) use ($messages, $others, &$counts) {
            if ($p['needs'] === 'messages' && ! $messages) {
                $counts['message_files']++;

                return false;
            }

            return $p['needs'] !== 'others' || $others;
        }));
    }

    /** Why a post is left out, as the name of a count, or null when it comes in. */
    private function leftOut(ArchivedPost $post, bool $messages, bool $others): ?string
    {
        return match (true) {
            $post->kind === 'message' && ! $messages => 'messages_left',
            $post->byOther && ! $others => 'others_left',
            $post->isEmpty() => 'empty',
            default => null,
        };
    }

    /**
     * The items of a part from the number $from on: number => [the item or null when it is too large, its name or null].
     *
     * @return \Generator<int, array{0: ?array<mixed>, 1: ?string}>
     */
    private function items(ExportSource $source, array $part, int $from): \Generator
    {
        $max = max(1, (int) config('outside_archive.item_mb', 32)) * 1048576;
        $stream = $source->stream($part['entry']);
        try {
            if ($part['format'] === 'csv') {
                foreach (CsvItems::read($stream, $from, $max) as $n => $row) {
                    yield $n => [$row, null];
                }

                return;
            }
            foreach (JsonItems::read($stream, $part['paths'], $from, $max, $part['format'] === 'js') as $n => [$path, $text, $name]) {
                $item = $text !== null ? json_decode($text, true, 64) : null;
                yield $n => [$text !== null && ! is_array($item) ? [] : $item, $name];
            }
        } finally {
            fclose($stream);
        }
    }

    private function read(object $row, ExportSource $source, float $until, ?callable $say): string
    {
        $platform = $row->platform !== null ? (string) $row->platform : null;
        [$reader, $parts] = $this->reader($source, $platform);
        $platform = $reader->platform();
        $counts = (json_decode((string) $row->counts, true) ?: []) + self::COUNTS;
        $problems = json_decode((string) $row->problems, true) ?: [];
        $place = (json_decode((string) $row->resume, true) ?: []) + ['phase' => 'posts', 'part' => 0, 'item' => 0, 'after' => null];
        unset($place['killed']);
        $fresh = $counts;
        $parts = $this->wanted($parts, (bool) $row->include_messages, (bool) $row->include_others, $fresh);
        $counts['message_files'] = $fresh['message_files'] - $counts['message_files']; // the count of this read, not of every run
        if ($row->run_id === null) {
            $row->run_id = $this->ledger->start((string) $row->created_by, self::LEDGER, $row->origin === 'box' ? (string) $row->path : (string) $row->name, false,
                $row->owner_type === 'organization' ? ['organization', (string) $row->owner_id] : null);
            DB::table(ArchiveFiles::TABLE)->where('id', $row->id)->update(['run_id' => $row->run_id, 'platform' => $platform]);
        } else {
            $this->ledger->reopen((string) $row->run_id);
        }
        $told = $counts;
        $save = function () use ($row, &$counts, &$problems, &$place, &$told, $say): void {
            $kept = DB::table(ArchiveFiles::TABLE)->where('id', $row->id)->where('state', 'reading')->update([
                'resume' => json_encode($place), 'counts' => json_encode($counts), 'problems' => json_encode($problems),
                'lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now(),
            ]);
            if ($kept === 0) {
                throw new ExportRefused('cancelled');
            }
            $this->ledger->count((string) $row->run_id, ['written' => $counts['new'] - $told['new'], 'skipped' => $counts['known'] - $told['known'], 'refused' => $counts['refused'] - $told['refused']]);
            $told = $counts;
            $say && $say($counts);
        };
        $note = function (string $code, string $where) use (&$problems): void {
            if (count($problems) < self::MAX_PROBLEMS) {
                $problems[] = [$code, mb_substr(mb_scrub($where), 0, 200)];
            }
        };

        try {
            $every = max(1, (int) config('outside_archive.save_every', 100));
            while ($place['phase'] === 'posts') {
                $part = $parts[$place['part']] ?? null;
                if ($part === null) {
                    // A part of an export that holds only films has no posts. It is read for the missing files.
                    if ($parts === [] && ! $this->owesFiles($row, $platform)) {
                        throw new ExportRefused($counts['message_files'] > 0 ? 'no_own_posts' : 'no_posts');
                    }
                    $place = ['phase' => 'files', 'part' => 0, 'item' => 0, 'after' => null];
                    $save();
                    break;
                }
                foreach ($this->items($source, $part, (int) $place['item']) as $n => [$item, $name]) {
                    $where = basename($part['entry']).' '.($n + 1);
                    if ($item === null) {
                        $counts['refused']++;
                        $note('too_large', $where);
                    }
                    foreach ($item !== null ? $reader->read($part, $item, $name) : [] as $post) {
                        $result = $this->leftOut($post, (bool) $row->include_messages, (bool) $row->include_others) ?? $this->keep($row, $platform, $post);
                        if (! isset($counts[$result])) {
                            $note($result, $where);
                            $result = 'refused';
                        }
                        $counts[$result]++;
                    }
                    $place['item'] = $n + 1;
                    if ($place['item'] % $every === 0 || microtime(true) >= $until) {
                        $save();
                        if (microtime(true) >= $until) {
                            return $this->rest($row);
                        }
                    }
                }
                $place['part']++;
                $place['item'] = 0;
                $save();
            }

            while (($files = $this->owed($row, $platform, $place['after'])) !== []) {
                foreach ($files as $file) {
                    $result = $this->bring($row, $source, $reader, $file, $save);
                    $result === 'kept' && $counts['files_new']++;
                    if ($result !== 'kept' && $result !== 'missing') {
                        $counts['files_refused']++;
                        $note($result, (string) ($file->source_path ?? $file->source_title));
                    }
                    $place['after'] = (string) $file->id;
                    $save();
                    if (microtime(true) >= $until) {
                        return $this->rest($row);
                    }
                }
            }
            $counts['files_missing'] = $this->media($row, $platform)->where('state', 'missing')->count();
            $save();
        } catch (ExportRefused $e) {
            if ($e->getMessage() === 'cancelled') {
                return 'cancelled';
            }
            throw $e;
        }

        return $this->end($row, 'done', null);
    }

    /** Gives the file free for the next run. */
    private function rest(object $row): string
    {
        DB::table(ArchiveFiles::TABLE)->where('id', $row->id)->where('state', 'reading')->update(['lease_until' => null]);

        return 'reading';
    }

    private function end(object $row, string $state, ?string $reason): string
    {
        $row = DB::table(ArchiveFiles::TABLE)->where('id', $row->id)->first();
        if ($row === null || $row->state !== 'reading') {
            return 'cancelled';
        }
        if ($state === 'done') {
            app(ArchiveFiles::class)->drop($row, 'done', ['reason' => null]);
        } else {
            DB::table(ArchiveFiles::TABLE)->where('id', $row->id)->update(['state' => $state, 'reason' => $reason, 'lease_until' => null, 'updated_at' => now()]);
        }
        if ($row->run_id !== null) {
            $this->ledger->finish((string) $row->run_id, $state, ArchiveText::reason($reason));
        }

        return $state;
    }

    /** Saves one post. Returns new or known, or the code of a problem. */
    private function keep(object $row, string $platform, ArchivedPost $post): string
    {
        if ($post->at === null) {
            return 'no_date';
        }

        try {
            return $this->archive->keep((string) $row->owner_type, (string) $row->owner_id, $platform, $post, (string) $row->id, (string) $row->run_id) ? 'new' : 'known';
        } catch (QueryException $e) {
            // One post the database does not take must not hold back the others. When the database
            // itself is away, the next save fails too and the read goes on later from its last place.
            // The message of the error holds the text of the post, so only its code is logged.
            Log::warning('outside archive: a post was not saved', ['file' => (string) $row->id, 'code' => (string) $e->getCode()]);

            return 'save';
        }
    }

    private function media(object $row, string $platform): \Illuminate\Database\Query\Builder
    {
        return DB::table(OutsideArchive::MEDIA)->where('owner_type', $row->owner_type)->where('owner_id', $row->owner_id)->where('platform', $platform);
    }

    private function owesFiles(object $row, string $platform): bool
    {
        return $this->media($row, $platform)->whereIn('state', ['waiting', 'missing'])->exists();
    }

    /** @return list<object> the next files that wait or are missing, for this owner and platform */
    private function owed(object $row, string $platform, ?string $after): array
    {
        return $this->media($row, $platform)->whereIn('state', ['waiting', 'missing'])->when($after !== null, fn ($q) => $q->where('id', '>', $after))
            ->orderBy('id')->limit(200)->get()->all();
    }

    /** Copies one file out of the export. Returns kept or missing, or the code of a problem. */
    private function bring(object $row, ExportSource $source, ExportReader $reader, object $file, callable $beat): string
    {
        $set = fn (array $changes) => DB::table(OutsideArchive::MEDIA)->where('id', $file->id)->update($changes + ['updated_at' => now()]);
        $entry = $reader->locate($source, $file->source_path, $file->source_title);
        if ($entry === null) {
            $file->state === 'missing' || $set(['state' => 'missing']);

            return 'missing';
        }
        $type = OutsideArchive::typeOf($entry);
        if ($type === null) {
            $set(['state' => 'refused']);

            return 'kind';
        }
        $bytes = $source->size($entry);
        $rel = OutsideArchive::place((string) $row->owner_id, (string) $file->id);
        $full = OutsideArchive::full($rel);
        $dir = dirname($full);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return 'file';
        }
        if (! FileCopy::fits($dir, $bytes)) {
            throw new ExportRefused('no_space');
        }
        $sha = $this->copy($source->stream($entry), $full, $bytes, $beat);
        if ($sha === null) {
            $set(['state' => 'refused']);

            return 'file';
        }
        $kept = $set(['state' => 'kept', 'kind' => $type[0], 'mime' => $type[1], 'name' => mb_substr(mb_scrub(basename($entry)), 0, 250), 'bytes' => $bytes, 'sha256' => $sha, 'path' => $rel]);
        if ($kept === 0) {
            @unlink($full); // the post was removed while its file was copied
        }

        return 'kept';
    }

    /** Writes a stream to $target under a passing name. Null when it does not have exactly the stated size. */
    private function copy($from, string $target, int $bytes, callable $beat): ?string
    {
        $part = $target.'.part';
        $to = @fopen($part, 'wb');
        if ($to === false) {
            fclose($from);

            return null;
        }
        $hash = hash_init('sha256');
        $done = 0;
        $last = microtime(true);
        try {
            while (! feof($from)) {
                $chunk = fread($from, 1048576);
                if ($chunk === false || ($done += strlen($chunk)) > $bytes || fwrite($to, $chunk) !== strlen($chunk)) {
                    $done = -1;
                    break;
                }
                hash_update($hash, $chunk);
                if (microtime(true) - $last > 20) {
                    $beat(); // a long film keeps the lease, and a cancelled read ends here
                    $last = microtime(true);
                }
            }
        } finally {
            fclose($from);
            fclose($to);
            if ($done !== $bytes) {
                @unlink($part);
            }
        }

        return $done === $bytes && @rename($part, $target) ? hash_final($hash) : null;
    }
}
