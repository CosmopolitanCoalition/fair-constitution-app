<?php

namespace App\Services\Judiciary;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CaseFiling;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\Executive;
use App\Models\ExecutiveOrder;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Opinion;
use App\Models\Organization;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AuditService;
use App\Services\Organizations\OrgRegistryService;
use App\Services\PublicRecordService;

/**
 * Two court paths that ride the existing case lifecycle (lane court-paths):
 *
 *   order_review     A resident challenges an issued executive order (W-0684). The filing
 *                    (F-IND-017) names the order. While the case is open the order shows
 *                    "under review" with the case link and stays in force, unless the panel
 *                    suspends it through a granted motion ruling (F-JDG-014). The panel's
 *                    verdict and its majority opinion (F-JDG-003) decide: a finding against
 *                    the order strikes it from that time, a finding for the order returns it
 *                    to issued. A dismissal (F-JDG-013) also returns it to issued.
 *
 *   org_dissolution  A resident asks the court to dissolve an organization (W-0685). Only
 *                    the panel's majority opinion orders it. The organization then closes
 *                    through the SAME closing steps as the voluntary path
 *                    (OrgRegistryService::dissolveByCourt).
 *
 * The finding is read from the panel's recorded verdict, so the opinion cannot say something
 * the panel did not decide: liable / for_petitioner is a finding for the person who filed
 * (against the order, or for dissolution); every other outcome is a finding against them.
 * Only a judge seated on the case's panel may file the deciding opinion or the interim ruling.
 */
class CourtPathService
{
    public const KINDS = [CourtCase::KIND_ORDER_REVIEW, CourtCase::KIND_ORG_DISSOLUTION];

    public const FINDING_AGAINST_ORDER = 'against_order';

    public const FINDING_FOR_ORDER = 'for_order';

    public const FINDING_DISSOLVE = 'dissolve';

    public const FINDING_NO_DISSOLUTION = 'no_dissolution';

    /** The party reference types that name the subject of a court-path case. */
    public const REF_ORDER = 'executive_orders';

    public const REF_ORGANIZATION = 'organizations';

    public function __construct(
        private readonly PublicRecordService $records,
        private readonly AuditService $audit,
        private readonly OrgRegistryService $registry,
        private readonly CaseService $cases,
    ) {}

