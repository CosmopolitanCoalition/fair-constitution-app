<?php

namespace App\Services\Household;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Links\JoinApproval;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Household rules across two boxes (W-0618).
 *
 * A household lives on one node, its home box. A member whose home is another node is held here
 * as a reference: the approved household link (JoinLinks, kind household, from that node) and the
 * node it came from. No local login is made for that person. Their own node knows who they are
 * from the same link.
 *
 * Under the rule "adults together" a proposal waits for every adult on every box:
 *
 *   1. The household's node sends the proposal to the node of each remote adult over the signed
 *      peer channel (FederationClient). It is sent only when (a) the link is approved and active,
 *      (b) a live grant in the consent ledger lets that person read the household's members data,
 *      and (c) the person is an active adult member of the household at the time of sending.
 *   2. The member's node keeps a marked copy of the proposal (household_remote_votes) and shows it
 *      to that member. The member answers there. The answer goes back signed by that node.
 *   3. The household's node records the answer with the node it came from and its signature. It
 *      takes an answer only from the node the member's link names, only while the link is active,
 *      and only while the proposal is open. An answer for a closed proposal is refused.
 *   4. The act runs when every local adult and every remote adult agreed. A no from any adult
 *      closes it. Either way the result is sent to every remote member who was told of it, so
 *      both boxes hold the same result.
 *
 * Text that arrives from another node is data. It is stored with its source node, it never
 * changes a local household row, and it is never read as an instruction.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class HouseholdAcross
{
    /** The path on the other node that takes every message of this feature. */
    public const WIRE_PATH = '/api/federation/household-vote';

    public const ROLES = ['adult', 'child'];

    /** The fields of a proposal that a member sees. The same fields the household page shows. */
    private const DETAIL_FIELDS = ['name', 'email', 'role', 'preset', 'on', 'person'];

    private const LIST_LIMIT = 50;

    public function __construct(
        private readonly JoinLinks $links,
        private readonly ConsentLedger $ledger,
        private readonly FederationClient $client,
    ) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return Schema::hasTable('household_remote_members') && Schema::hasTable('household_proposal_deliveries')
            && Schema::hasTable('household_proposal_answers') && Schema::hasTable('household_remote_votes')
            && Schema::hasTable('household_proposals') && $this->links->ready();
    }

    // ── On the household's node: members on other nodes ────────────────────────────────────

    /**
     * Admits the person behind an approved household link from another node as a member. The
     * person who decides join requests for the household does this. The link must allow members.
     */
    public function admit(User $by, string $householdId, string $linkId, string $role): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for members on other boxes yet.');
        }
        if (! in_array($role, self::ROLES, true)) {
            return __('Choose adult or child.');
        }
        if (! app(JoinApproval::class)->householdMayDecide((string) $by->id, $householdId)) {
            return __('Only a person who decides join requests for this household adds a member from another box.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->status !== 'active' || $link->kind !== 'household' || $link->direction !== 'incoming'
            || (string) $link->target_id !== $householdId || $link->peer_server_id === null) {
            return __('This is not an approved link to this household from another box.');
        }
        if (! $this->links->allows((string) $link->id, 'members')) {
            return __('This link does not allow membership. Ask the person for a link that includes members.');
        }
        $existing = DB::table('household_remote_members')->where('household_id', $householdId)->where('link_wire_id', $link->wire_id)->first();
        if ($existing !== null && $existing->status === 'active') {
            return __('This person is already a member.');
        }
        $row = ['link_id' => (string) $link->id, 'peer_server_id' => (string) $link->peer_server_id, 'peer_name' => $link->peer_name,
            'name' => mb_substr((string) $link->requester_name, 0, 160), 'role' => $role, 'status' => 'active',
            'added_by' => (string) $by->id, 'updated_at' => now()];
        if ($existing !== null) {
            DB::table('household_remote_members')->where('id', $existing->id)->update($row);
        } else {
            DB::table('household_remote_members')->insert($row + ['id' => (string) Str::uuid(), 'household_id' => $householdId,
                'link_wire_id' => (string) $link->wire_id, 'created_at' => now()]);
        }
        $this->links->writeEvent((string) $link->wire_id, 'household_member', $by, null, ['role' => $role]);
        // An adult who joins while a proposal is open must also agree to it, the same as a new local adult. Their node is owed it.
        if ($role === 'adult') {
            foreach (DB::table('household_proposals')->where('household_id', $householdId)->where('status', 'open')->orderBy('created_at')->limit(self::LIST_LIMIT)->pluck('id') as $pid) {
                $this->announce((string) $pid);
            }
        }

        return null;
    }

    /**
     * The remote members who count as adults now: active rows whose link is still active. A
     * member whose link ended no longer counts, the same as a local member who left.
     *
     * @return list<object>
     */
    public function remoteAdults(string $householdId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('household_remote_members as m')->join('peer_links as l', 'l.id', '=', 'm.link_id')
            ->where('m.household_id', $householdId)->where('m.status', 'active')->where('m.role', 'adult')->where('l.status', 'active')
            ->orderBy('m.created_at')->limit(self::LIST_LIMIT)->get(['m.*'])->all();
    }

    /** True when the household has at least one adult on another node. */
    public function hasRemoteAdults(string $householdId): bool
    {
        return $this->remoteAdults($householdId) !== [];
    }

    /** True when every adult on another node agreed to this proposal. A household with none is true. */
    public function everyRemoteAdultAgreed(string $householdId, string $proposalId): bool
    {
        $adults = $this->remoteAdults($householdId);
        if ($adults === []) {
            return true;
        }
        $agreed = DB::table('household_proposal_answers')->where('proposal_id', $proposalId)->where('answer', 'agree')
            ->whereIn('remote_member_id', array_map(fn ($m) => (string) $m->id, $adults))->count();

        return $agreed === count($adults);
    }

    /** A new proposal: each remote adult's node is owed it. Sends at once where the rule allows. */
    public function announce(string $proposalId): void
    {
        if (! $this->ready()) {
            return;
        }
        $p = DB::table('household_proposals')->where('id', $proposalId)->first();
        if ($p === null) {
            return;
        }
        foreach ($this->remoteAdults((string) $p->household_id) as $m) {
            $exists = DB::table('household_proposal_deliveries')->where('proposal_id', $proposalId)->where('remote_member_id', $m->id)->exists();
            if (! $exists) {
                DB::table('household_proposal_deliveries')->insert(['id' => (string) Str::uuid(), 'proposal_id' => $proposalId,
                    'remote_member_id' => (string) $m->id, 'owed' => 'proposal', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $this->deliverProposalRows($proposalId);
    }

    /** The proposal closed here (done, refused or failed). Every remote member who was told of it is owed the result. */
    public function closed(string $proposalId): void
    {
        if (! $this->ready()) {
            return;
        }
        // A member who was never told of the proposal is not told of its result either. Nothing about it leaves this node.
        DB::table('household_proposal_deliveries')->where('proposal_id', $proposalId)->whereNull('proposal_told_at')
            ->update(['owed' => null, 'held' => null, 'updated_at' => now()]);
        DB::table('household_proposal_deliveries')->where('proposal_id', $proposalId)->whereNotNull('proposal_told_at')->whereNull('result_told_at')
            ->update(['owed' => 'result', 'updated_at' => now()]);
        $this->deliverProposalRows($proposalId);
    }

    /**
     * Takes one message from a trusted node. The signature is already checked by the peer
     * channel. The sender is the node the signature names, never a value in the body.
     *
     * @param  array{signature?: string, timestamp?: string, raw?: string}  $signed  what the signature covers, kept with an answer
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(FederationPeer $peer, array $body, array $signed = []): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        // Each named field is text. A list in its place is refused here, before any field is read.
        foreach (['type', 'proposal_id', 'link_wire_id', 'answer', 'act', 'status'] as $field) {
            if (isset($body[$field]) && ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        if (! Str::isUuid((string) ($body['proposal_id'] ?? '')) || ! Str::isUuid((string) ($body['link_wire_id'] ?? ''))) {
            return [422, ['state' => 'invalid']];
        }
        $server = (string) $peer->server_id;

        return match ((string) ($body['type'] ?? '')) {
            'proposal' => $this->receiveProposal($peer, $server, $body),
            'answer' => $this->receiveAnswer($server, $body, $signed),
            'result' => $this->receiveResult($server, $body),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** On the household's node: the signed answer of a remote member. */
    private function receiveAnswer(string $server, array $body, array $signed): array
    {
        $answer = (string) ($body['answer'] ?? '');
        if (! in_array($answer, ['agree', 'refuse'], true)) {
            return [422, ['state' => 'invalid']];
        }
        // Only the node that the member's link names answers for that member.
        $member = DB::table('household_remote_members')->where('link_wire_id', (string) $body['link_wire_id'])
            ->where('peer_server_id', $server)->where('status', 'active')->first();
        if ($member === null) {
            return [404, ['state' => 'not_found']];
        }
        if (! $this->links->allows((string) $member->link_id, 'members')) {
            return [403, ['state' => 'no_link']];
        }
        if ($member->role !== 'adult') {
            return [403, ['state' => 'not_adult']];
        }
        $p = DB::table('household_proposals')->where('id', (string) $body['proposal_id'])->where('household_id', $member->household_id)->first();
        if ($p === null) {
            return [404, ['state' => 'not_found']];
        }
        // Only a member who was told of the proposal answers it.
        $told = DB::table('household_proposal_deliveries')->where('proposal_id', $p->id)->where('remote_member_id', $member->id)->whereNotNull('proposal_told_at')->exists();
        if (! $told) {
            return [404, ['state' => 'not_found']];
        }
        $before = DB::table('household_proposal_answers')->where('proposal_id', $p->id)->where('remote_member_id', $member->id)->first();
        if ($p->status !== 'open') {
            // "counted" is true when this same answer was recorded before the proposal closed and is now sent again.
            return [409, ['state' => 'closed', 'result' => (string) $p->status, 'counted' => $before !== null && $before->answer === $answer]];
        }
        if ($before !== null) {
            return $before->answer === $answer ? [200, ['state' => 'open']] : [409, ['state' => 'already_answered']];
        }
        try {
            DB::table('household_proposal_answers')->insert(['id' => (string) Str::uuid(), 'proposal_id' => (string) $p->id,
                'remote_member_id' => (string) $member->id, 'answer' => $answer, 'from_server_id' => $server,
                'signature' => isset($signed['signature']) ? mb_substr((string) $signed['signature'], 0, 512) : null,
                'signed_body' => $signed['raw'] ?? null, 'signed_at' => isset($signed['timestamp']) ? mb_substr((string) $signed['timestamp'], 0, 20) : null,
                'created_at' => now()]);
        } catch (\Illuminate\Database\QueryException $e) {
            // The same answer arrived twice at the same moment. The first one made the row.
            if (! DB::table('household_proposal_answers')->where('proposal_id', $p->id)->where('remote_member_id', $member->id)->exists()) {
                throw $e;
            }

            return [200, ['state' => 'open']];
        }

        if ($answer === 'refuse') {
            $note = mb_substr(__('Said no on another box: :name.', ['name' => $member->name]), 0, 255);
            $changed = DB::table('household_proposals')->where('id', $p->id)->where('status', 'open')
                ->update(['status' => 'refused', 'decided_at' => now(), 'note' => $note, 'updated_at' => now()]);
            if ($changed === 1) {
                $this->closed((string) $p->id);
            }

            return [200, ['state' => (string) DB::table('household_proposals')->where('id', $p->id)->value('status')]];
        }

        // The last yes runs the act. HouseholdKit makes the one decision for local and remote answers alike.
        app(HouseholdKit::class)->complete((string) $member->household_id, (string) $p->id, null);
        $status = (string) DB::table('household_proposals')->where('id', $p->id)->value('status');

        return [200, ['state' => $status]];
    }

    // ── Delivery from the household's node ──────────────────────────────────────────────────

    /** Sends what this node owes for one proposal. Returns how many were delivered. */
    private function deliverProposalRows(string $proposalId): int
    {
        $sent = 0;
        foreach (DB::table('household_proposal_deliveries')->where('proposal_id', $proposalId)->whereNotNull('owed')->limit(self::LIST_LIMIT)->pluck('id') as $id) {
            $sent += $this->deliverRow((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Delivers one owed message to a remote member's node. The three checks are made now, at
     * the time of sending: the link, the grant, and membership. A failed check holds the
     * message and records why. True when the other node has it.
     */
    private function deliverRow(string $id): bool
    {
        $d = DB::table('household_proposal_deliveries')->where('id', $id)->first();
        if ($d === null || $d->owed === null) {
            return false;
        }
        $member = DB::table('household_remote_members')->where('id', $d->remote_member_id)->first();
        $p = DB::table('household_proposals')->where('id', $d->proposal_id)->first();
        if ($member === null || $p === null) {
            DB::table('household_proposal_deliveries')->where('id', $id)->update(['owed' => null, 'updated_at' => now()]);

            return false;
        }
        $held = $this->heldBecause($member);
        if ($held !== null) {
            // A link that ended does not start again, so nothing more is owed under it. A missing grant can be given later, so that message stays owed.
            DB::table('household_proposal_deliveries')->where('id', $id)->update(['held' => $held, 'updated_at' => now()] + ($held === 'no_link' ? ['owed' => null] : []));

            return false;
        }
        $payload = $d->owed === 'proposal'
            ? ['type' => 'proposal', 'proposal_id' => (string) $p->id, 'link_wire_id' => (string) $member->link_wire_id,
                'household_name' => $this->householdName((string) $p->household_id), 'act' => (string) $p->act,
                'details' => $this->details((array) json_decode((string) $p->payload, true), true),
                'proposed_by_name' => $this->nameOf((string) $p->proposed_by)]
            : ['type' => 'result', 'proposal_id' => (string) $p->id, 'link_wire_id' => (string) $member->link_wire_id,
                'status' => (string) $p->status, 'note' => (string) ($p->note ?? '')];
        $answer = $this->tell((string) $member->peer_server_id, $payload);
        if ($answer === null) {
            DB::table('household_proposal_deliveries')->where('id', $id)->update(['held' => null, 'updated_at' => now()]);

            return false;
        }
        [$status, $state] = $answer;
        // "not_found" or "no_link": the other node holds no such link or copy. Nothing more is owed.
        if (($status >= 200 && $status < 300) || in_array($state, ['not_found', 'no_link'], true)) {
            $told = $d->owed === 'proposal' ? ['proposal_told_at' => now()] : ['result_told_at' => now()];
            // A proposal that closed while it was on the way is owed its result next.
            $next = $d->owed === 'proposal' && $p->status !== 'open' && $status < 300 ? 'result' : null;
            DB::table('household_proposal_deliveries')->where('id', $id)->where('owed', $d->owed)
                ->update($told + ['owed' => $next, 'held' => null, 'updated_at' => now()]);
            if ($next !== null) {
                $this->deliverRow($id);
            }

            return true;
        }
        DB::table('household_proposal_deliveries')->where('id', $id)->update(['held' => null, 'updated_at' => now()]);

        return false;
    }

    /** Why a message to this member may not leave this node now, or null when it may. */
    private function heldBecause(object $member): ?string
    {
        if ($member->status !== 'active') {
            return 'not_member';
        }
        if (! $this->links->allows((string) $member->link_id, 'members')) {
            return 'no_link';
        }
        $grantee = ConsentLedger::party('person', null, (string) $member->peer_server_id);
        $grantor = ConsentLedger::party('household', (string) $member->household_id, null);
        if (! $this->ledger->allowed($grantee, 'members', 'read', $grantor)) {
            return 'no_grant';
        }

        return null;
    }

    // ── On the member's node: the copy, the answer, the result ──────────────────────────────

    /** The household's node sends a proposal for a member of this node. */
    private function receiveProposal(FederationPeer $peer, string $server, array $body): array
    {
        $link = $this->ownLink($server, (string) $body['link_wire_id']);
        if ($link === null) {
            return [404, ['state' => 'no_link']];
        }
        $act = (string) ($body['act'] ?? '');
        if (! in_array($act, HouseholdKit::ACTS, true)) {
            return [422, ['state' => 'invalid']];
        }
        $wire = (string) $body['proposal_id'];
        $existing = DB::table('household_remote_votes')->where('peer_server_id', $server)->where('proposal_wire_id', $wire)->where('link_wire_id', $link->wire_id)->first();
        if ($existing !== null) {
            // The same proposal again. It makes no second row and never reopens a closed copy.
            return [200, ['state' => (string) $existing->status]];
        }
        $details = $this->details(is_array($body['details'] ?? null) ? $body['details'] : []);
        try {
            DB::table('household_remote_votes')->insert([
                'id' => (string) Str::uuid(), 'proposal_wire_id' => $wire, 'peer_server_id' => $server,
                'peer_name' => mb_substr((string) ($peer->name ?: $peer->url ?: $server), 0, 160),
                'link_id' => (string) $link->id, 'link_wire_id' => (string) $link->wire_id, 'user_id' => (string) $link->requester_user_id,
                'household_label' => $this->text($body['household_name'] ?? '', 160) ?: mb_substr((string) $link->target_label, 0, 160),
                'act' => $act, 'details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'proposed_by_name' => $this->text($body['proposed_by_name'] ?? '', 160) ?: null,
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if (! DB::table('household_remote_votes')->where('peer_server_id', $server)->where('proposal_wire_id', $wire)->exists()) {
                throw $e;
            }
        }

        return [200, ['state' => 'open']];
    }

    /** The household's node sends the result of a proposal. A closed copy never reopens. */
    private function receiveResult(string $server, array $body): array
    {
        $status = (string) ($body['status'] ?? '');
        if (! in_array($status, ['done', 'refused', 'failed'], true)) {
            return [422, ['state' => 'invalid']];
        }
        $row = DB::table('household_remote_votes')->where('peer_server_id', $server)->where('proposal_wire_id', (string) $body['proposal_id'])
            ->where('link_wire_id', (string) $body['link_wire_id'])->first();
        if ($row === null) {
            return [404, ['state' => 'not_found']];
        }
        DB::table('household_remote_votes')->where('id', $row->id)->where('status', 'open')->update([
            'status' => $status, 'result_note' => $this->text($body['note'] ?? '', 255) ?: null, 'owed' => null, 'updated_at' => now(),
        ]);

        return [200, ['state' => (string) DB::table('household_remote_votes')->where('id', $row->id)->value('status')]];
    }

    /**
     * The member answers a proposal of a household on another node. The answer is kept here and
     * sent signed to that node. One answer per proposal.
     */
    public function answer(User $by, string $voteId, bool $agree): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for this yet.');
        }
        $row = Str::isUuid($voteId) ? DB::table('household_remote_votes')->where('id', $voteId)->where('user_id', (string) $by->id)->first() : null;
        if ($row === null) {
            return __('This proposal is not yours to answer.');
        }
        if ($row->status !== 'open') {
            return __('That proposal is not open.');
        }
        if ($row->answer !== null) {
            return __('You already answered this proposal.');
        }
        $link = DB::table('peer_links')->where('id', $row->link_id)->where('status', 'active')->first();
        if ($link === null) {
            return __('Your link to this household has ended.');
        }
        $changed = DB::table('household_remote_votes')->where('id', $row->id)->whereNull('answer')->where('status', 'open')
            ->update(['answer' => $agree ? 'agree' : 'refuse', 'answered_at' => now(), 'owed' => 'answer', 'updated_at' => now()]);
        if ($changed !== 1) {
            return __('You already answered this proposal.');
        }
        // When the other node cannot be reached, the answer stays saved and owed. The page shows that it waits to be sent.
        $this->deliverAnswer((string) $row->id);

        return null;
    }

    /** Sends a member's saved answer to the household's node. True when that node took it. */
    private function deliverAnswer(string $id): bool
    {
        $row = DB::table('household_remote_votes')->where('id', $id)->first();
        if ($row === null || $row->owed !== 'answer' || $row->answer === null) {
            return false;
        }
        $answer = $this->tell((string) $row->peer_server_id, ['type' => 'answer', 'proposal_id' => (string) $row->proposal_wire_id,
            'link_wire_id' => (string) $row->link_wire_id, 'answer' => (string) $row->answer]);
        if ($answer === null) {
            DB::table('household_remote_votes')->where('id', $id)->update(['updated_at' => now()]);

            return false;
        }
        [$status, $state, $result, $counted] = $answer;
        if ($status >= 200 && $status < 300) {
            $update = ['owed' => null, 'updated_at' => now()];
            if (in_array($state, ['done', 'refused', 'failed'], true)) {
                $update['status'] = $state;
            }
            DB::table('household_remote_votes')->where('id', $id)->update($update);

            return true;
        }
        if ($state === 'closed') {
            // The proposal closed before this answer arrived. The other node refused the answer. Its result stands.
            // When the other node says this same answer was already counted, the first send arrived and only its reply was lost.
            DB::table('household_remote_votes')->where('id', $id)->update(['owed' => null,
                'status' => in_array($result, ['done', 'refused', 'failed'], true) ? $result : 'failed',
                'result_note' => $counted ? null : __('The proposal was already closed when your answer arrived. Your answer was not counted.'), 'updated_at' => now()]);

            return $counted;
        }
        if (in_array($state, ['not_found', 'no_link', 'not_adult', 'already_answered', 'invalid'], true)) {
            DB::table('household_remote_votes')->where('id', $id)->update(['owed' => null, 'status' => 'failed',
                'result_note' => __('The other box did not take your answer.'), 'updated_at' => now()]);

            return false;
        }
        DB::table('household_remote_votes')->where('id', $id)->update(['updated_at' => now()]);

        return false;
    }

    /** Sends every message this node still owes. `household:across-resend` calls this. Returns how many were delivered. */
    public function resend(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $sent = 0;
        foreach (DB::table('household_proposal_deliveries')->whereNotNull('owed')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliverRow((string) $id) ? 1 : 0;
        }
        foreach (DB::table('household_remote_votes')->whereNotNull('owed')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $sent += $this->deliverAnswer((string) $id) ? 1 : 0;
        }

        return $sent;
    }

    // ── What the household page shows ───────────────────────────────────────────────────────

    /** The proposals from other nodes that wait for this person, and the remote members of their households. */
    public function view(User $me): array
    {
        if (! $this->ready()) {
            return ['ready' => false, 'votes' => [], 'households' => []];
        }
        $uid = (string) $me->id;
        $votes = DB::table('household_remote_votes')->where('user_id', $uid)->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($v) => [
                'id' => (string) $v->id, 'household' => (string) $v->household_label, 'node' => (string) ($v->peer_name ?? ''),
                'act' => (string) $v->act, 'details' => (array) json_decode((string) $v->details, true), 'by' => (string) ($v->proposed_by_name ?? ''),
                'status' => (string) $v->status, 'answer' => $v->answer, 'waiting_to_send' => $v->owed !== null, 'note' => $v->result_note,
                'may_answer' => $v->status === 'open' && $v->answer === null,
            ])->all();

        $households = [];
        $ids = DB::table('household_members')->where('user_id', $uid)->where('status', 'active')->limit(self::LIST_LIMIT)->pluck('household_id')->map(fn ($v) => (string) $v)->all();
        foreach ($ids as $hid) {
            $members = DB::table('household_remote_members as m')->leftJoin('peer_links as l', 'l.id', '=', 'm.link_id')
                ->where('m.household_id', $hid)->where('m.status', 'active')->orderBy('m.created_at')->limit(self::LIST_LIMIT)
                ->get(['m.id', 'm.name', 'm.role', 'm.peer_name', 'l.status as link_status']);
            $mayAdmit = app(JoinApproval::class)->householdMayDecide($uid, $hid);
            $taken = DB::table('household_remote_members')->where('household_id', $hid)->where('status', 'active')->limit(self::LIST_LIMIT)->pluck('link_wire_id')->all();
            $candidates = $mayAdmit
                ? DB::table('peer_links')->where('kind', 'household')->where('direction', 'incoming')->where('target_id', $hid)->where('status', 'active')
                    ->whereNotIn('wire_id', $taken)->orderBy('created_at')->limit(self::LIST_LIMIT)->get(['id', 'requester_name', 'peer_name', 'scopes'])
                    ->filter(fn ($l) => in_array('members', (array) (is_string($l->scopes) ? json_decode($l->scopes, true) : $l->scopes), true))
                    ->map(fn ($l) => ['link_id' => (string) $l->id, 'name' => (string) $l->requester_name, 'node' => (string) ($l->peer_name ?? '')])->values()->all()
                : [];
            $proposals = [];
            $open = DB::table('household_proposals')->where('household_id', $hid)->where('status', 'open')->orderBy('created_at')->limit(self::LIST_LIMIT)->pluck('id')->all();
            $adults = $this->remoteAdults($hid);
            foreach ($open as $pid) {
                $answers = DB::table('household_proposal_answers')->where('proposal_id', $pid)->limit(self::LIST_LIMIT)->pluck('answer', 'remote_member_id')->all();
                $deliveries = DB::table('household_proposal_deliveries')->where('proposal_id', $pid)->limit(self::LIST_LIMIT)->get()->keyBy('remote_member_id');
                $proposals[] = ['id' => (string) $pid, 'remote' => array_map(fn ($m) => [
                    'name' => (string) $m->name, 'node' => (string) ($m->peer_name ?? ''),
                    'answer' => $answers[(string) $m->id] ?? null,
                    'told' => isset($deliveries[(string) $m->id]) && $deliveries[(string) $m->id]->proposal_told_at !== null,
                    'held' => isset($deliveries[(string) $m->id]) ? $deliveries[(string) $m->id]->held : null,
                ], $adults)];
            }
            $households[] = [
                'id' => $hid, 'may_admit' => $mayAdmit, 'candidates' => $candidates, 'proposals' => $proposals,
                'members' => $members->map(fn ($m) => ['id' => (string) $m->id, 'name' => (string) $m->name, 'role' => (string) $m->role,
                    'node' => (string) ($m->peer_name ?? ''), 'linked' => $m->link_status === 'active'])->all(),
            ];
        }

        return ['ready' => true, 'votes' => $votes, 'households' => $households];
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** On the member's node: the active household link to that node, held by a person of this node. */
    private function ownLink(string $server, string $wire): ?object
    {
        return DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'outgoing')->where('kind', 'household')
            ->where('peer_server_id', $server)->where('status', 'active')->whereNotNull('requester_user_id')->first();
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status, the "state" and the
     * "result" of the answer and whether it says "counted", or null when the node was not reached.
     * Nothing is sent while links to other nodes are switched off on this node.
     *
     * @return array{0: int, 1: string, 2: string, 3: bool}|null
     */
    private function tell(string $serverId, array $payload): ?array
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')
                || ! (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled')) {
                return null;
            }
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->url) === '') {
                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, $payload);
            $state = $response->json('state');
            $result = $response->json('result');

            return [$response->status(), is_string($state) ? $state : '', is_string($result) ? $result : '', $response->json('counted') === true];
        } catch (\Throwable) {
            // The local step already stands. The message stays owed and is sent again later.
            return null;
        }
    }

    /**
     * Keeps only the display fields, each a short string or a true or false. With $local true the
     * fields come from a proposal of this node, and a local member it names is shown by name.
     */
    private function details(array $d, bool $local = false): array
    {
        $out = [];
        foreach (self::DETAIL_FIELDS as $field) {
            if (! array_key_exists($field, $d)) {
                continue;
            }
            if (is_bool($d[$field])) {
                $out[$field] = $d[$field];
            } elseif (is_scalar($d[$field])) {
                $out[$field] = mb_substr((string) $d[$field], 0, 160);
            }
        }
        // A member of this node named in the proposal is shown by name. Their local id does not leave the node.
        if ($local && isset($d['user_id']) && is_string($d['user_id']) && Str::isUuid($d['user_id']) && ! isset($out['person'])) {
            $out['person'] = $this->nameOf($d['user_id']);
        }

        return $out;
    }

    private function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    private function householdName(string $householdId): string
    {
        return mb_substr((string) DB::table('households')->where('id', $householdId)->value('name'), 0, 160);
    }

    /** The display name of one person, read by primary key. */
    private function nameOf(string $userId): string
    {
        if (! Str::isUuid($userId)) {
            return '';
        }
        $u = DB::table('users')->where('id', $userId)->first(['name', 'display_name']);

        return $u !== null ? mb_substr((string) ($u->display_name ?: $u->name), 0, 160) : '';
    }
}
