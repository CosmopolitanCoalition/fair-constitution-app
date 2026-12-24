<?php

namespace App\Services\Mesh;

use App\Support\ReaderLanguage;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Links\JoinApproval;
use App\Services\Links\JoinLinks;
use App\Services\Notifier\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-block-receipts (W-0691) - an operator blocks a linked node.
 *
 * From the moment of the block:
 *
 *   - Every signed request of that node is refused with one stated answer (ANSWER), by
 *     VerifyPeerSignature, after the signature is checked. The check is made when the request
 *     arrives, so a request signed before the block is refused too. Join requests of that node
 *     that wait here are refused at the block, so nothing it sent earlier is taken later.
 *   - Nothing is sent to it. FederationClient refuses to sign a message for its address.
 *     THE RULE FOR WHAT WAITS: every delivery owed to the node is KEPT, not dropped. It stays owed,
 *     shows on the mesh health page as waiting, and goes out with the next resend after the block
 *     ends. No queue drops a message because of a block.
 *   - The block is a recorded act: a row in peer_blocks and an entry in the audit chain. The
 *     people of this node whose links or shared copies lived on that node are told, through the
 *     notifier, what stops working.
 *
 * The node operator blocks, after the password and the second factor again (the controller
 * checks both). Ending a block needs the same approval as a new key for a known node: it opens
 * a node join request for the community of this node through JoinApproval::openNodeJoin, with
 * the key change flag, so the "accept at once" setting never ends it and only an operator
 * approves it on the links page. The block ends when that request is approved.
 *
 * Every read touches the small peer_blocks table and the small table of known nodes.
 */
class PeerBlocks
{
    /** The one answer a blocked node gets to every signed request. */
    public const ANSWER = 'This node has blocked your node. It takes no requests from it.';

    /** The most blocks one page lists, and the most people one block tells. */
    private const LIST_LIMIT = 200;

    private const PEOPLE_LIMIT = 500;

