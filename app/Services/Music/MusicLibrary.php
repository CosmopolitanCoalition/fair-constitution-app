<?php

namespace App\Services\Music;

use App\Jobs\Music\ScanMusicLibraryJob;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Sharing\Audience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0621 - the music of a person: the sound files in their media folder, described by the tags
 * read from each file.
 *
 * Who hears a track is decided by the audience class (App\Services\Sharing\Audience), class
 * "music". The owner always hears their own music. A person hears the music of another person
 * only while that person has opened the class to them, for example to a household they share.
 *
 * The tags are read by a queued job in bounded chunks (ScanMusicLibraryJob). A web request only
 * starts a scan and reads rows by their keys or by the owner index.
 */
class MusicLibrary
{
    public const CLASS_NAME = 'music';

    private const TABLE = 'music_tracks';

    private const SCANS = 'music_scans';

    /** The most results one search gives. */
    private const RESULTS = 50;

    /** The most words of one search that are matched. */
    private const WORDS = 6;

    /** How deep below the media folder a scan looks. */
    private const DEPTH = 8;

    /** The most names one folder listing gives a scan. */
    private const DIR_NAMES = 20000;

    /** The most stale rows one delete removes. */
    private const PURGE = 500;

    public function __construct(
        private readonly PersonalMediaFolder $folder,
        private readonly Audience $audience,
        private readonly TagReader $tags,
    ) {}

