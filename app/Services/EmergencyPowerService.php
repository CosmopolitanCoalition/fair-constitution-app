<?php

namespace App\Services;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\ClockTimer;
use App\Models\EmergencyPower;
use App\Models\EmergencyPowerRenewal;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Support\CountedWords;
use Illuminate\Support\Facades\DB;

/**
 * C-E1 (PHASE_C_DESIGN_votes_laws §F) — emergency powers (ESM-12,
 * Art. II §7).
 *
 * ALL validation runs PRE-VOTE (the rejection rows are the
 * operator-visible record, exactly like F-LEG-031):
 *  - cause ∈ the CLOSED enum (natural_disaster | actual_invasion) —
 *    economic / political / public-order rationales rejected with
 *    citation;
 *  - duration 1..min(90, resolved emergency_powers_max_days);
 *  - area = the legislature's jurisdiction or a descendant (≤ its
 *    authority);
 *  - methods non-empty ("within constitutional order").
 *
 * The power row is created ON ADOPTION of the emergency_invoke
 * supermajority vote; CLK-03 arms at expires_at with payload.derive NULL —
 * deliberately non-re-derivable: an active power keeps its DECLARED
 * duration; a lowered max binds only new declarations/renewals (flagged
 * decision, ClockRederivationService pins the exclusion).
 *
 * Renewals (F-LEG-025): fresh supermajority, each extension ≤ the fresh
 * ceiling, extending from CURRENT expiry, filed at any time while the
 * power is in force (operator ruling 2026-12-19, rubric
 * `emergency-renewal-window`: "they can be renewed at any time"; no
 * renewal window exists).
 * "Nothing rolls over silently" — there is NO auto-renewal path anywhere.
 *
 * Civic-process protection is ENGINE-level, not here: see
 * ConstitutionalValidator::EMERGENCY_PROTECTED_FORMS (Art. II §7 shield)
 * — no handler for a protected form may read emergency state, and no
 * undeclared form may cite a power as enabling authority.
 */
class EmergencyPowerService
{
    /** Jurisdiction-chain walk bound (matches BillService). */
    private const MAX_CHAIN_DEPTH = 32;

    public function __construct(
        private readonly AuditService $audit,
        private readonly SettingsResolver $settings,
        private readonly PublicRecordService $records,
        private readonly ChamberVoteService $votes,
        private readonly ClockService $clocks,
    ) {}

    // =========================================================================
    // PURE Art. II §7 guards — pinned by EmergencyCeilingTest
    // =========================================================================

    /** The closed cause enum — anything else is rejected pre-vote. */
    public static function assertCause(string $cause): void
    {
        if (! in_array($cause, EmergencyPower::CAUSES, true)) {
            throw new ConstitutionalViolation(
                __('Emergency powers exist for natural disaster or actual invasion only. Cause :cause is rejected pre-vote (economic, political, or public-order rationales are not causes).', ['cause' => json_encode($cause)]),
                'Art. II §7'
            );
        }
    }

    /**
     * 1..min(90, resolved max) — the hardened 90-day ceiling binds every
     * declaration AND every renewal extension alike.
     */
    public static function assertDuration(int $days, int $resolvedMaxDays, ?string $what = null): void
    {
        $what ??= __('duration');
        $ceiling = min(EmergencyPower::HARD_MAX_DAYS, max(1, $resolvedMaxDays));

        if ($days < 1 || $days > $ceiling) {
            throw new ConstitutionalViolation(
                trans_choice('{1} Rejected pre-vote: :what of :days day exceeds the :ceiling-day constitutional ceiling (resolved emergency_powers_max_days = :maxDays; hardened maximum 90).|[2,*] Rejected pre-vote: :what of :days days exceeds the :ceiling-day constitutional ceiling (resolved emergency_powers_max_days = :maxDays; hardened maximum 90).', (int) $days, ['what' => $what, 'days' => $days, 'ceiling' => $ceiling, 'maxDays' => $resolvedMaxDays]),
                'Art. II §7'
            );
        }
    }

