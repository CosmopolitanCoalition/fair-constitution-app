<?php

namespace App\Services\Media;

use App\Models\MediaSurfaceVideo;
use App\Models\MediaVideo;
use App\Models\MediaVideoTrack;
use App\Services\AuditService;
use App\Support\MediaMeta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0449 - the write side of the video manager.
 *
 * A film file arrives in pieces. Each piece is one small request, so a large
 * film never needs one large request. The box keeps the count of bytes that
 * arrived in media_uploads. When a connection drops, the sender asks for that
 * count and sends the next piece from there.
 *
 * The pieces collect in <library root>/.uploads/<id>.part, on the same disk as
 * the library. When the last piece arrives the file moves to its final name:
 *
 *   <root>/<Subject>/<Subject>-Silent.mp4               the film without sound
 *   <root>/<Subject>/audio/<Subject>-<Language>.m4a     one sound file
 *   <root>/<Subject>/captions/<Subject>-<Language>.vtt  one caption file
 *
 * The kind of a file is read from its first bytes, never from its name.
 * The size limit of a file comes from config and from the free space on the
 * library disk. This class checks no permission: the controller does that
 * with VideoManagerAccess before it calls here.
 */
class VideoUploads
{
    public const KINDS = ['master', 'audio', 'captions'];

    /** The folder under the library root that holds files still on their way. */
    public const PARTS_DIR = '.uploads';

    /** How many first bytes the type check reads. */
    private const HEAD_BYTES = 64;

    /** The length of media_videos.id and media_uploads.video_id. */
    private const ID_MAX = 96;

    /** The length of media_videos.subject and media_uploads.subject. */
    private const SUBJECT_MAX = 160;

    public function __construct(protected readonly MediaLibraryService $library) {}

    // ------------------------------------------------------------------
    // Names
    // ------------------------------------------------------------------

    /**
     * The folder name of a film. The given subject wins, else the title.
     * Only letters, digits, spaces and hyphens stay, so the name cannot
     * point outside the library root.
     */
    public function subject(string $subject, string $title): string
    {
        $raw = trim($subject) !== '' ? $subject : $title;
        $s = str_replace(['/', '\\'], ' ', $raw);
        $s = preg_replace('/[^\p{L}\p{N} \-]+/u', '', $s) ?? '';
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';

        return trim($s);
    }

