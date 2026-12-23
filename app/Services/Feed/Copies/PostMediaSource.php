<?php

namespace App\Services\Feed\Copies;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Feed\PostMedia;
use App\Services\Feed\PostReach;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane media-copies (W-0754). This node is the owner's node: the media of a post stays here.
 *
 * A linked node that shows the post to one of its readers asks here first, for THAT reader:
 *   permit  the one rule of PostReach (approved link, live grant, audience of the post) is checked
 *           now, and the reader must fit the link. A person link stands for one person: the first
 *           reader under the link is kept, and a different reader is refused. The answer is sealed
 *           and names the reader, the file and the end time of the yes.
 *   range   the same check, then the bytes from one offset to another. The node that asked is
 *           recorded as a holder of the file.
 *   check   which of the files the other node holds are still offered. Used on a slow schedule.
 *
 * When the owner deletes a post or makes its audience smaller, the next run of posts:media-copies
 * finds the holders whose file is not offered any more and tells each node to remove its copy.
 * The owner can also ask at once from the settings page. A notice that was not delivered is sent
 * again by the next run. A delivered notice removes the holder row.
 *
 * Methods for the other node answer [status, body]. Nothing here sends a byte to a node that does
 * not pass the check at the moment of the read.
 */
class PostMediaSource
{
    public const HOLDERS = 'post_media_holders';

    public const READERS = 'post_media_readers';

    /** The largest range one read sends, in bytes. */
    private const MAX_RANGE = 16777216;

    /** The most links one run looks at, and the most holder rows one run reads. */
    private const RUN_LINKS = 50;

    private const RUN_ROWS = 500;

    /** The most holder rows the owner's page lists. */
    private const LIST_LIMIT = 200;

    public function __construct(
        private readonly PostReach $reach,
        private readonly PostMedia $media,
        private readonly FederationClient $client,
        private readonly PostCopySettings $settings,
    ) {}

    public function ready(): bool
    {
        try {
            return $this->reach->ready() && Schema::hasTable(self::HOLDERS) && Schema::hasTable(self::READERS) && Schema::hasTable('feed_post_files');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── The other node asks ──────────────────────────────────────────────────────────────────

    /**
     * The check for one reader of one file. On success the third value is the link and the fourth
     * the file row.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: ?object, 3: ?object}
     */
    public function checkReader(FederationPeer $peer, string $wireId, string $postId, string $fileId, string $readerRef): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready'], null, null];
        }
        $link = $this->servedLink($peer, $wireId);
        if ($link === null) {
            return [404, ['state' => 'no_link'], null, null];
        }
        $posts = $this->reach->offered($link);
        if ($posts === null) {
            return [403, ['state' => 'no_grant'], null, null];
        }
        $postId = strtolower($postId);
        $fileId = strtolower($fileId);
        $post = null;
        foreach ($posts as $p) {
            if (strtolower((string) $p['id']) === $postId) {
                $post = $p;
            }
        }
        $listed = $post !== null && in_array($fileId, array_map(fn ($f) => strtolower((string) $f['id']), $post['files'] ?? []), true);
        $row = $listed ? $this->media->find($postId, $fileId) : null;
        if ($row === null) {
            return [404, ['state' => 'gone'], null, null];
        }
        if (! $this->readerFits($link, $readerRef)) {
            return [403, ['state' => 'not_audience'], null, null];
        }

        return [200, ['state' => 'ok'], $link, $row];
    }

