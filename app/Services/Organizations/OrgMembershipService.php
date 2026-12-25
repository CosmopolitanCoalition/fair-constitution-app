<?php

namespace App\Services\Organizations;

use App\Domain\Engine\ConstitutionalViolation;
use App\Jobs\Organizations\RecomputeWorkerHeadcountJob;
use App\Models\Organization;
use App\Models\OrgContract;
use App\Models\OrgMembership;
use App\Models\OrgWorker;
use App\Models\User;
use App\Services\RoleService;
use App\Support\ReaderLanguage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D-O3 (PHASE_D_DESIGN_organizations §D) — memberships (R-24, WF-ORG-03)
 * and workers (R-25, F-IND-014 — THE headcount feed).
 *
 * Worker activation = org countersign of the backing labor_recurring
 * contract; every org_workers status flip dispatches
 * RecomputeWorkerHeadcountJob AFTER COMMIT (queued, never synchronous —
 * a 2,000-signup import must not run 2,000 board reconciliations in the
 * request path; the job is debounced via ShouldBeUnique).
 */
class OrgMembershipService
{
    public function __construct(
        private readonly RoleService $roles,
        private readonly CoDeterminationService $coDetermination,
    ) {
    }

    // =========================================================================
    // Memberships (F-IND-013 → F-ORG-001 accept/decline)
    // =========================================================================

