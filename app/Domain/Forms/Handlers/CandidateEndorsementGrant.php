<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\Candidacy;
use App\Models\Endorsement;
use App\Models\EndorsementRequest as EndorsementRequestModel;
use App\Models\Organization;
use App\Models\User;
use App\Services\RoleService;

/**
 * F-ORG-002 — Candidate Endorsement Grant (R-23).
 *
 * The second half of the F-CAN-002 → F-ORG-002 handshake: the org's
 * agent (organizations.agent_user_id — the minimal Phase B R-23
 * substrate) grants or declines a pending request. A grant creates the
 * endorsements row FORCED PUBLIC (org endorsements are never anonymous —
 * my-record contract) and is the R-07 derivation source for the
 * candidate.
 *
 * Four actions dispatch on the 'action' payload key (the F-ORG-001
 * multi-action precedent), default 'grant'. Operator ruling 2026-12-19
 * (rubric org-endorses-unchecked, endorsement-withdraw-late): an organization
 * may endorse any candidate at any time and withdraw at any time. The status
 * of the candidacy and the election board check do not decide it.
 *  - 'grant' (default): decide a pending request ('decision' grant/decline);
 *    a 'grant' on an already-granted request re-activates the row (a
 *    re-endorse after an earlier withdrawal). Byte-for-byte for existing
 *    callers, who pass 'decision' and no 'action'.
 *  - 'endorse': the organization endorses a candidacy that did not ask
 *    ('organization_id' + 'candidacy_id'). The request row is made as
 *    granted, so withdraw and re-endorse address the same row.
 *  - 'withdraw': deactivate the org's own live row for the candidacy.
 *  - 're-endorse': toggle the same logical row back active.
 * The R-23 agent gate holds on every action.
 */
class CandidateEndorsementGrant implements FormHandler
{
    public function __construct(
        private readonly RoleService $roles,
    ) {
    }

    public function module(): string
    {
        return 'elections';
    }

    public function event(): string
    {
        return 'endorsement.decided';
    }