    public static function isCourtPath(?string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /** A dissolved court takes no new case. The sentence is shown to the person who files. */
    public static function assertCourtTakesCases(Judiciary $judiciary): void
    {
        if ($judiciary->status === Judiciary::STATUS_DISSOLVED) {
            throw new ConstitutionalViolation(
                __('This court was dissolved. It takes no new cases.'),
                'Art. IV §1'
            );
        }
    }

    // =========================================================================
    // Filing (F-IND-017 / F-ADV-001 through OpensCases)
    // =========================================================================

    /**
     * Check the subject a court-path filing names and return the respondent party row. An
     * order review names an issued order of the place this court serves; a dissolution case
     * names an organization of that place that is not yet dissolved.
     *
     * @return list<array<string, mixed>>
     */
    public function subjectParties(string $kind, array $payload, string $formId): array
    {
        $judiciary = Judiciary::query()->find((string) ($payload['judiciary_id'] ?? ''));

        if ($judiciary === null) {
            throw new ConstitutionalViolation(__(':form names the court.', ['form' => $formId]), 'CGA Forms Catalog');
        }

        if ($kind === CourtCase::KIND_ORDER_REVIEW) {
            $order = ExecutiveOrder::query()->find((string) ($payload['executive_order_id'] ?? ''));

            if ($order === null) {
                throw new ConstitutionalViolation(__('Name the executive order you challenge.'), 'Art. IV §5');
            }

            if ($order->status === ExecutiveOrder::STATUS_UNDER_REVIEW) {
                throw new ConstitutionalViolation(__('This order already has an open court review.'), 'Art. IV §5');
            }

            if ($order->status !== ExecutiveOrder::STATUS_ISSUED) {
                throw new ConstitutionalViolation(__('Only an issued order can be challenged.'), 'Art. IV §5');
            }

            $place = Executive::query()->whereKey($order->executive_id)->value('jurisdiction_id');

            if ((string) $place !== (string) $judiciary->jurisdiction_id) {
                throw new ConstitutionalViolation(__('This court does not serve the place where the order was issued.'), 'Art. IV §4');
            }

            return [[
                'party_role' => CaseParty::ROLE_RESPONDENT,
                'party_type' => CaseParty::TYPE_GOVERNMENT_BODY,
                'party_ref_type' => self::REF_ORDER,
                'party_ref_id' => (string) $order->id,
            ]];
        }

        $org = Organization::query()->find((string) ($payload['organization_id'] ?? ''));

        if ($org === null) {
            throw new ConstitutionalViolation(__('Name the organization the court is asked to dissolve.'), 'WF-ORG-10');
        }

        if ($org->status === Organization::STATUS_DISSOLVED) {
            throw new ConstitutionalViolation(__('This organization is already dissolved.'), 'WF-ORG-10');
        }

        if ((string) $org->jurisdiction_id !== (string) $judiciary->jurisdiction_id) {
            throw new ConstitutionalViolation(__('This court does not serve the place where the organization is registered.'), 'Art. IV §4');
        }

        return [[
            'party_role' => CaseParty::ROLE_RESPONDENT,
            'party_type' => CaseParty::TYPE_ORGANIZATION,
            'party_ref_type' => self::REF_ORGANIZATION,
            'party_ref_id' => (string) $org->id,
        ]];
    }

    /** After the case opens: an order under challenge shows "under review" with the case link. */
    public function onCaseOpened(CourtCase $case): void
    {
        if ($case->kind !== CourtCase::KIND_ORDER_REVIEW) {
            return;
        }

        $order = $this->lockedOrder($case);

        if ($order === null || $order->status !== ExecutiveOrder::STATUS_ISSUED) {
            throw new ConstitutionalViolation(__('Only an issued order can be challenged.'), 'Art. IV §5');
        }

        $order->forceFill([
            'status' => ExecutiveOrder::STATUS_UNDER_REVIEW,
            'judicial_review_case_id' => (string) $case->id,
            'review_outcome' => null,
        ])->save();

        $this->seal('executive', 'order.under_review', $case, ['order_id' => (string) $order->id], 'F-IND-017');
    }

    /**
     * The subject a court-path case names: ['type' => 'executive_orders'|'organizations',
     * 'id' => uuid], or null for any other case.
     *
     * @return array{type: string, id: string}|null
     */
    public function subjectOf(CourtCase $case): ?array
    {
        if (! self::isCourtPath($case->kind)) {
            return null;
        }

        $party = CaseParty::query()
            ->where('case_id', (string) $case->id)
            ->where('party_role', CaseParty::ROLE_RESPONDENT)
            ->whereIn('party_ref_type', [self::REF_ORDER, self::REF_ORGANIZATION])
            ->whereNull('deleted_at')
            ->first(['party_ref_type', 'party_ref_id']);

        return $party === null ? null : ['type' => (string) $party->party_ref_type, 'id' => (string) $party->party_ref_id];
    }

    // =========================================================================
    // The deciding opinion (F-JDG-003)
    // =========================================================================

    /**
     * Apply the panel's finding when its majority opinion is filed on a court-path case.
     * Returns null for any other case. Throws, and so rolls back the opinion, when the
     * opinion is not the panel's majority opinion, the author is not on the panel, or the
     * panel has not recorded its verdict.
     *
     * @return array<string, mixed>|null
     */
    public function applyOpinion(CourtCase $case, JudicialSeat $seat, string $opinionKind, array $payload, ?User $actor): ?array
    {
        if (! self::isCourtPath($case->kind)) {
            return null;
        }

        // An appeal of a court-path case carries the original's kind and parties, but the
        // finding was applied by the original's opinion. The appeal opinion records the
        // appellate outcome through the existing appeal path and leaves the subject as it is.
        if ($case->isAppeal()) {
            return null;
        }

        if ($opinionKind !== Opinion::KIND_MAJORITY) {
            throw new ConstitutionalViolation(__('Only the panel\'s majority opinion decides this case.'), 'Art. IV §4');
        }

        $this->cases->assertActorOnPanel($case, $seat);

        $verdict = Verdict::query()->where('case_id', (string) $case->id)->first();

        if ($verdict === null) {
            throw new ConstitutionalViolation(__('The panel records its verdict before the opinion that decides this case.'), 'Art. IV §4');
        }

        $finding = self::findingFor((string) $case->kind, (string) $verdict->outcome);
        $given = trim((string) ($payload['finding'] ?? ''));

        if ($given !== '' && $given !== $finding) {
            throw new ConstitutionalViolation(__('The opinion\'s finding must match the panel\'s verdict.'), 'Art. IV §4');
        }

        if ($case->kind === CourtCase::KIND_ORDER_REVIEW) {
            return $this->decideOrder($case, $finding, $actor);
        }

        return $this->decideOrganization($case, $finding, $actor, trim((string) ($payload['body'] ?? '')));
    }

    /** The finding a verdict outcome carries for a court-path case kind. */
    public static function findingFor(string $kind, string $outcome): string
    {
        $forFiler = in_array($outcome, [Verdict::OUTCOME_LIABLE, Verdict::OUTCOME_FOR_PETITIONER], true);

        if ($kind === CourtCase::KIND_ORDER_REVIEW) {
            return $forFiler ? self::FINDING_AGAINST_ORDER : self::FINDING_FOR_ORDER;
        }

        return $forFiler ? self::FINDING_DISSOLVE : self::FINDING_NO_DISSOLUTION;
    }

    // =========================================================================
    // Interim relief (F-JDG-014) and dismissal (F-JDG-013)
    // =========================================================================

    /**
     * A granted motion ruling on an order review may suspend the order, or restore it, while
     * the case is open. Returns null when the ruling carries no order effect.
     *
     * @return array<string, mixed>|null
     */
    public function applyRuling(CourtCase $case, JudicialSeat $seat, string $filingKind, string $ruling, ?string $effect): ?array
    {
        if ($effect === null || $effect === '') {
            return null;
        }

        if ($case->kind !== CourtCase::KIND_ORDER_REVIEW) {
            throw new ConstitutionalViolation(__('Only a court review of an executive order can suspend or restore that order.'), 'Art. IV §4');
        }

        if (! in_array($effect, ['suspend', 'restore'], true)) {
            throw new ConstitutionalViolation(__('A ruling suspends the order or restores it.'), 'Art. IV §4');
        }

        if ($filingKind !== CaseFiling::KIND_MOTION || $ruling !== CaseFiling::RULING_GRANTED) {
            throw new ConstitutionalViolation(__('The order changes only when the court grants a motion.'), 'Art. IV §4');
        }

        $this->cases->assertActorOnPanel($case, $seat);

        $order = $this->lockedOrder($case);

        if ($order === null || $order->status !== ExecutiveOrder::STATUS_UNDER_REVIEW
            || (string) $order->judicial_review_case_id !== (string) $case->id) {
            throw new ConstitutionalViolation(__('This order is not under review in this case.'), 'Art. IV §4');
        }

        $order->forceFill(['suspended_at' => $effect === 'suspend' ? now() : null])->save();

        $this->seal('executive', $effect === 'suspend' ? 'order.suspended' : 'order.restored', $case, ['order_id' => (string) $order->id], 'F-JDG-014');

        return ['order_id' => (string) $order->id, 'order_effect' => $effect, 'in_force' => $order->inForce()];
    }

    /** A dismissed order review returns the order to issued. Other cases are untouched. */
    public function onCaseDismissed(CourtCase $case): void
    {
        if ($case->kind !== CourtCase::KIND_ORDER_REVIEW) {
            return;
        }

        $order = $this->lockedOrder($case);

        if ($order === null || $order->status !== ExecutiveOrder::STATUS_UNDER_REVIEW
            || (string) $order->judicial_review_case_id !== (string) $case->id) {
            return;
        }

        $order->forceFill(['status' => ExecutiveOrder::STATUS_ISSUED, 'suspended_at' => null])->save();

        $this->seal('executive', 'order.review_ended', $case, ['order_id' => (string) $order->id, 'reason' => 'dismissed'], 'F-JDG-013');
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /** @return array<string, mixed> */
    private function decideOrder(CourtCase $case, string $finding, ?User $actor): array
    {
        $order = $this->lockedOrder($case);

        if ($order === null || $order->status !== ExecutiveOrder::STATUS_UNDER_REVIEW
            || (string) $order->judicial_review_case_id !== (string) $case->id) {
            throw new ConstitutionalViolation(__('This order is not under review in this case.'), 'Art. IV §4');
        }

        $jurisdictionId = (string) $case->jurisdiction_id;

        if ($finding === self::FINDING_AGAINST_ORDER) {
            // The order ends from this moment. Its text, its issue date and its record stay.
            $order->forceFill([
                'status' => ExecutiveOrder::STATUS_STRUCK,
                'struck_at' => now(),
                'review_outcome' => 'struck',
            ])->save();
            $title = __(':order_no struck by the court (:docket_no)', ['order_no' => (string) ($order->order_no ?? $order->title), 'docket_no' => $case->docket_no]);
            $event = 'order.struck';
        } else {
            $order->forceFill([
                'status' => ExecutiveOrder::STATUS_ISSUED,
                'review_outcome' => 'upheld',
                'suspended_at' => null,
            ])->save();
            $title = __(':order_no upheld by the court (:docket_no)', ['order_no' => (string) ($order->order_no ?? $order->title), 'docket_no' => $case->docket_no]);
            $event = 'order.upheld';
        }

        $record = $this->records->publish(
            kind: 'act',
            title: $title,
            body: null,
            attrs: [
                'actor_user_id' => $actor !== null ? (string) $actor->getKey() : null,
                'jurisdiction_id' => $jurisdictionId,
                'via_form' => 'F-JDG-003',
                'subject_type' => 'executive_orders',
                'subject_id' => (string) $order->id,
            ],
        );

        $this->seal('executive', $event, $case, [
            'order_id' => (string) $order->id,
            'finding' => $finding,
            'struck_at' => $order->struck_at?->toIso8601String(),
            'record_id' => (string) $record->id,
        ], 'F-JDG-003', $actor);

        return [
            'finding' => $finding,
            'order_id' => (string) $order->id,
            'order_status' => (string) $order->status,
            'struck_at' => $order->struck_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function decideOrganization(CourtCase $case, string $finding, ?User $actor, string $reason): array
    {
        $subject = $this->subjectOf($case);
        $org = $subject !== null ? Organization::query()->find($subject['id']) : null;

        if ($org === null) {
            throw new ConstitutionalViolation(__('This case names no organization.'), 'WF-ORG-10');
        }

        if ($finding === self::FINDING_DISSOLVE) {
            $result = $this->registry->dissolveByCourt($org, (string) $case->id, $actor, $reason !== '' ? $reason : null);

            $this->seal('organizations', 'organization.dissolved', $case, [
                'organization_id' => (string) $org->id,
                'kind' => 'judicial',
                'open_contracts' => (int) ($result['open_contracts'] ?? 0),
            ], 'F-JDG-003', $actor);

            return ['finding' => $finding, 'organization_id' => (string) $org->id, 'organization_status' => Organization::STATUS_DISSOLVED]
                + $result;
        }

        $this->records->publish(
            kind: 'other',
            title: sprintf('The court did not dissolve %s (%s)', $org->name, $case->docket_no),
            body: null,
            attrs: [
                'jurisdiction_id' => (string) $case->jurisdiction_id,
                'via_form' => 'F-JDG-003',
                'subject_type' => 'organizations',
                'subject_id' => (string) $org->id,
            ],
        );

        $this->seal('organizations', 'organization.dissolution_refused', $case, ['organization_id' => (string) $org->id], 'F-JDG-003', $actor);

        return ['finding' => $finding, 'organization_id' => (string) $org->id, 'organization_status' => (string) $org->status];
    }

    private function lockedOrder(CourtCase $case): ?ExecutiveOrder
    {
        $subject = $this->subjectOf($case);

        if ($subject === null || $subject['type'] !== self::REF_ORDER) {
            return null;
        }

        return ExecutiveOrder::query()->whereKey($subject['id'])->lockForUpdate()->first();
    }

    private function seal(string $module, string $event, CourtCase $case, array $extra, string $ref, ?User $actor = null): void
    {
        $this->audit->append(
            module: $module,
            event: $event,
            payload: array_merge(['case_id' => (string) $case->id, 'docket_no' => (string) $case->docket_no], $extra),
            ref: $ref,
            actorId: $actor !== null ? (string) $actor->getKey() : null,
            jurisdictionId: (string) $case->jurisdiction_id,
        );
    }
}
