<?php

namespace App\Services\OwnSync;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Personal\ChangeFeed;
use App\Support\CountryZones;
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
 *
 * Storing a received item gives it a new change time here. So each item the other node holds is
 * recorded with its change time and the hash of its values, per other node (own_sync_held): after
 * it is stored from that node, and after it is sent to that node. While both still match, the item
 * is not sent to that node again and not counted as changed here. Any change here moves the time
 * or the values, so it is sent. The cursors still pass an item only after the other node took the
 * page, and a failed send records nothing.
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

    /** @var array<string, bool> per connection: true when own_sync_held exists */
    private array $heldTable = [];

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
            return __('This box needs a database update first.');
        }
        $owner = (string) $by->id;
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $this->ownerOf($link) !== $owner) {
            return __('That link is not yours.');
        }
        if ($link->status !== 'active') {
            return __('This link has ended. Ask for a new link first.');
        }
        // Lane satellite-node (W-0723): own-sync runs only between two nodes of the same person.
        if (! \App\Services\Satellite\OwnBox::ready() || ! \App\Services\Satellite\OwnBox::isOwnBox($link)) {
            return __('This link is not to your own box. Join your box to your main box as your own box first.');
        }
        $peer = FederationPeer::query()->where('server_id', $link->peer_server_id)->first();
        if ($peer === null || ! $peer->isTrusted() || (string) $peer->url === '') {
            return __('This box cannot reach your other box now.');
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
                // An item the other node already holds as it is here is read but not sent.
                [$items, $next, $full, $held] = $this->outgoing($store, $owner, $from['mine'], (string) $peer->server_id);
                try {
                    $response = $this->client->post((string) $peer->url, self::WIRE_PATH, [
                        'link' => (string) $link->wire_id, 'store' => $store, 'items' => $items, 'ack' => $from['theirs'], 'zone' => (string) $by->timezone,
                    ]);
                } catch (\Throwable) {
                    $problem = __('Your other box did not answer. Nothing was lost. Try again when it is in reach.');
                    break 2;
                }
                $answer = $response->json();
                if (! $response->successful() || ! is_array($answer) || ($answer['state'] ?? null) !== 'ok') {
                    // W-0517: a link approved before this store took part has no grant for it on the
                    // other box. The store then waits, and the calendar and the tasks are not held up.
                    if (! empty(OwnSyncStores::STORES[$store]['later']) && is_array($answer) && ($answer['state'] ?? null) === 'not_covered') {
                        continue 2;
                    }
                    $problem = is_array($answer) && ($answer['state'] ?? null) === 'not_covered'
                        ? __('Your other box does not allow this yet. On that box, allow sync for your :store.', ['store' => $store])
                        : __('Your other box refused the sync. Check the link on both boxes.');
                    break 2;
                }
                $this->takeZone($owner, $answer['zone'] ?? null);
                // The other node took the items: the next page and the next run start after them.
                if ($next !== null) {
                    $from['mine'] = $next;
                    $cursors['mine'][$store] = $next;
                }
                $total['sent'] += count($items);
                // The other node holds each sent item as it was read. A change made here since the read
                // differs from that record, so the next run sends it.
                $this->noteHeld($store, $owner, (string) $peer->server_id, $held);
                $back = is_array($answer['items'] ?? null) ? array_values(array_slice($answer['items'], 0, self::PAGE)) : [];
                $merged = $this->merge($store, $owner, $back, (string) $peer->server_id, $this->peerName($peer));
                $total['received'] += $merged['items'];
                $total['conflicts'] += $merged['conflicts'];
                // The other node read items after its cursor, sent or not. With no "read" it is an older
                // node that gives the cursor it was asked from, so only items move the cursor.
                $read = $back !== [] || ($answer['read'] ?? false) === true;
                if ($read && OwnSyncStores::isCursor($answer['cursor'] ?? null)) {
                    $from['theirs'] = (string) $answer['cursor'];
                    $cursors['theirs'][$store] = (string) $answer['cursor'];
                }
                $this->saveCursors($state->id, $cursors);
                if (! $full && empty($answer['more'])) {
                    break;
                }
            }
            $total['stores'][] = $store;
        }
        DB::table('own_sync_peers')->where('id', $state->id)->update([
            'last_run_at' => now(), 'last_ok_at' => $problem === null ? now() : $state->last_ok_at,
            'last_result' => $problem ?? __('Sent :sent, received :received.', ['sent' => $total['sent'], 'received' => $total['received']]), 'updated_at' => now(),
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
        if (! app(ConsentLedger::class)->allowed($grantee, OwnSyncStores::STORES[$store]['grant'] ?? $store, 'sync', ConsentLedger::person($owner))) {
            return [403, ['state' => 'not_covered']];
        }

        $merged = DB::transaction(fn () => $this->merge($store, $owner, $items, (string) $peer->server_id, $this->peerName($peer)));
        $this->takeZone($owner, $body['zone'] ?? null);
        $this->peerRow($owner, $link);
        // The items just stored from the other node are not sent back to it.
        [$back, $cursor, $full] = $this->outgoing($store, $owner, is_string($ack) ? $ack : null, (string) $peer->server_id);

        return [200, ['state' => 'ok', 'merged' => $merged['items'], 'conflicts' => $merged['conflicts'], 'items' => $back,
            'cursor' => $cursor ?? $ack, 'read' => $cursor !== null, 'more' => $full,
            'zone' => (string) DB::table('users')->where('id', $owner)->value('timezone')]];
    }

    /** The time zone the person chose on another own box. It is taken only while nobody chose one here. */
    private function takeZone(string $ownerId, mixed $zone): void
    {
        if (is_string($zone) && ! CountryZones::unset($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true)
            && CountryZones::unset(DB::table('users')->where('id', $ownerId)->value('timezone'))) {
            DB::table('users')->where('id', $ownerId)->update(['timezone' => $zone, 'updated_at' => now()]);
        }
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
            return __('That choice does not exist.');
        }
        $owner = (string) $by->id;
        $card = DB::table('own_sync_conflicts')->where('id', $cardId)->where('owner_user_id', $owner)->where('status', 'open')->first();
        if ($card === null) {
            return __('This card is already closed.');
        }
        $store = (string) $card->store;
        $field = (string) $card->field;
        $item = $this->stores->find($store, $owner, (string) $card->item_id);
        if ($item === null) {
            return __('This item is no longer here.');
        }

        return DB::transaction(function () use ($card, $store, $field, $item, $owner, $side) {
            $local = $this->localField($store, $owner, $item, $field);
            $remoteClock = FieldMerge::clock((string) $card->remote_clock) ?? [];
            $value = $side === 'there' ? json_decode((string) $card->remote_value, true) : $this->stores->values($store, $item)[$field];
            [$ok, $value] = $this->stores->check($store, $field, $value);
            if (! $ok) {
                return __('That value can no longer be used.');
            }
            $clock = FieldMerge::bump(FieldMerge::join($local['clock'], $remoteClock), $this->self());
            $this->stores->update($store, (string) $item->id, [$field => $value]);
            $this->saveField($store, $owner, (string) $item->id, $field, FieldMerge::hash($value), $clock);
            // The choice is a change here. It goes to every other node, even one that sent this value.
            $this->forgetHeld($store, (string) $item->id);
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
            // The full item as the other node holds it, when every field came. Null when one is missing.
            $sent = null;
            if (count($remote) === count($fields)) {
                $sent = [];
                foreach (array_keys($fields) as $field) {
                    $sent[$field] = $remote[$field]['value'];
                }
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
                    $this->noteReceived($store, $ownerId, $id, $fromServer, $sent);
                    $this->feed($ownerId, $store, $id, 'added');
                    $changed++;
                }

                continue;
            }

            $take = [];
            // True while every field here ends with the value and the clock of the other node.
            $same = $sent !== null;
            foreach ($remote as $field => $r) {
                $local = $this->localField($store, $ownerId, $row, $field);
                $decision = FieldMerge::decide($local, $r);
                if (! in_array($decision['action'], [FieldMerge::TAKE, FieldMerge::AGREE], true) || $decision['clock'] !== $r['clock']) {
                    $same = false;
                }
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
                        if ((OwnSyncStores::STORES[$store]['cards'] ?? true) === false) {
                            // A store with no cards: both nodes settle the field by the same fixed rule. A
                            // removal wins. Else the value with the larger hash wins. The clock that has seen
                            // both histories is kept, so the two nodes end with the same value.
                            $remoteWins = $field === 'deleted' ? $r['value'] === true : strcmp($r['hash'], $local['hash']) > 0;
                            $joined = FieldMerge::join($local['clock'], $r['clock']);
                            if ($remoteWins) {
                                $take[$field] = $r['value'];
                                $this->saveField($store, $ownerId, $id, $field, $r['hash'], $joined);
                            } else {
                                $this->saveField($store, $ownerId, $id, $field, $local['hash'], FieldMerge::bump($joined, $this->self()));
                            }
                            break;
                        }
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
                $this->noteReceived($store, $ownerId, $id, $fromServer, $same ? $sent : null);
                $this->feed($ownerId, $store, $id, 'changed');
                $changed++;
            } elseif (! $same) {
                // This node holds something the other node does not have. The item must go to it.
                $this->noteReceived($store, $ownerId, $id, $fromServer, null);
            }
        }

        return ['items' => $changed, 'conflicts' => $conflicts];
    }

    /**
     * After a received item is stored: records the item as the other node holds it, so it is not
     * sent back to that node and not counted as changed here. The record is read from the stored
     * row and kept only when the row equals the values the other node sent. A change the person
     * made here at the same time makes the two differ, so that change is still sent. $sent null
     * means this node holds something the other node does not have, and any record is removed.
     */
    private function noteReceived(string $store, string $ownerId, string $itemId, string $fromServer, ?array $sent): void
    {
        if (! Str::isUuid($fromServer) || ! $this->heldReady()) {
            return;
        }
        $row = $sent !== null ? $this->stores->find($store, $ownerId, $itemId) : null;
        $hash = $row !== null ? $this->itemHash($store, $row) : null;
        if ($row === null || ! hash_equals(FieldMerge::hash($sent), (string) $hash)) {
            DB::table('own_sync_held')->where(['store' => $store, 'item_id' => $itemId, 'peer_server_id' => strtolower($fromServer)])->delete();

            return;
        }
        $this->saveHeld($store, $ownerId, $itemId, $fromServer, (string) OwnSyncStores::normal('time', $row->updated_at), (string) $hash);
    }

    /**
     * After the other node took a page: records each sent item as it was read before the send.
     * The record is never read again from the row, so a change made during the send is not hidden.
     *
     * @param  list<array{id: string, at: string, hash: string}>  $held
     */
    private function noteHeld(string $store, string $ownerId, string $peer, array $held): void
    {
        if (! Str::isUuid($peer) || ! $this->heldReady()) {
            return;
        }
        foreach ($held as $h) {
            $this->saveHeld($store, $ownerId, $h['id'], $peer, $h['at'], $h['hash']);
        }
    }

    private function saveHeld(string $store, string $ownerId, string $itemId, string $peer, string $at, string $hash): void
    {
        $key = ['store' => $store, 'item_id' => $itemId, 'peer_server_id' => strtolower($peer)];
        $values = ['owner_user_id' => $ownerId, 'item_changed_at' => $at, 'hash' => $hash, 'updated_at' => now()];
        if (DB::table('own_sync_held')->where($key)->update($values) === 0) {
            DB::table('own_sync_held')->insert($values + $key + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        }
    }

    /** Removes the records of one item for every other node: the item changed here. */
    private function forgetHeld(string $store, string $itemId): void
    {
        if ($this->heldReady()) {
            DB::table('own_sync_held')->where('store', $store)->where('item_id', $itemId)->delete();
        }
    }

    /**
     * The rows that the other node does not hold yet. A row whose change time and values are still
     * those recorded for that node (when it was received from there or sent there) is left out.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function notHeldBy(string $store, array $rows, ?string $peer): array
    {
        if ($rows === [] || $peer === null || ! Str::isUuid($peer) || ! $this->heldReady()) {
            return $rows;
        }
        $kept = DB::table('own_sync_held')->where('store', $store)->where('peer_server_id', strtolower($peer))
            ->whereIn('item_id', array_map(fn ($r) => (string) $r->id, $rows))->get(['item_id', 'item_changed_at', 'hash'])
            ->keyBy(fn ($k) => strtolower((string) $k->item_id));

        return array_values(array_filter($rows, function ($row) use ($kept, $store) {
            $k = $kept->get(strtolower((string) $row->id));

            return $k === null || (string) $k->item_changed_at !== (string) OwnSyncStores::normal('time', $row->updated_at)
                || ! hash_equals((string) $k->hash, $this->itemHash($store, $row));
        }));
    }

    /**
     * The rows after the cursor that the other node does not hold yet.
     *
     * @return array{0: list<object>, 1: ?string, 2: bool}  the rows, the cursor after the last row read, and true when the page was full
     */
    private function pending(string $store, string $ownerId, ?string $cursor, ?string $peer): array
    {
        $rows = $this->stores->after($store, $ownerId, $cursor, self::PAGE);
        $next = $rows === [] ? null : OwnSyncStores::cursorOf($rows[count($rows) - 1]);

        return [$this->notHeldBy($store, $rows, $peer), $next, count($rows) >= self::PAGE];
    }

    /**
     * How many items wait to be sent to the other node, by the same rule as a run: read from a
     * little before the saved cursor, less the items that node holds as they are here. At most
     * $limit + 1, so the page can show "more than". Reads only.
     */
    public function waiting(string $store, string $ownerId, ?string $saved, ?string $peer, int $limit): int
    {
        if (! $this->stores->has($store)) {
            return 0;
        }
        $cursor = OwnSyncStores::isCursor($saved) ? OwnSyncStores::backoff((string) $saved, self::OVERLAP_SECONDS) : null;
        $count = 0;
        for ($page = 0; $page < self::MAX_ROUNDS; $page++) {
            [$rows, $next, $full] = $this->pending($store, $ownerId, $cursor, $peer);
            $count += count($rows);
            if ($count > $limit || ! $full || $next === null) {
                break;
            }
            $cursor = $next;
        }

        return min($count, $limit + 1);
    }

    private function itemHash(string $store, object $row): string
    {
        return FieldMerge::hash($this->stores->values($store, $row));
    }

    private function heldReady(): bool
    {
        return $this->heldTable[DB::getDefaultConnection()] ??= Schema::hasTable('own_sync_held');
    }

    /**
     * The items of the person changed after the cursor, with each field's value and clock.
     * A field changed on this node since its clock was written gets one more count first.
     * With $peer, an item that node already holds as it is here is read but not sent.
     *
     * The fourth part is each item as it was read (id, change time, hash), for noteHeld after a send.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?string, 2: bool, 3: list<array{id: string, at: string, hash: string}>}  the items, the cursor after the last item read, true when more may follow, and the items as read
     */
    public function outgoing(string $store, string $ownerId, ?string $cursor, ?string $peer = null): array
    {
        if (! $this->stores->has($store)) {
            return [[], null, false, []];
        }
        [$rows, $next, $full] = $this->pending($store, $ownerId, $cursor, $peer);
        $items = [];
        $held = [];
        foreach ($rows as $row) {
            $fields = [];
            $values = [];
            foreach (array_keys(OwnSyncStores::STORES[$store]['fields']) as $field) {
                $local = $this->localField($store, $ownerId, $row, $field);
                $fields[$field] = ['v' => $local['value'], 'c' => $local['clock']];
                $values[$field] = $local['value'];
            }
            $items[] = ['id' => (string) $row->id, 'fields' => $fields];
            $held[] = ['id' => (string) $row->id, 'at' => (string) OwnSyncStores::normal('time', $row->updated_at), 'hash' => FieldMerge::hash($values)];
        }

        return [$items, $next, $full, $held];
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
        // One statement: two boxes of the person can sync in the same second, and both then write the first row of a field.
        DB::table('own_sync_fields')->upsert($values + ['id' => (string) Str::uuid(), 'store' => $store, 'item_id' => $itemId, 'field' => $field, 'created_at' => now()],
            ['store', 'item_id', 'field'], array_keys($values));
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
