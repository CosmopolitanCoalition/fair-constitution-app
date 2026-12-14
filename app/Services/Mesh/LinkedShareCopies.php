<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane linked-shares (W-0617): the side of the node where the receiver lives.
 *
 * This node asks each linked node, over the signed peer channel, what it shares with a person
 * here. The answer is kept as marked copies in linked_share_copies: each copy names the node it
 * came from, it is read-only, and it never touches a row of this node. Text in a copy is data and
 * is shown as plain text.
 *
 * Each read replaces the copies of one link as a whole, so an item the other node no longer shares
 * is gone after the next read. A link that ended here, or a grant that this node knows has ended,
 * drops its copies at once, before any read. A node that cannot be reached keeps the copies of the
 * last good read, and the page says when that was.
 */
class LinkedShareCopies
{
    public const KINDS = ['calendar', 'event', 'note', 'file'];

    /** The link kinds that carry a person's shared items. */
    private const LINK_KINDS = ['person', 'household'];

    /** The most links one refresh asks, and the most copies one list shows. */
    private const MAX_LINKS = 8;

    private const LIST_LIMIT = 500;

    /** The largest list answer this node accepts, in bytes. */
    private const MAX_ANSWER_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly FederationClient $client,
        private readonly LinkedShareWire $wire,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('linked_share_copies') && $this->links->ready();
    }

    // ── Reading from the linked nodes ────────────────────────────────────────────────────────

    /**
     * Asks every linked node of this person what it shares with them. With $force false a link
     * that was read a short time ago is not asked again.
     *
     * @return array{asked: int, ok: int, failed: list<array{node: string, reason: string}>}
     */
    public function refresh(User $by, bool $force = false): array
    {
        $out = ['asked' => 0, 'ok' => 0, 'failed' => []];
        if (! $this->ready()) {
            return $out;
        }
        $this->dropEnded($by);
        foreach ($this->linksToAsk($by) as $link) {
            $key = 'lsh-read:'.$by->id.':'.$link->id;
            if (! $force && Cache::has($key)) {
                continue;
            }
            $out['asked']++;
            $reason = $this->readLink($by, $link);
            if ($reason === null) {
                $out['ok']++;
                Cache::put($key, true, max(1, (int) config('cga.linked_shares.fresh_seconds', 60)));
            } else {
                $out['failed'][] = ['node' => (string) ($link->peer_name ?? ''), 'reason' => $reason];
                Cache::put($key, true, max(1, (int) config('cga.linked_shares.failure_seconds', 30)));
            }
        }

        return $out;
    }

    /**
     * Reads one link from its node and replaces its copies. Returns null on success, or the reason.
     */
    public function readLink(User $by, object $link): ?string
    {
        $peer = $this->peer((string) $link->peer_server_id);
        if ($peer === null) {
            return 'unknown_node';
        }
        $nonce = Str::random(32);
        try {
            $timeout = max(1, (int) config('cga.capability.read_timeout_seconds', 5));
            $response = $this->client->get((string) $peer->url, LinkedShareWire::PATH, ['link' => (string) $link->wire_id, 'nonce' => $nonce], $timeout);
        } catch (\Throwable) {
            return 'unreachable';
        }
        $state = $response->json('state');
        if (! $response->successful()) {
            // The other node says there is no link. Nothing is shared any more under it.
            if (in_array($state, ['no_link'], true)) {
                $this->replace($by, $link, $peer, []);
            }

            return 'refused';
        }
        if (strlen($response->body()) > self::MAX_ANSWER_BYTES) {
            return 'too_large';
        }
        try {
            $opened = $this->wire->open($response->json(), (string) $peer->server_id, (string) $peer->public_key, (string) $link->wire_id, 'list', null, $nonce);
        } catch (\Throwable) {
            return 'malformed';
        }
        if ($opened['data'] === null) {
            return (string) $opened['reason'];
        }
        $this->replace($by, $link, $peer, self::clean($opened['data']['items'] ?? null));

        return null;
    }

    /**
     * The copies this person sees, of the kinds asked for. Copies of an ended link or an ended
     * grant are dropped first.
     *
     * @param  list<string>  $kinds
     * @return list<array<string, mixed>>
     */
    public function copies(User $by, array $kinds): array
    {
        if (! $this->ready()) {
            return [];
        }
        $kinds = array_values(array_intersect(self::KINDS, $kinds));
        if ($kinds === []) {
            return [];
        }
        $this->dropEnded($by);

        return DB::table('linked_share_copies')->where('user_id', $by->id)->whereIn('kind', $kinds)
            ->orderBy('kind')->orderBy('starts_at')->orderBy('title')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($c) => [
                'id' => (string) $c->id, 'kind' => (string) $c->kind, 'source_id' => (string) $c->source_id,
                'parent' => $c->parent_source_id !== null ? (string) $c->parent_source_id : null,
                'node' => (string) ($c->source_node ?? ''), 'owner' => (string) ($c->owner_name ?? ''),
                'title' => $c->title, 'body' => $c->body, 'starts_at' => $c->starts_at, 'ends_at' => $c->ends_at,
                'all_day' => (bool) $c->all_day, 'location' => $c->location, 'status' => $c->status,
                'mime' => $c->mime, 'bytes' => $c->bytes !== null ? (int) $c->bytes : null,
                'changed_at' => $c->changed_at, 'read_at' => (string) $c->read_at, 'read_only' => true,
            ])->values()->all();
    }

    /**
     * Opens one shared file. The bytes are read from the node that owns it, which checks the
     * grant again now. Null when the file is no longer shared or cannot be read; a file that is
     * no longer shared loses its copy here.
     *
     * @return array{name: string, mime: string, content: string}|null
     */
    public function openFile(User $by, string $copyId): ?array
    {
        if (! $this->ready() || ! Str::isUuid($copyId)) {
            return null;
        }
        $copy = DB::table('linked_share_copies')->where('id', $copyId)->where('user_id', $by->id)->where('kind', 'file')->first();
        if ($copy === null) {
            return null;
        }
        $link = DB::table('peer_links')->where('id', $copy->link_id)->where('status', 'active')->first();
        $peer = $link !== null ? $this->peer((string) $link->peer_server_id) : null;
        if ($link === null || $peer === null) {
            return null;
        }
        $nonce = Str::random(32);
        try {
            $timeout = max(5, (int) config('cga.linked_shares.file_timeout_seconds', 30));
            $response = $this->client->get((string) $peer->url, LinkedShareWire::FILE_PATH, ['link' => (string) $link->wire_id, 'id' => (string) $copy->source_id, 'nonce' => $nonce], $timeout);
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            if (in_array($response->json('state'), ['not_shared', 'no_link', 'not_found'], true)) {
                DB::table('linked_share_copies')->where('id', $copy->id)->delete();
            }

            return null;
        }
        if (strlen($response->body()) > (int) ceil(LinkedShareServe::maxFileBytes() * 4 / 3) + 65536) {
            return null;
        }
        try {
            $opened = $this->wire->open($response->json(), (string) $peer->server_id, (string) $peer->public_key, (string) $link->wire_id, 'file', (string) $copy->source_id, $nonce);
        } catch (\Throwable) {
            return null;
        }
        $data = $opened['data'];
        $content = is_array($data) && is_string($data['content'] ?? null) ? base64_decode($data['content'], true) : false;
        if ($content === false || ! is_string($data['sha256'] ?? null) || ! hash_equals($data['sha256'], hash('sha256', $content))) {
            return null;
        }

        return [
            'name' => (string) ($copy->title ?? 'file'),
            'mime' => is_string($data['mime'] ?? null) && preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $data['mime']) === 1 ? $data['mime'] : 'application/octet-stream',
            'content' => $content,
        ];
    }

    // ── Keeping the copies ───────────────────────────────────────────────────────────────────

    /** The links of this person that reach another node and may carry shared items. */
    private function linksToAsk(User $by): array
    {
        $out = [];
        foreach ($this->links->linksOf($by) as $found) {
            $l = $found['link'];
            if ($l->status !== 'active' || $l->peer_server_id === null || $l->direction === 'local' || ! in_array((string) $l->kind, self::LINK_KINDS, true)) {
                continue;
            }
            $scopes = is_string($l->scopes) ? json_decode($l->scopes, true) : $l->scopes;
            if (! is_array($scopes) || array_intersect(['calendar', 'datastore'], $scopes) === []) {
                continue;
            }
            $out[] = $l;
            if (count($out) >= self::MAX_LINKS) {
                break;
            }
        }

        return $out;
    }

    /** Replaces every copy of one link for this person with the items of one answer. */
    private function replace(User $by, object $link, FederationPeer $peer, array $items): void
    {
        $node = mb_substr(trim((string) (($link->peer_name ?? null) ?: ($peer->name ?? ''))), 0, 160);
        DB::transaction(function () use ($by, $link, $peer, $items, $node) {
            DB::table('linked_share_copies')->where('user_id', $by->id)->where('link_id', $link->id)->delete();
            foreach ($items as $item) {
                DB::table('linked_share_copies')->insert($item + [
                    'id' => (string) Str::uuid(), 'user_id' => (string) $by->id, 'link_id' => (string) $link->id,
                    'source_server_id' => strtolower((string) $peer->server_id), 'source_node' => $node !== '' ? $node : null,
                    'read_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * Drops the copies of this person whose link ended here, and the copies whose grant this node
     * holds as ended or as past its end date.
     */
    private function dropEnded(User $by): void
    {
        $rows = DB::table('linked_share_copies')->where('user_id', $by->id)->limit(self::LIST_LIMIT * 2)->get(['id', 'link_id', 'grant_id']);
        if ($rows->isEmpty()) {
            return;
        }
        $linkIds = $rows->pluck('link_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $active = DB::table('peer_links')->whereIn('id', $linkIds)->where('status', 'active')->pluck('id')->map(fn ($v) => (string) $v)->all();
        $grantIds = $rows->pluck('grant_id')->filter()->map(fn ($v) => (string) $v)->unique()->values()->all();
        $now = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $ended = $grantIds !== [] && Schema::hasTable('consent_grants')
            ? DB::table('consent_grants')->whereIn('id', $grantIds)
                // A grant ended when it was withdrawn or released, or when its end date has passed.
                ->where(fn ($q) => $q->where('status', '!=', 'active')->orWhere(fn ($w) => $w->whereNotNull('expires_at')->where('expires_at', '<=', $now)))
                ->pluck('id')->map(fn ($v) => (string) $v)->all()
            : [];
        $drop = [];
        foreach ($rows as $row) {
            if (! in_array((string) $row->link_id, $active, true) || ($row->grant_id !== null && in_array((string) $row->grant_id, $ended, true))) {
                $drop[] = (string) $row->id;
            }
        }
        if ($drop !== []) {
            DB::table('linked_share_copies')->whereIn('id', $drop)->delete();
        }
    }

    private function peer(string $serverId): ?FederationPeer
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        } catch (\Throwable) {
            return null;
        }

        return $peer !== null && $peer->isTrusted() && trim((string) $peer->public_key) !== '' && trim((string) $peer->url) !== '' ? $peer : null;
    }

    // ── Reading an answer as data ────────────────────────────────────────────────────────────

    /**
     * Keeps the known fields of each item, with a limit on every text. An item with a field of the
     * wrong form is left out. An event whose calendar is not in the answer is left out.
     *
     * @return list<array<string, mixed>> rows for linked_share_copies, without the columns of the link
     */
    public static function clean(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }
        $rows = [];
        $calendars = [];
        foreach (array_slice($items, 0, LinkedShareServe::MAX_ITEMS + LinkedShareServe::MAX_EVENTS) as $item) {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::KINDS, true) || ! is_string($item['id'] ?? null) || ! Str::isUuid($item['id'])) {
                continue;
            }
            $kind = $item['kind'];
            $key = $kind.':'.strtolower($item['id']);
            if (isset($rows[$key])) {
                continue;
            }
            $parent = null;
            if ($kind === 'event') {
                $parent = is_string($item['parent'] ?? null) && Str::isUuid($item['parent']) ? strtolower($item['parent']) : null;
                if ($parent === null) {
                    continue;
                }
            }
            $row = [
                'kind' => $kind, 'source_id' => strtolower($item['id']), 'parent_source_id' => $parent,
                'grant_id' => is_string($item['grant'] ?? null) && Str::isUuid($item['grant']) ? strtolower($item['grant']) : null,
                'owner_name' => self::text($item['owner'] ?? null, 160),
                'title' => self::text($item['title'] ?? null, 200),
                'body' => self::text($item['body'] ?? null, 20000),
                'starts_at' => self::time($item['starts_at'] ?? null), 'ends_at' => self::time($item['ends_at'] ?? null),
                'all_day' => ($item['all_day'] ?? false) === true,
                'location' => self::text($item['location'] ?? null, 200),
                'status' => in_array($item['status'] ?? null, ['confirmed', 'tentative', 'cancelled'], true) ? $item['status'] : null,
                'mime' => is_string($item['mime'] ?? null) && preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $item['mime']) === 1 ? mb_substr($item['mime'], 0, 120) : null,
                'bytes' => is_int($item['bytes'] ?? null) && $item['bytes'] >= 0 ? $item['bytes'] : null,
                'changed_at' => self::time($item['changed_at'] ?? null),
            ];
            if ($kind === 'event' && ($row['starts_at'] === null || $row['ends_at'] === null)) {
                continue;
            }
            if ($kind === 'calendar') {
                $calendars[$row['source_id']] = true;
            }
            $rows[$key] = $row;
        }

        return array_values(array_filter($rows, fn ($r) => $r['kind'] !== 'event' || isset($calendars[$r['parent_source_id']])));
    }

    /** Plain text of at most $max characters, or null. Tags are removed: the text is shown, never run. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(strip_tags($value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** A UTC time in the form the other node sends, or null. */
    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) !== 1) {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }
}