    /**
     * The yes for one reader of one file, sealed. It ends after the permit time of this node.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function permit(FederationPeer $peer, string $wireId, string $postId, string $fileId, string $readerRef, string $nonce): array
    {
        [$status, $body, , $row] = $this->checkReader($peer, $wireId, $postId, $fileId, $readerRef);
        if ($status !== 200 || $row === null) {
            return [$status, $body];
        }
        $until = now()->utc()->addMinutes($this->settings->permitMinutes());

        return [200, $this->reach->seal($wireId, $nonce, [
            'permit' => ['post' => strtolower($postId), 'file' => strtolower($fileId), 'reader' => $readerRef, 'until' => $until->toIso8601String()],
            'file' => ['bytes' => (int) $row->bytes, 'sha256' => (string) $row->sha256, 'mime' => (string) $row->mime],
        ])];
    }

    /**
     * The bytes of one file from $from to $to, both included, for one reader. The node that asked
     * is recorded as a holder of the file.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function range(FederationPeer $peer, string $wireId, string $postId, string $fileId, string $readerRef, int $from, int $to): array
    {
        [$status, $body, $link, $row] = $this->checkReader($peer, $wireId, $postId, $fileId, $readerRef);
        if ($status !== 200 || $row === null || $link === null) {
            return [$status, $body];
        }
        $total = (int) $row->bytes;
        if ($from < 0 || $to < $from || $from >= max(1, $total) || ($to - $from + 1) > self::MAX_RANGE) {
            return [416, ['state' => 'bad_range', 'total' => $total]];
        }
        $to = min($to, $total - 1);
        $disk = Storage::disk($this->media->disk());
        if (! $disk->exists((string) $row->path)) {
            return [404, ['state' => 'gone']];
        }
        $stream = $disk->readStream((string) $row->path);
        if (! is_resource($stream)) {
            return [404, ['state' => 'gone']];
        }
        try {
            $bytes = stream_get_contents($stream, $to - $from + 1, $from);
        } finally {
            fclose($stream);
        }
        if (! is_string($bytes)) {
            return [404, ['state' => 'gone']];
        }
        $this->hold($link, $peer, strtolower($postId), strtolower($fileId));

        return [206, ['bytes' => $bytes, 'from' => $from, 'to' => $from + strlen($bytes) - 1, 'total' => $total, 'mime' => (string) $row->mime, 'sha256' => (string) $row->sha256]];
    }

    /**
     * Which of these files are not offered to the asking node any more. Each item is "post:file".
     * The holders of the ones still offered are marked as seen now.
     *
     * @param  list<string>  $items
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function check(FederationPeer $peer, string $wireId, array $items, string $nonce): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $link = $this->servedLink($peer, $wireId);
        if ($link === null) {
            return [404, ['state' => 'no_link']];
        }
        $posts = $this->reach->offered($link);
        if ($posts === null) {
            return [403, ['state' => 'no_grant']];
        }
        $offered = [];
        foreach ($posts as $p) {
            foreach ($p['files'] ?? [] as $f) {
                $offered[PostMediaWire::itemKey((string) $p['id'], (string) $f['id'])] = true;
            }
        }
        $gone = [];
        $kept = [];
        foreach (array_slice($items, 0, PostMediaWire::MAX_ITEMS) as $item) {
            if (isset($offered[$item])) {
                $kept[] = $item;
            } else {
                $gone[] = $item;
            }
        }
        foreach ($kept as $item) {
            [$post, $file] = explode(':', $item);
            DB::table(self::HOLDERS)->where('link_id', $link->id)->where('post_id', $post)->where('file_id', $file)->whereNull('owed')
                ->update(['last_at' => now(), 'updated_at' => now()]);
        }
        // The other node removes these copies itself on this answer. Their holder rows go now.
        foreach ($gone as $item) {
            [$post, $file] = explode(':', $item);
            DB::table(self::HOLDERS)->where('link_id', $link->id)->where('post_id', $post)->where('file_id', $file)->delete();
        }

        return [200, $this->reach->seal($wireId, $nonce, ['gone' => $gone])];
    }

    /** Is this reader one the link stands for? The reader is kept for the next question. */
    private function readerFits(object $link, string $readerRef): bool
    {
        $known = DB::table(self::READERS)->where('link_id', $link->id)->limit(2)->pluck('reader_ref')->map(fn ($v) => (string) $v)->all();
        if (in_array($readerRef, $known, true)) {
            DB::table(self::READERS)->where('link_id', $link->id)->where('reader_ref', $readerRef)->update(['last_at' => now()]);

            return true;
        }
        // A person link stands for one person on the other node. A second reader is not that person.
        if ((string) $link->kind === 'person' && $known !== []) {
            return false;
        }
        DB::table(self::READERS)->insert(['id' => (string) Str::uuid(), 'link_id' => (string) $link->id, 'reader_ref' => $readerRef, 'first_at' => now(), 'last_at' => now()]);

        return true;
    }