    /**
     * The end of a renewed power (operator ruling emergency-renewal-total, 2026-12-19):
     * "You can only renew up to 90 days into the future." The new end is the EARLIER of
     * the present end plus the extension, and the day of the vote plus the ceiling
     * (min(90, resolved max)). Ten renewals voted in one week reach no further than one.
     * The end never moves earlier: a renewal that reaches no further leaves it as it is.
     */
    public static function renewedExpiry(
        \DateTimeInterface $presentEnd,
        int $extensionDays,
        \DateTimeInterface $voteAt,
        int $resolvedMaxDays,
    ): \Illuminate\Support\Carbon {
        $ceiling = min(EmergencyPower::HARD_MAX_DAYS, max(1, $resolvedMaxDays));
        $present = \Illuminate\Support\Carbon::instance($presentEnd);
        $byExtension = $present->copy()->addDays($extensionDays);
        $byVoteDay = \Illuminate\Support\Carbon::instance($voteAt)->addDays($ceiling);
        $new = $byExtension->lessThan($byVoteDay) ? $byExtension : $byVoteDay;

        return $new->greaterThan($present) ? $new : $present->copy();
    }

    // =========================================================================
    // F-LEG-024 — declaration
    // =========================================================================

    /**
     * Pre-vote validation + open the emergency_invoke supermajority vote.
     * The power row is created only on adoption.
     *
     * @param  array{cause: string, label: string, duration_days: int|string,
     *               area_jurisdiction_id?: ?string, methods: string}  $payload
     * @return array{proposal_id: string, vote_id: string}
     */
    public function proposeInvocation(Legislature $legislature, LegislatureMember $proposer, array $payload): array
    {
        $cause = (string) ($payload['cause'] ?? '');
        self::assertCause($cause);

        $days = (int) ($payload['duration_days'] ?? 0);
        self::assertDuration($days, $this->resolvedMaxDays((string) $legislature->jurisdiction_id), __('declared duration'));

        $label = trim((string) ($payload['label'] ?? ''));

        if ($label === '') {
            throw new ConstitutionalViolation(
                __('An emergency declaration names its emergency.'),
                'Art. II §7 · as implemented'
            );
        }

        $methods = trim((string) ($payload['methods'] ?? ''));

        if ($methods === '') {
            throw new ConstitutionalViolation(
                __('An emergency declaration states its methods: "within constitutional order" is published, not implied.'),
                'Art. II §7'
            );
        }

        $areaId = (string) ($payload['area_jurisdiction_id'] ?? $legislature->jurisdiction_id);

        if (! $this->inSubtree($areaId, (string) $legislature->jurisdiction_id)) {
            throw new ConstitutionalViolation(
                __('The declared area must be this legislature\'s jurisdiction or a descendant. Never beyond its authority.'),
                'Art. II §7'
            );
        }

        $proposal = ChamberVoteProposal::create([
            'legislature_id' => $legislature->id,
            'proposal_kind' => ChamberVoteProposal::KIND_EMERGENCY_INVOCATION,
            'payload' => [
                'cause' => $cause,
                'label' => $label,
                'duration_days' => $days,
                'area_jurisdiction_id' => $areaId,
                'methods' => $methods,
            ],
            'proposed_by_member_id' => $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: 'emergency_invoke',
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }

    /** Adoption side-effect: the power activates + CLK-03 arms (same txn). */
    public function activateFromProposal(ChamberVoteProposal $proposal, ChamberVote $vote): EmergencyPower
    {
        $legislature = $proposal->legislature()->firstOrFail();
        $payload = (array) $proposal->payload;

        $startsAt = now();
        $expiresAt = $startsAt->copy()->addDays((int) $payload['duration_days']);

        $power = EmergencyPower::create([
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'cause' => (string) $payload['cause'],
            'label' => (string) $payload['label'],
            'declared_duration_days' => (int) $payload['duration_days'],
            'area_jurisdiction_id' => (string) $payload['area_jurisdiction_id'],
            'methods' => (string) $payload['methods'],
            'invoke_vote_id' => (string) $vote->id,
            'status' => EmergencyPower::STATUS_ACTIVE,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
        ]);

        // CLK-03 — deliberately NON-re-derivable (derive null): the
        // declaration fixed the duration at vote time (Art. II §7).
        $this->clocks->arm(
            'CLK-03',
            (string) $legislature->jurisdiction_id,
            'emergency_power',
            (string) $power->id,
            $expiresAt,
            ['derive' => null, 'declared_duration_days' => (int) $payload['duration_days']],
        );

        $this->records->publish(
            kind: 'act',
            title: "Emergency powers invoked: {$power->label}",
            body: sprintf(
                'Cause: %s. Duration: %s. Auto-expires %s; nothing rolls over silently (CLK-03). '
                ."Area: within this legislature's authority. Methods: %s\n\n"
                .'Elections, sessions, courts, residency, petitions, and records cannot be disrupted: '
                .'enforced in code (Art. II §7).',
                $power->cause,
                CountedWords::of((int) $power->declared_duration_days, 'day'),
                $expiresAt->toDateString(),
                $power->methods
            ),
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id' => (string) $legislature->id,
                'via_form' => 'F-LEG-024',
                'subject_type' => 'emergency_power',
                'subject_id' => (string) $power->id,
            ],
        );

        return $power;
    }

    // =========================================================================
    // F-LEG-025 — renewal
    // =========================================================================

    /**
     * Pre-vote validation + open the fresh emergency_renew supermajority.
     *
     * @return array{proposal_id: string, vote_id: string}
     */
    public function proposeRenewal(EmergencyPower $power, LegislatureMember $proposer, int $extensionDays): array
    {
        if (! in_array($power->status, EmergencyPower::LIVE_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('An expired or struck power cannot be renewed (status: :status). A new emergency requires a new declaration.', ['status' => $power->status]),
                'Art. II §7'
            );
        }

        // Fresh ceiling on every renewal — resolved at filing time.
        self::assertDuration(
            $extensionDays,
            $this->resolvedMaxDays((string) $power->jurisdiction_id),
            __('renewal extension')
        );

        // Ruling emergency-renewal-total (2026-12-19): the end reaches at most the ceiling
        // past the day of the vote. A renewal that would not move the end later is refused here.
        $maxDays = $this->resolvedMaxDays((string) $power->jurisdiction_id);

        if (! self::renewedExpiry($power->expires_at, $extensionDays, now(), $maxDays)->greaterThan($power->expires_at)) {
            throw new ConstitutionalViolation(
                trans_choice('{1} This renewal would not move the end of the powers. They end on :date already, and a renewal reaches at most :days day after the day of its vote.|[2,*] This renewal would not move the end of the powers. They end on :date already, and a renewal reaches at most :days days after the day of its vote.', (int) (min(EmergencyPower::HARD_MAX_DAYS, max(1, $maxDays))), ['date' => $power->expires_at->toDateString(), 'days' => min(EmergencyPower::HARD_MAX_DAYS, max(1, $maxDays))]),
                'Art. II §7'
            );
        }

        // A renewal may be filed at any time while the power is in force
        // (ruling 2026-12-19, `emergency-renewal-window`). The live-status
        // check above, the fresh ceiling and the fresh supermajority bind.

        $legislature = $power->legislature()->firstOrFail();

        $proposal = ChamberVoteProposal::create([
            'legislature_id' => (string) $legislature->id,
            'proposal_kind' => ChamberVoteProposal::KIND_EMERGENCY_RENEWAL,
            'payload' => [
                'emergency_power_id' => (string) $power->id,
                'extension_days' => $extensionDays,
            ],
            'proposed_by_member_id' => $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: 'emergency_renew',
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id];
    }

    /**
     * Adoption side-effect: extend the end, re-arm CLK-03. The new end is the earlier of the
     * present end plus the extension and the day of the vote plus the ceiling (renewedExpiry).
     */
    public function renewFromProposal(ChamberVoteProposal $proposal, ChamberVote $vote): EmergencyPowerRenewal
    {
        $payload = (array) $proposal->payload;

        $power = EmergencyPower::query()
            ->whereKey((string) $payload['emergency_power_id'])
            ->lockForUpdate()
            ->firstOrFail();

        if (! in_array($power->status, EmergencyPower::LIVE_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('The power expired before the renewal vote closed (status: :status). Nothing rolls over silently; a new declaration is required.', ['status' => $power->status]),
                'Art. II §7'
            );
        }

        $extension = (int) $payload['extension_days'];

        // The ceiling binds at adoption too (TOCTOU posture, like settings).
        self::assertDuration($extension, $this->resolvedMaxDays((string) $power->jurisdiction_id), __('renewal extension'));

        $previous = $power->expires_at;
        $new = self::renewedExpiry(
            $previous,
            $extension,
            $vote->decided_at ?? now(),
            $this->resolvedMaxDays((string) $power->jurisdiction_id),
        );

        $renewal = EmergencyPowerRenewal::create([
            'emergency_power_id' => (string) $power->id,
            'vote_id' => (string) $vote->id,
            'extension_days' => $extension,
            'previous_expires_at' => $previous,
            'new_expires_at' => $new,
            'created_at' => now(),
        ]);

        $power->forceFill([
            'expires_at' => $new,
            'status' => EmergencyPower::STATUS_RENEWED,
        ])->save();

        // Cancel + re-arm CLK-03 (never move an armed timer).
        foreach ($this->armedTimers($power) as $timer) {
            $this->clocks->cancel($timer, 'renewed by fresh supermajority: CLK-03 re-armed at the new expiry');
        }

        $this->clocks->arm(
            'CLK-03',
            (string) $power->jurisdiction_id,
            'emergency_power',
            (string) $power->id,
            $new,
            ['derive' => null, 'extension_days' => $extension],
        );

        $this->records->publish(
            kind: 'act',
            title: "Emergency powers renewed: {$power->label}",
            body: sprintf(
                'Fresh supermajority extends the power by %s: %s → %s. The end reaches at most '
                .'%d days past the day of the vote; nothing rolls over silently (Art. II §7 · CLK-03).',
                CountedWords::of((int) $extension, 'day'),
                $previous->toDateString(),
                $new->toDateString(),
                EmergencyPower::HARD_MAX_DAYS
            ),
            attrs: [
                'jurisdiction_id' => (string) $power->jurisdiction_id,
                'legislature_id' => (string) $power->legislature_id,
                'via_form' => 'F-LEG-025',
                'subject_type' => 'emergency_power',
                'subject_id' => (string) $power->id,
            ],
        );

        return $renewal;
    }

    // =========================================================================
    // CLK-03 — auto-expiry (ExpireEmergencyPowerJob)
    // =========================================================================

    public function expire(EmergencyPower $power): bool
    {
        $fresh = EmergencyPower::query()->whereKey($power->id)->lockForUpdate()->firstOrFail();

        if (! in_array($fresh->status, EmergencyPower::LIVE_STATUSES, true)) {
            return false; // idempotent — already resolved
        }

        $fresh->forceFill(['status' => EmergencyPower::STATUS_EXPIRED])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'emergency.expired',
            payload: [
                'emergency_power_id' => (string) $fresh->id,
                'label' => $fresh->label,
                'declared_duration' => (int) $fresh->declared_duration_days,
                'expired_at' => now()->toIso8601String(),
            ],
            ref: 'CLK-03',
            jurisdictionId: (string) $fresh->jurisdiction_id,
        );

        $this->records->publish(
            kind: 'other',
            title: "Emergency powers expired: {$fresh->label}",
            body: 'The declared duration elapsed and the power expired automatically: no action was '
                .'required and none was possible; nothing rolls over silently (Art. II §7 · CLK-03).',
            attrs: [
                'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                'legislature_id' => (string) $fresh->legislature_id,
                'via_clock' => 'CLK-03',
                'subject_type' => 'emergency_power',
                'subject_id' => (string) $fresh->id,
            ],
        );

        // Phase D (PHASE_D_DESIGN_executive §A D-5): department rules
        // enabled by the dead power EXPIRE with it — the CLK-03 cascade.
        app(\App\Services\Executive\DepartmentService::class)
            ->expireRulesForEmergencyPower((string) $fresh->id);

        return true;
    }

    // =========================================================================
    // F-JDG-007 — judicial review (Art. II §7; PHASE_E_DESIGN_challenge_law §C.1)
    // =========================================================================

    /**
     * Open a judicial review on a LIVE power (status → under_review). CLK-03
     * keeps running — review does not pause the constitutional ceiling.
     */
    public function openReview(EmergencyPower $power, string $caseId): EmergencyPower
    {
        $fresh = EmergencyPower::query()->whereKey($power->id)->lockForUpdate()->firstOrFail();

        if (! in_array($fresh->status, EmergencyPower::LIVE_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('Only a live emergency power can be reviewed (status: :status).', ['status' => $fresh->status]),
                'Art. II §7'
            );
        }

        $fresh->forceFill([
            'status' => EmergencyPower::STATUS_UNDER_REVIEW,
            'judicial_review_case_id' => $caseId,
        ])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'emergency.under_review',
            payload: ['emergency_power_id' => (string) $fresh->id, 'case_id' => $caseId],
            ref: 'F-JDG-007',
            jurisdictionId: (string) $fresh->jurisdiction_id,
        );

        return $fresh;
    }

