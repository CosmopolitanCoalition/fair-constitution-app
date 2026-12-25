<?php

namespace App\Services\OutsideArchive;

use App\Models\User;
use App\Services\Import\FileCopy;
use App\Services\Import\ImportLedger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * W-1114. The export files on their way in. A file arrives in pieces, so a file of many gigabytes
 * never needs one large request and goes on after a lost connection. When the last piece is here the
 * file waits for the reader (ArchiveReader). It is removed as soon as it is read, because an export
 * holds much more about a person than the posts.
 *
 * Every method that changes something answers ['missing' => true], ['problem' => sentence] or the row.
 */
class ArchiveFiles
{
    public const TABLE = 'outside_archive_files';

    /** The states in which a file is not finished. */
    public const OPEN = ['open', 'waiting', 'reading', 'stopped', 'failed'];

    /** The most unfinished files of one person. */
    public const MOST_OPEN = 10;

    private const MISSING = ['missing' => true];

    public function __construct(private readonly OutsideArchive $archive, private readonly ImportLedger $ledger) {}

    /** True while an upload waits for the reader or is being read. */
    public static function waits(): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->whereIn('state', ['waiting', 'reading'])->where('origin', 'upload')->exists();
    }

    /** The folder of the files on their way, on this box. */
    public static function folder(): string
    {
        return Storage::disk(OutsideArchive::disk())->path('outside-archive-in');
    }

    /** Where the export of a row is on this box. */
    public static function pathOf(object $row): string
    {
        return $row->origin === 'box' ? (string) $row->path : self::folder().DIRECTORY_SEPARATOR.$row->id.'.zip';
    }

    /** One piece of an upload in bytes: the largest request PHP takes on this box, from 64 KiB to 16 MiB. */
    public static function pieceBytes(): int
    {
        $set = (int) config('outside_archive.piece_bytes', 0);
        if ($set > 0) {
            return $set;
        }
        $limits = array_filter([ini_parse_quantity((string) ini_get('upload_max_filesize')), ini_parse_quantity((string) ini_get('post_max_size')) - 65536], fn ($n) => $n > 0);

        return max(65536, min(16777216, ...array_values($limits)));
    }

    /** The files of one owner, newest first. */
    public function listing(User $user, ?string $owner): ?array
    {
        $who = $this->archive->managed($user, $owner);
        if ($who === null || ! $this->archive->ready()) {
            return null;
        }

        return DB::table(self::TABLE)->where('owner_type', $who[0])->where('owner_id', $who[1])->where('state', '!=', 'cancelled')
            ->orderByDesc('created_at')->limit(50)->get()->map(fn ($r) => $this->view($r))->all();
    }

    /** @return array<string, mixed> one file for the page */
    public function view(object $r): array
    {
        $counts = json_decode((string) $r->counts, true) ?: [];

        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'platform' => $r->platform, 'state' => (string) $r->state,
            'total_bytes' => (int) $r->total_bytes, 'received_bytes' => (int) $r->received_bytes, 'piece_bytes' => self::pieceBytes(),
            'include_messages' => (bool) $r->include_messages, 'include_others' => (bool) $r->include_others,
            'counts' => $counts + ArchiveReader::COUNTS, 'reason' => ArchiveText::reason($r->reason),
            'problems' => array_map(fn ($p) => ArchiveText::problem((string) ($p[0] ?? ''), (string) ($p[1] ?? '')), json_decode((string) $r->problems, true) ?: []),
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(), 'finished_at' => $r->finished_at !== null ? Carbon::parse($r->finished_at)->toIso8601String() : null,
        ];
    }

    /**
     * Starts an upload, or gives back the one already on its way for the same file (same owner, name
     * and size), so the sender goes on from the bytes that arrived.
     *
     * @param  array{name: string, bytes: int, platform?: ?string, messages?: bool, others?: bool}  $in
     */
    public function begin(User $user, ?string $owner, array $in): array
    {
        $who = $this->archive->managed($user, $owner);
        if ($who === null || ! $this->archive->ready()) {
            return self::MISSING;
        }
        $name = mb_substr(basename(str_replace('\\', '/', $in['name'])), 0, 250) ?: 'export.zip';
        $bytes = (int) $in['bytes'];
        $same = DB::table(self::TABLE)->where('owner_type', $who[0])->where('owner_id', $who[1])->where('state', 'open')
            ->where('created_by', (string) $user->getKey())->where('name', $name)->where('total_bytes', $bytes)->first();
        $choices = ['platform' => $in['platform'] ?? null, 'include_messages' => (bool) ($in['messages'] ?? false), 'include_others' => (bool) ($in['others'] ?? false), 'updated_at' => now()];
        if ($same !== null) {
            DB::table(self::TABLE)->where('id', $same->id)->update($choices);

            return $this->view(DB::table(self::TABLE)->where('id', $same->id)->first());
        }
        $max = (int) config('outside_archive.max_mb', 0) * 1048576;
        if ($max > 0 && $bytes > $max) {
            return ['problem' => __('This file is too large. The limit is :max_mb MB.', ['max_mb' => intdiv($max, 1048576)])];
        }
        if (! is_dir(self::folder())) {
            @mkdir(self::folder(), 0750, true);
        }
        if (DB::table(self::TABLE)->where('created_by', (string) $user->getKey())->where('origin', 'upload')->whereIn('state', self::OPEN)->count() >= self::MOST_OPEN) {
            return ['problem' => __('You have too many files that are not finished. Finish or remove one first.')];
        }
        // Only an upload that moves holds its place on the disk. A stated size alone keeps nobody else out for long.
        $coming = (int) DB::table(self::TABLE)->where('state', 'open')->where('updated_at', '>', now()->subHour())->sum(DB::raw('total_bytes - received_bytes'));
        if (! FileCopy::fits(self::folder(), $bytes + $coming)) {
            return ['problem' => ArchiveText::reason('no_space')];
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert($choices + [
            'id' => $id, 'owner_type' => $who[0], 'owner_id' => $who[1], 'created_by' => (string) $user->getKey(), 'origin' => 'upload', 'name' => $name,
            'total_bytes' => $bytes, 'received_bytes' => 0, 'state' => 'open', 'created_at' => now(),
        ]);

        return $this->view(DB::table(self::TABLE)->where('id', $id)->first());
    }

    /**
     * Adds one piece. $offset is the byte where it starts, and must be the byte the box waits for:
     * a wrong one is answered with 'expected', so the sender goes on from there.
     */
    public function piece(User $user, string $id, int $offset, string $file): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::MISSING;
        }
        $size = (int) @filesize($file);
        if ($size < 1 || $size > self::pieceBytes()) {
            return ['problem' => __('This piece of the file is empty or too large.')];
        }
        if (! FileCopy::fits(self::folder(), $size)) {
            return ['problem' => ArchiveText::reason('no_space')];
        }
        $target = @fopen(self::pathOf($row), 'c+b');
        if ($target === false) {
            return ['problem' => __('The box could not write the file.')];
        }
        try {
            // One piece at a time: the row is read again under the lock.
            flock($target, LOCK_EX);
            $row = DB::table(self::TABLE)->where('id', $id)->first();
            if ($row === null || $row->state !== 'open') {
                return ['problem' => __('This upload is closed. Start it again.')];
            }
            $have = (int) $row->received_bytes;
            if ($offset !== $have) {
                return ['problem' => __('The box waits for another part of the file.'), 'expected' => $have];
            }
            if ($have + $size > (int) $row->total_bytes) {
                return ['problem' => __('The file is longer than its stated size.')];
            }
            if ($have === 0 && ! in_array((string) file_get_contents($file, false, null, 0, 4), ["PK\x03\x04", "PK\x05\x06"], true)) {
                return ['problem' => ArchiveText::reason('not_zip')];
            }
            // A piece that was half written before a crash is dropped here.
            ftruncate($target, $have);
            fseek($target, $have);
            $from = fopen($file, 'rb');
            $copied = $from !== false ? stream_copy_to_stream($from, $target) : false;
            $from !== false && fclose($from);
            if ($copied !== $size || ! fflush($target)) {
                ftruncate($target, $have);

                return ['problem' => __('The box could not write the file.')];
            }
            $have += $size;
            DB::table(self::TABLE)->where('id', $id)->update(['received_bytes' => $have, 'state' => $have === (int) $row->total_bytes ? 'waiting' : 'open', 'updated_at' => now()]);
        } finally {
            flock($target, LOCK_UN);
            fclose($target);
        }

        return $this->view(DB::table(self::TABLE)->where('id', $id)->first());
    }

    /** Puts a stopped or failed file back in the row, from the place where it stopped. */
    public function again(User $user, string $id): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::MISSING;
        }
        if (in_array($row->state, ['stopped', 'failed'], true)) {
            DB::table(self::TABLE)->where('id', $id)->whereIn('state', ['stopped', 'failed'])
                ->update(['state' => 'waiting', 'reason' => null, 'lease_until' => null, 'updated_at' => now()]);
        }

        return $this->view(DB::table(self::TABLE)->where('id', $id)->first());
    }

    /** Stops a file at any time, also while it is read, and removes it. The posts that came in stay. */
    public function cancel(User $user, string $id): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::MISSING;
        }
        $this->drop($row, 'cancelled');

        return ['id' => $id];
    }

    /** Ends a row and removes the uploaded file. A file or folder that was already on the box is never removed. */
    public function drop(object $row, string $state, array $more = []): void
    {
        $ended = DB::table(self::TABLE)->where('id', $row->id)->whereIn('state', self::OPEN)
            ->update($more + ['state' => $state, 'lease_until' => null, 'finished_at' => now(), 'updated_at' => now()]);
        if ($ended > 0 && $state === 'cancelled' && $row->run_id !== null) {
            $this->ledger->finish((string) $row->run_id, 'stopped');
        }
        if ($row->origin === 'upload') {
            @unlink(self::pathOf($row));
        }
    }

    /** Removes the files that nobody went on with. */
    public function sweep(): int
    {
        $before = now()->subDays(max(1, (int) config('outside_archive.keep_days', 7)));
        $rows = DB::table(self::TABLE)->whereIn('state', ['open', 'stopped', 'failed'])->where('updated_at', '<', $before)->limit(200)->get();
        foreach ($rows as $row) {
            $this->drop($row, 'cancelled');
        }

        return $rows->count();
    }

    /** The row of an unfinished or finished file that this person manages, or null. */
    private function mine(User $user, string $id): ?object
    {
        $row = Str::isUuid($id) && $this->archive->ready() ? DB::table(self::TABLE)->where('id', $id)->where('state', '!=', 'cancelled')->first() : null;

        return $row !== null && $this->archive->manages($user, (string) $row->owner_type, (string) $row->owner_id) ? $row : null;
    }
}
