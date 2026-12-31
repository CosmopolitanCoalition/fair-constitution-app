<?php

namespace App\Services\Satellite;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane satellite-node (W-0723, ruling travel-box-shape 2026-12-14): a box of one person joins
 * that person's main node as the person's own box.
 *
 * The step uses the join request and the peer link that exist (JoinLinks). The person signs in on
 * the satellite as themselves. The satellite asks the main node for a person link to the same
 * person: the target is the person's own email address, and the request carries the mark "own
 * box". The main node keeps the mark only when the address the request names for the person on
 * the satellite is the target's own address. The person approves on the main node. That one
 * approval gives the link the mark and writes the grants in the consent ledger:
 *
 *   calendar          sync   own-sync of the calendar
 *   tasks             sync   own-sync of the tasks
 *   media_library     read   media streaming from the main node
 *   assistant_memory  call   the voice relay: the satellite sends speech to the person's assistant
 *   assistant_memory  sync   own-sync of what the assistant remembers about the person (W-0517)
 *
 * Own-sync takes only a link with the mark (OwnSync asks isOwnBox()). A link to another person
 * never carries a sync between nodes.
 */
class OwnBox
{
    /** The link scopes a request for an own box asks for. */
    public const SCOPES = ['calendar', 'datastore'];

    /** The grants one approval writes: store and verbs. */
    public const GRANTS = [
        'calendar' => ['sync'],
        'tasks' => ['sync'],
        'contacts' => ['sync'],
        'media_library' => ['read'],
        // W-0517: "sync" lets the memories follow the person to the own box.
        'assistant_memory' => ['call', 'sync'],
    ];

    /** The longest list of own nodes the pages show. */
    private const LIST_LIMIT = 50;

    public function __construct(private readonly JoinLinks $links) {}

    /** True when the link tables hold the columns of this lane. */
    public static function ready(): bool
    {
        try {
            return Schema::hasTable('peer_links') && Schema::hasColumn('peer_links', 'own_box')
                && Schema::hasTable('join_requests') && Schema::hasColumn('join_requests', 'own_box');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when this link joins two nodes of the same person. */
    public static function isOwnBox(object $link): bool
    {
        return (string) ($link->kind ?? '') === 'person' && ! empty($link->own_box);
    }

    // ── The satellite asks ───────────────────────────────────────────────────────────────────

    /**
     * The person on this box asks their main node to take this box as their own box. The main node
     * is a node this node already trusts. Returns null, or one plain sentence.
     */
    public function ask(User $by, string $peerId): ?string
    {
        if (! self::ready()) {
            return __('This box needs a database update first.');
        }
        if (! Str::isUuid($peerId)) {
            return __('Choose your main box.');
        }
        $email = trim((string) $by->email);
        if ($email === '') {
            return __('Your account here has no email address. Add the address you use on your main box.');
        }
        if ($this->mainLink($by) !== null) {
            return __('This box is already joined to your main box.');
        }
        $message = __('This is my own box. It asks to join my main box as a :value box of my household.', ['value' => NodeKind::current()]);

        return $this->links->send($by, 'person', $peerId, $email, self::SCOPES, $message, true);
    }

    /** Marks a request this node just made as a request for an own box. JoinLinks calls this before it sends the request. */
    public function stampRequest(string $requestId): void
    {
        if (self::ready()) {
            DB::table('join_requests')->where('id', $requestId)->update(['own_box' => true, 'node_kind' => NodeKind::current()]);
        }
    }

    /**
     * The fields a request or a decision about an own box carries to the other node. Empty for any
     * other request.
     *
     * @return array<string, mixed>
     */
    public function wire(object $row): array
    {
        if (! self::ready() || empty($row->own_box) || (string) $row->kind !== 'person') {
            return [];
        }
        if ($row->owed === 'request') {
            $email = $row->requester_user_id !== null ? DB::table('users')->where('id', $row->requester_user_id)->value('email') : null;

            return ['own_box' => true, 'node_kind' => NodeKind::current(), 'requester_email' => (string) ($email ?? '')];
        }
        if ($row->owed === 'decision' && $row->status === 'approved') {
            return ['own_box' => true, 'node_kind' => NodeKind::current(),
                'household' => $row->decided_by_user_id !== null ? (string) ($this->householdOf((string) $row->decided_by_user_id) ?? '') : ''];
        }

        return [];
    }

    // ── The main node ────────────────────────────────────────────────────────────────────────

    /**
     * A request from another node arrived. It is a request for an own box only when it says so and
     * the address it names for the person over there is the address of the target here.
     */
    public function markIncoming(string $requestId, array $body): void
    {
        if (! self::ready() || ($body['own_box'] ?? null) !== true || ($body['kind'] ?? null) !== 'person') {
            return;
        }
        $row = DB::table('join_requests')->where('id', $requestId)->first();
        $target = $row !== null && $row->target_id !== null ? DB::table('users')->where('id', $row->target_id)->value('email') : null;
        $claimed = mb_strtolower(trim((string) ($body['requester_email'] ?? '')));
        if ($target === null || $claimed === '' || $claimed !== mb_strtolower(trim((string) $target))) {
            return;
        }
        $kind = in_array($body['node_kind'] ?? null, NodeKind::KINDS, true) ? $body['node_kind'] : NodeKind::FULL;
        DB::table('join_requests')->where('id', $requestId)->update(['own_box' => true, 'node_kind' => $kind]);
    }

    /**
     * The person approved a request for an own box on this node. The link gets the mark, and the
     * grants for own-sync, media streaming and the voice relay are written under it. Returns the
     * problems, one plain sentence each; an empty list means every grant is written.
     *
     * @return list<string>
     */
    public function afterApproval(User $by, object $request): array
    {
        if (! self::ready() || empty($request->own_box) || (string) $request->kind !== 'person') {
            return [];
        }
        $link = DB::table('peer_links')->where('join_request_id', $request->id)->where('status', 'active')->first();
        if ($link === null) {
            return [__('The link was not made.')];
        }
        DB::table('peer_links')->where('id', $link->id)->update([
            'own_box' => true, 'node_kind' => $request->node_kind ?? null,
            'household_label' => $this->householdOf((string) $by->id), 'updated_at' => now(),
        ]);
        $problems = [];
        $ledger = app(ConsentLedger::class);
        foreach (self::GRANTS as $store => $verbs) {
            $problem = $ledger->grant($by, (string) $link->id, 'store', $store, $verbs, null);
            if ($problem !== null && ! str_starts_with($problem, 'You already share this here.')) {
                $problems[] = $store.': '.$problem;
            }
        }
        $this->links->writeEvent((string) $link->wire_id, 'own_box_grants', $by, null, ['stores' => array_keys(self::GRANTS), 'problems' => $problems]);

        return $problems;
    }

    /** The main node approved a request for an own box that this node sent. The link here gets the mark. */
    public function afterRemoteDecision(object $request, array $body): void
    {
        if (! self::ready() || empty($request->own_box) || ($body['own_box'] ?? null) !== true) {
            return;
        }
        $kind = in_array($body['node_kind'] ?? null, NodeKind::KINDS, true) ? $body['node_kind'] : NodeKind::FULL;
        $household = mb_substr(trim((string) ($body['household'] ?? '')), 0, 160);
        DB::table('peer_links')->where('join_request_id', $request->id)->where('status', 'active')->update([
            'own_box' => true, 'node_kind' => $kind, 'household_label' => $household !== '' ? $household : null, 'updated_at' => now(),
        ]);
    }

    // ── What the pages read ──────────────────────────────────────────────────────────────────

    /** The active link of this person to their main node: an own-box link this node asked for. */
    public function mainLink(User $by): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('peer_links')->where('kind', 'person')->where('direction', 'outgoing')->where('requester_user_id', (string) $by->id)
            ->where('own_box', true)->where('status', 'active')->orderByDesc('created_at')->first();
    }

    /** The waiting request of this person to join a main node, if any. */
    public function pendingRequest(User $by): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table('join_requests')->where('kind', 'person')->where('direction', 'outgoing')->where('requester_user_id', (string) $by->id)
            ->where('own_box', true)->where('status', 'pending')->orderByDesc('created_at')->first();
    }

