<?php

namespace App\Services;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\Motion;
use App\Models\SessionAttendance;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C-S1 (PHASE_C_DESIGN_votes_laws §A C-2, §G) — session lifecycle
 * orchestrator. Every mutation is invoked from inside an engine handler
 * (F-SPK-001/002/003/008/009, F-LEG-002/007) — the engine transaction and
 * chain entry wrap each one.
 *
 * Quorum semantics (hardened): serving members only — a vacant seat is
 * simply not serving (Montegiardino: 9 seats, 8 serving, quorum 5); the
 * thresholds snapshot through ConstitutionalValidator at open. Bicameral
 * chambers additionally snapshot PER-KIND quorums (q-ledger #q7 extended:
 * a session where one kind is below its own quorum has not met quorum,
 * because no bicameral act could validly pass in it).
 *
 * CLK-02 (Art. II §2, ≤90 days between meetings): adjourn() writes
 * legislatures.last_met_on / next_meeting_due_by and cancel+re-arms the
 * CLK-02 timer with a derivation anchor
 * payload.derive = {anchor_at: last_met_on, unit: 'days'} so a later
 * max_days_between_meetings setting change re-derives the deadline
 * (ClockService::rederiveForSetting).
 */
class SessionService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly SettingsResolver $settings,
        private readonly PublicRecordService $records,
        private readonly ClockService $clocks,
    ) {
    }

    // =========================================================================
    // F-SPK-001 — call / open
    // =========================================================================

    public function call(
        Legislature $legislature,
        ?LegislatureMember $calledBy = null,
        ?CarbonInterface $scheduledFor = null,
        bool $openNow = false,
    ): LegislatureSession {
        $open = LegislatureSession::query()
            ->where('legislature_id', $legislature->id)
            ->whereIn('status', [LegislatureSession::STATUS_SCHEDULED, LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM])
            ->exists();

        if ($open) {
            throw new ConstitutionalViolation(
                __('The chamber already has an unresolved session (scheduled or open).'),
                'Art. II §2 · as implemented'
            );
        }

        $sessionNo = (int) LegislatureSession::query()
            ->where('legislature_id', $legislature->id)
            ->withTrashed()
            ->max('session_no') + 1;

        $session = LegislatureSession::create([
            'legislature_id'      => $legislature->id,
            'session_no'          => $sessionNo,
            'called_by_member_id' => $calledBy?->id,
            'scheduled_for'       => $scheduledFor ?? now(),
            'status'              => LegislatureSession::STATUS_SCHEDULED,
        ]);

        return $openNow ? $this->open($session) : $session;
    }

    /**
     * Open: snapshot serving + quorum (per-kind when bicameral) through
     * the PROTECTED functions, materialize attendance rows (absent until
     * F-LEG-002 flips them), and compose the locked agenda head — one
     * slot-1 item per emergency power active in the chamber's footprint
     * (Art. II §2 order of business; the emergency substrate is batch 2 —
     * until its table exists the head is honestly empty) plus the
     * empty-capable slot-2 (constitutional matters, Phase E feed).
     */
    public function open(LegislatureSession $session): LegislatureSession
    {
        if (! in_array($session->status, [LegislatureSession::STATUS_SCHEDULED, LegislatureSession::STATUS_FAILED_QUORUM], true)) {
            throw new ConstitutionalViolation(
                __('Session :session_no cannot open from status [:status].', ['session_no' => $session->session_no, 'status' => $session->status]),
                'Art. II §2 · as implemented'
            );
        }

        $legislature = $session->legislature;
        $members = self::servingMembers($legislature);
        $plan = self::quorumPlanOf($legislature, $members);

        $session->forceFill([
            'status'                  => LegislatureSession::STATUS_OPEN,
            'opened_at'               => now(),
            'serving_at_open'         => $plan['serving'],
            'quorum_required'         => $plan['quorum_required'],
            'serving_by_kind'         => $plan['serving_by_kind'],
            'quorum_required_by_kind' => $plan['quorum_required_by_kind'],
            'agenda'                  => $this->composeLockedHead($legislature, $session->agenda ?? []),
        ])->save();

        // Materialize attendance (absent until F-LEG-002 / F-SPK-008).
        foreach ($members as $member) {
            SessionAttendance::query()->firstOrCreate(
                ['session_id' => $session->id, 'member_id' => $member->id],
                ['status' => SessionAttendance::STATUS_ABSENT, 'recorded_via_form' => 'system', 'recorded_at' => now()],
            );
        }

        return $session;
    }

    // =========================================================================
    // F-LEG-002 / F-SPK-008 — attendance
    // =========================================================================

    public function registerAttendance(
        LegislatureSession $session,
        LegislatureMember $member,
        string $status = SessionAttendance::STATUS_PRESENT,
        string $viaForm = 'F-LEG-002',
    ): SessionAttendance {
        if ($session->status !== LegislatureSession::STATUS_OPEN
            && ! ($viaForm === 'F-SPK-008' && $session->status === LegislatureSession::STATUS_FAILED_QUORUM)) {
            throw new ConstitutionalViolation(
                __('Attendance is recorded against an open session.'),
                'Art. II §2 · as implemented'
            );
        }

        if ((string) $member->legislature_id !== (string) $session->legislature_id
            || ! in_array($member->status, LegislatureMember::CURRENT_STATUSES, true)) {
            throw new ConstitutionalViolation(
                __('Only currently serving members of this chamber register attendance.'),
                'Art. II §2'
            );
        }

        return SessionAttendance::query()->updateOrCreate(
            ['session_id' => $session->id, 'member_id' => $member->id],
            ['status' => $status, 'recorded_via_form' => $viaForm, 'recorded_at' => now()],
        );
    }

    /**
     * Ruling vote-counts-as-present (operator, 2026-12-19): a member who votes is present by
     * definition. ChamberVoteService calls this at each cast on a vote held in a session. The
     * members named are marked present for that sitting, so the vote counts toward the quorum
     * (quorumCount reads the same rows). A member already counted present is left as recorded.
     * Bounded: the ids are written in chunks. The sitting must be open (or at a failed count).
     *
     * @param  list<string>  $memberIds
     * @return int  the members newly marked present
     */
    public static function markPresentByVote(string $sessionId, array $memberIds, string $viaForm): int
    {
        $status = DB::table('legislature_sessions')->where('id', $sessionId)->value('status');
        if (! in_array($status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true)) {
            return 0;
        }

        $marked = 0;
        $now = now();
        foreach (array_chunk(array_values(array_unique(array_map('strval', $memberIds))), 500) as $chunk) {
            $have = SessionAttendance::query()->where('session_id', $sessionId)->whereIn('member_id', $chunk)
                ->pluck('status', 'member_id');
            $absent = [];
            $rows = [];
            foreach ($chunk as $memberId) {
                if (! $have->has($memberId)) {
                    $rows[] = ['id' => (string) \Illuminate\Support\Str::uuid(), 'session_id' => $sessionId, 'member_id' => $memberId,
                        'status' => SessionAttendance::STATUS_PRESENT, 'recorded_via_form' => $viaForm, 'recorded_at' => $now];
                } elseif (! in_array($have[$memberId], SessionAttendance::COUNTED_PRESENT, true)) {
                    $absent[] = $memberId;
                }
            }
            if ($absent !== []) {
                $marked += SessionAttendance::query()->where('session_id', $sessionId)->whereIn('member_id', $absent)
                    ->update(['status' => SessionAttendance::STATUS_PRESENT, 'recorded_via_form' => $viaForm, 'recorded_at' => $now]);
            }
            if ($rows !== []) {
                DB::table('session_attendance')->insert($rows);
                $marked += count($rows);
            }
        }

        return $marked;
    }

    /** F-SPK-008 — compel every still-absent member (WF-LEG-20). */
    public function compelAttendance(LegislatureSession $session): int
    {
        if ($session->status !== LegislatureSession::STATUS_FAILED_QUORUM) {
            throw new ConstitutionalViolation(
                __('Attendance compulsion follows a failed quorum count.'),
                'Art. II §2'
            );
        }

        $compelled = SessionAttendance::query()
            ->where('session_id', $session->id)
            ->where('status', SessionAttendance::STATUS_ABSENT)
            ->update([
                'status'            => SessionAttendance::STATUS_COMPELLED,
                'recorded_via_form' => 'F-SPK-008',
                'recorded_at'       => now(),
            ]);

        $this->records->publish(
            kind: 'other',
            title: "Attendance compulsion order: session {$session->session_no}",
            body: "{$compelled} member(s) compelled to attend (Art. II §2, WF-LEG-20).",
            attrs: [
                'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
                'legislature_id'  => (string) $session->legislature_id,
                'via_form'        => 'F-SPK-008',
                'subject_type'    => 'legislature_session',
                'subject_id'      => (string) $session->id,
            ],
        );

        return $compelled;
    }

    /**
     * Lane Q2: the quorum a session of this legislature opens with NOW (the numbers open()
     * snapshots). A two-chamber legislature (Type B seats) answers each chamber's serving count
     * and quorum too: EVERY chamber must meet its own quorum. A guide reads these numbers here.
     *
     * @return array{serving: int, quorum_required: int, serving_by_kind: ?array{type_a: int, type_b: int}, quorum_required_by_kind: ?array{type_a: int, type_b: int}}
     */
    public static function quorumPlan(Legislature $legislature): array
    {
        return self::quorumPlanOf($legislature, self::servingMembers($legislature));
    }

    /** @return \Illuminate\Support\Collection<int, LegislatureMember> the serving members, id and seat type */
    private static function servingMembers(Legislature $legislature): \Illuminate\Support\Collection
    {
        return LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)
            ->get(['id', 'seat_type']);
    }

    private static function quorumPlanOf(Legislature $legislature, \Illuminate\Support\Collection $members): array
    {
        $serving = $members->count();
        $servingByKind = $quorumByKind = null;

        if ((int) $legislature->type_b_seats > 0) {
            $a = $members->where('seat_type', 'a')->count();
            $b = $members->where('seat_type', 'b')->count();

            $servingByKind = ['type_a' => $a, 'type_b' => $b];
            $quorumByKind  = [
                'type_a' => ConstitutionalValidator::quorum($a),
                'type_b' => ConstitutionalValidator::quorum($b),
            ];
        }

        return [
            'serving'                 => $serving,
            'quorum_required'         => ConstitutionalValidator::quorum($serving),
            'serving_by_kind'         => $servingByKind,
            'quorum_required_by_kind' => $quorumByKind,
        ];
    }

    // =========================================================================
    // F-SPK-003 — quorum count publication
    // =========================================================================

    /**
     * Lane Q2: the quorum count of a session as F-SPK-003 counts it, with no write: present vs
     * the quorum snapshot, per chamber when there are two. publishQuorumCount() publishes this.
     *
     * @return array{present: int, quorum_required: int, met: bool, by_kind: ?array<string, array{present: int, required: int, met: bool}>}
     */
    public static function quorumCount(LegislatureSession $session): array
    {
        $present = SessionAttendance::query()
            ->where('session_id', $session->id)
            ->whereIn('status', SessionAttendance::COUNTED_PRESENT)
            ->count();

        $met    = $present >= (int) $session->quorum_required;
        $byKind = null;

        if ($session->quorum_required_by_kind !== null) {
            $byKind = [];

            foreach ($session->quorum_required_by_kind as $kind => $required) {
                $seatType = $kind === 'type_a' ? 'a' : 'b';

                $kindPresent = SessionAttendance::query()
                    ->where('session_id', $session->id)
                    ->whereIn('status', SessionAttendance::COUNTED_PRESENT)
                    ->whereIn('member_id', fn ($sub) => $sub->select('id')->from('legislature_members')
                        ->where('legislature_id', $session->legislature_id)
                        ->where('seat_type', $seatType)
                        ->whereIn('status', LegislatureMember::CURRENT_STATUSES))
                    ->count();

                $kindMet = $kindPresent >= (int) $required;
                $byKind[$kind] = ['present' => $kindPresent, 'required' => (int) $required, 'met' => $kindMet];
                $met = $met && $kindMet;
            }
        }

        return ['present' => $present, 'quorum_required' => (int) $session->quorum_required, 'met' => $met, 'by_kind' => $byKind];
    }

    /**
     * Snapshot present vs quorum_required (per kind when bicameral —
     * EVERY kind must meet its own peg quorum). Not met → failed_quorum
     * (WF-LEG-20 branch); met → session stays/returns open.
     *
     * @return array{present: int, quorum_required: int, met: bool, by_kind: ?array}
     */
    public function publishQuorumCount(LegislatureSession $session): array
    {
        if (! in_array($session->status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true)) {
            throw new ConstitutionalViolation(
                __('Quorum is counted in an open session.'),
                'Art. II §2'
            );
        }

        ['present' => $present, 'met' => $met, 'by_kind' => $byKind] = self::quorumCount($session);

        $session->forceFill([
            'quorum_met' => $met,
            'status'     => $met ? LegislatureSession::STATUS_OPEN : LegislatureSession::STATUS_FAILED_QUORUM,
        ])->save();

        $this->records->publish(
            kind: 'participation',
            title: sprintf(
                'Quorum count: session %d: %d of %d serving present: %s',
                $session->session_no,
                $present,
                $session->serving_at_open,
                $met ? 'quorum met' : 'quorum NOT met'
            ),
            body: $byKind !== null ? json_encode($byKind) : null,
            attrs: [
                'jurisdiction_id' => (string) $session->legislature->jurisdiction_id,
                'legislature_id'  => (string) $session->legislature_id,
                'via_form'        => 'F-SPK-003',
                'subject_type'    => 'legislature_session',
                'subject_id'      => (string) $session->id,
            ],
        );

        return [
            'present'         => $present,
            'quorum_required' => (int) $session->quorum_required,
            'met'             => $met,
            'by_kind'         => $byKind,
        ];
    }

    // =========================================================================
    // F-SPK-002 — agenda
    // =========================================================================

    /**
     * Replace the unlocked agenda tail / mark a locked slot-1 item
     * addressed. Locked items are immutable to filings (Art. II §2 order
     * — the validator-grade rule, enforced server-side here).
     *
     * @param  list<array>  $tail   new unlocked items (slot ≥ 3 ordering preserved)
     * @param  string|null  $addressRefId  slot-1 item ref_id to mark addressed
     */
    public function setAgenda(LegislatureSession $session, array $tail = [], ?string $addressRefId = null): array
    {
        if ($session->status !== LegislatureSession::STATUS_OPEN) {
            throw new ConstitutionalViolation(__('Agenda is set on an open session.'), 'Art. II §2');
        }

        $agenda = $session->agenda ?? [];
        $locked = array_values(array_filter($agenda, fn (array $i) => $i['locked'] ?? false));

        if ($addressRefId !== null) {
            $found = false;

            foreach ($locked as &$item) {
                if (($item['ref_id'] ?? null) === $addressRefId && ($item['status'] ?? null) === 'pending') {
                    $item['status'] = 'addressed';
                    $found = true;
                }
            }
            unset($item);

            if (! $found) {
                throw new ConstitutionalViolation(
                    __('No pending locked agenda item matches the acknowledgment.'),
                    'Art. II §2'
                );
            }
        }

        $slot = 3; // slots 1–2 are the locked head
        $newTail = [];

        foreach ($tail as $item) {
            $item = (array) $item;

            if ($item['locked'] ?? false) {
                throw new ConstitutionalViolation(
                    __('Filings may not insert locked agenda items. The locked head is engine-composed.'),
                    'Art. II §2'
                );
            }

            $newTail[] = [
                'slot'     => $slot++,
                'kind'     => in_array($item['kind'] ?? 'general', LegislatureSession::AGENDA_KINDS, true) ? ($item['kind'] ?? 'general') : 'general',
                'ref_type' => $item['ref_type'] ?? null,
                'ref_id'   => $item['ref_id'] ?? null,
                'title'    => (string) ($item['title'] ?? ''),
                'locked'   => false,
                'status'   => $item['status'] ?? 'pending',
            ];
        }

        $agenda = array_merge($locked, $newTail);

        $session->forceFill(['agenda' => $agenda])->save();

        return $agenda;
    }

    // =========================================================================
    // F-LEG-007 — motions (+ the procedural vote)
    // =========================================================================

    /**
     * Create a motion and open its procedural_motion chamber vote in the
     * same filing (ESM-08; the speaker-recognition flow can use the
     * intermediate statuses later — the deciding threshold is identical
     * either way: ordinary majority of all serving, the owner ruling).
     */
    public function submitMotion(
        LegislatureSession $session,
        LegislatureMember $movedBy,
        string $kind,
        string $text,
        ?string $billId = null,
        ?string $amendmentText = null,
        bool $openVote = true,
        ?string $committeeId = null,
    ): Motion {
        if ($session->status !== LegislatureSession::STATUS_OPEN) {
            throw new ConstitutionalViolation(__('Motions are submitted in an open session.'), 'Art. II §2');
        }

        if (! in_array($kind, Motion::KINDS, true)) {
            throw new ConstitutionalViolation(__('Unknown motion kind [:kind].', ['kind' => $kind]), 'Art. II §2 · as implemented');
        }

        if (in_array($kind, Motion::BILL_KINDS, true) && $billId === null) {
            throw new ConstitutionalViolation(__('A [:kind] motion names a bill.', ['kind' => $kind]), 'Art. II §2 · as implemented');
        }

        // FE-C4 — referral motions name their target committee. The motions
        // table carries no committee column, so the target is stamped as a
        // POINTER on the bill at filing (bills.committee_id; the ESM-07
        // status transition still happens only on adoption via
        // resolveMotionVote → BillService::referToCommittee). A failed
        // motion leaves the pointer inert and re-referable.
        if ($kind === Motion::KIND_REFERRAL) {
            if ($committeeId === null) {
                throw new ConstitutionalViolation(__('A referral motion names a committee.'), 'Art. II §4 · as implemented');
            }

            $committeeBelongs = DB::table('committees')
                ->where('id', $committeeId)
                ->where('legislature_id', $session->legislature_id)
                ->where('status', '!=', 'dissolved')
                ->whereNull('deleted_at')
                ->exists();

            if (! $committeeBelongs) {
                throw new ConstitutionalViolation(__('The named committee is not a live committee of this chamber.'), 'Art. II §4');
            }

            \App\Models\Bill::query()
                ->whereKey($billId)
                ->update(['committee_id' => $committeeId, 'updated_at' => now()]);
        }

        $motion = Motion::create([
            'session_id'         => $session->id,
            'bill_id'            => $billId,
            'moved_by_member_id' => $movedBy->id,
            'text'               => $text,
            'kind'               => $kind,
            'status'             => Motion::STATUS_SUBMITTED,
            'amendment_text'     => $amendmentText,
        ]);

        if ($openVote) {
            $vote = app(ChamberVoteService::class)->open(
                bodyType: ChamberVote::BODY_LEGISLATURE,
                bodyId: (string) $session->legislature_id,
                voteType: 'procedural_motion',
                votable: $motion,
                stage: null,
                session: $session,
                opener: $movedBy,
            );

            $motion->forceFill(['status' => Motion::STATUS_VOTED, 'vote_id' => $vote->id])->save();
        }

        return $motion;
    }

    /**
     * F-SPK-011 (operator ruling speaker-puts-question, 2026-12-19): the Speaker moves a waiting
     * question to its vote. A waiting question is a motion a member filed without its vote
     * (F-LEG-007 with `open_vote` false). The question itself is not changed here, and no act
     * removes it: the Speaker is the referee of procedure, not of the question.
     */
    public function putQuestion(Motion $motion, LegislatureMember $speaker, ?\Illuminate\Support\Carbon $closesAt = null): ChamberVote
    {
        return DB::transaction(function () use ($motion, $speaker, $closesAt) {
            $fresh = Motion::query()->whereKey($motion->id)->lockForUpdate()->firstOrFail();

            if ($fresh->status !== Motion::STATUS_SUBMITTED || $fresh->vote_id !== null) {
                throw new ConstitutionalViolation(__('This question is not waiting for a vote. It has a vote already, or it is closed.'), 'Art. II §2 · as implemented');
            }

            $session = LegislatureSession::query()->findOrFail($fresh->session_id);

            if ($session->status !== LegislatureSession::STATUS_OPEN) {
                throw new ConstitutionalViolation(__('A question is put to the vote in an open session.'), 'Art. II §2');
            }

            $vote = app(ChamberVoteService::class)->open(
                bodyType: ChamberVote::BODY_LEGISLATURE,
                bodyId: (string) $session->legislature_id,
                voteType: 'procedural_motion',
                votable: $fresh,
                stage: null,
                session: $session,
                opener: $speaker,
                closesAt: $closesAt,
            );

            $fresh->forceFill(['status' => Motion::STATUS_VOTED, 'vote_id' => $vote->id])->save();

            return $vote;
        });
    }

    /**
     * Vote-close side-effect (called by ChamberVoteService inside the
     * closing transaction): resolve the motion and apply its ESM-08
     * consequence.
     */
    public function resolveMotionVote(ChamberVote $vote, string $outcome): void
    {
        $motion = Motion::query()->find($vote->votable_id);

        if ($motion === null || in_array($motion->status, [Motion::STATUS_ADOPTED, Motion::STATUS_FAILED, Motion::STATUS_WITHDRAWN], true)) {
            return;
        }

        $motion->forceFill([
            'status' => $outcome === ChamberVote::OUTCOME_ADOPTED ? Motion::STATUS_ADOPTED : Motion::STATUS_FAILED,
        ])->save();

        if ($outcome !== ChamberVote::OUTCOME_ADOPTED) {
            return;
        }

        $bills = app(BillService::class);

        match ($motion->kind) {
            Motion::KIND_DIRECT_TO_FLOOR => $bills->moveToFloor($motion->bill, $motion->session, $motion->movedBy),
            // Adopted referral: status → in_committee AND the committee_bill
            // vote opens in the same transaction (stage='committee'; per-kind
            // lanes in bicameral chambers — q7 binds at committee too), so
            // F-LEG-005 casts have a live vote to land on (FE-C4).
            Motion::KIND_REFERRAL        => $this->applyReferral($bills, $motion),
            Motion::KIND_TABLE           => $bills->table($motion->bill),
            Motion::KIND_AMENDMENT       => $bills->applyAmendment(
                $motion->bill,
                (string) $motion->amendment_text,
                $motion->movedBy,
                \App\Models\BillVersion::KIND_FLOOR_AMENDMENT,
            ),
            // replace_speaker adoption opens the chamber-ops speaker
            // balloting (auto-recognized — the chair cannot block its own
            // replacement; the supermajority lives in the resulting
            // ballot, not the motion). adjourn resolves through F-SPK-009.
            Motion::KIND_REPLACE_SPEAKER => app(\App\Services\Legislature\SpeakerService::class)
                ->openBallot($motion->session->legislature),
            default => null,
        };
    }

    /** Adopted referral motion: refer + open the committee-stage vote. */
    private function applyReferral(BillService $bills, Motion $motion): void
    {
        $bill = $motion->bill;

        if ($bill === null || $bill->committee_id === null) {
            return;
        }

        $bills->referToCommittee($bill, (string) $bill->committee_id);
        $bills->openCommitteeVote($bill->refresh(), (string) $bill->committee_id, $motion->movedBy);
    }

    // =========================================================================
    // F-SPK-009 — minutes + adjournment + CLK-02
    // =========================================================================

    /**
     * Publish minutes, adjourn, stamp last_met_on / next_meeting_due_by,
     * and cancel+re-arm CLK-02 with the derivation anchor. "The meeting
     * occurred" anchors at the session's quorum-verified opening date.
     */
    public function adjourn(LegislatureSession $session, string $minutesBody, ?string $minutesTitle = null): LegislatureSession
    {
        if (! in_array($session->status, [LegislatureSession::STATUS_OPEN, LegislatureSession::STATUS_FAILED_QUORUM], true)) {
            throw new ConstitutionalViolation(
                __('Session :session_no cannot adjourn from [:status].', ['session_no' => $session->session_no, 'status' => $session->status]),
                'Art. II §2 · as implemented'
            );
        }

        $legislature = $session->legislature;

        $record = $this->records->publish(
            kind: 'minutes',
            title: $minutesTitle ?? "Session {$session->session_no} minutes: " . now()->toDateString(),
            body: $minutesBody,
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id'  => (string) $legislature->id,
                'via_form'        => 'F-SPK-009',
                'subject_type'    => 'legislature_session',
                'subject_id'      => (string) $session->id,
            ],
        );

        $session->forceFill([
            'status'            => LegislatureSession::STATUS_ADJOURNED,
            'adjourned_at'      => now(),
            'minutes_record_id' => $record->id,
        ])->save();

        // A failed-quorum session never resets the clock — the chamber
        // did not constitutionally MEET (WF-LEG-20: "90-day clock still
        // enforced").
        if ($session->quorum_met === true) {
            $this->resetMeetingClock($legislature, Carbon::parse($session->opened_at ?? now()));
        }

        return $session;
    }

    /**
     * CLK-02 FIRST ARM AT SEATING (W-0187, Art. II §2). A chamber must meet
     * within max_days_between_meetings of being seated, so the 90-day clock
     * starts at certification, not only after the first adjournment. This
     * arms next_meeting_due_by from the seating moment WITHOUT stamping
     * last_met_on, the chamber has not met yet. Idempotent: a chamber that
     * already carries an armed CLK-02 (re-certification, or a chamber that
     * has since met) is left untouched.
     */
    public function armInitialMeetingClock(Legislature $legislature, CarbonInterface $seatedAt): void
    {
        $alreadyArmed = \App\Models\ClockTimer::query()
            ->armed()
            ->where('clock_id', 'CLK-02')
            ->where('subject_type', 'legislature')
            ->where('subject_id', (string) $legislature->id)
            ->exists();

        if ($alreadyArmed) {
            return;
        }

        $days  = $this->settings->resolveInt((string) $legislature->jurisdiction_id, 'max_days_between_meetings', 90);
        $dueBy = $seatedAt->copy()->startOfDay()->addDays($days);

        $legislature->forceFill([
            'next_meeting_due_by' => $dueBy->toDateString(),
        ])->save();

        $this->clocks->arm(
            'CLK-02',
            (string) $legislature->jurisdiction_id,
            'legislature',
            (string) $legislature->id,
            $dueBy,
            [
                'derive' => [
                    'anchor_at' => $seatedAt->copy()->startOfDay()->toIso8601String(),
                    'unit'      => 'days',
                ],
            ],
        );
    }

    /**
     * CLK-02 bookkeeping: last_met_on / next_meeting_due_by + cancel and
     * re-arm the rolling deadline with payload.derive — the anchor a
     * max_days_between_meetings change re-derives from.
     */
    public function resetMeetingClock(Legislature $legislature, CarbonInterface $metAt): void
    {
        $days  = $this->settings->resolveInt((string) $legislature->jurisdiction_id, 'max_days_between_meetings', 90);
        $dueBy = $metAt->copy()->startOfDay()->addDays($days);

        $legislature->forceFill([
            'last_met_on'         => $metAt->toDateString(),
            'next_meeting_due_by' => $dueBy->toDateString(),
        ])->save();

        $stale = \App\Models\ClockTimer::query()
            ->armed()
            ->where('clock_id', 'CLK-02')
            ->where('subject_type', 'legislature')
            ->where('subject_id', (string) $legislature->id)
            ->get();

        foreach ($stale as $timer) {
            $this->clocks->cancel($timer, 'chamber met: CLK-02 re-armed from the new meeting');
        }

        $this->clocks->arm(
            'CLK-02',
            (string) $legislature->jurisdiction_id,
            'legislature',
            (string) $legislature->id,
            $dueBy,
            [
                'derive' => [
                    'anchor_at' => $metAt->copy()->startOfDay()->toIso8601String(),
                    'unit'      => 'days',
                ],
            ],
        );
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /**
     * Locked agenda head — Art. II §2 order of business: one slot-1 item
     * per emergency power LIVE in the session's footprint (votes_laws §F:
     * area = the session jurisdiction, an ANCESTOR — downward visibility,
     * the Dorinda pattern: the county sees the state's power — or a
     * descendant). Existing locked items keep their addressed state
     * across re-opens.
     */
    private function composeLockedHead(Legislature $legislature, array $existing): array
    {
        $head = array_values(array_filter($existing, fn (array $i) => $i['locked'] ?? false));
        $tail = array_values(array_filter($existing, fn (array $i) => ! ($i['locked'] ?? false)));

        if ($head === [] && Schema::hasTable('emergency_powers')) {
            $powers = app(EmergencyPowerService::class)
                ->activeInFootprint((string) $legislature->jurisdiction_id);

            foreach ($powers as $power) {
                $head[] = [
                    'slot'     => 1,
                    'kind'     => 'emergency_power',
                    'ref_type' => 'emergency_power',
                    'ref_id'   => (string) $power->id,
                    'title'    => 'Emergency powers review: ' . $power->label,
                    'locked'   => true,
                    'status'   => 'pending',
                ];
            }
        }

        return array_merge($head, $tail);
    }
}