    /** F-IND-013 — apply for the org's ownership class. W-1104: a person may name the level they want to join at. */
    public function apply(User $actor, Organization $org, ?string $kind, ?string $levelId = null): OrgMembership
    {
        if ($org->status !== Organization::STATUS_ACTIVE) {
            throw new ConstitutionalViolation(
                __('Organization [:id] is not active (status: :status).', ['id' => $org->id, 'status' => $org->status]),
                'CGA Forms Catalog (F-IND-013)'
            );
        }

        $expected = $org->membershipKind();

        if ($expected === null) {
            throw new ConstitutionalViolation(
                __('This organization carries no ownership structure. It accepts no membership class.'),
                'CGA Forms Catalog (F-IND-013)'
            );
        }

        $kind ??= $expected;

        if ($kind !== $expected) {
            throw new ConstitutionalViolation(
                __('Membership class [:kind] does not match the organization\'s structure (:structure accepts [:expected]).', ['kind' => $kind, 'structure' => $org->structure, 'expected' => $expected]),
                'CGA Forms Catalog (F-IND-013)'
            );
        }

        $open = OrgMembership::query()
            ->where('organization_id', $org->id)
            ->where('user_id', (string) $actor->getKey())
            ->where('kind', $kind)
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])
            ->exists();

        if ($open) {
            throw new ConstitutionalViolation(
                __('An open membership (applied or active) already exists for this class.'),
                'CGA Forms Catalog (F-IND-013)'
            );
        }

        $levels = $levelId !== null ? app(OrgMemberLevels::class) : null;
        if ($levels !== null && ($kind !== OrgMembership::KIND_MEMBER || $levels->levelName((string) $org->id, $levelId) === null)) {
            throw new ConstitutionalViolation(__('That level was not found.'), 'CGA Forms Catalog (F-IND-013)');
        }
        if ($levels !== null && $levels->isLocked($levelId)) {
            throw new ConstitutionalViolation(__('That level is locked. It takes no new member.'), 'CGA Forms Catalog (F-IND-013)');
        }

        $membership = OrgMembership::create([
            'organization_id' => (string) $org->id,
            'user_id'         => (string) $actor->getKey(),
            'kind'            => $kind,
            'status'          => OrgMembership::STATUS_APPLIED,
            'applied_at'      => now(),
        ]);
        if ($levelId !== null) {
            $membership->forceFill(['level_id' => strtolower($levelId)])->save();
        }

        return $membership;
    }

    /** F-ORG-001 'accept_member' — grants R-24 on ACCEPTANCE. */
    public function accept(OrgMembership $membership, User $agent): OrgMembership
    {
        if ($membership->status !== OrgMembership::STATUS_APPLIED) {
            throw new ConstitutionalViolation(
                __('Membership [:id] is not pending (status: :status).', ['id' => $membership->id, 'status' => $membership->status]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        $membership->forceFill([
            'status'              => OrgMembership::STATUS_ACTIVE,
            'accepted_at'         => now(),
            'accepted_by_user_id' => (string) $agent->getKey(),
        ])->save();

        $this->roles->flushUser((string) $membership->user_id); // R-24
        // W-1100: the report of members over time counts the join in its month.
        app(OrgMemberReport::class)->joined((string) $membership->organization_id, $membership->level_id !== null ? (string) $membership->level_id : null);
        app(OrgReferrals::class)->joined((string) $membership->id); // W-1105
        \App\Services\Organizations\Discord\DiscordRoleSignal::changed((string) $membership->organization_id, (string) $membership->user_id); // W-1106

        return $membership;
    }

    /** F-ORG-001 'decline_member'. */
    public function decline(OrgMembership $membership): OrgMembership
    {
        if ($membership->status !== OrgMembership::STATUS_APPLIED) {
            throw new ConstitutionalViolation(
                __('Membership [:id] is not pending (status: :status).', ['id' => $membership->id, 'status' => $membership->status]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        $membership->forceFill(['status' => OrgMembership::STATUS_DECLINED])->save();

        return $membership;
    }

    /** End an active membership (resignation / removal per bylaws). */
    public function end(OrgMembership $membership, string $reason): OrgMembership
    {
        if ($membership->status !== OrgMembership::STATUS_ACTIVE) {
            throw new ConstitutionalViolation(
                __('Membership [:id] is not active.', ['id' => $membership->id]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        // The database holds a closed list of reasons. A free text here fails on a real box.
        if (! in_array($reason, OrgMembership::END_REASONS, true)) {
            throw new \InvalidArgumentException(__('A membership ends for one of: :end_reasons.', ['end_reasons' => ReaderLanguage::list(OrgMembership::END_REASONS)]));
        }

        $membership->forceFill([
            'status'     => OrgMembership::STATUS_ENDED,
            'ended_at'   => now(),
            'end_reason' => $reason,
        ])->save();

        $this->roles->flushUser((string) $membership->user_id);
        // W-1100: the report counts the leaving in its month. W-1095: a seat the member sat on is free again.
        app(OrgMemberReport::class)->left((string) $membership->organization_id, $membership->level_id !== null ? (string) $membership->level_id : null);
        app(OrgSeatGroups::class)->membershipEnded((string) $membership->id);
        \App\Services\Organizations\Discord\DiscordRoleSignal::changed((string) $membership->organization_id, (string) $membership->user_id); // W-1106: the Discord role of the level is taken
        \App\Services\Payments\DuesSignal::changed((string) $membership->id); // W-1104: the repeat payment of the dues ends

        return $membership;
    }

    // =========================================================================
    // Workers (F-IND-014 → F-ORG-001 countersign_contract)
    // =========================================================================

    /**
     * F-IND-014 — worker registration: a draft labor_recurring contract
     * (counterparty-signed by the worker at filing) + an org_workers row
     * 'applied'. Activation on org countersign.
     *
     * @return array{worker: OrgWorker, contract: OrgContract}
     */
    public function registerWorker(User $actor, string $employerType, string $employerId, ?string $contractTerms): array
    {
        $organizationId = $this->resolveEmployerOrg($employerType, $employerId);

        $open = OrgWorker::query()
            ->forEmployer($employerType, $employerId)
            ->where('user_id', (string) $actor->getKey())
            ->whereIn('status', [OrgWorker::STATUS_APPLIED, OrgWorker::STATUS_ACTIVE])
            ->exists();

        if ($open) {
            throw new ConstitutionalViolation(
                __('An open worker registration (applied or active) already exists with this employer.'),
                'CGA Forms Catalog (F-IND-014)'
            );
        }

        $contract = OrgContract::create([
            'organization_id'           => $organizationId,
            'counterparty_type'         => OrgContract::COUNTERPARTY_USERS,
            'counterparty_id'           => (string) $actor->getKey(),
            'kind'                      => OrgContract::KIND_LABOR_RECURRING,
            'terms'                     => $contractTerms ?? __('Recurring labor (F-IND-014 standard signup).'),
            'signed_by_counterparty_at' => now(), // the worker signs at filing
            'status'                    => OrgContract::STATUS_OFFERED,
        ]);

        $worker = OrgWorker::create([
            'employer_type' => $employerType,
            'employer_id'   => $employerId,
            'user_id'       => (string) $actor->getKey(),
            'contract_id'   => (string) $contract->id,
            'status'        => OrgWorker::STATUS_APPLIED,
        ]);

        // CLK-13/14 watchers arm lazily on the first worker write.
        $this->coDetermination->armWatchers(
            $employerType,
            $employerId,
            $this->employerJurisdiction($employerType, $employerId)
        );

        return ['worker' => $worker, 'contract' => $contract];
    }

    /**
     * F-ORG-001 'countersign_contract' — the org's signature completes
     * the co-sign gate; linked worker rows activate (R-25 + headcount).
     *
     * @return array{contract: OrgContract, activated: int}
     */
    public function countersignContract(OrgContract $contract, User $agent): array
    {
        if (! in_array($contract->status, [OrgContract::STATUS_DRAFT, OrgContract::STATUS_OFFERED], true)) {
            throw new ConstitutionalViolation(
                __('Contract [:id] is not open for countersigning (status: :status).', ['id' => $contract->id, 'status' => $contract->status]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        $contract->forceFill([
            'signed_by_org_user_id' => (string) $agent->getKey(),
            'signed_by_org_at'      => now(),
        ]);

        // CO-SIGN GATE (engine rule; the DB CHECK is the belt): activation
        // requires BOTH signatures.
        if ($contract->signed_by_counterparty_at === null) {
            $contract->save();

            return ['contract' => $contract, 'activated' => 0];
        }

        $contract->forceFill([
            'status'       => OrgContract::STATUS_ACTIVE,
            'effective_at' => now(),
        ])->save();

        $activated = 0;

        foreach (OrgWorker::query()->where('contract_id', $contract->id)->where('status', OrgWorker::STATUS_APPLIED)->get() as $worker) {
            $worker->forceFill([
                'status'     => OrgWorker::STATUS_ACTIVE,
                'started_at' => now(),
            ])->save();

            $this->roles->flushUser((string) $worker->user_id); // R-25
            $this->dispatchHeadcount($worker);
            $activated++;
        }

        return ['contract' => $contract, 'activated' => $activated];
    }

    /** F-ORG-001 'void_contract' — voiding ends backed worker rows. */
    public function voidContract(OrgContract $contract): array
    {
        if (in_array($contract->status, [OrgContract::STATUS_ENDED, OrgContract::STATUS_VOIDED], true)) {
            throw new ConstitutionalViolation(
                __('Contract [:id] is already closed.', ['id' => $contract->id]),
                'CGA Forms Catalog (F-ORG-001)'
            );
        }

        $contract->forceFill(['status' => OrgContract::STATUS_VOIDED, 'ended_at' => now()])->save();

        $ended = 0;

        foreach (OrgWorker::query()->where('contract_id', $contract->id)->whereIn('status', [OrgWorker::STATUS_APPLIED, OrgWorker::STATUS_ACTIVE])->get() as $worker) {
            $worker->forceFill(['status' => OrgWorker::STATUS_ENDED, 'ended_at' => now()])->save();
            $this->roles->flushUser((string) $worker->user_id);
            $this->dispatchHeadcount($worker);
            $ended++;
        }

        return ['contract' => $contract, 'workers_ended' => $ended];
    }

    /** End a single worker row (resignation). */
    public function endWorker(OrgWorker $worker): OrgWorker
    {
        if ($worker->status === OrgWorker::STATUS_ENDED) {
            throw new ConstitutionalViolation(__('Worker registration is already ended.'), 'CGA Forms Catalog (F-IND-014)');
        }

        $worker->forceFill(['status' => OrgWorker::STATUS_ENDED, 'ended_at' => now()])->save();

        $this->roles->flushUser((string) $worker->user_id);
        $this->dispatchHeadcount($worker);

        return $worker;
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /** Queued, never synchronous — after-commit, debounced (ShouldBeUnique). */
    private function dispatchHeadcount(OrgWorker $worker): void
    {
        RecomputeWorkerHeadcountJob::dispatch((string) $worker->employer_type, (string) $worker->employer_id)
            ->afterCommit();
    }

    /**
     * Resolve the contract-bearing organization for a polymorphic
     * employer: orgs are themselves; departments contract through their
     * overseeing structure (Phase D exec scope) — until departments
     * exist, department employers are rejected.
     */
    private function resolveEmployerOrg(string $employerType, string $employerId): string
    {
        if ($employerType === OrgWorker::EMPLOYER_ORGANIZATIONS) {
            $org = Organization::query()->find($employerId);

            if ($org === null || $org->status !== Organization::STATUS_ACTIVE) {
                throw new ConstitutionalViolation(
                    __('Worker registration names an unknown or inactive organization.'),
                    'CGA Forms Catalog (F-IND-014)'
                );
            }

            return (string) $org->id;
        }

        if ($employerType === OrgWorker::EMPLOYER_DEPARTMENTS) {
            if (! Schema::hasTable('departments') || DB::table('departments')->where('id', $employerId)->whereNull('deleted_at')->doesntExist()) {
                throw new ConstitutionalViolation(
                    __('Worker registration names an unknown department.'),
                    'CGA Forms Catalog (F-IND-014)'
                );
            }

            // Departments hire through the same registry (binding
            // contract); their labor contract rides without an org row.
            throw new ConstitutionalViolation(
                __('Department worker contracts land with the executive scope. File against the department once its contracting surface ships.'),
                'CGA Forms Catalog (F-IND-014) · as implemented'
            );
        }

        throw new ConstitutionalViolation(
            __('Unknown employer type [:employerType].', ['employerType' => $employerType]),
            'CGA Forms Catalog (F-IND-014)'
        );
    }

    private function employerJurisdiction(string $employerType, string $employerId): ?string
    {
        if (! Schema::hasTable($employerType)) {
            return null;
        }

        $row = DB::table($employerType)->where('id', $employerId)->first(['jurisdiction_id']);

        return $row?->jurisdiction_id !== null ? (string) $row->jurisdiction_id : null;
    }
}