    /** True when this node holds the block table. */
    public static function ready(): bool
    {
        try {
            return Schema::hasTable('peer_blocks');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * True when the node with this server id is blocked here. A fault in the read is reported and
     * read as "not blocked", so a box before its database update keeps working.
     */
    public static function blocks(?string $serverId): bool
    {
        $serverId = trim((string) $serverId);
        if ($serverId === '' || ! self::ready()) {
            return false;
        }
        try {
            return app(self::class)->active($serverId) !== null;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * True when this address belongs to a blocked node: its saved address, or one of its
     * transports. With no block in force this is one small indexed read.
     */
    public static function blocksAddress(string $baseUrl): bool
    {
        if (! self::ready()) {
            return false;
        }
        try {
            $ids = DB::table('peer_blocks')->whereNull('ended_at')->limit(self::LIST_LIMIT)->pluck('server_id')->all();
            if ($ids === []) {
                return false;
            }
            $self = app(self::class);
            $ids = array_values(array_filter(array_unique(array_map('strval', $ids)), fn ($id) => $self->active($id) !== null));
            if ($ids === []) {
                return false;
            }
            $url = rtrim(trim($baseUrl), '/');
            $forms = [$url, $url.'/'];
            if (Schema::hasTable('federation_peers') && DB::table('federation_peers')->whereIn('server_id', $ids)->whereIn('url', $forms)->exists()) {
                return true;
            }

            return Schema::hasTable('federation_transports')
                && DB::table('federation_transports')->whereIn('server_id', $ids)->whereIn('address', $forms)->exists();
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The block in force for this node, or null. A block whose end was approved by an operator is
     * closed here, on the first read after the approval. A refused or withdrawn end request is
     * cleared, so the operator can ask again.
     */
    public function active(string $serverId): ?object
    {
        $row = DB::table('peer_blocks')->where('server_id', $serverId)->whereNull('ended_at')->orderByDesc('blocked_at')->first();
        if ($row === null) {
            return null;
        }
        if ($row->unblock_request_id !== null && Schema::hasTable('join_requests')) {
            $req = DB::table('join_requests')->where('id', $row->unblock_request_id)->first(['status', 'decided_by_name', 'decided_at']);
            if ($req !== null && $req->status === 'approved') {
                DB::table('peer_blocks')->where('id', $row->id)->whereNull('ended_at')->update([
                    'ended_at' => $req->decided_at ?? now(), 'ended_by_name' => $req->decided_by_name, 'updated_at' => now(),
                ]);

                return null;
            }
            if ($req === null || in_array($req->status, ['refused', 'withdrawn'], true)) {
                DB::table('peer_blocks')->where('id', $row->id)->update(['unblock_request_id' => null, 'unblock_asked_by_name' => null, 'unblock_asked_at' => null, 'updated_at' => now()]);
                $row->unblock_request_id = null;
                $row->unblock_asked_by_name = null;
                $row->unblock_asked_at = null;
            }
        }

        return $row;
    }

    /**
     * The operator blocks a linked node. The caller has checked that this person is the node
     * operator and has given the password and the second factor again. Returns null, or why
     * nothing changed.
     */
    public function block(User $by, string $serverId, string $reason): ?string
    {
        if (! self::ready()) {
            return __('This node is not ready to block other nodes yet.');
        }
        $reason = mb_substr(trim(strip_tags($reason)), 0, 300);
        if ($reason === '') {
            return __('Say why this node is blocked.');
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        if ($peer === null) {
            return __('This node was not found.');
        }
        if ($this->active($serverId) !== null) {
            return __('This node is already blocked.');
        }
        $name = mb_substr((string) ($peer->name ?: $peer->url ?: $serverId), 0, 160);
        $byName = $this->nameOf($by);

        DB::transaction(function () use ($by, $serverId, $reason, $name, $byName) {
            DB::table('peer_blocks')->insert([
                'id' => (string) Str::uuid(), 'server_id' => $serverId, 'peer_name' => $name, 'reason' => $reason,
                'blocked_by_user_id' => (string) $by->id, 'blocked_by_name' => $byName, 'blocked_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            // The block is an act in the audit chain of this node.
            app(AuditService::class)->append('federation', 'peer.blocked', [
                'peer_server_id' => $serverId, 'peer_name' => $name, 'reason' => $reason,
            ], 'WF-JUR-06', (string) $by->id);
        });

        $this->refuseWaiting($serverId);
        $this->tellPeople($serverId, $name);

        return null;
    }

    /**
     * The operator asks to end a block. This opens the same approval as a new key for a known
     * node. The block stays in force until an operator approves the request on the links page.
     * Returns null, or why nothing changed.
     */
    public function askUnblock(User $by, string $serverId): ?string
    {
        $row = self::ready() ? $this->active($serverId) : null;
        if ($row === null) {
            return __('This node is not blocked.');
        }
        if ($row->unblock_request_id !== null) {
            return __('An end of this block already waits for an operator to approve it.');
        }
        $gate = app(JoinApproval::class);
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        $key = trim((string) ($peer?->public_key ?? ''));
        if (! $gate->nodeGateOn() || $key === '') {
            return __('This node cannot ask for approval yet. Its join tables or the key of the other node are missing.');
        }
        $byName = $this->nameOf($by);
        // The key change flag makes this a community request that only an operator decides,
        // and keeps the "accept at once" setting from ending the block.
        $join = $gate->openNodeJoin($serverId, $key, (string) ($row->peer_name ?? $serverId), true, [
            'message' => mb_substr(__('End the block of this node. Asked by :by_name.', ['by_name' => $byName]), 0, 500),
        ]);
        $wire = (string) ($join['wire_id'] ?? '');
        $requestId = $wire !== '' ? DB::table('join_requests')->where('wire_id', $wire)->value('id') : null;
        if (($join['state'] ?? '') !== 'pending' || $requestId === null) {
            return __('The approval could not be opened. Try again.');
        }
        DB::table('peer_blocks')->where('id', $row->id)->update([
            'unblock_request_id' => (string) $requestId, 'unblock_asked_by_name' => $byName, 'unblock_asked_at' => now(), 'updated_at' => now(),
        ]);
        app(AuditService::class)->append('federation', 'peer.unblock_asked', [
            'peer_server_id' => $serverId, 'join_request_id' => (string) $requestId,
        ], 'WF-JUR-06', (string) $by->id);

        return null;
    }

    /**
     * Adds the block of each node to the rows of the mesh health page. A blocked node shows who
     * blocked it, when, why, how many of its requests were refused since, and whether an end of
     * the block waits for approval.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    public function decorate(array $nodes, bool $operator): array
    {
        if (! self::ready()) {
            return $nodes;
        }
        $blocked = [];
        foreach (DB::table('peer_blocks')->whereNull('ended_at')->orderByDesc('blocked_at')->limit(self::LIST_LIMIT)->pluck('server_id')->all() as $sid) {
            $row = $this->active((string) $sid);
            if ($row !== null) {
                $blocked[(string) $sid] = $row;
            }
        }
        foreach ($nodes as $i => $n) {
            $sid = (string) ($n['server_id'] ?? '');
            $row = $blocked[$sid] ?? null;
            $nodes[$i]['block'] = $row === null ? null : [
                'by' => (string) $row->blocked_by_name, 'at' => WaitingDeliveries::iso($row->blocked_at), 'reason' => (string) $row->reason,
                'refused' => $this->refusedSince($sid, $row->blocked_at),
                'unblock_waiting' => $row->unblock_request_id !== null,
                'unblock_asked_by' => $row->unblock_asked_by_name, 'unblock_asked_at' => WaitingDeliveries::iso($row->unblock_asked_at),
            ];
            // Only a known node (one with a row id) can be blocked from its row.
            $nodes[$i]['can_block'] = $operator && $row === null && ! empty($n['id']);
            $nodes[$i]['can_unblock'] = $operator && $row !== null && $row->unblock_request_id === null;
        }

        return $nodes;
    }

    /** How many requests of the node were refused because of the block, since it began. */
    public function refusedSince(string $serverId, mixed $since): int
    {
        if (! PeerRefusals::ready()) {
            return 0;
        }

        return (int) DB::table('peer_refusals')->where('server_id', $serverId)->where('reason', 'blocked')
            ->where('last_at', '>=', $since)->sum('count');
    }

    /** Join requests of the node that wait here are refused. The node is not told. */
    private function refuseWaiting(string $serverId): void
    {
        if (! Schema::hasTable('join_requests')) {
            return;
        }
        $rows = DB::table('join_requests')->where('direction', 'incoming')->where('peer_server_id', $serverId)
            ->where('status', 'pending')->limit(self::LIST_LIMIT)->get(['id', 'wire_id']);
        foreach ($rows as $r) {
            $changed = DB::table('join_requests')->where('id', $r->id)->where('status', 'pending')->update([
                'status' => 'refused', 'decision_note' => __('This node blocked the node that sent the request.'),
                'decided_at' => now(), 'owed' => null, 'updated_at' => now(),
            ]);
            if ($changed === 1) {
                app(JoinLinks::class)->writeEvent((string) $r->wire_id, 'refused', null, $serverId, ['reason' => 'node_blocked']);
            }
        }
    }

    /**
     * Tells each person of this node whose links or shared copies live on the blocked node what
     * stops working. One notice per person.
     */
    private function tellPeople(string $serverId, string $name): void
    {
        $people = [];
        $linkIds = [];
        if (Schema::hasTable('peer_links')) {
            $links = DB::table('peer_links')->where('peer_server_id', $serverId)->where('status', 'active')
                ->limit(self::PEOPLE_LIMIT)->get(['id', 'direction', 'kind', 'target_id', 'requester_user_id']);
            foreach ($links as $l) {
                $linkIds[] = (string) $l->id;
                if ($l->requester_user_id !== null && $l->direction !== 'incoming') {
                    $people[(string) $l->requester_user_id] = true;
                }
                if ($l->direction === 'incoming' && $l->kind === 'person' && $l->target_id !== null) {
                    $people[(string) $l->target_id] = true;
                }
            }
        }
        if ($linkIds !== [] && Schema::hasTable('linked_share_copies')) {
            foreach (DB::table('linked_share_copies')->whereIn('link_id', $linkIds)->distinct()->limit(self::PEOPLE_LIMIT)->pluck('user_id') as $uid) {
                $people[(string) $uid] = true;
            }
        }
        if ($people === []) {
            return;
        }
        // Lane reader-language: each person reads the notice in their own language.
        $words = fn () => [mb_substr(__('A linked node is blocked: :name', ['name' => $name]), 0, 160),
            __('The operator of this node blocked :name. Your links with it, the things it shares with you, and the things you share with it stop working until the block ends. Nothing is sent to it and nothing from it is taken.', ['name' => $name])];
        foreach (array_slice(array_keys($people), 0, self::PEOPLE_LIMIT) as $uid) {
            if (! Str::isUuid($uid)) {
                continue;
            }
            try {
                [$title, $body] = ReaderLanguage::as($uid, $words);
                app(Notifier::class)->toPerson($uid, 'mesh', 2, $title, $body, 'peer-block:'.$serverId);
            } catch (\Throwable $e) {
                // One notice that fails never stops the block or the other notices.
                report($e);
            }
        }
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name ?: __('An operator')), 0, 160);
    }
}
