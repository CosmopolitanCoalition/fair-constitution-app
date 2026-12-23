<?php

namespace App\Services\Media\Play;

use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaWorker;
use App\Services\Media\Worker\MediaWorkerSizing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane player-gaps (W-0745). How one file of a person's media folder plays in the browser.
 *
 * open() answers with a mode:
 *   direct        the browser plays the file. No job starts.
 *   copy          a browser-playable copy is ready. "src" is its address.
 *   wait          the media worker makes the copy now. "job" holds its progress.
 *   needs_worker  the file needs a copy and the media worker is switched off.
 *   failed        the copy could not be made. "message" says why. A call with $again starts a new job.
 *   none          the person has no media folder.
 *   missing       the file is not in the folder.
 *
 * The probe program reads the container and the codecs once. The answer is kept on the ledger row
 * with the size and the change time of the file, so the file is probed again only when it changed.
 * No probe runs while the worker is switched off; the file name gives the answer then, and that
 * answer is not counted as a probe.
 *
 * Every row belongs to one owner, and every read is by that owner's id. A copy is served only to
 * the person who owns the file.
 */
class PlayCopies
{
    public const TABLE = 'media_play_files';

    /** The kind of media job that makes a copy (MediaJobKinds). */
    public const KIND = 'play_copy';

    /** The most rows one listing mark reads in one query. */
    private const MARK_CHUNK = 500;

    public function __construct(
        private readonly PersonalMediaFolder $personal,
        private readonly MediaWorker $worker,
        private readonly MediaRunner $runner,
        private readonly MediaWorkerSizing $sizing,
        private readonly PlayCopyCache $cache,
    ) {}

    public function ready(): bool
    {
        return $this->cache->ready();
    }

    /** The fixed-width key of a relative path. */
    public static function key(string $rel): string
    {
        return hash('sha256', self::clean($rel));
    }

    public static function clean(string $rel): string
    {
        return trim(str_replace('\\', '/', $rel), '/');
    }

    /**
     * How one file plays. $again starts a new copy job after a failed one.
     *
     * @return array<string, mixed>
     */
    public function open(string $userId, string $rel, bool $again = false): array
    {
        $root = $this->personal->root($userId);
        if ($root === null) {
            return ['mode' => 'none', 'message' => __('Connect your media folder first.')];
        }
        $rel = self::clean($rel);
        $file = $rel === '' ? null : $this->personal->resolve($root, $rel);
        $named = $file !== null && (PersonalMediaFolder::kind($file) === 'video' || PlayCheck::needsCopyByName($file));
        if ($file === null || ! is_file($file) || ! $named) {
            return ['mode' => 'missing', 'message' => __('That file is not in your media folder.')];
        }
        $direct = ['mode' => 'direct', 'src' => '/workspace/media/stream?path='.rawurlencode($rel)];
        if (! $this->ready()) {
            // Before the database update the old rule holds: a file the browser may play is tried directly.
            return PlayCheck::needsCopyByName($file)
                ? ['mode' => 'failed', 'message' => __('This box needs a database update before this file can be played.')]
                : $direct;
        }

        $row = $this->row(MediaOwnerFolder::PERSON, $userId, $rel, $root, $file);
        // A file ending the stream route does not serve (for example a 3GP file that holds H.264
        // and AAC) always plays from a copy, whatever the probe found.
        if ($row->verdict !== PlayCheck::CONVERT && ! PlayCheck::needsCopyByName($file)) {
            return $direct + ['facts' => $this->facts($row)];
        }

        // The file needs a copy.
        if ($row->copy_ready_at !== null && $this->cache->file($root, (string) $row->id) !== null) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['last_used_at' => now()]);

