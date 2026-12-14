<?php

namespace App\Services\Feed\Copies;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Feed\PostReach;
use App\Services\Household\HouseholdFiles;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lane media-copies (W-0754). This node is a reader's node: it keeps copies of post media from
 * linked nodes for a time.
 *
 * The list of posts from a linked node (PostReach) carries a reference to each file: its id, type,
 * size, name and SHA-256. Never the bytes. When a reader here opens a file:
 *   1. The reader must stand on the link the post came under.
 *   2. The reader needs a permit: the owner's node said yes for THIS reader, until a time. With no
 *      live permit, this node asks the owner's node. A refusal removes the copy and the post here.
 *   3. With no copy, this node reads the file from the owner's node in ranges, checks the SHA-256
 *      of the whole file against the signed list, and keeps it in the copy store.
 *   4. The copy is sent to the reader, with range support. The next play is served from the copy,
 *      also when the owner's node is switched off, for as long as the reader's permit lasts.
 *   5. A copy not checked for the recheck time is checked with the owner's node before it is
 *      served. When the owner's node cannot be reached, the copy is served on the live permit.
 *
 * The copy store never holds more than its size: before a copy is written, the copies played
 * longest ago are removed until the new one fits, and the run does the same. A file larger than
 * the whole store is passed through and not kept. Each copy has a time to live.
 *
 * The owner's node tells this node to remove a copy (notice), and answers a check on a slow
 * schedule. A notice is accepted only from the node the copy came from, under an active link.
 */
class PostMediaCopies
{
    public const TABLE = 'post_media_copies';

    public const PERMITS = 'post_media_permits';

    /** The most rows one step of a run reads. */
    private const RUN_ROWS = 200;

    /** The most links one slow check asks. */
    private const CHECK_LINKS = 20;

    /** The most copies one step of eviction reads. */
    private const EVICT_ROWS = 50;

    /** One piece of a file sent to the reader, in bytes. */
    private const SEND_PIECE = 65536;

    public function __construct(
        private readonly PostReach $reach,
        private readonly JoinLinks $links,
        private readonly FederationClient $client,
        private readonly PostCopySettings $settings,
    ) {}

