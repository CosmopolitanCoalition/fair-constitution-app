<?php

namespace App\Services\OwnSync;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Personal\ChangeFeed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane home-shares (W-0723): one person's calendar and tasks kept in step on that person's own
 * nodes, for example a box at home and a box in the car that is often out of reach.
 *
 * The two nodes are joined by a person link (JoinLinks) that the person asked for on one node
 * and approved on the other, and by a grant with the verb "sync" in the consent ledger
 * (ConsentLedger) for the store. Nothing moves without both.
 *
 * A sync is one or more signed messages over the peer channel. The node that starts sends the
 * items it changed since the last sync. The other node merges them and answers with the items it
 * changed. The starting node merges the answer. Each field is merged by its change clock
 * (FieldMerge): a later change wins, a change made on both nodes during a gap keeps both values
 * and shows the person a card. An item keeps one id everywhere, so it is never doubled. A
 * message that arrives twice merges to the same result and changes nothing.
 *
 * Before a field is compared, a change made on this node since the last sync is first given its
 * own count on the clock, so a local change is never overwritten by an older one.
 */
class OwnSync
{
    public const WIRE_PATH = '/api/federation/own-sync';

    /** The most items one message carries, each way. */
    public const PAGE = 100;

    /** The most messages one run sends for one store. */
    public const MAX_ROUNDS = 40;

    /** How far before its saved cursors a run starts reading, in seconds. */
    public const OVERLAP_SECONDS = 2;

    /** The most open cards one person sees on the page. */
    private const CARD_LIMIT = 100;

    /** The link must be one of these: a person link between two nodes. */
    private const DIRECTIONS = ['incoming', 'outgoing'];

    private ?string $self = null;

    public function __construct(
        private readonly OwnSyncStores $stores,
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('own_sync_fields') && Schema::hasTable('own_sync_conflicts') && Schema::hasTable('own_sync_peers')
            && Schema::hasTable('peer_links');
    }

    // ── The node that starts ─────────────────────────────────────────────────────────────────

    /**
     * The person syncs with their other node over one link. Returns what moved, or one plain
     * sentence when it could not run.
     *
     * @return array{sent: int, received: int, conflicts: int, stores: list<string>}|string
     */
    public function run(User $by, string $linkId): array|string
    {
        if (! $this->ready()) {
            return 'This node needs a database update first.';
        }
        $owner = (string) $by->id;
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $this->ownerOf($link) !== $owner) {
            return 'That link is not yours.';
        }
        if ($link->status !== 'active') {
            return 'This link has ended. Ask for a new link first.';
        }
        // Lane satellite-node (W-0723): own-sync runs only between two nodes of the same person.
        if (! \App\Services\Satellite\OwnBox::ready() || ! \App\Services\Satellite\OwnBox::isOwnBox($link)) {
            return 'This link is not to your own box. Join your box to your main node as your own box first.';
        }
        $peer = FederationPeer::query()->where('server_id', $link->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || (string) $peer->url === '') {
            return 'This node cannot reach your other node now.';
        }

