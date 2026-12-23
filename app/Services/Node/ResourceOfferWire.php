<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Resource offers between linked nodes (W-0506).
 *
 * The owner of this node sends an offer to a member node over an approved community link. The
 * offer travels as one signed message on the peer channel (FederationClient). The other node
 * keeps it as a marked copy with its source node. A person there answers: take an amount, or
 * decline. The answer travels back as a signed message. A take inside the offer becomes an
 * accepted use on this node (ResourceOffers::takeOverWire). That use is the limit that the
 * holder of sealed copies reads (OfferAllowance).
 *
 * The rule for the offer that leaves this node, checked when it is sent and again at each
 * resend: the link is approved and allows the resource, the offer is on and its audience holds
 * the link, and a live grant of this node's resource to the other side stands in the consent
 * ledger. The send makes that grant when it is missing.
 *
 * An incoming message is data. Only fixed fields are read and stored. The name of the source
 * node comes from the trusted peer row, never from the message. No local offer is changed by it.
 *
 * Switching an offer off withdraws it from every node it was sent to and ends the uses made
 * through the wire. Either side can end a take.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class ResourceOfferWire
{
    public const TABLE = 'resource_offer_wires';

    /** The path on the other node that takes every offer message. */
    public const WIRE_PATH = '/api/federation/resource-offer';

    /** Answers of the other node that end a delivery: it will never take this message. */
    private const FINAL_STATES = ['no_link', 'not_found', 'conflict', 'invalid'];

    private const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    private const LIST_LIMIT = 100;

    /** Nodes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(
        private readonly ResourceOffers $offers,
        private readonly JoinLinks $links,
        private readonly ConsentLedger $ledger,
        private readonly FederationClient $client,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && $this->offers->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    // ── This node offers ─────────────────────────────────────────────────────────────────────

    /** The owner sends one offer to the member node on the other end of an approved community link. */
    public function send(User $by, string $offerId, string $linkId): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready to send offers yet.');
        }
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can send an offer.');
        }
        $offer = Str::isUuid($offerId) ? DB::table(ResourceOffers::OFFERS)->where('id', $offerId)->first() : null;
        if ($offer === null) {
            return __('This offer was not found.');
        }
        if (! (bool) $offer->is_on) {
            return __('Switch the offer on first.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || ! $this->remoteMember($link)) {
            return __('Choose a box with an approved link to this community.');
        }
        if (! $this->inAudience($offer, $link)) {
            return __('That box is not one of the people this offer is for.');
        }
        $scope = self::scopeOf((string) $offer->resource);
        if (! $this->links->allows((string) $link->id, $scope)) {
            return __('The link with that box does not allow this. Ask for a link that includes it.');
        }
        if (! $this->peerReachable((string) $link->peer_server_id)) {
            return __('This box cannot reach that box. Links to other boxes may be switched off.');
        }
        $open = DB::table(self::TABLE)->where('direction', 'out')->where('offer_id', $offer->id)->where('link_id', $link->id)
            ->whereIn('status', ['offered', 'taken'])->exists();
        if ($open) {
            return __('This offer was already sent to that box.');
        }
        // The consent ledger records that this node lends this resource to that node, and how
        // much: the sum of the offers of this kind that stand on the link, this one included.
        $problem = $this->ledger->settleNodeGrant($by, (string) $link->id, $scope, $this->offeredOn((string) $link->id, $scope) + (int) $offer->amount);
        if ($problem !== null) {
            return $problem;
        }

        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'direction' => 'out', 'offer_id' => $offer->id, 'link_id' => $link->id,
            'peer_server_id' => $link->peer_server_id, 'peer_name' => $link->peer_name, 'resource' => $offer->resource,
            'amount' => (int) $offer->amount, 'taken' => 0, 'use_id' => null, 'status' => 'offered', 'owed' => 'offer',
            'sent_by_user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deliver($id);

        return null;
    }

    /**
     * Called after the owner changed an offer. An offer that is off is withdrawn from every node
     * it was sent to, and the uses made through the wire end.
     */
    public function afterChange(string $offerId): void
    {
        if (! $this->ready() || ! Str::isUuid($offerId)) {
            return;
        }
        $offer = DB::table(ResourceOffers::OFFERS)->where('id', $offerId)->first();
        if ($offer === null || (bool) $offer->is_on) {
            return;
        }
        $rows = DB::table(self::TABLE)->where('direction', 'out')->where('offer_id', $offerId)->whereIn('status', ['offered', 'taken'])
            ->limit(self::LIST_LIMIT * 5)->get();
        foreach ($rows as $row) {
            if ($row->use_id !== null) {
                $this->offers->endUse((string) $row->use_id);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'withdrawn', 'owed' => 'withdraw', 'updated_at' => now()]);
            $this->settleFor($row);
            $this->deliver((string) $row->id);
        }
    }

    /**
     * Called after a use was ended on this node (ResourceOffers::end). When the use was made
     * through the wire, the offer is withdrawn from the node that took it.
     */
    public function afterUseEnded(string $useId): void
    {
        if (! $this->ready() || ! Str::isUuid($useId)) {
            return;
        }
        $row = DB::table(self::TABLE)->where('direction', 'out')->where('use_id', $useId)->where('status', 'taken')->first();
        if ($row === null || DB::table(ResourceOffers::USES)->where('id', $useId)->where('status', 'ended')->doesntExist()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'taken')->update(['status' => 'withdrawn', 'owed' => 'withdraw', 'updated_at' => now()]);
        $this->settleFor($row);
        $this->deliver((string) $row->id);
    }

    // ── Either side ends ─────────────────────────────────────────────────────────────────────

    /**
     * Ends one offer that crossed between nodes. On the sending node the owner withdraws it and
     * the use ends. On the receiving node the person who may answer ends the take.
     */
    public function end(User $by, string $rowId): ?string
    {
        $row = $this->ready() && Str::isUuid($rowId) ? DB::table(self::TABLE)->where('id', $rowId)->first() : null;
        if ($row === null) {
            return __('This offer was not found.');
        }
        if ($row->direction === 'out') {
            if (! ($by->is_operator ?? false)) {
                return __('Only the owner of this box can withdraw an offer.');
            }
        } elseif (! $this->mayAnswer($by, $row)) {
            return __('This is not yours to end.');
        }
        if (! in_array($row->status, ['offered', 'taken'], true)) {
            return __('This has already ended.');
        }
        if ($row->direction === 'out' && $row->use_id !== null) {
            $this->offers->endUse((string) $row->use_id);
        }
        $out = $row->direction === 'out';
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'status' => $out ? 'withdrawn' : 'ended', 'owed' => $out ? 'withdraw' : 'end', 'updated_at' => now(),
        ]);
        if ($out) {
            $this->settleFor($row);
        }
        $this->deliver((string) $row->id);

        return null;
    }

    // ── This node receives an offer and answers ──────────────────────────────────────────────

    /** A person here takes part of an offer from a linked node, or declines it with zero. */
    public function answer(User $by, string $rowId, int $take): ?string
    {
        $row = $this->ready() && Str::isUuid($rowId) ? DB::table(self::TABLE)->where('id', $rowId)->where('direction', 'in')->first() : null;
        if ($row === null || ! $this->mayAnswer($by, $row)) {
            return __('This offer is not yours to answer.');
        }
        if ($row->status !== 'offered' || $row->owed === 'answer') {
            return __('This offer is already answered.');
        }
        if ($take < 0 || $take > (int) $row->amount) {
            return __('Take at most :amount.', ['amount' => NodeMeasure::size((int) $row->amount)]);
        }
        if (! $this->links->allows((string) $row->link_id, self::scopeOf((string) $row->resource))) {
            return __('The link with that box has ended or no longer allows this.');
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['taken' => $take, 'owed' => 'answer', 'updated_at' => now()]);
        $this->deliver((string) $row->id);

        return null;
    }

    /**
     * Takes one offer message from a trusted node. The signature is already checked. The sender
     * is the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'wire_id', 'link', 'resource', 'amount', 'take'] as $field) {
            if (isset($body[$field]) && ! is_scalar($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $server = (string) $peer->server_id;
        $wire = (string) ($body['wire_id'] ?? '');
        if (! Str::isUuid($wire) || ! Str::isUuid($server)) {
            return [422, ['state' => 'invalid']];
        }
        $name = mb_substr((string) ($peer->name ?: $peer->url ?: $server), 0, 160);

        return match ((string) ($body['type'] ?? '')) {
            'offer' => $this->receiveOffer($server, $name, $wire, $body),
            'answer' => $this->receiveAnswer($server, $name, $wire, $body),
            'withdraw', 'end' => $this->receiveEnd($server, $wire),
            default => [422, ['state' => 'invalid']],
        };
    }

    private function receiveOffer(string $server, string $name, string $wire, array $body): array
    {
        $resource = (string) ($body['resource'] ?? '');
        $amount = filter_var($body['amount'] ?? null, FILTER_VALIDATE_INT);
        if (! isset(ResourceOffers::RESOURCES[$resource]) || $amount === false || $amount < 1) {
            return [422, ['state' => 'invalid']];
        }
        // The link this node asked for, on the node that sent the offer.
        $linkWire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($linkWire)
            ? DB::table('peer_links')->where('wire_id', $linkWire)->where('direction', 'outgoing')->where('peer_server_id', $server)->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, self::scopeOf($resource))) {
            return [403, ['state' => 'no_link']];
        }
        $known = DB::table(self::TABLE)->where('direction', 'in')->where('peer_server_id', $server)->where('wire_id', $wire)->exists();
        if (! $known) {
            // One link leaves a bounded list of open offers here. The sender tries again later.
            $open = DB::table(self::TABLE)->where('direction', 'in')->where('link_id', $link->id)->where('status', 'offered')->count();
            if ($open >= self::LIST_LIMIT) {
                return [429, ['state' => 'busy']];
            }
            try {
                DB::table(self::TABLE)->insert([
                    'id' => (string) Str::uuid(), 'wire_id' => $wire, 'direction' => 'in', 'offer_id' => null, 'link_id' => $link->id,
                    'peer_server_id' => $server, 'peer_name' => $name, 'resource' => $resource, 'amount' => (int) $amount,
                    'taken' => 0, 'use_id' => null, 'status' => 'offered', 'owed' => null, 'sent_by_user_id' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Throwable) {
                // The same message arrived twice at the same moment. One row stands.
            }
        }

        return [200, ['state' => 'offered']];
    }

    private function receiveAnswer(string $server, string $name, string $wire, array $body): array
    {
        $row = DB::table(self::TABLE)->where('direction', 'out')->where('peer_server_id', $server)->where('wire_id', $wire)->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        $take = filter_var($body['take'] ?? null, FILTER_VALIDATE_INT);
        if ($take === false || $take < 0) {
            return [422, ['state' => 'invalid']];
        }
        // The same answer sent twice gets the same reply. Another answer to an answered offer changes nothing.
        if ($row->status === 'taken') {
            return (int) $row->taken === $take ? [200, ['state' => 'taken', 'amount' => (int) $row->taken]] : [409, ['state' => 'conflict']];
        }
        if ($row->status === 'declined' && $take === 0) {
            return [200, ['state' => 'declined']];
        }
        if ($row->status !== 'offered') {
            return [409, ['state' => 'conflict']];
        }
        $link = DB::table('peer_links')->where('id', $row->link_id)->first();
        if ($link === null || $link->direction !== 'incoming' || (string) $link->peer_server_id !== $server || ! $this->remoteMember($link)) {
            return [403, ['state' => 'no_link']];
        }
        if ($take === 0) {
            DB::table(self::TABLE)->where('id', $row->id)->where('status', 'offered')->update(['status' => 'declined', 'owed' => null, 'updated_at' => now()]);

            return [200, ['state' => 'declined']];
        }
        [$problem, $useId] = $this->offers->takeOverWire((string) $row->offer_id, (string) $link->id, $take, $name);
        if ($problem !== null) {
            return [409, ['state' => 'refused']];
        }
        $changed = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'offered')
            ->update(['status' => 'taken', 'taken' => $take, 'use_id' => $useId, 'owed' => null, 'updated_at' => now()]);
        if ($changed !== 1) {
            // Another answer came first. The use made here holds nothing.
            $this->offers->endUse((string) $useId);

            return [409, ['state' => 'conflict']];
        }

        return [200, ['state' => 'taken', 'amount' => $take]];
    }

    private function receiveEnd(string $server, string $wire): array
    {
        $rows = DB::table(self::TABLE)->where('peer_server_id', $server)->where('wire_id', $wire)->get();
        if ($rows->isEmpty()) {
            return [404, ['state' => 'not_found']];
        }
        foreach ($rows as $row) {
            if (! in_array($row->status, ['offered', 'taken'], true)) {
                continue;
            }
            if ($row->direction === 'out' && $row->use_id !== null) {
                $this->offers->endUse((string) $row->use_id);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'status' => $row->direction === 'out' ? 'ended' : 'withdrawn', 'owed' => null, 'updated_at' => now(),
            ]);
            if ($row->direction === 'out') {
                $this->settleFor($row);
            }
        }

        return [200, ['state' => 'ended']];
    }

    // ── Delivery ─────────────────────────────────────────────────────────────────────────────

    /** Sends every message another node has not received yet. `offers:resend` calls this. */
    public function resend(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->unreachable = [];
        $sent = 0;
        foreach (DB::table(self::TABLE)->whereNotNull('owed')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliver((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    /** Delivers the message one row owes. True when the other node has it. */
    private function deliver(string $id): bool
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null || $row->owed === null) {
            return false;
        }
        if ($row->owed === 'offer' && ! $this->offerMayLeave($row)) {
            // The rule no longer holds, so the offer does not leave this node.
            DB::table(self::TABLE)->where('id', $id)->update(['status' => 'withdrawn', 'owed' => null, 'updated_at' => now()]);

            return false;
        }
        $payload = match ($row->owed) {
            'offer' => ['type' => 'offer', 'wire_id' => $row->wire_id, 'link' => (string) DB::table('peer_links')->where('id', $row->link_id)->value('wire_id'),
                'resource' => $row->resource, 'amount' => (int) $row->amount],
            'answer' => ['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => (int) $row->taken],
            'withdraw' => ['type' => 'withdraw', 'wire_id' => $row->wire_id],
            'end' => ['type' => 'end', 'wire_id' => $row->wire_id],
            default => null,
        };
        if ($payload === null) {
            return false;
        }
        $answer = $this->tell((string) $row->peer_server_id, $payload);
        if ($answer === null) {
            DB::table(self::TABLE)->where('id', $id)->whereNotNull('owed')->update(['updated_at' => now()]);

            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        $ok = $status >= 200 && $status < 300;
        if ($row->owed === 'answer') {
            $result = match (true) {
                $ok && $state === 'taken' => ['status' => 'taken', 'taken' => (int) $row->taken],
                $ok && $state === 'declined' => ['status' => 'declined', 'taken' => 0],
                in_array($state, ['refused', 'conflict', 'not_found', 'no_link', 'invalid'], true) => ['status' => 'refused', 'taken' => 0],
                default => null,
            };
            if ($result === null) {
                DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);

                return false;
            }
            DB::table(self::TABLE)->where('id', $id)->update($result + ['owed' => null, 'updated_at' => now()]);

            return true;
        }
        if ($ok || in_array($state, self::FINAL_STATES, true)) {
            DB::table(self::TABLE)->where('id', $id)->where('owed', $row->owed)->update(['owed' => null, 'updated_at' => now()]);

            return true;
        }
        DB::table(self::TABLE)->where('id', $id)->update(['updated_at' => now()]);

        return false;
    }

    /** The rule for an offer that leaves this node, read at the moment it is sent. */
    private function offerMayLeave(object $row): bool
    {
        $offer = DB::table(ResourceOffers::OFFERS)->where('id', $row->offer_id)->first();
        $link = DB::table('peer_links')->where('id', $row->link_id)->first();
        if ($offer === null || $link === null || ! (bool) $offer->is_on || ! $this->remoteMember($link) || ! $this->inAudience($offer, $link)) {
            return false;
        }
        $scope = self::scopeOf((string) $offer->resource);

        return $this->links->allows((string) $link->id, $scope) && $this->grantStands($link, $scope);
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the answer, or null
     * when the node was not reached.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            if (! $this->federationOn()) {
                return null;
            }
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! in_array($peer->status, self::TRUSTED, true) || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /**
     * The offers this node sent (for the owner), the offers other nodes sent here (for the
     * people who may answer them), and the member nodes an offer can be sent to.
     */
    public function view(User $by): array
    {
        $owner = (bool) ($by->is_operator ?? false);
        $out = ['ready' => $this->ready(), 'owner' => $owner, 'offers' => [], 'sent' => [], 'received' => [], 'nodes' => []];
        if (! $out['ready']) {
            return $out;
        }
        if ($owner) {
            // The offers that are on and can travel: those for the community and those for named links.
            $out['offers'] = DB::table(ResourceOffers::OFFERS)->where('is_on', true)->whereIn('audience_kind', ['community', 'links'])
                ->orderBy('resource')->orderBy('created_at')->limit(self::LIST_LIMIT)->get(['id', 'resource', 'amount'])
                ->map(fn ($o) => ['id' => (string) $o->id, 'resource' => (string) $o->resource, 'base' => ResourceOffers::RESOURCES[$o->resource]['base'] ?? 'disk', 'amount' => (int) $o->amount])
                ->values()->all();
            $out['sent'] = DB::table(self::TABLE)->where('direction', 'out')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get()
                ->map(fn ($r) => $this->line($r) + ['offer_id' => (string) $r->offer_id, 'can_end' => in_array($r->status, ['offered', 'taken'], true)])
                ->values()->all();
            $out['nodes'] = DB::table('peer_links')->where('status', 'active')->where('kind', 'community')->where('direction', 'incoming')
                ->whereNotNull('peer_server_id')->orderBy('created_at')->limit(self::LIST_LIMIT)->get(['id', 'peer_name', 'requester_name'])
                ->map(fn ($l) => ['link_id' => (string) $l->id, 'node' => $l->peer_name, 'who' => $l->requester_name])->values()->all();
        }
        $me = (string) $by->id;
        $q = DB::table(self::TABLE.' as w')->join('peer_links as l', 'l.id', '=', 'w.link_id')->where('w.direction', 'in');
        if (! $owner) {
            $q->where('l.requester_user_id', $me);
        }
        $out['received'] = $q->orderByDesc('w.created_at')->limit(self::LIST_LIMIT)->get(['w.*'])
            ->map(fn ($r) => $this->line($r) + [
                'can_answer' => $r->status === 'offered' && $r->owed !== 'answer',
                'waiting' => $r->owed === 'answer',
                'can_end' => $r->status === 'taken',
            ])->values()->all();

        return $out;
    }

    /** One row as the page shows it. The node name on an incoming row is the trusted peer's own name. */
    private function line(object $r): array
    {
        $resource = (string) $r->resource;

        return [
            'id' => (string) $r->id, 'resource' => $resource, 'base' => ResourceOffers::RESOURCES[$resource]['base'] ?? 'disk',
            'amount' => (int) $r->amount, 'taken' => (int) $r->taken, 'status' => (string) $r->status, 'node' => $r->peer_name,
            'not_told' => $r->owed !== null && $r->owed !== 'answer', 'at' => $r->created_at,
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The link scope and the consent-ledger kind of one resource. */
    public static function scopeOf(string $resource): string
    {
        return ResourceOffers::RESOURCES[$resource]['scope'] ?? 'storage';
    }

    /** An active community link that a member node asked for on this node. */
    private function remoteMember(object $link): bool
    {
        return $link->status === 'active' && $link->direction === 'incoming' && $link->kind === 'community' && $link->peer_server_id !== null;
    }

    /** Is this link in the audience of this offer? An offer over the wire is for the community or for named links. */
    private function inAudience(object $offer, object $link): bool
    {
        if ($offer->audience_kind === 'community') {
            return true;
        }
        if ($offer->audience_kind !== 'links') {
            return false;
        }
        $list = is_string($offer->audience_links) ? json_decode($offer->audience_links, true) : $offer->audience_links;

        return is_array($list) && in_array((string) $link->id, $list, true);
    }

    /** The amount of the offers of one kind that stand on a link and left this node. */
    private function offeredOn(string $linkId, string $scope): int
    {
        $resources = array_keys(array_filter(ResourceOffers::RESOURCES, fn ($r) => $r['scope'] === $scope));

        return (int) DB::table(self::TABLE)->where('direction', 'out')->where('link_id', $linkId)->whereIn('resource', $resources)
            ->whereIn('status', ['offered', 'taken'])->sum('amount');
    }

    /** After an offer that left this node ended, the grant of its kind holds what still stands on the link. */
    private function settleFor(object $row): void
    {
        try {
            $scope = self::scopeOf((string) $row->resource);
            $this->ledger->settleNodeGrant(null, (string) $row->link_id, $scope, $this->offeredOn((string) $row->link_id, $scope));
        } catch (\Throwable $e) {
            // The offer has ended on this box. The grant follows at the next change.
            report($e);
        }
    }

    /** Does a live grant of this node's resource to the node on the other end of the link stand? */
    private function grantStands(object $link, string $scope): bool
    {
        if (! $this->ledger->ready() || $link->peer_server_id === null) {
            return false;
        }

        return $this->ledger->allowed(ConsentLedger::party('node', null, (string) $link->peer_server_id), $scope, 'sync', ConsentLedger::node());
    }

    /** Who may answer an incoming offer: the person who asked for the link, or the operator for a node link. */
    private function mayAnswer(User $by, object $row): bool
    {
        $link = DB::table('peer_links')->where('id', $row->link_id)->first();
        if ($link === null) {
            return false;
        }
        if ($link->requester_user_id !== null && (string) $link->requester_user_id === (string) $by->id) {
            return true;
        }

        return (bool) ($by->is_operator ?? false) && in_array((string) $link->kind, ['community', 'organization'], true);
    }

    private function peerReachable(string $serverId): bool
    {
        if (! $this->federationOn()) {
            return false;
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        return $peer !== null && in_array($peer->status, self::TRUSTED, true) && trim((string) $peer->url) !== '';
    }

    private function federationOn(): bool
    {
        if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
            return false;
        }

        return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
    }
}