    public function ready(): bool
    {
        try {
            return $this->reach->ready() && Schema::hasTable(self::TABLE) && Schema::hasTable(self::PERMITS) && $this->settings->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    // ── The reader opens a file ──────────────────────────────────────────────────────────────

    /**
     * The answer to a reader who opens one file of a post from a linked node. Null means "not
     * found": the reader may not read it, or it cannot be had now.
     */
    public function response(User $by, string $copyId, string $fileId, ?string $range): ?Response
    {
        if (! $this->ready()) {
            return $this->passThrough($by, $copyId, $fileId);
        }
        if (! Str::isUuid($copyId) || ! Str::isUuid($fileId)) {
            return null;
        }
        $post = DB::table('feed_remote_posts')->where('id', $copyId)->first();
        if ($post === null || ! in_array((string) $post->link_id, array_column($this->links->nodeLinks($by), 'link_id'), true)) {
            return null;
        }
        $entry = null;
        foreach ((array) json_decode((string) $post->files, true) as $f) {
            if (is_array($f) && ($f['id'] ?? null) === strtolower($fileId)) {
                $entry = $f;
            }
        }
        if ($entry === null) {
            return null;
        }
        $link = DB::table('peer_links')->where('id', $post->link_id)->where('status', 'active')->first();
        if ($link === null) {
            $this->dropLink((string) $post->link_id);

            return null;
        }
        $peer = $this->peerOf($link);
        $postId = (string) $post->source_post_id;
        $fileId = strtolower($fileId);
        $userId = (string) $by->id;

        $permit = DB::table(self::PERMITS)->where('link_id', $link->id)->where('source_post_id', $postId)->where('file_id', $fileId)
            ->where('reader_user_id', $userId)->where('until', '>', now())->exists();
        $stored = $this->stored((string) $link->id, $postId, $fileId);
        $stale = $stored !== null && ($stored->checked_at === null || Carbon::parse((string) $stored->checked_at)->lt(now()->subMinutes($this->settings->recheckMinutes())));

        if (! $permit || $stored === null || $stale) {
            $answer = $peer === null ? ['state' => 'unreachable'] : $this->askPermit($link, $peer, $postId, $fileId, $userId);
            $state = $answer['state'];
            if ($state === 'ok') {
                $this->keepPermit((string) $link->id, $postId, $fileId, $userId, $answer['until']);
                $permit = true;
                if ($stored !== null) {
                    DB::table(self::TABLE)->where('id', $stored->id)->update(['checked_at' => now(), 'updated_at' => now()]);
                }
            } elseif (in_array($state, PostMediaWire::GONE, true)) {
                // The owner's node does not offer this post to this node now. The copy and the post go.
                $this->forget((string) $link->id, $postId, null);
                DB::table('feed_remote_posts')->where('id', $post->id)->delete();

                return null;
            } elseif ($state === 'not_audience') {
                DB::table(self::PERMITS)->where('link_id', $link->id)->where('source_post_id', $postId)->where('file_id', $fileId)->where('reader_user_id', $userId)->delete();

                return null;
            }
            // Any other answer: the owner's node cannot be reached now. A live permit still holds.
        }
        if (! $permit) {
            return null;
        }
        if ($stored === null) {
            if ($peer === null) {
                return null;
            }
            if ($this->filling((string) $link->id, $postId, $fileId)) {
                // Another play of the same file is filling the copy now. This play reads the file
                // from the owner's node and keeps nothing, so neither play breaks the other.
                return $this->passThrough($by, $copyId, $fileId);
            }
            $bytes = (int) $entry['bytes'];
            if (! $this->makeRoom($bytes)) {
                // Larger than the whole store: passed through to the reader, not kept.
                return $this->passThrough($by, $copyId, $fileId);
            }
            $stored = $this->fetch($link, $peer, $postId, $entry, $userId);
            if ($stored === null) {
                return null;
            }
        }
        DB::table(self::TABLE)->where('id', $stored->id)->update(['last_played_at' => now(), 'updated_at' => now()]);

        return $this->send($stored, $range);
    }

    /** The complete copy of one file that is still alive, or null. A copy whose bytes are missing goes. */
    private function stored(string $linkId, string $postId, string $fileId): ?object
    {
        $row = DB::table(self::TABLE)->where('link_id', $linkId)->where('source_post_id', $postId)->where('file_id', $fileId)->first();
        if ($row === null) {
            return null;
        }
        if ((string) $row->state !== 'complete' && $this->freshFill($row)) {
            // Another play is filling this copy now. It is not ready, and it is not removed.
            return null;
        }
        if ((string) $row->state !== 'complete' || Carbon::parse((string) $row->expires_at)->lte(now()) || ! Storage::disk($this->settings->disk())->exists((string) $row->path)) {
            $this->drop($row);

            return null;
        }

        return $row;
    }

    /** Is a copy of this file being filled now by another play? */
    private function filling(string $linkId, string $postId, string $fileId): bool
    {
        $row = DB::table(self::TABLE)->where('link_id', $linkId)->where('source_post_id', $postId)->where('file_id', $fileId)
            ->where('state', '!=', 'complete')->first();

        return $row !== null && $this->freshFill($row);
    }

    /** A filling copy that received a range within the time one range may take. Older ones were left by a stopped play. */
    private function freshFill(object $row): bool
    {
        return $row->updated_at !== null && Carbon::parse((string) $row->updated_at)->gte(now()->subSeconds($this->fillSeconds()));
    }

    private function fillSeconds(): int
    {
        return $this->fileTimeout() + 60;
    }

    /**
     * Asks the owner's node for a permit for one reader.
     *
     * @return array{state: string, until?: Carbon}
     */
    private function askPermit(object $link, FederationPeer $peer, string $postId, string $fileId, string $userId): array
    {
        $nonce = Str::random(32);
        $reader = PostMediaWire::readerRef((string) $link->wire_id, $userId);
        try {
            $response = $this->client->get((string) $peer->url, PostMediaWire::PERMIT_PATH,
                ['link' => (string) $link->wire_id, 'post' => $postId, 'file' => $fileId, 'reader' => $reader, 'nonce' => $nonce], $this->timeout());
        } catch (\Throwable) {
            return ['state' => 'unreachable'];
        }
        $json = $response->json();
        if ($response->status() !== 200) {
            $state = is_array($json) ? ($json['state'] ?? null) : null;

            return ['state' => in_array($state, PostMediaWire::GONE, true) || $state === 'not_audience' ? $state : 'unreachable'];
        }
        if (strlen($response->body()) > PostMediaWire::MAX_ANSWER_BYTES) {
            return ['state' => 'bad_answer'];
        }
        $data = PostMediaWire::open($json, (string) $peer->server_id, (string) $peer->public_key, (string) $link->wire_id, $nonce);
        $p = is_array($data['permit'] ?? null) ? $data['permit'] : null;
        if ($p === null || ($p['post'] ?? null) !== $postId || ($p['file'] ?? null) !== $fileId || ($p['reader'] ?? null) !== $reader || ! is_string($p['until'] ?? null)) {
            return ['state' => 'bad_answer'];
        }
        try {
            $until = Carbon::parse($p['until'])->utc();
        } catch (\Throwable) {
            return ['state' => 'bad_answer'];
        }

        return ['state' => 'ok', 'until' => $until];
    }

    /** Keeps the yes of the owner's node for one reader. It never lasts longer than this node allows. */
    private function keepPermit(string $linkId, string $postId, string $fileId, string $userId, Carbon $until): void
    {
        $until = $until->min(now()->addMinutes($this->settings->permitMinutes()));
        $q = DB::table(self::PERMITS)->where('link_id', $linkId)->where('source_post_id', $postId)->where('file_id', $fileId)->where('reader_user_id', $userId);
        if ((clone $q)->exists()) {
            $q->update(['until' => $until]);
        } else {
            DB::table(self::PERMITS)->insert(['id' => (string) Str::uuid(), 'link_id' => $linkId, 'source_post_id' => $postId, 'file_id' => $fileId,
                'reader_user_id' => $userId, 'until' => $until, 'created_at' => now()]);
        }
    }

    /**
     * Reads one file from the owner's node in ranges into the copy store. The SHA-256 of the whole
     * file must match the signed list. Null when any part fails; nothing is kept then.
     */
    private function fetch(object $link, FederationPeer $peer, string $postId, array $entry, string $userId): ?object
    {
        $fileId = (string) $entry['id'];
        $bytes = (int) $entry['bytes'];
        $id = (string) Str::uuid();
        $path = PostCopySettings::FOLDER.'/'.$id.'.bin';
        // A row left by a run that stopped half way is replaced.
        DB::table(self::TABLE)->where('link_id', $link->id)->where('source_post_id', $postId)->where('file_id', $fileId)->get()
            ->reject(fn ($r) => (string) $r->state !== 'complete' && $this->freshFill($r))->each(fn ($r) => $this->drop($r));
        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'link_id' => (string) $link->id, 'source_server_id' => strtolower((string) $peer->server_id), 'source_post_id' => $postId,
                'file_id' => $fileId, 'mime' => mb_substr((string) $entry['mime'], 0, 100), 'name' => mb_substr(HouseholdFiles::safeName((string) ($entry['name'] ?? 'file')), 0, 190),
                'bytes' => $bytes, 'sha256' => (string) $entry['sha256'], 'path' => $path, 'state' => 'filling',
                'expires_at' => now()->addHours($this->settings->ttlHours()), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // Another play of the same file is filling it now.
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        $disk = Storage::disk($this->settings->disk());
        $ok = false;
        $handle = null;
        try {
            $disk->put($path, '');
            $handle = fopen($disk->path($path), 'wb');
            if ($handle === false) {
                throw new \RuntimeException('The copy file could not be opened.');
            }
            $hash = hash_init('sha256');
            $chunk = $this->settings->chunkBytes();
            $reader = PostMediaWire::readerRef((string) $link->wire_id, $userId);
            for ($from = 0; $from < $bytes; $from += $chunk) {
                $to = min($bytes, $from + $chunk) - 1;
                $response = $this->client->get((string) $peer->url, PostMediaWire::RANGE_PATH,
                    ['link' => (string) $link->wire_id, 'post' => $postId, 'file' => $fileId, 'reader' => $reader, 'from' => $from, 'to' => $to], $this->fileTimeout());
                if (! in_array($response->status(), [200, 206], true)) {
                    $state = is_array($response->json()) ? ($response->json('state') ?? null) : null;
                    if (in_array($state, PostMediaWire::GONE, true)) {
                        $this->forget((string) $link->id, $postId, null);
                    }
                    throw new \RuntimeException('The owner\'s node refused a range.');
                }
                $body = $response->body();
                if (strlen($body) !== $to - $from + 1) {
                    throw new \RuntimeException('A range came back with the wrong length.');
                }
                fwrite($handle, $body);
                hash_update($hash, $body);
                // The copy is still being filled: other plays leave it alone.
                DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);
            }
            fclose($handle);
            $handle = null;
            $ok = hash_equals((string) $entry['sha256'], hash_final($hash));
        } catch (\Throwable) {
            $ok = false;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        if (! $ok) {
            $this->drop($row);

            return null;
        }
        DB::table(self::TABLE)->where('id', $id)->update(['state' => 'complete', 'checked_at' => now(), 'last_played_at' => now(), 'updated_at' => now()]);

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /** Sends a copy to the reader: the whole file, or the one range the reader asked for. */
    private function send(object $row, ?string $range): Response
    {
        $abs = Storage::disk($this->settings->disk())->path((string) $row->path);
        $size = (int) @filesize($abs);
        $from = 0;
        $to = $size - 1;
        $status = 200;
        $headers = [
            'Content-Type' => (string) $row->mime,
            'Content-Disposition' => 'inline; filename="'.HouseholdFiles::safeName((string) $row->name).'"',
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        if (is_string($range) && $range !== '') {
            $asked = self::parseRange($range, $size);
            if ($asked === null) {
                return new Response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            [$from, $to] = $asked;
            $status = 206;
            $headers['Content-Range'] = "bytes $from-$to/$size";
        }
        $headers['Content-Length'] = (string) max(0, $to - $from + 1);

        return new StreamedResponse(function () use ($abs, $from, $to) {
            $h = @fopen($abs, 'rb');
            if ($h === false) {
                return;
            }
            fseek($h, $from);
            $left = $to - $from + 1;
            while ($left > 0 && ! feof($h)) {
                $piece = fread($h, min(self::SEND_PIECE, $left));
                if ($piece === false || $piece === '') {
                    break;
                }
                $left -= strlen($piece);
                echo $piece;
                flush();
            }
            fclose($h);
        }, $status, $headers);
    }

    /**
     * One byte range of a Range header: "bytes=a-b", "bytes=a-" or "bytes=-n". Several ranges are
     * answered with the first. Null when the range cannot be served.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function parseRange(string $header, int $size): ?array
    {
        if ($size <= 0 || preg_match('/^bytes=\s*(\d*)\s*-\s*(\d*)/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            $n = (int) $m[2];
            if ($n <= 0) {
                return null;
            }

            return [max(0, $size - $n), $size - 1];
        }
        $from = (int) $m[1];
        $to = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);

        return $from > $to || $from >= $size ? null : [$from, $to];
    }

    /** The old way, for a node without the copy store or a file larger than the store: read now, keep nothing. */
    private function passThrough(User $by, string $copyId, string $fileId): ?Response
    {
        $found = $this->reach->remoteFile($by, $copyId, $fileId);
        if ($found === null) {
            return null;
        }

        return new Response($found['body'], 200, [
            'Content-Type' => $found['mime'],
            'Content-Disposition' => 'inline; filename="'.HouseholdFiles::safeName($found['name']).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    // ── The size of the store ────────────────────────────────────────────────────────────────

    /** The bytes the store holds now, filling copies included. */
    public function usedBytes(): int
    {
        return $this->ready() ? (int) DB::table(self::TABLE)->sum('bytes') : 0;
    }

    /**
     * Removes the copies played longest ago until $need more bytes fit in the store. False when
     * $need is larger than the whole store.
     */
    public function makeRoom(int $need): bool
    {
        $used = $this->usedBytes();
        $max = $this->settings->maxBytes($used);
        if ($need > $max) {
            return false;
        }
        // Each round removes up to EVICT_ROWS copies. The store is small: a few rounds at most.
        for ($round = 0; $round < 100 && $used + $need > $max; $round++) {
            // A copy another play is filling now is not removed under it.
            $rows = DB::table(self::TABLE)
                ->where(fn ($w) => $w->where('state', 'complete')->orWhere('updated_at', '<', now()->subSeconds($this->fillSeconds())))
                ->orderByRaw('COALESCE(last_played_at, created_at)')->orderBy('id')->limit(self::EVICT_ROWS)->get();
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                if ($used + $need <= $max) {
                    break;
                }
                $this->drop($row);
                $used -= (int) $row->bytes;
            }
        }

        return $used + $need <= $max;
    }

    // ── Removal ──────────────────────────────────────────────────────────────────────────────

    /** Removes one copy: its bytes and its row. */
    private function drop(object $row): void
    {
        try {
            Storage::disk($this->settings->disk())->delete((string) $row->path);
        } catch (\Throwable) {
            // A file that is not there is already removed.
        }
        DB::table(self::TABLE)->where('id', $row->id)->delete();
    }

    /** Removes the copies of one post (or of one file of it) under one link, and the permits for them. Returns the copies removed. */
    public function forget(string $linkId, string $postId, ?string $fileId): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table(self::TABLE)->where('link_id', $linkId)->where('source_post_id', $postId)
            ->when($fileId !== null, fn ($q) => $q->where('file_id', $fileId))->limit(self::RUN_ROWS)->get();
        $rows->each(fn ($r) => $this->drop($r));
        DB::table(self::PERMITS)->where('link_id', $linkId)->where('source_post_id', $postId)
            ->when($fileId !== null, fn ($q) => $q->where('file_id', $fileId))->delete();

        return $rows->count();
    }

    /** Removes every copy and permit under one link. PostReach calls this when the copies of the link go. */
    public function dropLink(string $linkId): void
    {
        if (! $this->ready()) {
            return;
        }
        DB::table(self::TABLE)->where('link_id', $linkId)->limit(self::RUN_ROWS * 5)->get()->each(fn ($r) => $this->drop($r));
        DB::table(self::PERMITS)->where('link_id', $linkId)->delete();
    }

    /** Removes the copies under one link whose post is not kept here any more. PostReach calls this after each list. */
    public function dropMissing(string $linkId): void
    {
        if (! $this->ready()) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('link_id', $linkId)->limit(self::RUN_ROWS * 5)->get();
        if ($rows->isEmpty()) {
            return;
        }
        $kept = DB::table('feed_remote_posts')->where('link_id', $linkId)->whereIn('source_post_id', $rows->pluck('source_post_id')->unique()->values()->all())
            ->pluck('source_post_id')->map(fn ($v) => strtolower((string) $v))->all();
        foreach ($rows as $row) {
            if (! in_array(strtolower((string) $row->source_post_id), $kept, true)) {
                $this->forget($linkId, (string) $row->source_post_id, null);
            }
        }
    }

    /**
     * The owner's node says: remove the copies of these files. Accepted only from the node the
     * copies came from, under an active link. A notice that arrives twice changes nothing.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receiveNotice(FederationPeer $peer, mixed $wireId, mixed $items): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        if (! is_string($wireId) || ! Str::isUuid($wireId) || ! is_array($items) || count($items) > PostMediaWire::MAX_ITEMS) {
            return [422, ['state' => 'invalid']];
        }
        $link = DB::table('peer_links')->where('wire_id', $wireId)->whereIn('direction', ['incoming', 'outgoing'])
            ->where('peer_server_id', (string) $peer->server_id)->first();
        if ($link === null || (string) $link->status !== 'active') {
            return [404, ['state' => 'no_link']];
        }
        $clean = [];
        foreach ($items as $item) {
            $post = is_array($item) ? ($item['post'] ?? null) : null;
            $file = is_array($item) ? ($item['file'] ?? null) : null;
            if (! is_string($post) || ! Str::isUuid($post) || ($file !== null && (! is_string($file) || ! Str::isUuid($file)))) {
                return [422, ['state' => 'invalid']];
            }
            $clean[] = [strtolower($post), $file !== null ? strtolower($file) : null];
        }
        $removed = 0;
        foreach ($clean as [$post, $file]) {
            $removed += $this->forget((string) $link->id, $post, $file);
        }

        return [200, ['state' => 'ok', 'removed' => $removed]];
    }

    // ── The run ──────────────────────────────────────────────────────────────────────────────

    /**
     * One bounded run: copies past their time and under ended links go, the store is brought
     * within its size, ended permits go, and the copies not checked for the check time are
     * checked with the owner's node.
     *
     * @return array<string, int>
     */
    public function sweep(): array
    {
        $out = ['expired' => 0, 'ended' => 0, 'trimmed' => 0, 'permits' => 0, 'checked' => 0, 'gone' => 0];
        if (! $this->ready()) {
            return $out;
        }
        $expired = DB::table(self::TABLE)->where('expires_at', '<=', now())->limit(self::RUN_ROWS)->get();
        $expired->each(fn ($r) => $this->drop($r));
        $out['expired'] = $expired->count();

        $ended = DB::table(self::TABLE.' as c')->leftJoin('peer_links as l', 'l.id', '=', 'c.link_id')
            ->where(fn ($w) => $w->whereNull('l.id')->orWhere('l.status', '!=', 'active'))
            ->limit(self::RUN_ROWS)->get(['c.id', 'c.path', 'c.bytes']);
        $ended->each(fn ($r) => $this->drop($r));
        $out['ended'] = $ended->count();

        $before = (int) DB::table(self::TABLE)->count();
        $this->makeRoom(0);
        $out['trimmed'] = max(0, $before - (int) DB::table(self::TABLE)->count());

        $permits = DB::table(self::PERMITS)->where('until', '<=', now())->limit(self::RUN_ROWS * 5)->pluck('id')->all();
        if ($permits !== []) {
            $out['permits'] = DB::table(self::PERMITS)->whereIn('id', $permits)->delete();
        }

        [$out['checked'], $out['gone']] = $this->checkDue();

        return $out;
    }

    /**
     * The slow check: copies not checked for the check time are checked with the owner's node,
     * one question per link. Returns the copies checked and the copies removed.
     *
     * @return array{0: int, 1: int}
     */
    public function checkDue(): array
    {
        $due = DB::table(self::TABLE)->where('state', 'complete')
            ->where(fn ($w) => $w->whereNull('checked_at')->orWhere('checked_at', '<', now()->subHours($this->settings->checkHours())))
            ->orderBy('checked_at')->limit(self::RUN_ROWS)->get(['id', 'link_id', 'source_post_id', 'file_id']);
        $checked = 0;
        $gone = 0;
        foreach ($due->groupBy('link_id')->take(self::CHECK_LINKS) as $linkId => $rows) {
            $link = DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->first();
            $peer = $link !== null ? $this->peerOf($link) : null;
            if ($peer === null) {
                continue;
            }
            $rows = $rows->take(PostMediaWire::MAX_ITEMS);
            $items = $rows->map(fn ($r) => PostMediaWire::itemKey((string) $r->source_post_id, (string) $r->file_id))->values()->all();
            $nonce = Str::random(32);
            try {
                $response = $this->client->get((string) $peer->url, PostMediaWire::CHECK_PATH,
                    ['link' => (string) $link->wire_id, 'nonce' => $nonce, 'items' => implode(',', $items)], $this->timeout());
            } catch (\Throwable) {
                continue;
            }
            $state = is_array($response->json()) ? ($response->json('state') ?? null) : null;
            if (in_array($response->status(), [403, 404], true) && in_array($state, PostReach::REFUSALS, true)) {
                // The owner's node refused the link: every copy and post under it goes, as on a refused list.
                $this->dropLink((string) $linkId);
                $this->reach->purge((string) $linkId);
                $gone += $rows->count();

                continue;
            }
            if ($response->status() !== 200) {
                continue;
            }
            $data = PostMediaWire::open($response->json(), (string) $peer->server_id, (string) $peer->public_key, (string) $link->wire_id, $nonce);
            if ($data === null || ! is_array($data['gone'] ?? null)) {
                continue;
            }
            $goneKeys = array_values(array_filter($data['gone'], 'is_string'));
            foreach ($rows as $r) {
                if (in_array(PostMediaWire::itemKey((string) $r->source_post_id, (string) $r->file_id), $goneKeys, true)) {
                    $gone += $this->forget((string) $linkId, (string) $r->source_post_id, (string) $r->file_id);
                } else {
                    DB::table(self::TABLE)->where('id', $r->id)->update(['checked_at' => now(), 'updated_at' => now()]);
                    $checked++;
                }
            }
        }

        return [$checked, $gone];
    }

    // ── What the settings page shows ─────────────────────────────────────────────────────────

    /**
     * The copy store of this node: its size, what it holds, and the copies by node.
     *
     * @return array<string, mixed>
     */
    public function view(): array
    {
        if (! $this->ready()) {
            return ['ready' => false];
        }
        $used = $this->usedBytes();
        $nodes = DB::table(self::TABLE.' as c')->leftJoin('peer_links as l', 'l.id', '=', 'c.link_id')
            ->groupBy('c.link_id', 'l.peer_name')
            ->selectRaw('c.link_id, l.peer_name as node, COUNT(*) as copies, SUM(c.bytes) as bytes')
            ->limit(100)->get()
            ->map(fn ($r) => ['node' => (string) ($r->node ?? ''), 'copies' => (int) $r->copies, 'bytes' => (int) $r->bytes])->values()->all();

        return [
            'ready' => true, 'used_bytes' => $used, 'max_bytes' => $this->settings->maxBytes($used), 'copies' => (int) DB::table(self::TABLE)->count(),
            'nodes' => $nodes,
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The node at the other end of a link, when this node trusts it and can reach it. */
    private function peerOf(object $link): ?FederationPeer
    {
        if ($link->peer_server_id === null) {
            return null;
        }
        try {
            $peer = FederationPeer::query()->where('server_id', (string) $link->peer_server_id)->first();
        } catch (\Throwable) {
            return null;
        }

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '' && trim((string) $peer->public_key) !== '' ? $peer : null;
    }

    private function timeout(): int
    {
        return max(1, (int) config('posts.reach.timeout_seconds', 8));
    }

    private function fileTimeout(): int
    {
        return max($this->timeout(), (int) config('posts.reach.file_timeout_seconds', 60));
    }
}
