<?php

namespace App\Services\Mesh\Probes;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\HouseholdAcross;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\StoredText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The household_approval step of the two-node check (W-0618, W-0620).
 *
 * It finds a household of the owner of this node that holds an adult member whose home is the
 * named node (HouseholdAcross::remoteAdults). It checks the three conditions that let a proposal
 * leave this node for that adult: the link allows members, a live grant in the consent ledger
 * lets that person read the household's members data, and links to other nodes are on.
 *
 * Then it sends the lightest message of the household wire to that node, signed by this node: the
 * result of a proposal that does not exist (a fresh random id), under the member's real link.
 * The other node looks the proposal up, finds nothing, and answers "not_found". That answer
 * shows the other node took the signed message on the household path and spoke for itself. No
 * proposal, answer, vote or result row exists on either node before or after: the other node
 * changes a row only when a copy with that id exists, and none can.
 *
 * The probe makes no row on this node, so it marks none. It never creates a household, a
 * member or a proposal.
 */
class HouseholdApprovalProbe implements TwoNodeProbe
{
    private const LIST_LIMIT = 50;

    public function probe(FederationPeer $peer, User $by): array
    {
        try {
            return $this->check($peer, $by);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => StoredText::of('The household step stopped with an error of the kind :error. No household row was changed.', ['error' => class_basename($e)])];
        }
    }

    private function check(FederationPeer $peer, User $by): array
    {
        $across = app(HouseholdAcross::class);
        if (! $across->ready() || ! Schema::hasTable('households') || ! Schema::hasTable('household_members')) {
            return $this->skipped(StoredText::of('This node has no tables for households across nodes yet, so there is nothing to check.'));
        }

        // Older rows keep the case of the id they came with, so the ids are compared in lower case.
        $serverId = strtolower((string) $peer->server_id);
        $member = null;
        $householdId = null;
        foreach ($this->householdsOf($by) as $hid) {
            foreach ($across->remoteAdults($hid) as $m) {
                if (strtolower((string) $m->peer_server_id) === $serverId) {
                    $member = $m;
                    $householdId = $hid;
                    break 2;
                }
            }
        }
        if ($member === null) {
            return $this->skipped(StoredText::of('No household of yours has an adult member whose home is that node, so there is no approval to check. Add a member from that node on the household page first.'));
        }

        if (! app(InstanceIdentityService::class)->isEnabled()) {
            return $this->fault(StoredText::of('Links to other nodes are switched off on this node, so no household proposal can leave it.'));
        }
        // HouseholdAcross sends a household message only to a node this node trusts.
        if (! $peer->isTrusted()) {
            return $this->fault(StoredText::of('This node does not trust that node, so no household proposal can leave for it.'));
        }
        if (! app(JoinLinks::class)->allows((string) $member->link_id, 'members')) {
            return $this->fault(StoredText::of('The household link of that member does not allow membership now, so a proposal would not be sent.'));
        }
        $grantee = ConsentLedger::party('person', null, (string) $member->peer_server_id);
        $grantor = ConsentLedger::party('household', $householdId, null);
        if (! app(ConsentLedger::class)->allowed($grantee, 'members', 'read', $grantor)) {
            return $this->fault(StoredText::of('No live grant lets that member read the member list of the household, so a proposal would wait on this node. Share the member list with that link on the Sharing page.'));
        }

        $url = trim((string) ($peer->url ?? ''));
        if ($url === '') {
            return $this->fault(StoredText::of('This node has no address for the other node.'));
        }

        // A result for a proposal id that exists nowhere. The other node finds no copy and changes nothing.
        $payload = ['type' => 'result', 'proposal_id' => (string) Str::uuid(), 'link_wire_id' => (string) $member->link_wire_id, 'status' => 'failed', 'note' => ''];
        try {
            $response = app(FederationClient::class)->post($url, HouseholdAcross::WIRE_PATH, $payload);
        } catch (\Throwable) {
            return $this->fault(StoredText::of('The other node did not answer the signed household message.'));
        }
        $status = $response->status();
        $state = $response->json('state');
        $state = is_string($state) ? $state : '';

        if ($status === 404 && $state === 'not_found') {
            $open = (int) DB::table('household_proposals')->where('household_id', $householdId)->where('status', 'open')->count();

            return $this->ok(StoredText::of($open === 1
                ? 'The other node took a signed household message for the adult member :clean and gave a valid answer. 1 proposal of the household is open here.'
                : 'The other node took a signed household message for the adult member :clean and gave a valid answer. :open proposals of the household are open here.', ['clean' => $this->clean((string) $member->name), 'open' => $open]));
        }
        if ($status >= 200 && $status < 300) {
            return $this->fault(StoredText::of('The other node said it holds a proposal that does not exist (its state: :value). Its household records do not match this node.', ['value' => ($this->clean($state) ?: StoredText::of('none'))]));
        }
        if ($state === 'not_ready') {
            return $this->fault(StoredText::of('The other node is not ready for households across nodes yet. It needs its database update.'));
        }
        if ($status === 401 || $status === 403) {
            return $this->fault(StoredText::of('The other node refused the signed household message (code :status). It may not trust the key of this node.', ['status' => $status]));
        }
        if ($status === 429) {
            return $this->fault(StoredText::of('The other node refused the household message because too many came at once. Run the check again in a minute.'));
        }

        return $this->fault($state === ''
            ? StoredText::of('The other node answered the household message with code :status instead of a valid answer.', ['status' => $status])
            : StoredText::of('The other node answered the household message with code :status and state :state instead of a valid answer.', ['status' => $status, 'state' => $this->clean($state)]));
    }

    /** @return list<string> the households where this person is an active member, oldest membership first */
    private function householdsOf(User $by): array
    {
        return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->where('m.user_id', (string) $by->id)->where('m.status', 'active')->whereNull('h.deleted_at')
            ->orderBy('m.created_at')->limit(self::LIST_LIMIT)->pluck('m.household_id')
            ->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    private function clean(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($text))), 0, 60);
    }

    private function ok(string $detail): array
    {
        return ['ok' => true, 'detail' => $detail];
    }

    private function fault(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail];
    }

    private function skipped(string $detail): array
    {
        return ['ok' => false, 'detail' => $detail, 'skipped' => true];
    }
}