            return ['mode' => 'copy', 'src' => '/workspace/media/play/copy/'.$row->id, 'facts' => $this->facts($row)];
        }
        if (! $this->worker->on()) {
            return ['mode' => 'needs_worker', 'facts' => $this->facts($row)];
        }
        $job = $row->copy_job_id !== null ? DB::table(MediaWorker::TABLE)->where('id', $row->copy_job_id)->first() : null;
        if ($job !== null && in_array($job->state, MediaWorker::OPEN, true)) {
            return $this->waiting($job);
        }
        if ($job !== null && $job->state === 'failed' && ! $again) {
            return ['mode' => 'failed', 'message' => (string) ($job->error ?: __('The copy of this file could not be made.')), 'job' => $this->worker->view($job)];
        }

        $made = $this->worker->enqueue(self::KIND, MediaOwnerFolder::PERSON, $userId, null, ['row_id' => (string) $row->id], $userId);
        if (! isset($made['id'])) {
            return ['mode' => 'failed', 'message' => (string) ($made['error'] ?? __('The copy of this file could not be made.'))];
        }
        // Two opens at the same moment: the first job to be written on the row wins. The other is cancelled.
        $won = DB::table(self::TABLE)->where('id', $row->id)
            ->where(fn ($q) => $row->copy_job_id === null ? $q->whereNull('copy_job_id') : $q->where('copy_job_id', $row->copy_job_id))
            ->update(['copy_job_id' => $made['id'], 'updated_at' => now()]);
        if ($won !== 1) {
            $this->worker->cancel($made['id']);
            $other = DB::table(self::TABLE)->where('id', $row->id)->value('copy_job_id');
            $job = $other !== null ? DB::table(MediaWorker::TABLE)->where('id', $other)->first() : null;

            return $job !== null ? $this->waiting($job) : ['mode' => 'failed', 'message' => __('The copy of this file could not be made.')];
        }

        return $this->waiting(DB::table(MediaWorker::TABLE)->where('id', $made['id'])->first());
    }

    /** The real path of a ready copy that belongs to this person, or null. */
    public function copyFile(string $userId, string $rowId): ?string
    {
        if (! $this->ready() || ! Str::isUuid($rowId)) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $rowId)->where('owner_kind', MediaOwnerFolder::PERSON)->where('owner_id', $userId)->first(['id', 'copy_ready_at']);
        if ($row === null || $row->copy_ready_at === null) {
            return null;
        }
        $root = $this->personal->root($userId);

        return $root === null ? null : $this->cache->file($root, $rowId);
    }

    /**
     * Adds "play" to each file of a library listing: "copy" when the file needs a copy, "direct"
     * when a probe found it playable, null when nothing is known yet. Reads the rows of these
     * files only, in bounded queries.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function markListing(string $userId, array $items): array
    {
        $keys = [];
        foreach ($items as $i => $it) {
            if (empty($it['dir']) && ($it['kind'] ?? '') === 'video') {
                $keys[self::key((string) $it['path'])] = $i;
            }
        }
        $known = [];
        if ($keys !== [] && $this->ready()) {
            foreach (array_chunk(array_keys($keys), self::MARK_CHUNK) as $chunk) {
                foreach (DB::table(self::TABLE)->where('owner_kind', MediaOwnerFolder::PERSON)->where('owner_id', $userId)->whereIn('path_key', $chunk)->get(['path_key', 'verdict', 'probed_at']) as $r) {
                    $known[(string) $r->path_key] = $r;
                }
            }
        }
        foreach ($keys as $key => $i) {
            $r = $known[$key] ?? null;
            $path = (string) $items[$i]['path'];
            if (PlayCheck::needsCopyByName($path)) {
                $items[$i]['play'] = PlayCheck::CONVERT;
            } elseif ($r !== null && $r->probed_at !== null) {
                $items[$i]['play'] = $r->verdict;
            } else {
                $items[$i]['play'] = null;
            }
        }

        return $items;
    }

    /**
     * The ledger row of one file, made or brought up to date. A changed file loses its old answer
     * and its old copy. A file with no probe yet is probed when the worker is on and the probe
     * program is present.
     */
    private function row(string $ownerKind, string $ownerId, string $rel, string $root, string $file): object
    {
        $key = self::key($rel);
        $bytes = (int) @filesize($file);
        $mtime = (int) @filemtime($file);
        $row = DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->where('path_key', $key)->first();
        $now = now();
        if ($row === null) {
            $id = (string) Str::uuid();
            try {
                DB::table(self::TABLE)->insert([
                    'id' => $id, 'owner_kind' => $ownerKind, 'owner_id' => $ownerId, 'path_key' => $key, 'path' => mb_substr($rel, 0, 1000),
                    'bytes' => $bytes, 'mtime' => $mtime, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (\Illuminate\Database\QueryException) {
                // Another request made the row at the same moment. Its row is used.
            }
            $row = DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->where('path_key', $key)->first();
        } elseif ((int) $row->bytes !== $bytes || (int) $row->mtime !== $mtime) {
            $this->cache->drop($root, (string) $row->id);
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'bytes' => $bytes, 'mtime' => $mtime, 'container' => null, 'video_codec' => null, 'audio_codec' => null,
                'verdict' => null, 'probed_at' => null, 'copy_job_id' => null, 'updated_at' => $now,
            ]);
            $row = DB::table(self::TABLE)->where('id', $row->id)->first();
        }

        if ($row->probed_at === null) {
            $facts = $this->probe($root, $file);
            $changes = $facts !== null
                ? ['container' => $facts['container'], 'video_codec' => $facts['video'], 'audio_codec' => $facts['audio'], 'verdict' => $facts['verdict'], 'probed_at' => $now]
                : ['verdict' => PlayCheck::fromName($file)];
            DB::table(self::TABLE)->where('id', $row->id)->update($changes + ['updated_at' => $now]);
            $row = DB::table(self::TABLE)->where('id', $row->id)->first();
        }

        return $row;
    }

    /**
     * The container and codecs of one file, read by the probe program through the one runner.
     * Null when the worker is off, the program is absent, or the answer cannot be read.
     *
     * @return array{container: string, video: ?string, audio: ?string, verdict: string}|null
     */
    private function probe(string $root, string $file): ?array
    {
        if (! $this->worker->on() || ! $this->runner->has('ffprobe')) {
            return null;
        }
        $result = $this->runner->run(
            ['ffprobe', '-v', 'error', '-show_entries', 'format=format_name:stream=codec_type,codec_name', '-of', 'json', $file],
            $root,
            $this->probeSeconds(),
            fn (): bool => $this->worker->on(),
        );

        return $result->ok() ? PlayCheck::fromProbe($result->output) : null;
    }

    /** The time limit of one probe: env CGA_MEDIA_PROBE_SECONDS, else a share of the step limit. */
    private function probeSeconds(): int
    {
        $set = \App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_PROBE_SECONDS');
        if (is_numeric($set) && (int) $set > 0) {
            return (int) $set;
        }

        return max(10, intdiv($this->sizing->stepSeconds(), 60));
    }

    /** @return array<string, mixed> */
    private function waiting(object $job): array
    {
        return ['mode' => 'wait', 'job' => $this->worker->view($job)];
    }

    /** @return array{container: ?string, video: ?string, audio: ?string} */
    private function facts(object $row): array
    {
        return ['container' => $row->container, 'video' => $row->video_codec, 'audio' => $row->audio_codec];
    }
}