    /** False on a node before its database update. Every read then answers empty. */
    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(self::SCANS);
    }

    /**
     * The files a scan reads in one chunk. It follows the memory the worker may use, so a small
     * box reads small chunks. MUSIC_SCAN_CHUNK sets it by hand.
     */
    public static function chunkSize(): int
    {
        $set = (int) env('MUSIC_SCAN_CHUNK', 0);
        if ($set > 0) {
            return $set;
        }
        $limit = (string) ini_get('memory_limit');
        $mb = match (true) {
            $limit === '' || $limit === '-1' => 1024,
            str_ends_with(strtoupper($limit), 'G') => (int) $limit * 1024,
            str_ends_with(strtoupper($limit), 'M') => (int) $limit,
            str_ends_with(strtoupper($limit), 'K') => intdiv((int) $limit, 1024),
            default => intdiv((int) $limit, 1048576),
        };

        return max(50, min(500, intdiv(max(1, $mb), 2)));
    }

    // ── Who hears what ───────────────────────────────────────────────────────────────────────

    /**
     * The people whose music this person may hear: the person, and every person who opened the
     * music class to them now.
     *
     * @return list<string>
     */
    public function owners(string $viewerId): array
    {
        $ids = [$viewerId];
        foreach ($this->audience->classesOpenTo($viewerId) as $owner => $classes) {
            if (in_array(self::CLASS_NAME, $classes, true)) {
                $ids[] = (string) $owner;
            }
        }

        return array_values(array_unique($ids));
    }

    /** May this person hear this track now? */
    public function mayHear(?string $viewerId, object $track): bool
    {
        if ($viewerId === null) {
            return false;
        }
        $owner = (string) $track->user_id;

        return ($owner === $viewerId || $this->audience->mayClass($viewerId, $owner, self::CLASS_NAME)) && $this->unlocked([$track]) !== [];
    }

    /**
     * The tracks without those in a library their owner locked, while the locked area is closed (W-0607).
     * When the check cannot run, every track of that owner counts as closed.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function unlocked(array $rows): array
    {
        $closed = [];

        return array_values(array_filter($rows, function ($row) use (&$closed) {
            $owner = (string) $row->user_id;
            $closed[$owner] ??= rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($owner), fn () => fn (string $path): bool => true, false);

            return ! $closed[$owner]((string) $row->path);
        }));
    }

    /** One track row by its id, or null. */
    public function track(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /**
     * The tracks with these ids that this person may hear, in the order given.
     *
     * @param  list<string>  $ids
     * @return list<object>
     */
    public function audible(string $viewerId, array $ids): array
    {
        $ids = array_values(array_filter(array_map('strval', $ids), fn ($id) => Str::isUuid($id)));
        if ($ids === [] || ! $this->ready()) {
            return [];
        }
        $rows = DB::table(self::TABLE)->whereIn('id', array_slice(array_unique($ids), 0, 1000))->get()->keyBy('id');
        $owners = array_flip($this->owners($viewerId));
        $out = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if ($row !== null && isset($owners[(string) $row->user_id])) {
                $out[] = $row;
            }
        }

        return $this->unlocked($out);
    }

    /** The real path of a track's file, or null when the owner's folder no longer holds it. */
    public function file(object $track): ?string
    {
        $root = $this->folder->root((string) $track->user_id);
        $file = $root === null ? null : $this->folder->resolve($root, (string) $track->path);

        return $file !== null && is_file($file) && PersonalMediaFolder::kind($file) === 'audio' ? $file : null;
    }

    /**
     * An address a speaker can open for this track, with no session. Null when the person may not
     * hear the track. The address names no file and stops working after a few hours.
     */
    public function speakerAddress(string $viewerId, object $track): ?string
    {
        if (! $this->mayHear($viewerId, $track)) {
            return null;
        }

        return $this->folder->outAddress((string) $track->user_id, (string) $track->path);
    }

    // ── Search ───────────────────────────────────────────────────────────────────────────────

    /**
     * Tracks whose title, artist, album or file name hold every word. The search reads the rows of
     * the person and of the people who share their music with them, through the owner index.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $viewerId, string $query, int $limit = self::RESULTS): array
    {
        if (! $this->ready()) {
            return [];
        }
        $words = self::words($query);
        $owners = $this->owners($viewerId);
        $q = DB::table(self::TABLE)->whereIn('user_id', $owners);
        foreach (array_slice($words, 0, self::WORDS) as $word) {
            $q->where('search_text', 'like', '%'.$word.'%');
        }
        $limit = max(1, min(self::RESULTS, $limit));
        $q->orderBy('artist')->orderBy('album')->orderBy('track_no')->orderBy('title')->orderBy('id');
        // Tracks of a locked library leave the page of results, so the next page fills their places. At most 20 pages are read.
        $rows = [];
        for ($page = 0; $page < 20 && count($rows) < $limit; $page++) {
            $read = (clone $q)->offset($page * self::RESULTS)->limit(self::RESULTS)->get();
            $rows = array_merge($rows, $this->unlocked($read->all()));
            if ($read->count() < self::RESULTS) {
                break;
            }
        }

        return $this->present($viewerId, array_slice($rows, 0, $limit));
    }

    /**
     * Tracks as the page and the assistant show them. A track of another person carries that
     * person's name, read by key.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    public function present(string $viewerId, array $rows): array
    {
        $others = [];
        foreach ($rows as $row) {
            if ((string) $row->user_id !== $viewerId) {
                $others[(string) $row->user_id] = true;
            }
        }
        $names = $others === [] ? [] : DB::table('users')->whereIn('id', array_keys($others))->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) (($u->display_name ?? null) ?: $u->name)])->all();

        return array_map(fn ($r) => [
            'id' => (string) $r->id,
            'title' => (string) $r->title,
            'artist' => $r->artist !== null ? (string) $r->artist : null,
            'album' => $r->album !== null ? (string) $r->album : null,
            'track' => $r->track_no !== null ? (int) $r->track_no : null,
            'duration' => $r->duration !== null ? (int) $r->duration : null,
            'audio_streams' => (int) $r->audio_streams,
            'mine' => (string) $r->user_id === $viewerId,
            'owner' => (string) $r->user_id === $viewerId ? null : ($names[(string) $r->user_id] ?? null),
            'src' => '/workspace/music/stream/'.$r->id,
        ], $rows);
    }

    /** @return list<string> lower case words with letters and digits only */
    public static function words(string $s): array
    {
        $s = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($s))));

        return $s === '' ? [] : array_values(array_unique(explode(' ', $s)));
    }

    // ── Sharing ──────────────────────────────────────────────────────────────────────────────

    /**
     * The owner opens or closes their music to one household. The other rings of the class stay.
     * Returns null when it was done, else one sentence that says why not.
     */
    public function shareWith(string $userId, string $householdId, bool $on): ?string
    {
        $id = Audience::classKey($userId, self::CLASS_NAME);
        $rings = array_values(array_filter($this->audience->rings('data_class', $id),
            fn ($r) => ! ($r['ring'] === 'household' && $r['ring_id'] === $householdId)));
        if ($on) {
            $rings[] = ['ring' => 'household', 'ring_id' => $householdId, 'guests' => false];
        }

        return $this->audience->set($userId, 'data_class', $id, $rings);
    }

    /** @return list<string> the households the person opened their music to */
    public function sharedHouseholds(string $userId): array
    {
        $out = [];
        foreach ($this->audience->rings('data_class', Audience::classKey($userId, self::CLASS_NAME)) as $ring) {
            if ($ring['ring'] === 'household' && $ring['ring_id'] !== null) {
                $out[] = $ring['ring_id'];
            }
        }

        return $out;
    }

    // ── The scan ─────────────────────────────────────────────────────────────────────────────

    /**
     * Where the scan of the person's folder stands, and how many tracks are known.
     *
     * @return array{state: string, files_seen: int, tracks: int, started_at: ?string, finished_at: ?string, error: ?string, folder: bool}
     */
    public function status(string $userId): array
    {
        $folder = $this->folder->root($userId) !== null;
        if (! $this->ready()) {
            return ['state' => 'none', 'files_seen' => 0, 'tracks' => 0, 'started_at' => null, 'finished_at' => null, 'error' => null, 'folder' => $folder];
        }
        $scan = DB::table(self::SCANS)->where('user_id', $userId)->first();

        return [
            'state' => $scan ? (string) $scan->state : 'none',
            'files_seen' => $scan ? (int) $scan->files_seen : 0,
            'tracks' => DB::table(self::TABLE)->where('user_id', $userId)->count(),
            'started_at' => $scan && $scan->started_at ? (string) $scan->started_at : null,
            'finished_at' => $scan && $scan->finished_at ? (string) $scan->finished_at : null,
            'error' => $scan && $scan->error ? (string) $scan->error : null,
            'folder' => $folder,
        ];
    }

    /**
     * Starts a new scan of the person's folder, or starts again a scan that stopped. The reading
     * happens in a queued job. Returns null when it was started, else one sentence that says why not.
     */
    public function startScan(string $userId): ?string
    {
        if (! $this->ready()) {
            return __('The music library is not set up on this box yet.');
        }
        if ($this->folder->root($userId) === null) {
            return __('Your media folder is not connected. Connect it under Connected services.');
        }
        $row = ['state' => 'queued', 'pending' => json_encode([['', 0, 0]]), 'files_seen' => 0, 'chunks' => 0, 'error' => null,
            'started_at' => now(), 'finished_at' => null, 'updated_at' => now()];
        if (DB::table(self::SCANS)->where('user_id', $userId)->exists()) {
            DB::table(self::SCANS)->where('user_id', $userId)->update($row);
        } else {
            DB::table(self::SCANS)->insert($row + ['user_id' => $userId, 'created_at' => now()]);
        }
        ScanMusicLibraryJob::dispatch($userId);

        return null;
    }

    /**
     * Reads one bounded chunk of the person's folder and commits it. Returns true when more of the
     * folder remains, so the job queues the next chunk. A scan that was stopped half way goes on
     * from the last committed chunk.
     */
    public function scanChunk(string $userId, int $budget): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $scan = DB::table(self::SCANS)->where('user_id', $userId)->first();
        if ($scan === null || ! in_array((string) $scan->state, ['queued', 'running'], true)) {
            return false;
        }
        $root = $this->folder->root($userId);
        if ($root === null) {
            DB::table(self::SCANS)->where('user_id', $userId)->update(['state' => 'failed', 'error' => __('The media folder is not connected.'), 'updated_at' => now()]);

            return false;
        }
        $pending = json_decode((string) $scan->pending, true);
        $pending = is_array($pending) ? $pending : [];
        $read = 0;
        $looked = 0;
        $startedAt = $scan->started_at ? (string) $scan->started_at : (string) now();
        while ($pending !== [] && $read < $budget && $looked < $budget * 20) {
            [$rel, $depth, $offset] = array_pad((array) $pending[0], 3, 0);
            $rel = (string) $rel;
            $dir = $rel === '' ? $root : $this->folder->resolve($root, $rel);
            $names = $dir !== null && is_dir($dir) ? (@scandir($dir) ?: []) : [];
            $names = array_slice($names, 0, self::DIR_NAMES);
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            $i = (int) $offset;
            for (; $i < count($names) && $read < $budget && $looked < $budget * 20; $i++) {
                $name = (string) $names[$i];
                $looked++;
                if ($name === '' || $name[0] === '.') {
                    continue;
                }
                $full = $dir.DIRECTORY_SEPARATOR.$name;
                // A name that is not valid text, or a path too long for its row, cannot be kept. It is left out, and the scan goes on.
                if (! mb_check_encoding($name, 'UTF-8') || strlen($rel.'/'.$name) > 1000) {
                    continue;
                }
                if (is_link($full)) {
                    continue;
                }
                $child = ltrim($rel.'/'.$name, '/');
                if (is_dir($full)) {
                    if ((int) $depth < self::DEPTH) {
                        $pending[] = [$child, (int) $depth + 1, 0];
                    }
                    continue;
                }
                if (PersonalMediaFolder::kind($name) !== 'audio') {
                    continue;
                }
                $read++;
                try {
                    $this->record($userId, $child, $full);
                } catch (\Throwable $e) {
                    // One file that cannot be kept does not stop the scan of the others.
                    report($e);
                }
            }
            if ($i >= count($names)) {
                array_shift($pending);
            } else {
                $pending[0] = [$rel, (int) $depth, $i];
            }
        }
        $done = $pending === [];
        DB::table(self::SCANS)->where('user_id', $userId)->update([
            'state' => $done ? 'done' : 'running', 'pending' => json_encode($pending), 'files_seen' => (int) $scan->files_seen + $read,
            'chunks' => (int) $scan->chunks + 1, 'finished_at' => $done ? now() : null, 'updated_at' => now(),
        ]);
        if ($done) {
            $this->purge($userId, $startedAt);
        }

        return ! $done;
    }

    /** Marks a scan that could not go on, so the page does not show it as running. */
    public function failScan(string $userId, string $why): void
    {
        if ($this->ready()) {
            DB::table(self::SCANS)->where('user_id', $userId)->whereIn('state', ['queued', 'running'])
                ->update(['state' => 'failed', 'error' => mb_substr($why, 0, 250), 'updated_at' => now()]);
        }
    }

    /** Reads the tags of one file and keeps its row. A file that did not change keeps its tags. */
    private function record(string $userId, string $rel, string $full): void
    {
        $key = hash('sha256', $rel);
        $bytes = (int) @filesize($full);
        $mtime = (int) @filemtime($full);
        $have = DB::table(self::TABLE)->where('user_id', $userId)->where('path_key', $key)->first(['id', 'bytes', 'mtime']);
        if ($have !== null && (int) $have->bytes === $bytes && (int) $have->mtime === $mtime) {
            DB::table(self::TABLE)->where('id', $have->id)->update(['scanned_at' => now()]);

            return;
        }
        $tags = $this->tags->read($full);
        $base = pathinfo($rel, PATHINFO_FILENAME);
        // With no title in the file, the file name is the title. A leading number is the track number.
        $track = $tags['track'];
        if ($tags['title'] === null && preg_match('/^(\d{1,3})[\s._-]+(.+)$/u', $base, $m)) {
            $track ??= (int) $m[1];
            $base = $m[2];
        }
        $title = mb_substr($tags['title'] ?? $base, 0, 200);
        $search = mb_substr(implode(' ', self::words($title.' '.($tags['artist'] ?? '').' '.($tags['album'] ?? '').' '.pathinfo($rel, PATHINFO_FILENAME))), 0, 800);
        $row = ['path' => $rel, 'title' => $title, 'artist' => $tags['artist'], 'album' => $tags['album'], 'track_no' => $track,
            'duration' => $tags['duration'], 'audio_streams' => $tags['audio_streams'], 'bytes' => $bytes, 'mtime' => $mtime,
            'search_text' => $search, 'scanned_at' => now(), 'updated_at' => now()];
        if ($have !== null) {
            DB::table(self::TABLE)->where('id', $have->id)->update($row);
        } else {
            DB::table(self::TABLE)->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'path_key' => $key, 'created_at' => now()]);
        }
    }

    /** Removes the rows of files that the finished scan did not find, a bounded number at a time. */
    private function purge(string $userId, string $startedAt): void
    {
        for ($round = 0; $round < 200; $round++) {
            $ids = DB::table(self::TABLE)->where('user_id', $userId)
                ->where(fn ($w) => $w->whereNull('scanned_at')->orWhere('scanned_at', '<', $startedAt))
                ->limit(self::PURGE)->pluck('id')->all();
            if ($ids === []) {
                return;
            }
            DB::table(self::TABLE)->whereIn('id', $ids)->delete();
            if (Schema::hasTable('music_playlist_items')) {
                DB::table('music_playlist_items')->whereIn('track_id', $ids)->delete();
            }
        }
    }
}
