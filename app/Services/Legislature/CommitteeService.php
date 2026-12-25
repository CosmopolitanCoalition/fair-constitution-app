<?php

namespace App\Services\Legislature;

use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Committee;
use App\Models\CommitteeMeeting;
use App\Models\CommitteeSeat;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\VoteCast;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\VoteCountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Committee lifecycle (chamber ops §C): creation kind-split (Art. V §3
 * mirror), creation-on-adoption, chair/alternate whole-house RCV
 * (F-LEG-011), vacancy refill eligibility (WF-LEG-13).
 *
 * Bicameral committees hold district and panel members in the same
 * proportion as the two chambers hold serving members (kindSplit, the
 * seat law, ruling committee-split-law 2026-12-14). San Marino (32a:9b),
 * 5 seats → 4a + 1b. ConstitutionalValidator::assertCommitteeKindSplit
 * still refuses a split that leaves one side empty at 2+ seats.
 *
 * Chair ballots are whole-house RCV chamber votes (votable = the
 * committee row); the engine auto-closes at full participation and its
 * votable-effect dispatch routes back to resolveChairVote() — chair at
 * majority-of-continuing (PROTECTED countRcv), alternate = top runner-up
 * by sequential exclusion (the Phase B deriveAdvisors doctrine).
 */
class CommitteeService
{
    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly PublicRecordService $records,
        private readonly VoteCountingService $counter,
        private readonly AuditService $audit,
        private readonly RoleService $roles,
    ) {
    }

    // =========================================================================
    // Meeting lifecycle (F-CHR-005 open · F-CHR-006 adjourn)
    // =========================================================================

    /**
     * F-CHR-005 — gavel a SCHEDULED meeting open. Until a meeting is open the
     * hearing room's raise-hand / recognize / testimony floor is not
     * constitutionally live and no agenda item can be in progress
     * (LiveRoomController::agendaItems gates `in_progress` on STATUS_OPEN).
     * The engine audits the filing; this is the durable state transition.
     */
    public function openMeeting(CommitteeMeeting $meeting): CommitteeMeeting
    {
        if ($meeting->status !== CommitteeMeeting::STATUS_SCHEDULED) {
            throw new ConstitutionalViolation(
                __('Only a scheduled meeting opens (status: :status).', ['status' => $meeting->status]),
                'CGA Forms Catalog (F-CHR-005)'
            );
        }

        $meeting->forceFill([
            'status'    => CommitteeMeeting::STATUS_OPEN,
            'opened_at' => now(),
        ])->save();

        return $meeting->refresh();
    }

    /**
     * F-CHR-005 with no called meeting (operator ruling committee-vote-needs-meeting,
     * 2026-12-19): a committee vote is cast only in an open meeting, and the chair may open a
     * meeting only for the vote. An open meeting is returned as it is. Else the newest called
     * meeting opens. Else a meeting is made for now and opened in the same act.
     */
    public function openMeetingNow(Committee $committee, LegislatureMember $chair, bool $chairForTheDay = false): CommitteeMeeting
    {
        if ($committee->status !== Committee::STATUS_SEATED) {
            throw new ConstitutionalViolation(__('Meetings run on SEATED committees.'), 'CGA Forms Catalog (F-CHR-005)');
        }

        return DB::transaction(function () use ($committee, $chair, $chairForTheDay) {
            $live = CommitteeMeeting::query()->where('committee_id', $committee->id)
                ->whereIn('status', [CommitteeMeeting::STATUS_OPEN, CommitteeMeeting::STATUS_SCHEDULED])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [CommitteeMeeting::STATUS_OPEN])
                ->orderByDesc('scheduled_for')->orderByDesc('id')->lockForUpdate()->first();

            if ($live !== null && $live->status === CommitteeMeeting::STATUS_OPEN) {
                return $live;
            }

            $meeting = $live ?? CommitteeMeeting::create([
                'committee_id'        => $committee->id,
                'called_by_member_id' => $chair->id,
                'scheduled_for'       => now(),
                'agenda'              => [],
                'status'              => CommitteeMeeting::STATUS_SCHEDULED,
            ]);
            if ($live === null) {
                // Work row W-0918: a meeting called now reaches the members seated on the committee, after the commit.
                \App\Services\Notifier\CivicSignals::after('meetingCalled', (string) $meeting->id);
            }

            // Ruling committee-no-chair: the record names the member who presides for the day.
            if ($chairForTheDay) {
                $meeting->forceFill(['chair_for_day_member_id' => (string) $chair->id])->save();
            }

            return $this->openMeeting($meeting);
        });
    }

    // =========================================================================
    // A quorum with no chair (ruling committee-no-chair, operator 2026-12-19, night)
    // =========================================================================

    /**
     * A member of the committee marks presence for today (F-LEG-002 with `committee_id`).
     * One row a member a day; a second filing on the same day changes nothing.
     */
    public function markPresent(Committee $committee, LegislatureMember $member): void
    {
        if (! in_array((string) $member->id, $this->seatedMemberIds($committee), true)) {
            throw new ConstitutionalViolation(__('Only a member of this committee marks presence at it.'), 'Art. II §4 · as implemented');
        }

        DB::table('committee_attendance')->insertOrIgnore([
            'id'           => (string) \Illuminate\Support\Str::uuid(),
            'committee_id' => (string) $committee->id,
            'member_id'    => (string) $member->id,
            'present_on'   => now()->toDateString(),
            'created_at'   => now(),
        ]);
    }

    /** @return list<string> the seated, serving members of the committee who marked presence today */
    public function presentToday(Committee $committee): array
    {
        return array_values(array_intersect($this->servingSeatedMemberIds($committee), $this->markedOn($committee, now()->toDateString())));
    }

    /**
     * Work row W-1060: the members who marked their own presence at the committee on one day, in
     * the order of the marks. Presence is the own mark of each member. No other member confirms a
     * mark. The committee page and the record of a meeting name these members.
     *
     * @return list<string> member ids
     */
    public function markedOn(Committee $committee, string $date): array
    {
        return DB::table('committee_attendance')->where('committee_id', $committee->id)
            ->where('present_on', $date)->orderBy('created_at')->orderBy('member_id')
            ->pluck('member_id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return list<string> the members who hold a live seat of the committee and still serve in the chamber */
    public function servingSeatedMemberIds(Committee $committee): array
    {
        $serving = LegislatureMember::query()->where('legislature_id', $committee->legislature_id)->current()
            ->pluck('id')->map(fn ($id) => (string) $id)->all();

        return array_values(array_intersect($this->seatedMemberIds($committee), $serving));
    }

    /**
     * The rank order of the committee: the chair, the alternate, and then each next member by
     * the same public ballot that chose them (the newest adopted chair ballot, counted again
     * with the members already ranked left out, as the alternate is derived). A member the
     * ballot does not rank comes after, by the day of seating and then by seat id. Any auditor
     * can compute the same order from the public casts.
     *
     * @return list<string> member ids
     */
    public function rankOrder(Committee $committee): array
    {
        $seated = $this->servingSeatedMemberIds($committee);
        $order = array_values(array_intersect(
            array_filter([(string) $committee->chair_member_id, (string) $committee->alternate_member_id]),
            $seated
        ));

        $ballot = ChamberVote::query()->where('votable_type', 'committee')->where('votable_id', (string) $committee->id)
            ->where('vote_type', 'committee_chair')->where('status', ChamberVote::STATUS_CLOSED)
            ->where('outcome', ChamberVote::OUTCOME_ADOPTED)->orderByDesc('decided_at')->orderByDesc('id')->first();

        if ($ballot !== null) {
            $rankings = VoteCast::query()->where('vote_id', $ballot->id)->get()
                ->map(fn (VoteCast $cast) => array_values(array_map('strval', $cast->rankings ?? [])))
                ->filter(fn (array $r) => $r !== [])->values()->all();

            while ($rankings !== [] && count($order) < count($seated)) {
                $next = $this->counter->countRcv(new CountInput(
                    $seated,
                    1,
                    BallotSet::fromRankings($rankings),
                    $order,
                    hash('sha256', (string) $ballot->id),
                ))->elected[0]['candidacy_id'] ?? null;

                if ($next === null || in_array((string) $next, $order, true) || ! in_array((string) $next, $seated, true)) {
                    break;
                }
                $order[] = (string) $next;
            }
        }

        $rest = CommitteeSeat::query()->where('committee_id', $committee->id)->live()
            ->whereIn('member_id', array_values(array_diff($seated, $order)))
            ->orderBy('seated_at')->orderBy('id')->pluck('member_id')->map(fn ($id) => (string) $id)->all();

        return array_values(array_unique(array_merge($order, $rest)));
    }

    /**
     * Ruling committee-no-chair: "A quorum of the members can meet. The next member in rank
     * order is the chair for the day." Refuses unless (1) the chair and the alternate are each
     * absent today or their seat is vacant, (2) a majority of the members of the committee is
     * present today, and (3) this member is the first member in rank order who is present.
     */
    public function assertChairForTheDay(Committee $committee, LegislatureMember $member): void
    {
        $seated = $this->servingSeatedMemberIds($committee);
        $present = $this->presentToday($committee);

        foreach ([$committee->chair_member_id, $committee->alternate_member_id] as $officer) {
            if ($officer !== null && in_array((string) $officer, $present, true)) {
                throw new ConstitutionalViolation(
                    __('The chair or the alternate is present today. That member opens the meeting.'),
                    'Art. II §4 · as implemented'
                );
            }
        }

        $needed = intdiv(count($seated), 2) + 1;

        if (count($present) < $needed) {
            throw new ConstitutionalViolation(
                __('A majority of the members of the committee must be present to meet with no chair. :present of :seated are present today. :needed must be present. Each member marks presence on the committee page.', ['present' => count($present), 'seated' => count($seated), 'needed' => $needed]),
                'Art. II §4 · as implemented'
            );
        }

        $next = collect($this->rankOrder($committee))->first(fn (string $id) => in_array($id, $present, true));

        if ($next === null || $next !== (string) $member->id) {
            throw new ConstitutionalViolation(
                __('The next member in the rank order of the committee who is present opens the meeting and is the chair for the day.'),
                'Art. II §4 · as implemented'
            );
        }
    }

    /** The member who presides over the open meeting of the committee for the day, or null. */
    public static function chairForTheDayOf(string $committeeId): ?string
    {
        $id = CommitteeMeeting::query()->where('committee_id', $committeeId)
            ->where('status', CommitteeMeeting::STATUS_OPEN)->value('chair_for_day_member_id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * F-CHR-006 — adjourn an OPEN meeting and seal its minutes into the
     * append-only public record (the committee analogue of F-SPK-009).
     * `minutes_record_id` soft-refs public_records — no FK by design.
     */
    public function adjournMeeting(
        CommitteeMeeting $meeting,
        string $minutesBody,
        ?string $minutesTitle = null,
    ): CommitteeMeeting {
        if ($meeting->status !== CommitteeMeeting::STATUS_OPEN) {
            throw new ConstitutionalViolation(
                __('Only an open meeting adjourns (status: :status).', ['status' => $meeting->status]),
                'CGA Forms Catalog (F-CHR-006)'
            );
        }

        $minutes = trim($minutesBody);
        $votes = $this->votesOfMeeting($meeting);

        if ($minutes === '' && $votes === []) {
            throw new ConstitutionalViolation(__('Minutes carry text.'), 'Art. II §2');
        }

        // W-0940 (ruling committee-vote-needs-meeting): the minutes list each vote cast during the
        // meeting with its result. The chair types none of it.
        if ($votes !== []) {
            $lines = [__('Votes cast in this meeting:')];
            foreach ($votes as $v) {
                $lines[] = '- '.__(':subject: :result (yes :yes, no :no, abstain :abstain)', [
                    'subject' => $v['subject'], 'result' => $v['result'],
                    'yes' => $v['yes'], 'no' => $v['no'], 'abstain' => $v['abstain'],
                ]);
            }
            $minutes = trim($minutes."\n\n".implode("\n", $lines));
        }

        $committee   = $meeting->committee()->firstOrFail();
        $legislature = $committee->legislature()->firstOrFail();

        return DB::transaction(function () use ($meeting, $committee, $legislature, $minutes, $minutesTitle) {
            $record = $this->records->publish(
                kind: 'minutes',
                title: $minutesTitle ?: sprintf('Minutes — %s', $committee->name),
                body: $minutes,
                attrs: [
                    'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                    'legislature_id'  => (string) $legislature->id,
                    'subject_type'    => 'committee_meetings',
                    'subject_id'      => (string) $meeting->id,
                    'via_workflow'    => 'WF-LEG-08',
                ],
            );

            $meeting->forceFill([
                'status'            => CommitteeMeeting::STATUS_ADJOURNED,
                'adjourned_at'      => now(),
                'minutes_record_id' => (string) $record->id,
            ])->save();

            return $meeting->refresh();
        });
    }

    /**
     * The votes of the committee that had a cast during the meeting (from its opening to now),
     * each with its result and its counts, in the order of the first cast. Reads only the votes
     * of this one committee.
     *
     * @return list<array{vote_id: string, subject: string, result: string, yes: int, no: int, abstain: int}>
     */
    public function votesOfMeeting(CommitteeMeeting $meeting): array
    {
        $from = $meeting->opened_at ?? $meeting->created_at ?? now();
        $until = $meeting->adjourned_at ?? now();
        // A cast in the second an earlier meeting adjourned belongs to that meeting.
        $before = CommitteeMeeting::query()->where('committee_id', $meeting->committee_id)
            ->whereKeyNot($meeting->id)->whereNotNull('adjourned_at')->where('adjourned_at', '<=', $until)
            ->max('adjourned_at');

        $ids = DB::table('vote_casts')
            ->join('chamber_votes', 'chamber_votes.id', '=', 'vote_casts.vote_id')
            ->where('chamber_votes.body_type', ChamberVote::BODY_COMMITTEE)
            ->where('chamber_votes.body_id', (string) $meeting->committee_id)
            ->where('vote_casts.cast_at', '>=', $from)
            ->where('vote_casts.cast_at', '<=', $until)
            ->when($before !== null, fn ($q) => $q->where('vote_casts.cast_at', '>', $before))
            ->groupBy('vote_casts.vote_id')
            ->orderByRaw('MIN(vote_casts.cast_at)')
            ->pluck('vote_casts.vote_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $out = [];
        foreach ($ids as $id) {
            $vote = ChamberVote::query()->find($id);
            if ($vote === null) {
                continue;
            }
            $counts = DB::table('vote_casts')->where('vote_id', $id)->whereNotNull('value')
                ->selectRaw('value, COUNT(*) AS n')->groupBy('value')->pluck('n', 'value');
            $out[] = [
                'vote_id' => $id,
                'subject' => $this->voteSubject($vote),
                'result'  => match (true) {
                    $vote->status === ChamberVote::STATUS_CLOSED && $vote->outcome === ChamberVote::OUTCOME_ADOPTED => __('adopted'),
                    $vote->status === ChamberVote::STATUS_CLOSED && $vote->outcome === 'tied' => __('tied'),
                    $vote->status === ChamberVote::STATUS_CLOSED => __('failed'),
                    $vote->status === 'void' => __('void'),
                    default => __('still open'),
                },
                'yes'     => (int) ($counts['yes'] ?? 0),
                'no'      => (int) ($counts['no'] ?? 0),
                'abstain' => (int) ($counts['abstain'] ?? 0),
            ];
        }

        return $out;
    }

    /** The plain name of what a vote decides: the bill title, else the kind of vote. */
    private function voteSubject(ChamberVote $vote): string
    {
        if ($vote->votable_id !== null && str_contains(strtolower((string) $vote->votable_type), 'bill')) {
            $title = DB::table('bills')->where('id', $vote->votable_id)->value('title');
            if ($title !== null) {
                return (string) $title;
            }
        }

        return \App\Support\CodeWords::of((string) $vote->vote_type, true);
    }

    // =========================================================================
    // Kind split (pure — pinned DB-free)
    // =========================================================================

    /**
     * THE committee seat split of a two-chamber legislature (operator ruling
     * committee-split-law, 2026-12-14). This is the one method that splits
     * committee seats between district members (Type A) and panel members
     * (Type B). Every caller reads it.
     *
     * The rule is the seat law, with no textbook method:
     *  - The district side's share is its serving members over the sum of
     *    both sides' serving members, times the committee seats.
     *  - That share rounds to the nearest whole seat.
     *  - The panel side gets the committee seats minus the district side, so
     *    the two numbers always sum to the committee size exactly.
     *  - Tie rule: an exact half rounds up, so the odd seat goes to the
     *    district side.
     *  - No floor is added. A side whose share rounds to zero gets zero.
     *
     * Integer arithmetic only: round(seats × a ÷ (a + b)) with half up is
     * floor((2 × seats × a + (a + b)) ÷ (2 × (a + b))).
     *
     * A chamber ratio of 2 to 1 and a committee of 9 give 6 and 3.
     *
     * @return array{type_a: int, type_b: int}
     */
    public static function kindSplit(int $seats, int $servingA, int $servingB): array
    {
        $total = $servingA + $servingB;

        if ($seats < 1 || $servingA < 0 || $servingB < 0 || $total < 1) {
            throw new ConstitutionalViolation(
                __('A committee split needs at least one seat and at least one serving member.'),
                'Art. V §3'
            );
        }

        $a = intdiv(2 * $seats * $servingA + $total, 2 * $total);
        $a = max(0, min($seats, $a));

        return ['type_a' => $a, 'type_b' => $seats - $a];
    }

    /**
     * The two chamber counts a committee split came from, as committee row
     * columns. Returns an empty array when the committees table has no such
     * columns (an older test fixture), so the row still writes.
     *
     * @return array<string, int>
     */
    public static function splitBasisColumns(int $servingA, int $servingB): array
    {
        if (! Schema::hasColumn('committees', 'split_basis_a')) {
            return [];
        }

        return ['split_basis_a' => $servingA, 'split_basis_b' => $servingB];
    }

    // =========================================================================
    // Creation (F-LEG-009 → supermajority vote → adoption effect)
    // =========================================================================

    /**
     * F-LEG-009 filing: validate, store the proposal, open the
     * supermajority chamber vote (vote_type committee_create). The
     * committee row is created only on adoption — a failed vote leaves a
     * rejected proposal, never a half-born institution.
     */
    public function proposeCreation(
        Legislature $legislature,
        LegislatureMember $proposer,
        string $name,
        ?string $purpose,
        int $seats,
    ): array {
        if (trim($name) === '') {
            throw new ConstitutionalViolation(__('A committee needs a name.'), 'CGA Forms Catalog (F-LEG-009)');
        }

        if ($seats < 1) {
            throw new ConstitutionalViolation(__('A committee carries at least one seat.'), 'CGA Forms Catalog (F-LEG-009)');
        }

        $bicameral = (int) $legislature->type_b_seats > 0;
        $split     = null;
        $servingA  = null;
        $servingB  = null;

        if ($bicameral) {
            [$servingA, $servingB] = $this->servingByKind($legislature);
            $split = self::kindSplit($seats, $servingA, $servingB);

            ConstitutionalValidator::assertCommitteeKindSplit($seats, $split['type_a'], $split['type_b'], true);
        }

        $proposal = ChamberVoteProposal::create([
            'legislature_id'        => $legislature->id,
            'proposal_kind'         => ChamberVoteProposal::KIND_COMMITTEE_CREATION,
            'payload'               => [
                'name'          => $name,
                'purpose'       => $purpose,
                'seats'         => $seats,
                'type_a_seats'  => $split['type_a'] ?? null,
                'type_b_seats'  => $split['type_b'] ?? null,
                // The two chamber counts the split came from (shown on the page).
                'split_basis_a' => $servingA,
                'split_basis_b' => $servingB,
            ],
            'proposed_by_member_id' => $proposer->id,
            'status'                => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: 'committee_create',
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();

        return [
            'proposal_id' => (string) $proposal->id,
            'vote_id'     => (string) $vote->id,
            'kind_split'  => $split,
        ];
    }

    /**
     * THE SYSTEM ACT (Wave 6, ruling sub-institutions-path B, 2026-09-05):
     * the Step 4 engine files F-LEG-009 as the system actor for a chamber
     * that has not seated yet. The committee is created directly, recorded
     * as an act with no vote id (no chamber voted) and the via_form marked
     * system. Bicameral chambers take the kind split over the chamber's own
     * seat counts (no serving members exist yet). A seated chamber never
     * takes this path: the engine routes a member's filing to
     * proposeCreation().
     */
    public function createAsSystemAct(Legislature $legislature, string $name, ?string $purpose, int $seats): Committee
    {
        if (trim($name) === '') {
            throw new ConstitutionalViolation(__('A committee needs a name.'), 'CGA Forms Catalog (F-LEG-009)');
        }
        if ($seats < 1) {
            throw new ConstitutionalViolation(__('A committee carries at least one seat.'), 'CGA Forms Catalog (F-LEG-009)');
        }
        if (LegislatureMember::query()->where('legislature_id', $legislature->id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists()) {
            throw new ConstitutionalViolation(
                __('A seated chamber creates its committees by vote; the system act is for unseated chambers only.'),
                'Art. II §9'
            );
        }

        $bicameral = (int) $legislature->type_b_seats > 0;
        $split     = null;
        $basis     = [];
        if ($bicameral) {
            $typeA = max(1, (int) $legislature->type_a_seats);
            $typeB = max(1, (int) $legislature->type_b_seats);
            $split = self::kindSplit($seats, $typeA, $typeB);
            ConstitutionalValidator::assertCommitteeKindSplit($seats, $split['type_a'], $split['type_b'], true);
            $basis = self::splitBasisColumns($typeA, $typeB);
        }

        $committee = Committee::create([
            'legislature_id'     => $legislature->id,
            'name'               => $name,
            'purpose'            => $purpose,
            'seats'              => $seats,
            'type_a_seats'       => $split['type_a'] ?? null,
            'type_b_seats'       => $split['type_b'] ?? null,
            'created_by_vote_id' => null,
            'status'             => Committee::STATUS_CREATED,
        ] + $basis);

        $this->records->publish(
            kind: 'act',
            title: sprintf('Committee created at founding: %s (%d seats)', $committee->name, $committee->seats),
            body: $purpose,
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id'  => (string) $legislature->id,
                'via_form'        => 'F-LEG-009',
                'subject_type'    => 'committees',
                'subject_id'      => (string) $committee->id,
                'system_act'      => true,
            ],
        );

        return $committee;
    }

    /**
     * SET-BASED system-act committee creation (performance 2026-09-06): the
     * same product as calling createAsSystemAct() once per spec — committee row
     * + 'act' public record + the two buffered audit acts (records.published
     * and the engine's F-LEG-009 committee.creation_proposed) — for a whole
     * unit's committees in a constant handful of round trips instead of ~3 per
     * committee plus the per-filing engine overhead. Unseated-chamber guard
     * runs ONCE. Wrapped in DB::transaction so a failure rolls back with the
     * audit batch truncate in the caller.
     *
     * @param  list<array{name:string,purpose:?string,seats:int}>  $specs
     * @return list<string> committee ids, in spec order
     */
    public function createManyAsSystemAct(Legislature $legislature, array $specs, bool $atBreakpoint = false): array
    {
        if ($specs === []) {
            return [];
        }

        // $atBreakpoint (operator ruling 2026-12-19, night, box-settings-constitutional): the committees
        // open by themselves when the population reaches the breakpoint, also for a seated chamber.
        // InstitutionOpenings calls this only for a chamber that has no committee.
        if (! $atBreakpoint && LegislatureMember::query()->where('legislature_id', $legislature->id)
                ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists()) {
            throw new ConstitutionalViolation(
                __('A seated chamber creates its committees by vote; the system act is for unseated chambers only.'),
                'Art. II §9'
            );
        }

        $legislatureId  = (string) $legislature->id;
        $jurisdictionId = (string) $legislature->jurisdiction_id;
        $bicameral      = (int) $legislature->type_b_seats > 0;
        $typeA          = max(1, (int) $legislature->type_a_seats);
        $typeB          = max(1, (int) $legislature->type_b_seats);
        // Read once per batch so every inserted row carries the same keys.
        $basis          = $bicameral ? self::splitBasisColumns($typeA, $typeB) : [];

        return DB::transaction(function () use ($specs, $legislature, $legislatureId, $jurisdictionId, $bicameral, $typeA, $typeB, $basis) {
            $now = now();

            $committeeRows = [];
            $recordRows    = [];
            $ids           = [];

            foreach ($specs as $spec) {
                $name = trim((string) ($spec['name'] ?? ''));
                if ($name === '') {
                    throw new ConstitutionalViolation(__('A committee needs a name.'), 'CGA Forms Catalog (F-LEG-009)');
                }
                $seats = (int) ($spec['seats'] ?? 0);
                if ($seats < 1) {
                    throw new ConstitutionalViolation(__('A committee carries at least one seat.'), 'CGA Forms Catalog (F-LEG-009)');
                }
                $purpose = isset($spec['purpose']) ? (string) $spec['purpose'] : null;

                $split = null;
                if ($bicameral) {
                    $split = self::kindSplit($seats, $typeA, $typeB);
                    ConstitutionalValidator::assertCommitteeKindSplit($seats, $split['type_a'], $split['type_b'], true);
                }

                $committeeId = (string) Str::uuid();
                $committeeRows[] = [
                    'id'                 => $committeeId,
                    'legislature_id'     => $legislatureId,
                    'name'               => $name,
                    'purpose'            => $purpose,
                    'seats'              => $seats,
                    'type_a_seats'       => $split['type_a'] ?? null,
                    'type_b_seats'       => $split['type_b'] ?? null,
                    'created_by_vote_id' => null,
                    'status'             => Committee::STATUS_CREATED,
                    'created_at'         => $now,
                    'updated_at'         => $now,
                ] + $basis;

                $recordId = (string) Str::uuid7();
                $title = trans_choice('{1} Committee created at founding: :name (:seats seat)|[2,*] Committee created at founding: :name (:seats seats)', (int) $seats, ['name' => $name, 'seats' => $seats]);
                $this->audit->append(
                    module: 'records',
                    event: 'published',
                    payload: [
                        'record_id'    => $recordId,
                        'kind'         => 'act',
                        'title'        => $title,
                        'subject_type' => 'committees',
                        'subject_id'   => $committeeId,
                        'via_form'     => 'F-LEG-009',
                        'via_workflow' => null,
                        'via_clock'    => null,
                    ],
                    ref: 'F-LEG-009',
                    jurisdictionId: $jurisdictionId,
                );
                $recordRows[] = [
                    'id'              => $recordId,
                    'kind'            => 'act',
                    'title'           => $title,
                    'body'            => $purpose,
                    'jurisdiction_id' => $jurisdictionId,
                    'legislature_id'  => $legislatureId,
                    'via_form'        => 'F-LEG-009',
                    'subject_type'    => 'committees',
                    'subject_id'      => $committeeId,
                    'audit_seq'       => null,
                    'published_at'    => $now,
                ];

                // The engine's F-LEG-009 form-filing act (handler return).
                $this->audit->append(
                    module: 'legislature',
                    event: 'committee.creation_proposed',
                    payload: [
                        'legislature_id' => $legislatureId,
                        'committee_id'   => $committeeId,
                        'name'           => $name,
                        'seats'          => $seats,
                        'system_act'     => true,
                    ],
                    ref: 'F-LEG-009',
                    jurisdictionId: $jurisdictionId,
                );

                $ids[] = $committeeId;
            }

            DB::table('committees')->insert($committeeRows);
            DB::table('public_records')->insert($recordRows);

            return $ids;
        });
    }

    /**
     * Adoption effect (routed by ChamberActService::resolveProposalVote
     * inside the closing transaction).
     */
    public function createFromProposal(ChamberVoteProposal $proposal): Committee
    {
        $payload = (array) $proposal->payload;

        // The chamber counts the proposal's split came from, when it has them.
        $basis = isset($payload['split_basis_a'], $payload['split_basis_b'])
            ? self::splitBasisColumns((int) $payload['split_basis_a'], (int) $payload['split_basis_b'])
            : [];

        $committee = Committee::create([
            'legislature_id'     => $proposal->legislature_id,
            'name'               => (string) $payload['name'],
            'purpose'            => $payload['purpose'] ?? null,
            'seats'              => (int) $payload['seats'],
            'type_a_seats'       => $payload['type_a_seats'] ?? null,
            'type_b_seats'       => $payload['type_b_seats'] ?? null,
            'created_by_vote_id' => $proposal->vote_id,
            'status'             => Committee::STATUS_CREATED,
        ] + $basis);

        $legislature = $proposal->legislature()->firstOrFail();

        $this->records->publish(
            kind: 'act',
            title: sprintf('Committee created: %s (%d seats)', $committee->name, $committee->seats),
            body: $payload['purpose'] ?? null,
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id'  => (string) $legislature->id,
                'via_form'        => 'F-LEG-009',
                'subject_type'    => 'committees',
                'subject_id'      => (string) $committee->id,
            ],
        );

        return $committee;
    }

    // =========================================================================
    // Chairs + alternates (F-LEG-011)
    // =========================================================================

    /**
     * Open the chair balloting for one seated committee: whole-house RCV
     * (all serving cast, Speaker included — constitutive election),
     * candidates = the committee's seated members (R-12 requires R-11).
     */
    public function openChairBallot(Committee $committee, ?LegislatureMember $opener = null): ChamberVote
    {
        if ($committee->status !== Committee::STATUS_SEATED) {
            throw new ConstitutionalViolation(
                __('Chair elections run on seated committees. Run the committee assignment first.'),
                'CGA Forms Catalog (F-LEG-011)'
            );
        }

        if ($this->openChairBallotFor($committee) !== null) {
            throw new ConstitutionalViolation(
                __('A chair balloting is already open for this committee.'),
                'CGA Forms Catalog (F-LEG-011)'
            );
        }

        return $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $committee->legislature_id,
            voteType: 'committee_chair',
            votable: $committee,
            opener: $opener,
        );
    }

    public function openChairBallotFor(Committee $committee): ?ChamberVote
    {
        return ChamberVote::query()
            ->where('votable_type', 'committee')
            ->where('votable_id', (string) $committee->id)
            ->where('vote_type', 'committee_chair')
            ->where('status', ChamberVote::STATUS_OPEN)
            ->first();
    }

    /**
     * Record one member's F-LEG-011 cast (rankings ⊆ the committee's
     * seated members). The engine auto-closes at full participation; its
     * votable dispatch routes to resolveChairVote().
     *
     * @return array{vote_id: string, closed: bool,
     *               chair_member_id: string|null, alternate_member_id: string|null}
     */
    public function recordChairCast(
        ChamberVote $vote,
        Committee $committee,
        LegislatureMember $member,
        array $rankings,
        ?string $explanation = null,
    ): array {
        $candidates = $this->seatedMemberIds($committee);

        $unknown = array_diff(array_map('strval', $rankings), $candidates);

        if ($rankings === [] || $unknown !== []) {
            throw new ConstitutionalViolation(
                __('Chair ballot rankings must name seated members of this committee.'),
                'CGA Roles & Forms Chart (R-12)'
            );
        }

        $this->votes->cast(
            vote: $vote,
            member: $member,
            value: null,
            rankings: $rankings,
            explanation: $explanation,
            viaForm: 'F-LEG-011',
        );

        $vote->refresh();
        $committee->refresh();

        return [
            'vote_id'             => (string) $vote->id,
            'closed'              => $vote->status === ChamberVote::STATUS_CLOSED,
            'chair_member_id'     => $committee->chair_member_id !== null ? (string) $committee->chair_member_id : null,
            'alternate_member_id' => $committee->alternate_member_id !== null ? (string) $committee->alternate_member_id : null,
        ];
    }

    /**
     * Vote-close side-effect (ChamberVoteService dispatch, same
     * transaction): the chair is the engine's RCV winner (majority of
     * continuing); the alternate is derived by sequential exclusion over
     * the SAME public casts — deterministic, recomputable by any auditor.
     */
    public function resolveChairVote(ChamberVote $vote, string $outcome): void
    {
        if ($vote->vote_type !== 'committee_chair') {
            return; // other committee-votable votes (e.g. seat fills) resolve elsewhere
        }

        $committee = Committee::query()->find($vote->votable_id);

        if ($committee === null || $outcome !== ChamberVote::OUTCOME_ADOPTED) {
            return; // failed balloting = re-ballot posture (WF-LEG-02 analog)
        }

        $chairId = $vote->rcv_record['winner_member_id'] ?? null;

        if ($chairId === null) {
            return;
        }

        $candidates = $this->seatedMemberIds($committee);

        $rankings = VoteCast::query()
            ->where('vote_id', $vote->id)
            ->get()
            ->map(fn (VoteCast $cast) => array_values(array_map('strval', $cast->rankings ?? [])))
            ->filter(fn (array $r) => $r !== [])
            ->values()
            ->all();

        $alternateId = null;

        if (count($candidates) > 1) {
            $alternateRun = $this->counter->countRcv(new CountInput(
                $candidates,
                1,
                BallotSet::fromRankings($rankings),
                [$chairId],
                hash('sha256', (string) $vote->id),
            ));

            $alternateId = $alternateRun->elected[0]['candidacy_id'] ?? null;
        }

        $legislature = $committee->legislature()->firstOrFail();

        $committee->forceFill([
            'chair_member_id'     => $chairId,
            'alternate_member_id' => $alternateId,
        ])->save();

        $this->records->publish(
            kind: 'certification',
            title: sprintf('Committee chair elected: %s', $committee->name),
            body: sprintf(
                'Chair member %s; alternate %s (whole-house ranked-choice ballot, F-LEG-011).',
                $chairId,
                $alternateId ?? 'none derivable'
            ),
            attrs: [
                'jurisdiction_id' => (string) $legislature->jurisdiction_id,
                'legislature_id'  => (string) $legislature->id,
                'via_form'        => 'F-LEG-011',
                'subject_type'    => 'committees',
                'subject_id'      => (string) $committee->id,
            ],
        );

        $this->audit->append(
            module: 'legislature',
            event: 'committee.chair_elected',
            payload: [
                'committee_id'        => (string) $committee->id,
                'vote_id'             => (string) $vote->id,
                'chair_member_id'     => $chairId,
                'alternate_member_id' => $alternateId,
            ],
            ref: 'F-LEG-011',
            jurisdictionId: (string) $legislature->jurisdiction_id,
        );

        // R-12 / R-13 derive from the chair/alternate pointers.
        foreach (array_filter([$chairId, $alternateId]) as $memberId) {
            $userId = LegislatureMember::query()->whereKey($memberId)->value('user_id');

            if ($userId !== null) {
                $this->roles->flushUser((string) $userId);
            }
        }
    }

    // =========================================================================
    // Refill eligibility (WF-LEG-13) — proportion-safe
    // =========================================================================

    /**
     * Candidates for a vacated committee seat: members of the SAME seat
     * kind whose current live placement count is at the chamber minimum —
     * prevents placement concentration, which is what "preserving
     * proportion" honestly means with no faction layer (Art. II §4 · as
     * implemented).
     *
     * @return list<string> member ids
     */
    public function refillCandidates(Committee $committee, ?string $seatKind): array
    {
        $members = LegislatureMember::query()
            ->where('legislature_id', $committee->legislature_id)
            ->current()
            ->when($seatKind !== null, fn ($q) => $q->where('seat_type', $seatKind === 'type_b' ? 'b' : 'a'))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if ($members === []) {
            return [];
        }

        $counts = DB::table('committee_seats')
            ->join('committees', 'committees.id', '=', 'committee_seats.committee_id')
            ->whereIn('committee_seats.member_id', $members)
            ->whereNull('committee_seats.vacated_at')
            ->where('committees.status', '!=', Committee::STATUS_DISSOLVED)
            ->groupBy('committee_seats.member_id')
            ->selectRaw('committee_seats.member_id, count(*) as n')
            ->pluck('n', 'member_id');

        $byCount = [];
        foreach ($members as $memberId) {
            $byCount[$memberId] = (int) ($counts[$memberId] ?? 0);
        }

        $min = min($byCount);

        // Already-sitting members of THIS committee are not candidates.
        $sitting = $this->seatedMemberIds($committee);

        return array_values(array_filter(
            array_keys(array_filter($byCount, fn ($n) => $n === $min)),
            fn ($memberId) => ! in_array($memberId, $sitting, true)
        ));
    }

    // =========================================================================
    // Internals
    // =========================================================================

    /** @return list<string> live-seat member ids of the committee */
    public function seatedMemberIds(Committee $committee): array
    {
        return CommitteeSeat::query()
            ->where('committee_id', $committee->id)
            ->live()
            ->pluck('member_id')
            ->map(fn ($id) => (string) $id)
            ->sort()
            ->values()
            ->all();
    }

    /** @return array{0: int, 1: int} serving counts by kind (a, b) */
    private function servingByKind(Legislature $legislature): array
    {
        $rows = LegislatureMember::query()
            ->where('legislature_id', $legislature->id)
            ->current()
            ->selectRaw('seat_type, count(*) as n')
            ->groupBy('seat_type')
            ->pluck('n', 'seat_type');

        return [(int) ($rows['a'] ?? 0), (int) ($rows['b'] ?? 0)];
    }
}