    /** Records that the node at the other end of the link holds a copy of one file. */
    private function hold(object $link, FederationPeer $peer, string $postId, string $fileId): void
    {
        $row = DB::table(self::HOLDERS)->where('link_id', $link->id)->where('post_id', $postId)->where('file_id', $fileId)->first(['id']);
        if ($row !== null) {
            DB::table(self::HOLDERS)->where('id', $row->id)->update(['last_at' => now(), 'owed' => null, 'owed_at' => null, 'updated_at' => now()]);

            return;
        }
        DB::table(self::HOLDERS)->insert([
            'id' => (string) Str::uuid(), 'link_id' => (string) $link->id, 'peer_server_id' => strtolower((string) $peer->server_id),
            'node_name' => mb_substr((string) ($link->peer_name ?? $peer->name ?? ''), 0, 160), 'post_id' => $postId, 'file_id' => $fileId,
            'first_at' => now(), 'last_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The active link on this node that the asking node holds, by the id both nodes share. */
    private function servedLink(FederationPeer $peer, string $wireId): ?object
    {
        if (! Str::isUuid($wireId)) {
            return null;
        }

        return DB::table('peer_links')->where('wire_id', $wireId)->where('status', 'active')
            ->whereIn('direction', ['incoming', 'outgoing'])
            ->where('peer_server_id', (string) $peer->server_id)->first();
    }

    // ── The owner ────────────────────────────────────────────────────────────────────────────

    /**
     * The nodes that hold a copy of the files of this person's posts, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function holders(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table(self::HOLDERS.' as h')->join('feed_posts as p', 'p.id', '=', 'h.post_id')
            ->leftJoin('feed_post_files as f', 'f.id', '=', 'h.file_id')
            ->where('p.author_id', (string) $by->id)
            ->orderByDesc('h.last_at')->limit(self::LIST_LIMIT)
            ->get(['h.id', 'h.post_id', 'h.file_id', 'h.node_name', 'h.first_at', 'h.last_at', 'h.owed', 'p.body', 'p.deleted_at', 'f.name as file_name']);
        $out = [];
        foreach ($rows as $r) {
            $post = (string) $r->post_id;
            $out[$post] ??= [
                'post_id' => $post, 'excerpt' => mb_substr((string) $r->body, 0, 80), 'deleted' => $r->deleted_at !== null, 'nodes' => [],
            ];
            $out[$post]['nodes'][] = [
                'id' => (string) $r->id, 'node' => (string) ($r->node_name ?? ''), 'file' => (string) ($r->file_name ?? ''),
                'first_at' => $this->iso($r->first_at), 'last_at' => $this->iso($r->last_at), 'asked' => $r->owed !== null,
            ];
        }

        return array_values($out);
    }

    /** The owner asks every node that holds a copy of the files of one post to remove it now. */
    public function askRemove(User $by, string $postId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for this yet.');
        }
        if (! Str::isUuid($postId) || ! DB::table('feed_posts')->where('id', $postId)->where('author_id', (string) $by->id)->exists()) {
            return __('That post was not found.');
        }
        $links = DB::table(self::HOLDERS)->where('post_id', $postId)->limit(self::RUN_ROWS)->pluck('link_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        if ($links === []) {
            return __('No other box holds a copy of this post.');
        }
        DB::table(self::HOLDERS)->where('post_id', $postId)->update(['owed' => 'remove', 'owed_at' => now(), 'updated_at' => now()]);
        $this->deliver($links);

        return null;
    }

    // ── The run ──────────────────────────────────────────────────────────────────────────────

    /**
     * One bounded run: holders under ended links go, holders of files that are not offered any
     * more are marked, and the owed notices are sent.
     *
     * @return array{ended: int, marked: int, told: int}
     */
    public function sweep(): array
    {
        $out = ['ended' => 0, 'marked' => 0, 'told' => 0];
        if (! $this->ready()) {
            return $out;
        }
        // A link that ended: the other node removes its copies itself when its next read is refused.
        $ended = DB::table(self::HOLDERS.' as h')->leftJoin('peer_links as l', 'l.id', '=', 'h.link_id')
            ->where(fn ($w) => $w->whereNull('l.id')->orWhere('l.status', '!=', 'active'))
            ->limit(self::RUN_ROWS)->pluck('h.id')->all();
        if ($ended !== []) {
            $out['ended'] = DB::table(self::HOLDERS)->whereIn('id', $ended)->delete();
        }

        $links = DB::table(self::HOLDERS)->whereNull('owed')->orderBy('last_at')->limit(self::RUN_ROWS)
            ->pluck('link_id')->map(fn ($v) => (string) $v)->unique()->take(self::RUN_LINKS)->values()->all();
        foreach ($links as $linkId) {
            $link = DB::table('peer_links')->where('id', $linkId)->where('status', 'active')->first();
            if ($link === null) {
                continue;
            }
            $posts = $this->reach->offered($link);
            $offered = [];
            foreach ($posts ?? [] as $p) {
                foreach ($p['files'] ?? [] as $f) {
                    $offered[PostMediaWire::itemKey((string) $p['id'], (string) $f['id'])] = true;
                }
            }
            $rows = DB::table(self::HOLDERS)->where('link_id', $linkId)->whereNull('owed')->limit(self::RUN_ROWS)->get(['id', 'post_id', 'file_id']);
            $gone = $rows->filter(fn ($r) => ! isset($offered[PostMediaWire::itemKey((string) $r->post_id, (string) $r->file_id)]))->pluck('id')->all();
            if ($gone !== []) {
                $out['marked'] += DB::table(self::HOLDERS)->whereIn('id', $gone)->update(['owed' => 'remove', 'owed_at' => now(), 'updated_at' => now()]);
            }
        }
        $out['told'] = $this->deliver();

        return $out;
    }

    /**
     * Sends the owed removal notices, one message per link. A delivered notice removes its holder
     * rows. Returns the number of rows told.
     *
     * @param  list<string>|null  $linkIds  only these links, or every link with an owed notice
     */
    public function deliver(?array $linkIds = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $rows = DB::table(self::HOLDERS)->where('owed', 'remove')->when($linkIds !== null, fn ($q) => $q->whereIn('link_id', $linkIds))
            ->orderBy('owed_at')->limit(self::RUN_ROWS)->get(['id', 'link_id', 'post_id', 'file_id']);
        $told = 0;
        foreach ($rows->groupBy('link_id')->take(self::RUN_LINKS) as $linkId => $group) {
            $link = DB::table('peer_links')->where('id', $linkId)->first();
            if ($link === null || (string) $link->status !== 'active') {
                // The link ended. The other node removes every copy under it by itself.
                DB::table(self::HOLDERS)->whereIn('id', $group->pluck('id')->all())->delete();

                continue;
            }
            $peer = $this->peerOf($link);
            $ids = $group->pluck('id')->all();
            if ($peer === null) {
                DB::table(self::HOLDERS)->whereIn('id', $ids)->update(['tried_at' => now()]);

                continue;
            }
            $ok = false;
            foreach ($group->chunk(PostMediaWire::MAX_ITEMS) as $part) {
                $items = $part->map(fn ($r) => ['post' => (string) $r->post_id, 'file' => (string) $r->file_id])->values()->all();
                try {
                    $response = $this->client->post((string) $peer->url, PostMediaWire::NOTICE_PATH, ['link' => (string) $link->wire_id, 'items' => $items]);
                    $state = is_array($response->json()) ? ($response->json('state') ?? null) : null;
                    // "no_link" means the other node ended the link: it removed its copies already.
                    $ok = ($response->successful() && $state === 'ok') || ($response->status() === 404 && $state === 'no_link');
                } catch (\Throwable) {
                    $ok = false;
                }
                $partIds = $part->pluck('id')->all();
                if ($ok) {
                    $told += DB::table(self::HOLDERS)->whereIn('id', $partIds)->where('owed', 'remove')->delete();
                } else {
                    DB::table(self::HOLDERS)->whereIn('id', $partIds)->update(['tried_at' => now()]);
                }
            }
        }

        return $told;
    }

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

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->url) !== '' ? $peer : null;
    }

    private function iso(mixed $at): ?string
    {
        try {
            return $at === null ? null : \Illuminate\Support\Carbon::parse((string) $at)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