    /**
     * Decide the review: write the emergency_power_reviews row and APPLY the
     * outcome to the power (upheld → back live; narrowed → area/methods limited;
     * struck → ended now + the emergency-enabled-rule cascade, like CLK-03).
     *
     * @param  array{review_basis:string, outcome:string, opinion_text:string,
     *     narrowed_area_jurisdiction_id?:?string, narrowed_methods?:?array,
     *     judiciary_id:string, case_id?:?string, challenge_id?:?string}  $attrs
     */
    public function decideReview(EmergencyPower $power, array $attrs): \App\Models\EmergencyPowerReview
    {
        $fresh = EmergencyPower::query()->whereKey($power->id)->lockForUpdate()->firstOrFail();

        $outcome = (string) ($attrs['outcome'] ?? '');

        if (! in_array($outcome, ['upheld', 'narrowed', 'struck'], true)) {
            throw new ConstitutionalViolation(__('A review upholds, narrows, or strikes the power (Art. II §7).'), 'Art. II §7');
        }

        $review = \App\Models\EmergencyPowerReview::create([
            'emergency_power_id' => (string) $fresh->id,
            'judiciary_id' => (string) $attrs['judiciary_id'],
            'case_id' => isset($attrs['case_id']) ? (string) $attrs['case_id'] : null,
            'challenge_id' => isset($attrs['challenge_id']) ? (string) $attrs['challenge_id'] : null,
            'review_basis' => (string) ($attrs['review_basis'] ?? 'methods'),
            'outcome' => $outcome,
            'narrowed_area_jurisdiction_id' => $outcome === 'narrowed' && isset($attrs['narrowed_area_jurisdiction_id'])
                ? (string) $attrs['narrowed_area_jurisdiction_id'] : null,
            'narrowed_methods' => $outcome === 'narrowed' ? ($attrs['narrowed_methods'] ?? null) : null,
            'opinion_text' => (string) ($attrs['opinion_text'] ?? ''),
            'issued_at' => now(),
        ]);

        match ($outcome) {
            'upheld' => $fresh->forceFill([
                'status' => $fresh->renewals()->exists() ? EmergencyPower::STATUS_RENEWED : EmergencyPower::STATUS_ACTIVE,
                'review_outcome' => 'upheld',
            ])->save(),
            'narrowed' => $fresh->forceFill([
                'status' => EmergencyPower::STATUS_NARROWED,
                'review_outcome' => 'narrowed',
                'area_jurisdiction_id' => $review->narrowed_area_jurisdiction_id ?? $fresh->area_jurisdiction_id,
                // methods is jsonb with no model cast — encode an array narrowing.
                'methods' => $review->narrowed_methods !== null
                    ? json_encode($review->narrowed_methods)
                    : $fresh->methods,
            ])->save(),
            'struck' => $fresh->forceFill([
                'status' => EmergencyPower::STATUS_STRUCK,
                'review_outcome' => 'struck',
            ])->save(),
        };

        $record = $this->records->publish(
            kind: 'opinion',
            title: sprintf('Emergency powers review — %s: %s', $fresh->label, $outcome),
            body: (string) ($attrs['opinion_text'] ?? ''),
            attrs: [
                'jurisdiction_id' => (string) $fresh->jurisdiction_id,
                'via_form' => 'F-JDG-007',
                'subject_type' => 'emergency_powers',
                'subject_id' => (string) $fresh->id,
            ],
        );

        $review->forceFill(['record_id' => (string) $record->id])->save();

        $this->audit->append(
            module: 'legislature',
            event: 'emergency.reviewed',
            payload: [
                'emergency_power_id' => (string) $fresh->id,
                'review_id' => (string) $review->id,
                'outcome' => $outcome,
                'review_basis' => $review->review_basis,
            ],
            ref: 'F-JDG-007',
            jurisdictionId: (string) $fresh->jurisdiction_id,
        );

        // A struck power ends immediately; emergency-enabled rules/orders citing
        // it expire — the existing CLK-03 cascade hook.
        if ($outcome === 'struck') {
            app(\App\Services\Executive\DepartmentService::class)
                ->expireRulesForEmergencyPower((string) $fresh->id);
        }

        return $review;
    }

