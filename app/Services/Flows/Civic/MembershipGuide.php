<?php

namespace App\Services\Flows\Civic;

use App\Models\Organization;
use App\Models\OrgMembership;
use App\Models\OrgWorker;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane GF12: the services of the flow `join-organization` (resources/flows/join-organization.json).
 * A person joins an organization by one of the two doors of the organization page: membership of
 * its ownership class (F-IND-013), or work for it (F-IND-014, the worker registration that the work
 * board's accepted offer files too). The organization's agent, or a delegate holding the task,
 * accepts (F-ORG-001 accept_member, countersign_contract). Only then does the person hold the role.
 *
 *   join.orgs    (read) the organization of the run: its subject, else the active organizations of
 *                the person's home places (at most 20). Each with its kind, whether it takes members
 *                and what the person holds there now.
 *   join.apply   files F-IND-013 (door "member") or F-IND-014 (door "worker") as the person.
 *   join.decide  a sample agent's move in practice: F-ORG-001 accept_member or countersign_contract
 *                on the newest application to the agent's sample organization.
 *   join.status  (read) where the person stands with the organization now, and who decides.
 */
final class MembershipGuide
{
    public const KEYS = [
        'jo_none', 'jo_no_place', 'gate_practice', 'jo_org', 'jo_org_takes', 'jo_org_no_members', 'jo_org_member', 'jo_org_worker',
        'jo_org_applied', 'jo_status_member_applied', 'jo_status_member_active', 'jo_status_worker_applied', 'jo_status_worker_active',
        'jo_status_nothing', 'jo_status_decides', 'jo_status_page', 'jo_kind_member', 'jo_kind_shareholder', 'jo_kind_partner',
        'jo_type_business', 'jo_type_nonprofit', 'jo_type_political_party', 'jo_type_informal', 'jo_type_common_good_corp', 'jo_type_other',
    ];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'join.orgs' => $this->orgs($holder, $payload),
            'join.apply' => $this->apply($holder, $payload),
            'join.decide' => $this->decide($holder),
            'join.status' => $this->status($holder, $payload),
        };
    }

    private function orgs(FlowHolder $holder, array $payload): array
    {
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        $subject = (array) ($payload['subject'] ?? []);
        $q = DB::table('organizations')->where('status', Organization::STATUS_ACTIVE)->whereNull('deleted_at');
        $id = $subject['id'] ?? null;
        if (is_string($id) && Str::isUuid($id) && (! isset($subject['kind']) || $subject['kind'] === 'organization')) {
            $q->where('id', $id);
        } elseif (isset($subject['kind']) || $uid === null) {
            return $this->none('none', 'jo_none');
        } else {
            $places = DB::table('residency_confirmations')->where('user_id', $uid)->where('is_active', true)->pluck('jurisdiction_id')->all();
            if ($places === []) {
                return $this->none('not_resident', 'jo_no_place');
            }
            $q->whereIn('jurisdiction_id', $places)->where('type', '!=', Organization::TYPE_HOUSEHOLD);
        }
        $rows = $q->orderBy('name')->orderBy('id')->limit(20)->get(['id', 'name', 'type', 'structure']);
        if ($rows->isEmpty()) {
            return $this->none('none', 'jo_none');
        }
        $items = [];
        foreach ($rows as $o) {
            $kind = Organization::STRUCTURE_MEMBERSHIP_KIND[(string) $o->structure] ?? null;
            $type = in_array($o->type, ['business', 'nonprofit', 'political_party', 'informal', 'common_good_corp'], true) ? 'jo_type_'.$o->type : 'jo_type_other';
            $mine = $uid !== null ? $this->mine($uid, (string) $o->id) : [];
            $items[] = ['id' => (string) $o->id, 'name' => (string) $o->name,
                'line' => self::line('jo_org', ['name' => (string) $o->name], ['type' => $type]),
                'lines' => array_values(array_filter([
                    $kind !== null ? self::line('jo_org_takes', [], ['kind' => 'jo_kind_'.$kind]) : self::line('jo_org_no_members'),
                    $mine['member'] ?? null, $mine['worker'] ?? null,
                ]))];
        }

        return ['status' => 'read', 'words' => '', 'who' => ['R-01'], 'found' => true, 'may_act' => $uid !== null, 'open' => true,
            'items' => $items, 'lines' => []];
    }

    /** @return array{member?: array, worker?: array} what the person holds with the organization now */
    private function mine(string $uid, string $org): array
    {
        $out = [];
        $m = DB::table('org_memberships')->where('organization_id', $org)->where('user_id', $uid)->whereNull('deleted_at')
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])->orderByDesc('applied_at')->value('status');
        if ($m !== null) {
            $out['member'] = self::line($m === OrgMembership::STATUS_ACTIVE ? 'jo_org_member' : 'jo_org_applied');
        }
        $w = DB::table('org_workers')->where('employer_type', OrgWorker::EMPLOYER_ORGANIZATIONS)->where('employer_id', $org)
            ->where('user_id', $uid)->whereNull('deleted_at')->whereIn('status', [OrgWorker::STATUS_APPLIED, OrgWorker::STATUS_ACTIVE])->value('status');
        if ($w !== null) {
            $out['worker'] = self::line($w === OrgWorker::STATUS_ACTIVE ? 'jo_org_worker' : 'jo_org_applied');
        }

        return $out;
    }

    private function none(string $why, string $key): array
    {
        return ['status' => 'read', 'words' => '', 'who' => ['R-01'], 'found' => false, 'may_act' => false, 'open' => false,
            'offer_practice' => true, 'why' => $why, 'items' => [], 'lines' => [self::line($key), self::line('gate_practice')]];
    }

    private function apply(FlowHolder $holder, array $payload): array
    {
        $org = $payload['organization_id'] ?? null;
        $org = is_string($org) && Str::isUuid($org) ? $org : null;

        return ($payload['door'] ?? null) === 'worker'
            ? CivicFiling::file('F-IND-014', $holder->user, ['employer_type' => OrgWorker::EMPLOYER_ORGANIZATIONS, 'employer_id' => $org])
            : CivicFiling::file('F-IND-013', $holder->user, ['organization_id' => $org]);
    }

    /** A sample agent accepts the newest application to the sample organization. Practice only. */
    private function decide(FlowHolder $holder): array
    {
        $org = Rehearsal::open() ? DB::table('organizations')->where('agent_user_id', (string) $holder->userId())
            ->where('slug', 'like', 'practice-%')->orderByDesc('created_at')->value('id') : null;
        if ($org === null) {
            return ['status' => 'refused', 'reason' => __('A guide decides an application only on a sample organization in practice.')];
        }
        $membership = DB::table('org_memberships')->where('organization_id', $org)->where('status', OrgMembership::STATUS_APPLIED)
            ->orderByDesc('applied_at')->value('id');
        if ($membership !== null) {
            return CivicFiling::file('F-ORG-001', $holder->user, ['organization_id' => (string) $org, 'action' => 'accept_member',
                'membership_id' => (string) $membership]);
        }
        $contract = DB::table('org_workers')->where('employer_type', OrgWorker::EMPLOYER_ORGANIZATIONS)->where('employer_id', $org)
            ->where('status', OrgWorker::STATUS_APPLIED)->orderByDesc('created_at')->value('contract_id');

        return CivicFiling::file('F-ORG-001', $holder->user, ['organization_id' => (string) $org, 'action' => 'countersign_contract',
            'contract_id' => $contract !== null ? (string) $contract : null]);
    }

    private function status(FlowHolder $holder, array $payload): array
    {
        $org = $payload['answers']['org']['id'] ?? null;
        $uid = $holder->isPerson() ? (string) $holder->userId() : null;
        if (! is_string($org) || ! Str::isUuid($org) || $uid === null) {
            return ['status' => 'read', 'lines' => [self::line('jo_status_nothing')]];
        }
        $lines = [];
        $m = DB::table('org_memberships')->where('organization_id', $org)->where('user_id', $uid)->whereNull('deleted_at')
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])->orderByDesc('applied_at')->value('status');
        if ($m !== null) {
            $lines[] = self::line($m === OrgMembership::STATUS_ACTIVE ? 'jo_status_member_active' : 'jo_status_member_applied');
        }
        $w = DB::table('org_workers')->where('employer_type', OrgWorker::EMPLOYER_ORGANIZATIONS)->where('employer_id', $org)
            ->where('user_id', $uid)->whereNull('deleted_at')->whereIn('status', [OrgWorker::STATUS_APPLIED, OrgWorker::STATUS_ACTIVE])->value('status');
        if ($w !== null) {
            $lines[] = self::line($w === OrgWorker::STATUS_ACTIVE ? 'jo_status_worker_active' : 'jo_status_worker_applied');
        }
        if ($lines === []) {
            $lines[] = self::line('jo_status_nothing');
        }
        $lines[] = self::line('jo_status_decides');
        $lines[] = self::line('jo_status_page');

        return ['status' => 'read', 'lines' => $lines];
    }

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }
}