    /**
     * The language of a sound or caption file. A language code the person
     * chose wins. Otherwise the language is read from the end of the file
     * name, "-<English name>", and the longest name that fits wins. Null
     * means the language is not known.
     *
     * @return array{code: string, name: string}|null
     */
    public function language(string $filename, string $explicit): ?array
    {
        $langs = MediaMeta::languages();

        if ($explicit !== '') {
            return isset($langs[$explicit])
                ? ['code' => $explicit, 'name' => (string) ($langs[$explicit]['name'] ?? $explicit)]
                : null;
        }

        $base = mb_strtolower(pathinfo($filename, PATHINFO_FILENAME));
        $best = null;
        $bestLen = -1;

        foreach ($langs as $code => $meta) {
            $name = (string) ($meta['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $lower = mb_strtolower($name);
            if (($base === $lower || str_ends_with($base, '-'.$lower)) && mb_strlen($name) > $bestLen) {
                $best = ['code' => (string) $code, 'name' => $name];
                $bestLen = mb_strlen($name);
            }
        }

        return $best;
    }

    /** The path of a track file under the library root, with its final name. */
    public function trackRel(string $subject, string $kind, string $name): string
    {
        return $kind === 'captions'
            ? $subject.'/captions/'.$subject.'-'.$name.'.vtt'
            : $subject.'/audio/'.$subject.'-'.$name.'.m4a';
    }

    // ------------------------------------------------------------------
    // Limits
    // ------------------------------------------------------------------

    /**
     * Bytes in one piece. A value in config wins. Otherwise it is the largest
     * request PHP accepts on this box, kept between 64 KiB and 16 MiB.
     */
    public function chunkBytes(): int
    {
        $set = (int) config('cga.media_local.upload.chunk_bytes', 0);
        if ($set > 0) {
            return $set;
        }

        $limits = array_filter([
            self::iniBytes((string) ini_get('upload_max_filesize')),
            // A request carries a little more than the piece itself.
            self::iniBytes((string) ini_get('post_max_size')) - 65536,
        ], static fn (int $n): bool => $n > 0);

        $php = $limits === [] ? 16 * 1024 * 1024 : min($limits);

        return max(65536, min(16 * 1024 * 1024, $php));
    }

    /** The fixed limit for one kind of file from config, or null when there is none. */
    public function capFor(string $kind): ?int
    {
        $cap = (int) config('cga.media_local.upload.max_bytes.'.$kind, 0);

        return $cap > 0 ? $cap : null;
    }

    /**
     * Bytes a new upload can still take on the library disk: the free space,
     * less the space that always stays free, less what the uploads on their
     * way still need. Null when the box cannot read its free space.
     */
    public function roomLeft(): ?int
    {
        $free = $this->freeBytes();
        if ($free === null) {
            return null;
        }

        $reserve = (int) config('cga.media_local.upload.reserve_bytes', 0);
        if ($reserve <= 0) {
            $fraction = (float) config('cga.media_local.upload.reserve_fraction', 0.05);
            $reserve = (int) (($this->diskBytes() ?? 0) * max(0.0, min(0.9, $fraction)));
        }

        $pending = 0;
        if (Schema::hasTable('media_uploads')) {
            $pending = (int) DB::table('media_uploads')
                ->where('status', 'open')
                ->sum(DB::raw('total_bytes - received_bytes'));
        }

        return max(0, $free - $reserve - $pending);
    }

    /** Free bytes on the disk that holds the library, or null when unknown. */
    public function freeBytes(): ?int
    {
        $free = @disk_free_space($this->diskDir());

        return $free === false ? null : (int) $free;
    }

    /** The size of the disk that holds the library, or null when unknown. */
    public function diskBytes(): ?int
    {
        $total = @disk_total_space($this->diskDir());

        return $total === false ? null : (int) $total;
    }

    /**
     * What the page shows before a person picks a file.
     *
     * @return array{chunk_bytes: int, room_bytes: int|null, max_bytes: array<string, int|null>}
     */
    public function limits(): array
    {
        $room = $this->roomLeft();
        $max = [];
        foreach (self::KINDS as $kind) {
            $cap = $this->capFor($kind);
            $max[$kind] = match (true) {
                $cap !== null && $room !== null => min($cap, $room),
                $cap !== null => $cap,
                default => $room,
            };
        }

        return ['chunk_bytes' => $this->chunkBytes(), 'room_bytes' => $room, 'max_bytes' => $max];
    }

    // ------------------------------------------------------------------
    // The type check
    // ------------------------------------------------------------------

    /**
     * Do the first bytes of a file match its kind? A film and a sound file
     * are MP4 files: bytes 4 to 7 read "ftyp". A film must not carry a
     * sound-only brand. A caption file is WebVTT: it starts with "WEBVTT".
     */
    public function sniff(string $kind, string $head): bool
    {
        if ($kind === 'captions') {
            if (str_starts_with($head, "\xEF\xBB\xBF")) {
                $head = substr($head, 3);
            }
            if (! str_starts_with($head, 'WEBVTT')) {
                return false;
            }
            $next = substr($head, 6, 1);

            return $next === '' || in_array($next, [' ', "\t", "\n", "\r"], true);
        }

        if (strlen($head) < 12 || substr($head, 4, 4) !== 'ftyp') {
            return false;
        }

        if ($kind === 'audio') {
            return true;
        }

        return ! in_array(substr($head, 8, 4), ['M4A ', 'M4B ', 'M4P '], true);
    }

    // ------------------------------------------------------------------
    // Start, send, stop
    // ------------------------------------------------------------------

    /**
     * Start an upload, or find the one already on its way for the same file.
     * The same person, the same film, the same kind, the same language and the
     * same size is the same file: its row comes back with the bytes that
     * arrived, and the sender goes on from there.
     *
     * @param  array<string, mixed>  $in  video_id | title, subject, summary; kind; lang; filename; total_bytes; replace
     */
    public function start(array $in, string $userId): object
    {
        $kind = (string) ($in['kind'] ?? '');
        if (! in_array($kind, self::KINDS, true)) {
            throw new VideoUploadRefused('bad_kind', __('Choose a film, a sound file or a caption file.'));
        }

        $total = (int) ($in['total_bytes'] ?? 0);
        if ($total < 1) {
            throw new VideoUploadRefused('empty', __('This file is empty.'));
        }

        $film = $this->filmFor($in);

        $code = null;
        $name = null;
        if ($kind !== 'master') {
            $lang = $this->language((string) ($in['filename'] ?? ''), trim((string) ($in['lang'] ?? '')));
            if ($lang === null) {
                throw new VideoUploadRefused('no_language', __('Choose the language of this file.'));
            }
            if (! $film['known']) {
                throw new VideoUploadRefused('no_film', __('Upload the film first. Then add sound and captions.'));
            }
            $code = $lang['code'];
            $name = $lang['name'];
        }

        $this->clearStale();

        $mine = DB::table('media_uploads')
            ->where('status', 'open')
            ->where('video_id', $film['id'])
            ->where('kind', $kind)
            ->where('created_by', $userId)
            ->when(
                $code === null,
                static fn ($q) => $q->whereNull('code'),
                static fn ($q) => $q->where('code', $code),
            )
            ->orderByDesc('updated_at')
            ->get();

        $resume = null;
        foreach ($mine as $row) {
            if ($resume === null && (int) $row->total_bytes === $total) {
                $resume = $row;

                continue;
            }
            // A different file for the same place replaces the older try.
            $this->stop($row);
        }
        if ($resume !== null) {
            return $this->settle($resume);
        }

        if ($kind === 'master' && ! (bool) ($in['replace'] ?? false) && $this->masterOnDisk($film)) {
            throw new VideoUploadRefused('master_exists', __('This film is already on the box. Choose to replace it, or pick another title.'));
        }

        $cap = $this->capFor($kind);
        if ($cap !== null && $total > $cap) {
            throw new VideoUploadRefused('too_big', __('This file is larger than the limit for its kind.'), 422, ['limit_bytes' => $cap]);
        }
        $room = $this->roomLeft();
        if ($room !== null && $total > $room) {
            throw new VideoUploadRefused('no_room', __('The box does not have enough free space for this file.'), 422, ['limit_bytes' => $room]);
        }

        $id = (string) Str::uuid();
        $now = now();
        DB::table('media_uploads')->insert([
            'id'             => $id,
            'video_id'       => $film['id'],
            'subject'        => $film['subject'],
            'title'          => $film['title'],
            'summary'        => $film['summary'],
            'kind'           => $kind,
            'code'           => $code,
            'name'           => $name,
            'total_bytes'    => $total,
            'received_bytes' => 0,
            'status'         => 'open',
            'created_by'     => $userId,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        return DB::table('media_uploads')->where('id', $id)->first();
    }

    /** One upload row by id, or null. */
    public function find(string $id): ?object
    {
        return DB::table('media_uploads')->where('id', $id)->first();
    }

    /**
     * Add one piece to an upload. `$offset` is the byte where the piece
     * starts; it must be the byte the box waits for. When the last piece
     * arrives the file moves to its final name and the film is in the library.
     *
     * @return array{received_bytes: int, total_bytes: int, done: bool, video_id: string}
     */
    public function append(object $row, string $chunkPath, int $offset): array
    {
        $size = is_file($chunkPath) ? (int) filesize($chunkPath) : 0;
        if ($size < 1) {
            throw new VideoUploadRefused('empty', __('This piece of the file is empty.'));
        }
        if ($size > $this->chunkBytes()) {
            throw new VideoUploadRefused('piece_too_big', __('This piece is larger than the box accepts.'), 413, ['chunk_bytes' => $this->chunkBytes()]);
        }

        // A closed upload gets no waiting file. The check under the lock below
        // is the one that decides between two requests at the same time.
        if (($row->status ?? 'open') !== 'open') {
            throw new VideoUploadRefused('closed', __('This upload is closed. Start it again.'), 409);
        }

        $part = $this->partPath((string) $row->id);
        $this->library->ensureDir(dirname($part));

        $handle = @fopen($part, 'c+b');
        if ($handle === false) {
            throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
        }

        $wrongType = false;
        $fresh = null;
        $received = 0;

        try {
            // One piece at a time for one file. The row is read again under the
            // lock, so two requests for the same byte cannot both write.
            flock($handle, LOCK_EX);

            $fresh = DB::table('media_uploads')->where('id', $row->id)->first();
            if ($fresh === null || $fresh->status !== 'open') {
                throw new VideoUploadRefused('closed', __('This upload is closed. Start it again.'), 409);
            }

            $received = (int) $fresh->received_bytes;
            if ($offset !== $received) {
                throw new VideoUploadRefused('offset', __('The box waits for another part of the file.'), 409, ['received_bytes' => $received]);
            }
            if ($received + $size > (int) $fresh->total_bytes) {
                throw new VideoUploadRefused('too_long', __('The file is longer than its stated size.'));
            }

            if ($received === 0) {
                $head = (string) file_get_contents($chunkPath, false, null, 0, self::HEAD_BYTES);
                $wrongType = ! $this->sniff((string) $fresh->kind, $head);
            }

            if (! $wrongType) {
                // Cut the file back to the counted bytes, then add the piece.
                // A piece that was half written before a crash is dropped here.
                ftruncate($handle, $received);
                fseek($handle, $received);
                $source = fopen($chunkPath, 'rb');
                $copied = $source === false ? false : stream_copy_to_stream($source, $handle);
                if ($source !== false) {
                    fclose($source);
                }
                fflush($handle);

                if ($copied !== $size) {
                    ftruncate($handle, $received);
                    throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
                }

                $received += $size;
                DB::table('media_uploads')->where('id', $fresh->id)->update([
                    'received_bytes' => $received,
                    'updated_at'     => now(),
                ]);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        if ($wrongType) {
            $this->stop($fresh);

            throw new VideoUploadRefused('wrong_type', $this->wrongTypeMessage((string) $fresh->kind));
        }

        $total = (int) $fresh->total_bytes;
        if ($received < $total) {
            return ['received_bytes' => $received, 'total_bytes' => $total, 'done' => false, 'video_id' => (string) $fresh->video_id];
        }

        return $this->finish($fresh);
    }

    /** Stop an upload and delete the bytes that arrived. */
    public function stop(object $row): void
    {
        DB::table('media_uploads')->where('id', $row->id)->where('status', 'open')->update([
            'status'     => 'stopped',
            'updated_at' => now(),
        ]);

        $part = $this->partPath((string) $row->id);
        if (is_file($part)) {
            @unlink($part);
        }
    }

    // ------------------------------------------------------------------
    // Remove a film
    // ------------------------------------------------------------------

    /** Is this id a film that came with the library (the generated list)? */
    public function inRegistry(string $videoId): bool
    {
        foreach ((array) config('cga.media.videos', []) as $video) {
            if (($video['id'] ?? null) === $videoId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove an uploaded film: its rows, its place on every surface and its
     * files. When the film sits on top of a film that came with the library,
     * only the rows go. The files stay, and the library film shows again.
     *
     * @return array{files_removed: int, kept_library_film: bool}
     */
    public function removeFilm(MediaVideo $video): array
    {
        $videoId = (string) $video->id;
        $registry = $this->inRegistry($videoId);
        $subject = (string) $video->subject;

        $files = [];
        if (! $registry && $this->safeFolder($subject)) {
            $master = (string) $video->master;
            if ($master !== '' && basename($master) === $master) {
                $files[] = $subject.'/'.$master;
            }
            foreach ($video->tracks as $track) {
                $name = (string) $track->name;
                if ($name !== '' && basename($name) === $name) {
                    $files[] = $this->trackRel($subject, (string) $track->kind, $name);
                }
            }
        }

        foreach (DB::table('media_uploads')->where('video_id', $videoId)->where('status', 'open')->get() as $open) {
            $this->stop($open);
        }

        DB::transaction(function () use ($video, $videoId, $registry): void {
            if (! $registry) {
                MediaSurfaceVideo::query()->where('video_id', $videoId)->delete();
                if (Schema::hasTable('media_hidden_videos')) {
                    DB::table('media_hidden_videos')->where('video_id', $videoId)->delete();
                }
            }
            MediaVideoTrack::query()->where('video_id', $videoId)->delete();
            $video->forceDelete();
        });

        $removed = 0;
        foreach ($files as $rel) {
            $abs = $this->library->destAbs($rel);
            if (is_file($abs) && @unlink($abs)) {
                $removed++;
            }
        }
        if ($files !== []) {
            // rmdir removes a folder only when it is empty, so other files stay.
            foreach (['/audio', '/captions', ''] as $tail) {
                $dir = $this->library->destAbs($subject.$tail);
                if (is_dir($dir)) {
                    @rmdir($dir);
                }
            }
        }

        Cache::forget('cga:media:present');

        return ['files_removed' => $removed, 'kept_library_film' => $registry];
    }

    // ------------------------------------------------------------------
    // The record of a change
    // ------------------------------------------------------------------

    /**
     * Write one entry in the audit log, when the box has one. The sqlite test
     * box has none, and a failed entry never undoes the change itself.
     *
     * @param  array<string, mixed>  $payload
     */
    public function audit(?string $actorId, string $event, array $payload, ?string $ref): void
    {
        if (! Schema::hasTable('audit_log')) {
            return;
        }

        try {
            app(AuditService::class)->append('education', $event, $payload, $ref, $actorId);
        } catch (\Throwable) {
            // The change is saved. A box without the audit lock still works.
        }
    }

    // ------------------------------------------------------------------
    // Inside
    // ------------------------------------------------------------------

    /**
     * The film an upload belongs to. An id names a film already in the
     * library. A title makes a new film, or names the film with that folder.
     *
     * @param  array<string, mixed>  $in
     * @return array{id: string, subject: string, title: string|null, summary: string|null, known: bool, record: array<string, mixed>|null}
     */
    private function filmFor(array $in): array
    {
        $videoId = trim((string) ($in['video_id'] ?? ''));

        if ($videoId !== '') {
            $record = $this->catalogRecord($videoId);
            if ($record === null || ! $this->safeFolder((string) ($record['subject'] ?? ''))) {
                throw new VideoUploadRefused('no_film', __('This film is not in the library.'));
            }

            return [
                'id'      => $videoId,
                'subject' => (string) $record['subject'],
                'title'   => null,
                'summary' => null,
                'known'   => true,
                'record'  => $record,
            ];
        }

        $title = trim((string) ($in['title'] ?? ''));
        $subject = $this->subject((string) ($in['subject'] ?? ''), $title);
        $slug = Str::slug($subject);
        if ($title === '' || $subject === '' || $slug === '') {
            throw new VideoUploadRefused('bad_name', __('Give the film a title with letters or digits.'));
        }

        $id = 'v-'.$slug;
        // The id and the folder name are database columns with a fixed length.
        if (strlen($id) > self::ID_MAX || mb_strlen($subject) > self::SUBJECT_MAX) {
            throw new VideoUploadRefused('long_name', __('This title is too long. Use a shorter title.'));
        }

        $record = $this->catalogRecord($id);
        if ($record !== null && $this->safeFolder((string) ($record['subject'] ?? ''))) {
            // The film has a folder already. New files go to that folder.
            $subject = (string) $record['subject'];
        }

        $summary = trim((string) ($in['summary'] ?? ''));

        return [
            'id'      => $id,
            'subject' => $subject,
            'title'   => $title,
            'summary' => $summary === '' ? null : $summary,
            'known'   => $record !== null,
            'record'  => $record,
        ];
    }

    /**
     * One film from the merged list (library and uploaded), or null.
     *
     * @return array<string, mixed>|null
     */
    private function catalogRecord(string $videoId): ?array
    {
        foreach (MediaMeta::catalog() as $record) {
            if (($record['id'] ?? null) === $videoId) {
                return $record;
            }
        }

        return null;
    }

    /** The file name of a film's master: the one the library names, else the usual one. */
    private function masterName(string $subject, ?array $record): string
    {
        $named = (string) ($record['master'] ?? '');

        return $named !== '' && basename($named) === $named ? $named : $subject.'-Silent.mp4';
    }

    /**
     * @param  array{subject: string, record: array<string, mixed>|null}  $film
     */
    private function masterOnDisk(array $film): bool
    {
        return $this->library->masterExists([
            'subject' => $film['subject'],
            'master'  => $this->masterName($film['subject'], $film['record']),
        ]);
    }

    /** A folder name that stays inside the library root. */
    private function safeFolder(string $subject): bool
    {
        return $subject !== ''
            && ! str_contains($subject, '/')
            && ! str_contains($subject, '\\')
            && ! str_contains($subject, "\0")
            && ! str_starts_with($subject, '.');
    }

    private function partPath(string $uploadId): string
    {
        return $this->library->destAbs(self::PARTS_DIR.'/'.$uploadId.'.part');
    }

    /** The folder whose disk is measured: the library root, or its parent before the root exists. */
    private function diskDir(): string
    {
        $root = $this->library->root();

        return is_dir($root) ? $root : dirname($root);
    }

    /**
     * Make the row agree with the bytes on disk before a sender goes on.
     * The smaller count wins, so no byte is counted that is not on disk.
     */
    private function settle(object $row): object
    {
        $part = $this->partPath((string) $row->id);
        clearstatcache(true, $part);
        $onDisk = is_file($part) ? (int) filesize($part) : 0;
        $received = min((int) $row->received_bytes, $onDisk);

        if ($received !== (int) $row->received_bytes) {
            DB::table('media_uploads')->where('id', $row->id)->update([
                'received_bytes' => $received,
                'updated_at'     => now(),
            ]);
        }

        return DB::table('media_uploads')->where('id', $row->id)->first();
    }

    /** Clear a few uploads that got no new piece for a long time. */
    private function clearStale(): void
    {
        $hours = max(1, (int) config('cga.media_local.upload.stale_hours', 48));

        $old = DB::table('media_uploads')
            ->where('status', 'open')
            ->where('updated_at', '<', now()->subHours($hours))
            ->limit(20)
            ->get();

        foreach ($old as $row) {
            $this->stop($row);
        }
    }

    private function wrongTypeMessage(string $kind): string
    {
        return match ($kind) {
            'captions' => __('This is not a caption file. A caption file is a WebVTT file.'),
            'audio'    => __('This is not a sound file. A sound file is an M4A file.'),
            default    => __('This is not a film file. A film is an MP4 file.'),
        };
    }

    /**
     * The last piece arrived. Check the whole file, move it to its final
     * name, and write the film and its track into the library tables.
     *
     * @return array{received_bytes: int, total_bytes: int, done: bool, video_id: string}
     */
    private function finish(object $row): array
    {
        $part = $this->partPath((string) $row->id);
        $total = (int) $row->total_bytes;
        $kind = (string) $row->kind;
        $subject = (string) $row->subject;
        $videoId = (string) $row->video_id;

        clearstatcache(true, $part);
        if (! is_file($part) || (int) filesize($part) !== $total) {
            $this->stop($row);

            throw new VideoUploadRefused('broken', __('The file did not arrive whole. Send it again.'), 409);
        }

        // A caption file is text. The limit for captions is small, so the
        // whole file is read once to check that it is valid text.
        if ($kind === 'captions' && ! mb_check_encoding((string) file_get_contents($part), 'UTF-8')) {
            $this->stop($row);

            throw new VideoUploadRefused('wrong_type', $this->wrongTypeMessage($kind));
        }

        $name = (string) ($row->name ?? '');
        if (! $this->safeFolder($subject) || ($kind !== 'master' && ($name === '' || basename($name) !== $name))) {
            $this->stop($row);

            throw new VideoUploadRefused('bad_name', __('Give the film a title with letters or digits.'));
        }

        $record = $this->catalogRecord($videoId);
        $masterName = $this->masterName($subject, $record);
        $rel = $kind === 'master' ? $subject.'/'.$masterName : $this->trackRel($subject, $kind, $name);
        $dest = $this->library->destAbs($rel);
        $this->library->ensureDir(dirname($dest));

        if (! $this->moveInto($part, $dest)) {
            $this->stop($row);

            throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
        }

        DB::transaction(function () use ($row, $record, $videoId, $subject, $masterName, $kind, $name): void {
            $this->filmRow($row, $record, $videoId, $subject, $masterName);

            if ($kind !== 'master') {
                MediaVideoTrack::query()->updateOrCreate(
                    ['video_id' => $videoId, 'kind' => $kind, 'code' => (string) $row->code],
                    ['name' => $name],
                );
            }

            DB::table('media_uploads')->where('id', $row->id)->update([
                'status'     => 'done',
                'updated_at' => now(),
            ]);
        });

        // A new master changes what the box can play. The next page reads it fresh.
        Cache::forget('cga:media:present');

        return ['received_bytes' => $total, 'total_bytes' => $total, 'done' => true, 'video_id' => $videoId];
    }

    /** Move a finished file to its final name. A copy is the fallback across disks. */
    private function moveInto(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }

        if (@copy($from, $to)) {
            @unlink($from);

            return true;
        }

        return false;
    }

    /**
     * The media_videos row of a film. A new row for a film that came with the
     * library takes that film's details and its track list, because an
     * uploaded row replaces the library record as a whole.
     *
     * @param  array<string, mixed>|null  $record
     */
    private function filmRow(object $row, ?array $record, string $videoId, string $subject, string $masterName): void
    {
        $video = MediaVideo::withTrashed()->find($videoId);

        if ($video !== null) {
            if ($video->trashed()) {
                $video->restore();
            }
            if ($row->kind === 'master' && $row->title !== null) {
                $video->update([
                    'title'   => (string) $row->title,
                    'summary' => $row->summary ?? $video->summary,
                    'master'  => $masterName,
                ]);
            }

            return;
        }

        $slug = (string) ($record['slug'] ?? '');
        if ($slug === '') {
            $slug = Str::slug($subject) ?: Str::after($videoId, 'v-');
        }

        $creator = (string) ($row->created_by ?? '');

        MediaVideo::query()->create([
            'id'         => $videoId,
            'subject'    => $subject,
            'slug'       => $slug,
            'master'     => $masterName,
            'title'      => (string) ($row->title ?? ($record['title'] ?? $subject)),
            'summary'    => $row->summary ?? ($record['summary'] ?? null),
            'poster'     => (string) ($record['poster'] ?? 'learn'),
            'seconds'    => $record['seconds'] ?? null,
            'source'     => MediaVideo::SOURCE,
            'created_by' => Str::isUuid($creator) ? $creator : null,
        ]);

        if ($record !== null && ($record['source'] ?? 'registry') === 'registry') {
            foreach (['audio', 'captions'] as $bucket) {
                foreach ((array) ($record[$bucket] ?? []) as $track) {
                    $code = (string) ($track['code'] ?? '');
                    $trackName = (string) ($track['name'] ?? '');
                    if ($code === '' || $trackName === '') {
                        continue;
                    }
                    MediaVideoTrack::query()->firstOrCreate(
                        ['video_id' => $videoId, 'kind' => $bucket, 'code' => $code],
                        ['name' => $trackName],
                    );
                }
            }
        }
    }

    /** Read a PHP size setting such as "8M" as bytes. Zero means no limit or unknown. */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;
        if ($value === '' || $number <= 0) {
            return 0;
        }

        return match (strtolower(substr($value, -1))) {
            'g'     => $number * 1024 * 1024 * 1024,
            'm'     => $number * 1024 * 1024,
            'k'     => $number * 1024,
            default => $number,
        };
    }
}