    // =========================================================================
    // Agenda slot-1 feed (SessionService consumes — votes_laws §F)
    // =========================================================================

    /**
     * Live powers visible from a jurisdiction: area = the jurisdiction
     * itself, an ANCESTOR (downward visibility — the Dorinda pattern: the
     * county sees the state's power), or a DESCENDANT.
     *
     * @return list<object{id: string, label: string, legislature_id: string}>
     */
    public function activeInFootprint(string $jurisdictionId): array
    {
        return DB::select(
            'WITH RECURSIVE ups AS (
                SELECT j.id, j.parent_id FROM jurisdictions j WHERE j.id = ?
                UNION ALL
                SELECT p.id, p.parent_id FROM ups u JOIN jurisdictions p ON p.id = u.parent_id
            ),
            downs AS (
                SELECT j.id FROM jurisdictions j WHERE j.id = ?
                UNION ALL
                SELECT c.id FROM downs d JOIN jurisdictions c ON c.parent_id = d.id AND c.deleted_at IS NULL
            )
            SELECT ep.id, ep.label, ep.legislature_id
            FROM emergency_powers ep
            WHERE ep.deleted_at IS NULL
              AND ep.status IN (\'active\', \'renewed\', \'under_review\', \'narrowed\')
              AND (ep.area_jurisdiction_id IN (SELECT id FROM ups)
                   OR ep.area_jurisdiction_id IN (SELECT id FROM downs))
            ORDER BY ep.starts_at',
            [$jurisdictionId, $jurisdictionId]
        );
    }

    // =========================================================================
    // Internals
    // =========================================================================

    private function resolvedMaxDays(string $jurisdictionId): int
    {
        return $this->settings->resolveInt($jurisdictionId, 'emergency_powers_max_days', EmergencyPower::HARD_MAX_DAYS);
    }

    /** @return list<ClockTimer> */
    private function armedTimers(EmergencyPower $power): array
    {
        return ClockTimer::query()
            ->armed()
            ->where('clock_id', 'CLK-03')
            ->where('subject_type', 'emergency_power')
            ->where('subject_id', (string) $power->id)
            ->get()
            ->all();
    }

    /** Is $candidate inside (or equal to) $root's subtree? Bounded walk up parent_id. */
    private function inSubtree(string $candidate, string $root): bool
    {
        if ($candidate === $root) {
            return true;
        }

        $current = $candidate;

        for ($depth = 0; $depth < self::MAX_CHAIN_DEPTH; $depth++) {
            $parent = DB::table('jurisdictions')->where('id', $current)->whereNull('deleted_at')->value('parent_id');

            if ($parent === null) {
                return false;
            }

            if ((string) $parent === $root) {
                return true;
            }

            $current = (string) $parent;
        }

        return false;
    }
}