    /**
     * This node and the person's other nodes, each with its kind. A node joined as the person's own
     * box shows the kind it gave; the other side of a link to the main node shows the main node's kind.
     *
     * @return list<array{here: bool, name: string, kind: string, household: ?string, link_id: ?string, active: bool, since: ?string}>
     */
    public function nodes(User $by): array
    {
        $out = [['here' => true, 'name' => $this->links->thisNodeName(), 'kind' => NodeKind::current(), 'household' => $this->householdOf((string) $by->id),
            'link_id' => null, 'active' => true, 'since' => null]];
        if (! self::ready()) {
            return $out;
        }
        $me = (string) $by->id;
        $rows = DB::table('peer_links')->where('kind', 'person')->where('own_box', true)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('direction', 'outgoing')->where('requester_user_id', $me))
                ->orWhere(fn ($w) => $w->where('direction', 'incoming')->where('target_id', $me)))
            ->orderBy('status')->orderBy('created_at')->limit(self::LIST_LIMIT)->get();
        foreach ($rows as $l) {
            $out[] = [
                'here' => false, 'name' => (string) ($l->peer_name ?: $l->peer_server_id), 'kind' => in_array($l->node_kind, NodeKind::KINDS, true) ? (string) $l->node_kind : NodeKind::FULL,
                'household' => $l->household_label !== null ? (string) $l->household_label : null, 'link_id' => (string) $l->id,
                'active' => $l->status === 'active', 'since' => $l->created_at !== null ? (string) $l->created_at : null,
            ];
        }

        return $out;
    }

    /**
     * The trusted nodes this box can ask, for the choice of the main node.
     *
     * @return list<array{id: string, name: string}>
     */
    public function mainChoices(): array
    {
        if (! Schema::hasTable('federation_peers') || ! Schema::hasTable('instance_settings')
            || ! (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled')) {
            return [];
        }
        $trusted = [FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
            FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED];

        return DB::table('federation_peers')->whereNull('deleted_at')->whereIn('status', $trusted)->orderBy('created_at')->limit(self::LIST_LIMIT)
            ->get(['id', 'name', 'url'])->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) ($p->name ?: $p->url)])->values()->all();
    }

    /** The name of the person's household on this node, or null. */
    public function householdOf(string $userId): ?string
    {
        $name = $this->householdRow($userId)?->name;

        return $name !== null ? mb_substr((string) $name, 0, 160) : null;
    }

    /** The id and the name of the person's first household on this node, or null. */
    public function householdRow(string $userId): ?object
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return null;
        }
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('h.deleted_at')
            ->orderBy('m.created_at')->first(['h.id', 'h.name']);
    }

    /**
     * The household of the person as another box of the person named it, or null.
     *
     * @return array{name: string, box: string}|null
     */
    public function linkedHousehold(User $by): ?array
    {
        $link = self::ready() ? $this->mainLink($by) : null;
        $name = trim((string) ($link->household_label ?? ''));

        return $name === '' ? null : ['name' => $name, 'box' => (string) ($link->peer_name ?? '')];
    }
}