    public function requiredRoles(): array
    {
        return ['R-23'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        // Default 'grant' keeps the F-CAN-002 → F-ORG-002 handshake
        // byte-for-byte for existing callers (they pass 'decision', no
        // 'action'). The F-ORG-001 multi-action precedent: an 'action' key.
        $action = (string) ($payload['action'] ?? 'grant');

        return match ($action) {
            'grant'      => $this->grant($actor, $payload),
            'endorse'    => $this->endorse($actor, $payload),
            'withdraw'   => $this->withdraw($actor, $payload),
            're-endorse' => $this->reEndorse($actor, $payload),
            default      => throw new ConstitutionalViolation(
                __('Unknown F-ORG-002 action [:action].', ['action' => $action]),
                'CGA Forms Catalog (F-ORG-002)'
            ),
        };
    }

    /**
     * The pending-request decision. A 'grant' on an already-granted request
     * re-activates the org's row instead of refusing (a re-endorse after a
     * prior withdrawal).
     */
    private function grant(?User $actor, array $payload): array
    {
        $decision = $payload['decision'] ?? null;

        if (! in_array($decision, ['grant', 'decline'], true)) {
            throw new ConstitutionalViolation(
                __('F-ORG-002 requires decision \'grant\' or \'decline\'.'),
                'CGA Forms Catalog (F-ORG-002)'
            );
        }

        $request = $this->requireRequest($payload);

        // A 'grant' on an already-granted request re-activates the org's row
        // (a re-endorse after an earlier withdrawal) rather than refusing.
        if ($decision === 'grant' && $request->status === EndorsementRequestModel::STATUS_GRANTED) {
            return $this->reEndorse($actor, $payload);
        }

        if ($request->status !== EndorsementRequestModel::STATUS_PENDING) {
            throw new ConstitutionalViolation(
                __('Endorsement request [:request_id] is already decided (status: :status).', ['request_id' => $request->id, 'status' => $request->status]),
                'CGA Forms Catalog (F-ORG-002)'
            );
        }

        $organization = Organization::query()->findOrFail($request->organization_id);
        $this->assertAgent($actor, $organization);

        $candidacy = Candidacy::query()->findOrFail($request->candidacy_id);

        if ($decision === 'decline') {
            $request->forceFill([
                'status'     => EndorsementRequestModel::STATUS_DECLINED,
                'decided_at' => now(),
            ])->save();

            return [
                'request_id'      => (string) $request->id,
                'decision'        => 'declined',
                'candidacy_id'    => (string) $candidacy->id,
                'organization_id' => (string) $organization->id,
            ];
        }

        $endorsement = Endorsement::recordFor($candidacy, Endorsement::ENDORSER_ORGANIZATION, (string) $organization->id, [
            'statement'     => isset($payload['statement']) ? (string) $payload['statement'] : null,
            'endorsed_at'   => now(),
            'withdrawn_at'  => null,
            'is_active'     => true,
            'is_public'     => true, // org endorsements are forced public
        ]);

        $request->forceFill([
            'status'         => EndorsementRequestModel::STATUS_GRANTED,
            'decided_at'     => now(),
            'endorsement_id' => (string) $endorsement->id,
        ])->save();

        // R-07 derives from this row — flush the candidate's cache.
        $this->roles->flushUser((string) $candidacy->user_id);

        // AC-1 achievement wiring (engine-transaction-coupled). The org AGENT
        // who granted the endorsement earns ORG-005 (self); the CANDIDATE the
        // endorsement names earns CAN-004 (EARNER_SUBJECT — resolved from the
        // candidacy row, never the filer, the ACH-CAN-005 lesson).
        if ($actor !== null) {
            app(\App\Services\AchievementService::class)->awardSelf($actor, 'ACH-ORG-005');
        }
        $candidate = \App\Models\User::find((string) $candidacy->user_id);
        if ($candidate !== null) {
            app(\App\Services\AchievementService::class)->awardSubject($candidate, 'ACH-CAN-004');
        }

        return [
            'request_id'      => (string) $request->id,
            'decision'        => 'granted',
            'endorsement_id'  => (string) $endorsement->id,
            'candidacy_id'    => (string) $candidacy->id,
            'organization_id' => (string) $organization->id,
        ];
    }

    /**
     * Ruling 2026-12-19: the organization endorses a candidacy that did not
     * ask it. The request row of (candidacy, organization) is made or reused
     * and marked granted, so the later withdraw and re-endorse use it.
     */
    private function endorse(?User $actor, array $payload): array
    {
        $organization = Organization::query()->find($payload['organization_id'] ?? null);
        $candidacy = Candidacy::query()->find($payload['candidacy_id'] ?? null);

        if ($organization === null || $candidacy === null) {
            throw new ConstitutionalViolation(
                __('F-ORG-002 endorse needs a known organization and a known candidacy.'),
                'CGA Forms Catalog (F-ORG-002)'
            );
        }

        $this->assertAgent($actor, $organization);

        $request = EndorsementRequestModel::query()
            ->where('candidacy_id', (string) $candidacy->id)
            ->where('organization_id', (string) $organization->id)
            ->first();

        if ($request === null) {
            $request = EndorsementRequestModel::query()->create([
                'candidacy_id'    => (string) $candidacy->id,
                'organization_id' => (string) $organization->id,
                'status'          => EndorsementRequestModel::STATUS_PENDING,
                'requested_at'    => now(),
            ]);
        }

        $result = $this->reEndorse($actor, ['request_id' => (string) $request->id]);
        $result['action'] = 'endorse';

        return $result;
    }

    /**
     * Deactivate the organization's own live endorsement row for the
     * candidacy — withdrawn_at set, is_active false. The granted request row
     * is left in place, so a later re-endorse toggles the SAME logical row
     * back active. Refuses when the org holds no live row.
     */
    private function withdraw(?User $actor, array $payload): array
    {
        $request = $this->requireRequest($payload);
        $organization = Organization::query()->findOrFail($request->organization_id);
        $this->assertAgent($actor, $organization);

        $candidacy = Candidacy::query()->findOrFail($request->candidacy_id);

        $existing = Endorsement::query()->logicalType(Endorsement::ENDORSER_ORGANIZATION)
            ->where('endorsements.election_id', $candidacy->election_id)
            ->where('endorsements.candidate_id', $candidacy->id)
            ->where('endorsements.endorser_id', (string) $organization->id)
            ->where('endorsements.is_active', true)
            ->whereNull('endorsements.withdrawn_at')
            ->first();

        if ($existing === null) {
            throw new ConstitutionalViolation(
                __('This organization has no active endorsement of this candidacy to withdraw.'),
                'CGA Forms Catalog (F-ORG-002)'
            );
        }

        $endorsement = Endorsement::recordFor($candidacy, Endorsement::ENDORSER_ORGANIZATION, (string) $organization->id, [
            'withdrawn_at' => now(),
            'is_active'    => false,
        ]);

        // R-07 derives from this row — flush the candidate's cache so a
        // withdrawn org endorsement no longer confers the role.
        $this->roles->flushUser((string) $candidacy->user_id);

        return [
            'request_id'      => (string) $request->id,
            'action'          => 'withdraw',
            'endorsement_id'  => (string) $endorsement->id,
            'candidacy_id'    => (string) $candidacy->id,
            'organization_id' => (string) $organization->id,
            'withdrawn'       => true,
        ];
    }

    /**
     * Toggle the organization's endorsement row back active (withdrawn_at
     * null, is_active true) via the same logical row — forced public, as all
     * org endorsements are. The granted request is refreshed to point at the
     * live row.
     */
    private function reEndorse(?User $actor, array $payload): array
    {
        $request = $this->requireRequest($payload);
        $organization = Organization::query()->findOrFail($request->organization_id);
        $this->assertAgent($actor, $organization);

        $candidacy = Candidacy::query()->findOrFail($request->candidacy_id);

        $endorsement = Endorsement::recordFor($candidacy, Endorsement::ENDORSER_ORGANIZATION, (string) $organization->id, [
            'endorsed_at'  => now(),
            'withdrawn_at' => null,
            'is_active'    => true,
            'is_public'    => true, // org endorsements are forced public
        ]);

        $request->forceFill([
            'status'         => EndorsementRequestModel::STATUS_GRANTED,
            'decided_at'     => now(),
            'endorsement_id' => (string) $endorsement->id,
        ])->save();

        // R-07 derives from this row — flush the candidate's cache.
        $this->roles->flushUser((string) $candidacy->user_id);

        return [
            'request_id'      => (string) $request->id,
            'action'          => 're-endorse',
            'decision'        => 'granted',
            'endorsement_id'  => (string) $endorsement->id,
            'candidacy_id'    => (string) $candidacy->id,
            'organization_id' => (string) $organization->id,
        ];
    }

    private function requireRequest(array $payload): EndorsementRequestModel
    {
        $request = EndorsementRequestModel::query()->find($payload['request_id'] ?? null);

        if ($request === null) {
            throw new ConstitutionalViolation(
                __('F-ORG-002 targets an unknown endorsement request.'),
                'CGA Forms Catalog (F-ORG-002)'
            );
        }

        return $request;
    }

    /**
     * The R-23 role gate proves agency over SOME org; the action must come
     * from THIS org's agent. System filings (null actor) pass — engine rule.
     */
    private function assertAgent(?User $actor, Organization $organization): void
    {
        if ($actor !== null && (string) $organization->agent_user_id !== (string) $actor->getKey()) {
            throw new ConstitutionalViolation(
                __('Only the agent of the requested organization may decide its endorsements.'),
                'CGA Forms Catalog (R-23)'
            );
        }
    }
}