        $total = ['sent' => 0, 'received' => 0, 'conflicts' => 0, 'stores' => []];
        $state = $this->peerRow($owner, $link);
        $cursors = $this->cursors($state);
        $problem = null;
        foreach (array_keys(OwnSyncStores::STORES) as $store) {
            if (! $this->stores->has($store) || ! app(JoinLinks::class)->allows((string) $link->id, OwnSyncStores::STORES[$store]['scope'])) {
                continue;
            }
            // A run reads from a little before the saved cursors, so an item changed in the same second
            // as the last item of the run before is sent too. Sending an item twice changes nothing.
            // The saved cursors move only forward, after the other node took a page.
            $from = [];
            foreach (['mine', 'theirs'] as $side) {
                $from[$side] = isset($cursors[$side][$store]) ? OwnSyncStores::backoff($cursors[$side][$store], self::OVERLAP_SECONDS) : null;
            }
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                [$items, $next] = $this->outgoing($store, $owner, $from['mine']);
                try {
                    $response = $this->client->post((string) $peer->url, self::WIRE_PATH, [
                        'link' => (string) $link->wire_id, 'store' => $store, 'items' => $items, 'ack' => $from['theirs'],
                    ]);
                } catch (\Throwable) {
                    $problem = 'Your other node did not answer. Nothing was lost. Try again when it is in reach.';
                    break 2;
                }
                $answer = $response->json();
                if (! $response->successful() || ! is_array($answer) || ($answer['state'] ?? null) !== 'ok') {
                    $problem = is_array($answer) && ($answer['state'] ?? null) === 'not_covered'
                        ? 'Your other node does not allow this yet. On that node, allow sync for your '.$store.'.'
                        : 'Your other node refused the sync. Check the link on both nodes.';
                    break 2;
                }
                // The other node took the items: the next page and the next run start after them.
                if ($next !== null) {
                    $from['mine'] = $next;
                    $cursors['mine'][$store] = $next;
                }
                $total['sent'] += count($items);
                $back = is_array($answer['items'] ?? null) ? array_values(array_slice($answer['items'], 0, self::PAGE)) : [];
                $merged = $this->merge($store, $owner, $back, (string) $peer->server_id, $this->peerName($peer));
                $total['received'] += $merged['items'];
                $total['conflicts'] += $merged['conflicts'];
                if ($back !== [] && OwnSyncStores::isCursor($answer['cursor'] ?? null)) {
                    $from['theirs'] = (string) $answer['cursor'];
                    $cursors['theirs'][$store] = (string) $answer['cursor'];
                }
                $this->saveCursors($state->id, $cursors);
                if (count($items) < self::PAGE && empty($answer['more'])) {
                    break;
                }
            }
            $total['stores'][] = $store;
        }
        DB::table('own_sync_peers')->where('id', $state->id)->update([
            'last_run_at' => now(), 'last_ok_at' => $problem === null ? now() : $state->last_ok_at,
            'last_result' => $problem ?? 'Sent '.$total['sent'].', received '.$total['received'].'.', 'updated_at' => now(),
        ]);

        return $problem ?? $total;
    }

    // ── The node that answers ────────────────────────────────────────────────────────────────

    /**
     * One signed message from another node of the person. The link and the grant are checked for
     * the exact store. Returns [status, answer].
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        $wire = $body['link'] ?? null;
        $store = $body['store'] ?? null;
        $items = $body['items'] ?? [];
        $ack = $body['ack'] ?? null;
        if (! is_string($wire) || ! Str::isUuid($wire) || ! is_string($store) || ! isset(OwnSyncStores::STORES[$store])
            || ! is_array($items) || ! array_is_list($items) || count($items) > self::PAGE || ($ack !== null && ! OwnSyncStores::isCursor($ack))) {
            return [422, ['state' => 'invalid']];
        }
        $link = DB::table('peer_links')->where('wire_id', strtolower($wire))->where('peer_server_id', (string) $peer->server_id)->first();
        $owner = $link !== null ? $this->ownerOf($link) : null;
        if ($link === null || $owner === null || $link->status !== 'active') {
            return [403, ['state' => 'no_link']];
        }
        // Lane satellite-node (W-0723): only a link between two nodes of the same person carries a sync.
        if (! \App\Services\Satellite\OwnBox::ready() || ! \App\Services\Satellite\OwnBox::isOwnBox($link)) {
            return [403, ['state' => 'not_own_box']];
        }
        if (! $this->stores->has($store) || ! app(JoinLinks::class)->allows((string) $link->id, OwnSyncStores::STORES[$store]['scope'])) {
            return [403, ['state' => 'not_covered']];
        }
        // The grant: the person on this node lets the person on the other node sync this store.
        $grantee = ConsentLedger::party('person', null, (string) $peer->server_id);
        if (! app(ConsentLedger::class)->allowed($grantee, $store, 'sync', ConsentLedger::person($owner))) {
            return [403, ['state' => 'not_covered']];
        }

        $merged = DB::transaction(fn () => $this->merge($store, $owner, $items, (string) $peer->server_id, $this->peerName($peer)));
        $this->peerRow($owner, $link);
        [$back, $cursor] = $this->outgoing($store, $owner, is_string($ack) ? $ack : null);

        return [200, ['state' => 'ok', 'merged' => $merged['items'], 'conflicts' => $merged['conflicts'], 'items' => $back,
            'cursor' => $cursor ?? $ack, 'more' => count($back) >= self::PAGE]];
    }

    // ── The person's cards ───────────────────────────────────────────────────────────────────

    /**
     * The open cards of the person: one field of one item that changed on two nodes, with both values.
     *
     * @return list<array<string, mixed>>
     */
    public function cards(string $ownerId): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('own_sync_conflicts')->where('owner_user_id', $ownerId)->where('status', 'open')
            ->orderByDesc('created_at')->limit(self::CARD_LIMIT)->get();
        $out = [];
        foreach ($rows as $c) {
            $item = $this->stores->find((string) $c->store, $ownerId, (string) $c->item_id);
            $out[] = [
                'id' => (string) $c->id, 'store' => (string) $c->store, 'field' => (string) $c->field,
                'title' => $item !== null ? (string) ($item->title ?? '') : '',
                'here' => json_decode((string) $c->local_value, true), 'there' => json_decode((string) $c->remote_value, true),
                'there_name' => (string) ($c->remote_name ?? ''), 'at' => (string) $c->created_at,
            ];
        }

        return $out;
    }

    /**
     * The person chooses one of the two values of a card: "here" (this node's value when the card
     * was made, or its value now) or "there" (the other node's value). The chosen value gets a
     * clock that has seen both changes, so it reaches the other node and closes the card there
     * too. Returns null, or a plain sentence.
     */
    public function choose(User $by, string $cardId, string $side): ?string
    {
        if (! $this->ready() || ! Str::isUuid($cardId) || ! in_array($side, ['here', 'there'], true)) {
            return 'That choice does not exist.';
        }
        $owner = (string) $by->id;
        $card = DB::table('own_sync_conflicts')->where('id', $cardId)->where('owner_user_id', $owner)->where('status', 'open')->first();
        if ($card === null) {
            return 'This card is already closed.';
        }
        $store = (string) $card->store;
        $field = (string) $card->field;
        $item = $this->stores->find($store, $owner, (string) $card->item_id);
        if ($item === null) {
            return 'This item is no longer here.';
        }

        return DB::transaction(function () use ($card, $store, $field, $item, $owner, $side) {
            $local = $this->localField($store, $owner, $item, $field);
            $remoteClock = FieldMerge::clock((string) $card->remote_clock) ?? [];
            $value = $side === 'there' ? json_decode((string) $card->remote_value, true) : $this->stores->values($store, $item)[$field];
            [$ok, $value] = $this->stores->check($store, $field, $value);
            if (! $ok) {
                return 'That value can no longer be used.';
            }
            $clock = FieldMerge::bump(FieldMerge::join($local['clock'], $remoteClock), $this->self());
            $this->stores->update($store, (string) $item->id, [$field => $value]);
            $this->saveField($store, $owner, (string) $item->id, $field, FieldMerge::hash($value), $clock);
            // Every open card of this field closes: the chosen value has seen all of them.
            DB::table('own_sync_conflicts')->where('store', $store)->where('item_id', $item->id)->where('field', $field)->where('status', 'open')
                ->update(['status' => 'closed', 'resolved_at' => now(), 'updated_at' => now()]);
            DB::table('own_sync_conflicts')->where('id', $card->id)->update(['status' => 'chosen', 'chosen' => $side, 'updated_at' => now()]);
            $this->feed($owner, $store, (string) $item->id, 'changed');

            return null;
        });
    }

    /**
     * The person's links to other nodes that can carry a sync, with the time of the last run.
     *
     * @return list<array<string, mixed>>
     */
    public function links(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $me = (string) $by->id;
        // Lane satellite-node (W-0723): only the links to the person's own boxes are listed.
        if (! \App\Services\Satellite\OwnBox::ready()) {
            return [];
        }
        $rows = DB::table('peer_links')->where('kind', 'person')->where('own_box', true)->whereIn('direction', self::DIRECTIONS)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('direction', 'outgoing')->where('requester_user_id', $me))
                ->orWhere(fn ($w) => $w->where('direction', 'incoming')->where('target_id', $me)))
            ->orderByDesc('created_at')->limit(50)->get();
        $state = DB::table('own_sync_peers')->whereIn('link_id', $rows->pluck('id')->all())->get()->keyBy('link_id');
        $out = [];
        foreach ($rows as $l) {
            $s = $state->get($l->id);
            $out[] = [
                'id' => (string) $l->id, 'node' => (string) ($l->peer_name ?: $l->peer_server_id), 'active' => $l->status === 'active',
                'scopes' => array_values(array_intersect(['calendar', 'datastore'], (array) json_decode((string) $l->scopes, true))),
                'last_run_at' => $s?->last_run_at, 'last_ok_at' => $s?->last_ok_at, 'last_result' => $s?->last_result,
            ];
        }

        return $out;
    }

    // ── Merging ──────────────────────────────────────────────────────────────────────────────

    /**
     * Merges items from another node of the person. An item or a field that is not valid is left
     * out; the rest of the message still counts.
     *
     * @return array{items: int, conflicts: int}
     */
    public function merge(string $store, string $ownerId, array $items, string $fromServer, string $fromName): array
    {
        $changed = 0;
        $conflicts = 0;
        $fields = OwnSyncStores::STORES[$store]['fields'];
        foreach (array_slice($items, 0, self::PAGE) as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            $incoming = is_array($item) ? ($item['fields'] ?? null) : null;
            if (! is_string($id) || ! Str::isUuid($id) || ! is_array($incoming) || count($incoming) > count($fields)) {
                continue;
            }
            $id = strtolower($id);
            // Each field: a valid value and a valid clock.
            $remote = [];
            foreach ($incoming as $field => $pair) {
                if (! is_string($field) || ! isset($fields[$field]) || ! is_array($pair) || ! array_key_exists('v', $pair)) {
                    continue;
                }
                [$ok, $value] = $this->stores->check($store, $field, $pair['v']);
                $clock = FieldMerge::clock($pair['c'] ?? null);
                if ($ok && $clock !== null && $clock !== []) {
                    $remote[$field] = ['value' => $value, 'hash' => FieldMerge::hash($value), 'clock' => $clock];
                }
            }
            if ($remote === []) {
                continue;
            }

            $row = $this->stores->find($store, $ownerId, $id);
            if ($row === null) {
                // An id that belongs to something else on this node is never written over.
                if ($this->stores->takenElsewhere($store, $ownerId, $id)) {
                    continue;
                }
                if ($this->stores->insert($store, $ownerId, $id, array_map(fn ($r) => $r['value'], $remote))) {
                    foreach ($remote as $field => $r) {
                        $this->saveField($store, $ownerId, $id, $field, $r['hash'], $r['clock']);
                    }
                    $this->feed($ownerId, $store, $id, 'added');
                    $changed++;
                }

                continue;
            }

            $take = [];
            foreach ($remote as $field => $r) {
                $local = $this->localField($store, $ownerId, $row, $field);
                $decision = FieldMerge::decide($local, $r);
                switch ($decision['action']) {
                    case FieldMerge::TAKE:
                        $take[$field] = $r['value'];
                        $this->saveField($store, $ownerId, $id, $field, $r['hash'], $decision['clock']);
                        // The later value has seen both sides of any open card of this field.
                        DB::table('own_sync_conflicts')->where('store', $store)->where('item_id', $id)->where('field', $field)->where('status', 'open')
                            ->update(['status' => 'closed', 'resolved_at' => now(), 'updated_at' => now()]);
                        break;
                    case FieldMerge::AGREE:
                        if ($decision['clock'] !== $local['clock']) {
                            $this->saveField($store, $ownerId, $id, $field, $r['hash'], $decision['clock']);
                            // Both nodes hold the same value now, for example the value the person chose
                            // on the other node. A card of this field has nothing left to choose.
                            DB::table('own_sync_conflicts')->where('store', $store)->where('item_id', $id)->where('field', $field)->where('status', 'open')
                                ->update(['status' => 'closed', 'resolved_at' => now(), 'updated_at' => now()]);
                        }
                        break;
                    case FieldMerge::CONFLICT:
                        if ($this->openCard($store, $ownerId, $id, $field, $local, $r, $fromServer, $fromName)) {
                            $conflicts++;
                        }
                        break;
                    default:
                        // KEEP: this node's value is the later one. The other node takes it from the answer.
                        break;
                }
            }
            if ($take !== []) {
                $this->stores->update($store, $id, $take);
                $this->feed($ownerId, $store, $id, 'changed');
                $changed++;
            }
        }

        return ['items' => $changed, 'conflicts' => $conflicts];
    }

    /**
     * The items of the person changed after the cursor, with each field's value and clock.
     * A field changed on this node since its clock was written gets one more count first.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?string}  the items, and the cursor after the last one
     */
    public function outgoing(string $store, string $ownerId, ?string $cursor): array
    {
        if (! $this->stores->has($store)) {
            return [[], null];
        }
        $rows = $this->stores->after($store, $ownerId, $cursor, self::PAGE);
        $items = [];
        $next = null;
        foreach ($rows as $row) {
            $fields = [];
            foreach (array_keys(OwnSyncStores::STORES[$store]['fields']) as $field) {
                $local = $this->localField($store, $ownerId, $row, $field);
                $fields[$field] = ['v' => $local['value'], 'c' => $local['clock']];
            }
            $items[] = ['id' => (string) $row->id, 'fields' => $fields];
            $next = OwnSyncStores::cursorOf($row);
        }

        return [$items, $next];
    }

    /**
     * The present value of one field here, with its hash and its clock. A value that differs from
     * the stored hash was changed on this node: its clock gets one more count for this node now.
     *
     * @return array{value: mixed, hash: string, clock: array<string, int>}
     */
    private function localField(string $store, string $ownerId, object $row, string $field): array
    {
        $value = $this->stores->values($store, $row)[$field];
        $hash = FieldMerge::hash($value);
        $kept = DB::table('own_sync_fields')->where('store', $store)->where('item_id', $row->id)->where('field', $field)->first(['hash', 'clock']);
        $clock = $kept !== null ? (FieldMerge::clock((string) $kept->clock) ?? []) : [];
        if ($kept === null || ! hash_equals((string) $kept->hash, $hash) || $clock === []) {
            $clock = FieldMerge::bump($clock, $this->self());
            $this->saveField($store, $ownerId, (string) $row->id, $field, $hash, $clock);
        }

        return ['value' => $value, 'hash' => $hash, 'clock' => $clock];
    }

    private function saveField(string $store, string $ownerId, string $itemId, string $field, string $hash, array $clock): void
    {
        $values = ['owner_user_id' => $ownerId, 'hash' => $hash, 'clock' => (string) json_encode($clock), 'updated_at' => now()];
        $done = DB::table('own_sync_fields')->where('store', $store)->where('item_id', $itemId)->where('field', $field)->update($values);
        if ($done === 0) {
            DB::table('own_sync_fields')->insert($values + ['id' => (string) Str::uuid(), 'store' => $store, 'item_id' => $itemId, 'field' => $field, 'created_at' => now()]);
        }
    }

    /** Opens a card for one field. A card with the same value from the other node is not made twice. */
    private function openCard(string $store, string $ownerId, string $itemId, string $field, array $local, array $remote, string $fromServer, string $fromName): bool
    {
        $same = DB::table('own_sync_conflicts')->where('store', $store)->where('item_id', $itemId)->where('field', $field)
            ->where('status', 'open')->where('remote_hash', $remote['hash'])->exists();
        if ($same) {
            return false;
        }
        DB::table('own_sync_conflicts')->insert([
            'id' => (string) Str::uuid(), 'owner_user_id' => $ownerId, 'store' => $store, 'item_id' => $itemId, 'field' => $field,
            'local_value' => json_encode($local['value']), 'local_clock' => json_encode($local['clock']),
            'remote_value' => json_encode($remote['value']), 'remote_clock' => json_encode($remote['clock']), 'remote_hash' => $remote['hash'],
            'remote_server_id' => Str::isUuid($fromServer) ? $fromServer : null, 'remote_name' => mb_substr($fromName, 0, 160),
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    // ── Links and state ──────────────────────────────────────────────────────────────────────

    /** The person on this node a person link belongs to, or null when it is not a link between two nodes. */
    private function ownerOf(object $link): ?string
    {
        if ($link->kind !== 'person' || ! in_array($link->direction, self::DIRECTIONS, true)) {
            return null;
        }
        $id = $link->direction === 'outgoing' ? $link->requester_user_id : $link->target_id;

        return $id !== null ? (string) $id : null;
    }

    private function peerRow(string $ownerId, object $link): object
    {
        $row = DB::table('own_sync_peers')->where('link_id', $link->id)->first();
        if ($row === null) {
            DB::table('own_sync_peers')->insert(['id' => (string) Str::uuid(), 'owner_user_id' => $ownerId, 'link_id' => $link->id,
                'peer_server_id' => $link->peer_server_id, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('own_sync_peers')->where('link_id', $link->id)->first();
        }

        return $row;
    }

    /** @return array{mine: array<string, string>, theirs: array<string, string>} */
    private function cursors(object $state): array
    {
        $raw = json_decode((string) ($state->cursors ?? ''), true);
        $out = ['mine' => [], 'theirs' => []];
        foreach (['mine', 'theirs'] as $side) {
            foreach (array_keys(OwnSyncStores::STORES) as $store) {
                $c = $raw[$side][$store] ?? null;
                if (OwnSyncStores::isCursor($c)) {
                    $out[$side][$store] = $c;
                }
            }
        }

        return $out;
    }

    private function saveCursors(string $stateId, array $cursors): void
    {
        DB::table('own_sync_peers')->where('id', $stateId)->update(['cursors' => json_encode($cursors), 'updated_at' => now()]);
    }

    private function peerName(FederationPeer $peer): string
    {
        return (string) ($peer->name ?: $peer->url ?: $peer->server_id);
    }

    private function feed(string $ownerId, string $store, string $itemId, string $act): void
    {
        rescue(fn () => app(ChangeFeed::class)->record($ownerId, OwnSyncStores::STORES[$store]['kind'], $itemId, $act), null, false);
    }

    /** The server id of this node: the name of this node's count on every clock. */
    private function self(): string
    {
        return $this->self ??= strtolower($this->identity->serverId());
    }
}
