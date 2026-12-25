<?php

namespace App\Services\Flows\Civic;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\JudicialSeat;
use App\Models\Jury;
use App\Models\JuryMember;
use App\Models\PanelJudge;
use App\Models\User;
use App\Models\Verdict;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\JurorScreening;
use App\Services\Judiciary\JuryVotes;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Rooms\LiveFloorService;
use App\Services\Rooms\RoomFloorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Lane GF6-A: what the court room guides read, and their acts that are not forms. The guides are
 * resources/flows/jury-service.json, witness-testimony.json, judge-verdict.json and file-appeal.json.
 * Lines are keys of the catalogue c_flow_court2 (ChamberVoteGuide::line); the screen is Crt2Facts.
 *
 * Reads (each takes the run's subject, a case):
 *   jury.summons   the person's summons on the case's jury: the draw, the person's screening stage,
 *                  the stage of the case, the deliberation room, the jury's verdict, or when the
 *                  jurors do not agree, that no verdict is recorded and the three orders of a judge
 *                  (F-JDG-018, work row W-0863). With no case
 *                  named: the person's open summonses, each with a link that starts this guide.
 *   witness.room   the court room of the case: open or closed, the person's hand, the witness stand.
 *   verdict.case   the case for a judge: its stage, where the person sits, the verdict and its
 *                  finding, and whether an appeal is open now.
 *   appeal.case    the case for a party: the verdict, whether the person is a party, whether an
 *                  appeal is open now, and the appeals already filed.
 *
 * Acts (each takes the same steps, in the same order, as the page that offers the act today):
 *   jury.screening  the juror's own answers to the five conflict questions (JurorController::screening,
 *                   through the one owner JurorScreening). Not a form: a record the court reads.
 *   jury.vote       a seated juror records a vote on the verdict (JurorController::vote, the same
 *                   owner JuryVotes): the case in deliberation, the juror seated, an alternate
 *                   refused. When every seated juror has voted and all agree, the app records the
 *                   verdict of the jury through CaseService::recordVerdict (ruling 2026-12-19).
 *   witness.hand    a hand raised in the court room (RoomFloorController, action raise).
 *   witness.stand   the presiding judge places a waiting person on the witness stand
 *                   (RoomFloorController, action witness). The sample judge does it by script.
 *
 * The orders of the court (F-JDG-011, 012) and the appeal (F-IND-027) are forms and go through
 * the engine. This class adds no rule and removes none.
 */
final class CourtRoomGuide
{
    public const ENTRIES = 3;

    /** The read and act ids of this guide. */
    public const IDS = ['jury.summons', 'jury.screening', 'jury.vote', 'witness.room', 'witness.hand', 'witness.stand', 'verdict.case', 'appeal.case',
        'court.floor', 'court.call'];

    /** Work row W-0891: the line keys of the judge's view of the court room (catalogue c_flow_civic_a). */
    public const FLOOR_KEYS = ['court_fl_none', 'court_fl_closed', 'court_fl_waiting', 'court_fl_first', 'court_fl_stand', 'court_fl_stand_none',
        'court_fl_you_preside', 'court_fl_not_presiding', 'court_fl_next_call', 'court_fl_next_hear', 'court_fl_next_wait'];

    public function __construct(private readonly CaseService $cases) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'jury.summons' => $this->summons($holder, $payload),
            'jury.screening' => $this->screening($holder, $payload),
            'jury.vote' => $this->juryVote($holder, $payload),
            'witness.room' => $this->room($holder, $payload),
            'witness.hand' => $this->floor($holder, $payload, 'raise'),
            'witness.stand' => $this->floor($holder, $payload, 'witness'),
            'court.floor' => $this->benchView($holder, $payload),
            'court.call' => $this->callStand($holder, $payload),
            'verdict.case' => $this->judgeCase($holder, $payload),
            'appeal.case' => $this->appealCase($holder, $payload),
        };
    }

    // ------------------------------------------------------------------ the shared lines

    private static function line(string $key, array $args = [], array $keys = []): array
    {
        return ChamberVoteGuide::line($key, $args, $keys);
    }

    private function caseOf(mixed $id): ?CourtCase
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? CourtCase::query()->find($id) : null;
    }

    /** The subject case of a read, or of an act payload. */
    private function subject(array $payload): ?CourtCase
    {
        return $this->caseOf($payload['subject']['id'] ?? $payload['case_id'] ?? null);
    }

    /** The case, its court and its stage. */
    private function caseLines(CourtCase $case): array
    {
        $lines = [self::line('cr_case', ['title' => (string) $case->title, 'docket' => (string) $case->docket_no])];
        $court = DB::table('judiciaries')->where('id', $case->judiciary_id)->value('court_name');
        if ($court !== null) {
            $lines[] = self::line('cr_court', ['court' => (string) $court]);
        }
        if (in_array($case->status, CourtHearingGuide::STATES, true)) {
            $lines[] = self::line('cr_state_'.$case->status);
        }

        return $lines;
    }

    /** The verdict line, with its finding when the panel wrote one. */
    private function verdictLines(CourtCase $case): array
    {
        $v = Verdict::query()->where('case_id', (string) $case->id)->first();
        if ($v === null || ! in_array((string) $v->outcome, self::OUTCOMES, true)) {
            return [];
        }
        $lines = [$v->decided_by === Verdict::BY_JURY
            ? self::line('cr_verdict_jury', [], ['outcome' => 'cr_outcome_'.$v->outcome])
            : self::line('cr_verdict_panel', ['for' => (int) $v->panel_vote_for, 'count' => (int) $v->panel_vote_for, 'against' => (int) $v->panel_vote_against], ['outcome' => 'cr_outcome_'.$v->outcome])];
        if (is_string($v->summary) && trim($v->summary) !== '') {
            $lines[] = self::line('cr_finding', ['text' => trim($v->summary)]);
        }
        if ($v->double_jeopardy_flag) {
            $lines[] = self::line('cr_double_jeopardy');
        }

        return $lines;
    }

    public const OUTCOMES = ['guilty', 'not_guilty', 'liable', 'not_liable', 'dismissed', 'for_petitioner', 'for_respondent'];

    private function tag(): array
    {
        return Rehearsal::open() ? ['practice' => true] : [];
    }

    private function refused(string $service, string $reason, ?string $citation = null, array $who = []): array
    {
        return ['service' => $service, 'status' => 'refused', 'reason' => $reason, 'citation' => $citation, 'who' => $who];
    }

    // ------------------------------------------------------------------ jury-service

    private function memberOf(CourtCase $case, ?User $user): ?JuryMember
    {
        if ($user === null) {
            return null;
        }
        $jury = Jury::query()->where('case_id', (string) $case->id)->whereNull('deleted_at')->first();

        return $jury === null ? null : JuryMember::query()->where('jury_id', (string) $jury->id)
            ->where('user_id', (string) $user->getKey())->whereNull('deleted_at')->first();
    }

    private function summons(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload);
        if ($case === null) {
            return $this->mySummonses($holder) + $this->tag();
        }
        $lines = $this->caseLines($case);
        $member = $this->memberOf($case, $holder->user);
        $jury = $member?->jury;
        $links = [];
        if ($member === null || $jury === null) {
            $lines[] = self::line('cr_jy_none');
            $lines[] = self::line('cr_try_practice');

            return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => [], 'found' => true, 'may_act' => false,
                'why' => 'none', 'offer_practice' => ! Rehearsal::open()] + $this->tag();
        }
        $lines[] = self::line('cr_jy_drawn', ['pool' => (int) $jury->pool_size, 'seats' => (int) $jury->seats, 'count' => (int) $jury->seats, 'alternates' => (int) $jury->alternates]);
        $lines[] = self::line('cr_jy_seat_'.($member->seat_kind === JuryMember::SEAT_ALTERNATE ? 'alternate' : 'juror'));
        $lines[] = self::line('cr_jy_status_'.$member->screening_status);
        $room = $case->status === CourtCase::STATUS_DELIBERATION;
        $lines[] = self::line($room ? 'cr_jy_room_open' : 'cr_jy_room_closed');
        // Ruling 2026-12-19: each seated juror records a vote; the app computes the verdict.
        $votes = app(JuryVotes::class);
        $mayVote = $room && $member->screening_status === JuryMember::SCREENING_EMPANELED && $member->seat_kind === JuryMember::SEAT_JUROR;
        if ($room && $jury->status !== Jury::STATUS_VOIR_DIRE) {
            $count = $votes->count($jury);
            $lines[] = self::line('cr_jy_votes', ['cast' => $count['votes_cast'], 'n' => $count['seated']]);
            if ($mayVote) {
                $lines[] = self::line($votes->voteOf($member) === null ? 'cr_jy_vote_open' : 'cr_jy_voted');
            }
            // Work row W-0863 (row W-0981): a jury that does not agree. No verdict is recorded, the
            // count says how many voted and never how each voted, and the three orders of a judge of
            // the panel (F-JDG-018: more time, a new jury, an end with no verdict) are named.
            if ($count['not_agreed']) {
                array_push($lines, self::line('cr_jy_not_agreed'), self::line('cr_jy_orders'),
                    self::line('cr_jy_order_more_time'), self::line('cr_jy_order_new_jury'), self::line('cr_jy_order_end'));
            }
        }
        array_push($lines, ...$this->verdictLines($case));
        if (! Rehearsal::open()) {
            $links[] = ['key' => 'cr_link_summons', 'href' => '/judiciary/jury/'.$member->id];
        }
        $open = app(JurorScreening::class)->isOpen($member);

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'found' => true, 'may_act' => $open,
            'why' => $open ? null : 'closed', 'offer_practice' => false, 'case_status' => (string) $case->status,
            'screening' => (string) $member->screening_status, 'may_vote' => $mayVote] + $this->tag();
    }

    /** No case named: the person's summonses on a jury that is not discharged. */
    private function mySummonses(FlowHolder $holder): array
    {
        $rows = $holder->user === null || Rehearsal::open() ? collect() : JuryMember::query()
            ->where('user_id', (string) $holder->userId())->whereIn('screening_status', JuryMember::ACTIVE_SCREENING_STATUSES)
            ->whereNull('deleted_at')->with('jury.case')->limit(5)->get();
        $links = [];
        foreach ($rows as $m) {
            if ($m->jury?->case !== null) {
                $links[] = ['key' => 'cr_link_case', 'args' => ['title' => (string) $m->jury->case->title], 'href' => '/flows/jury-service?subject=case:'.$m->jury->case->id];
            }
        }
        $lines = $links === [] ? [self::line('cr_jy_none_any'), self::line('cr_try_practice')] : [self::line('cr_jy_choose', ['n' => count($links)])];

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'found' => false, 'may_act' => false,
            'why' => 'none', 'offer_practice' => $links === []];
    }

    private function screening(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload);
        $member = $case === null ? null : $this->memberOf($case, $holder->user);
        if ($member === null) {
            return $this->refused('jury.screening', __('You can answer only your own jury screening.'), 'Art. IV §4', ['R-22']);
        }
        $screen = app(JurorScreening::class);
        if (! $screen->isOpen($member)) {
            return $this->refused('jury.screening', __('Screening is closed for this summons. Voir dire has moved on.'), 'Art. IV §4', ['R-22']);
        }
        $out = $screen->record($member, $holder->user, $payload);

        return ['service' => 'jury.screening', 'status' => 'accepted', 'flagged' => $out['flagged'], 'who' => ['R-22']];
    }

    /** Ruling 2026-12-19: a seated juror records a vote; the app computes the verdict of the jury. */
    private function juryVote(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload) ?? $this->caseOf($payload['case_id'] ?? null);
        $member = $case === null ? null : $this->memberOf($case, $holder->user);
        if ($member === null) {
            return $this->refused('jury.vote', __('You hold no seat on the jury of this case.'), 'Art. IV §4', ['R-22']);
        }
        try {
            $out = app(JuryVotes::class)->cast($member, $holder->user, (string) ($payload['outcome'] ?? ''));
        } catch (ConstitutionalViolation $e) {
            return $this->refused('jury.vote', $e->getMessage(), $e->citationForAPerson(), ['R-22']);
        }

        return ['service' => 'jury.vote', 'status' => 'accepted', 'votes_cast' => $out['votes_cast'], 'seated' => $out['seated'],
            'decided' => $out['decided'], 'outcome' => $out['outcome'], 'who' => ['R-22']];
    }

    // ------------------------------------------------------------------ witness-testimony

    private function handleOf(User $user): string
    {
        return app(MatrixPostingGateService::class)->matrixUserId($user);
    }

    private function room(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload);
        if ($case === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cr_wt_none'), self::line('cr_try_practice')], 'links' => [],
                'found' => false, 'may_act' => false, 'why' => 'none', 'offer_practice' => ! Rehearsal::open()] + $this->tag();
        }
        $lines = $this->caseLines($case);
        $open = ! in_array($case->status, CourtCase::TERMINAL_STATUSES, true);
        $lines[] = self::line($open ? 'cr_wt_room_open' : 'cr_wt_room_closed');
        $state = ['queue' => [], 'activeWitness' => null];
        if ($open) {
            $floor = app(LiveFloorService::class);
            $state = $floor->state($floor->key('case', (string) $case->id));
        }
        $mine = $holder->user !== null && $open ? $this->handleOf($holder->user) : null;
        if ($mine !== null && ($state['activeWitness'] ?? null) === $mine) {
            $lines[] = self::line('cr_wt_on_stand');
            // Work row W-0891: the stand view. It shows the moment a judge puts the person on the stand.
            $lines[] = self::line('cr_wt_stand_now');
        } elseif ($mine !== null && in_array($mine, array_column((array) $state['queue'], 'handle'), true)) {
            $lines[] = self::line('cr_wt_hand_up');
        } elseif ($open) {
            $lines[] = self::line('cr_wt_waiting_none', ['n' => count((array) $state['queue'])]);
        }
        // Ruling 2026-12-19: the testimony of the hearing is kept on the docket of the case.
        $kept = \App\Models\CaseFiling::query()->where('case_id', (string) $case->id)->where('filing_kind', \App\Models\CaseFiling::KIND_TESTIMONY)->count();
        $lines[] = self::line('cr_wt_kept', ['n' => $kept]);
        $links = Rehearsal::open() ? [] : [['key' => 'cr_link_room', 'href' => '/rooms/court/'.$case->id]];

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'found' => true, 'may_act' => $open && $holder->user !== null,
            'why' => $open ? null : 'closed', 'offer_practice' => false, 'case_status' => (string) $case->status,
            'on_stand' => $mine !== null && ($state['activeWitness'] ?? null) === $mine]
            // Work row W-0891 (FlowLive): a person on the stand is on the stand step of the guide.
            + ($mine !== null && ($state['activeWitness'] ?? null) === $mine ? ['go' => 'stand'] : []) + $this->tag();
    }

    // ------------------------------------------------------------------ court-hearing: the witness stand (work row W-0891)

    /** The court room as the bench sees it: the people who wait, the stand, and the judge's next step. */
    private function benchView(FlowHolder $holder, array $payload): array
    {
        $base = ['status' => 'read', 'words' => '', 'links' => [], 'who' => ['R-19', 'R-20']];
        $case = $this->subject($payload);
        if ($case === null) {
            return $base + ['found' => false, 'may_act' => false, 'lines' => [self::line('court_fl_none')]] + $this->tag();
        }
        if (in_array($case->status, CourtCase::TERMINAL_STATUSES, true)) {
            return $base + ['found' => true, 'may_act' => false, 'waiting' => 0, 'stand' => null, 'lines' => [self::line('court_fl_closed')]] + $this->tag();
        }
        $this->practicePresides($case, $holder);
        $view = app(RoomFloorService::class)->view('court', (string) $case->id, $holder->user);
        $names = (array) $view['displayNames'];
        $name = fn (?string $h) => $h === null ? '' : (string) ($names[$h] ?? $h);
        $queue = (array) $view['queue'];
        $stand = $view['activeWitness'] ?? null;
        $lines = [self::line('court_fl_waiting', ['n' => count($queue)])];
        if ($queue !== []) {
            $lines[] = self::line('court_fl_first', ['name' => $name($queue[0]['handle'])]);
        }
        $lines[] = $stand !== null ? self::line('court_fl_stand', ['name' => $name($stand)]) : self::line('court_fl_stand_none');
        $lines[] = self::line($view['canPreside'] ? 'court_fl_you_preside' : 'court_fl_not_presiding');
        $lines[] = self::line($stand !== null ? 'court_fl_next_hear' : ($queue !== [] ? 'court_fl_next_call' : 'court_fl_next_wait'),
            $stand !== null ? ['name' => $name($stand)] : ($queue !== [] ? ['name' => $name($queue[0]['handle'])] : []));

        return $base + ['found' => true, 'may_act' => (bool) $view['canPreside'] && $queue !== [], 'waiting' => count($queue),
            'stand' => $stand !== null ? $name($stand) : null, 'lines' => $lines] + $this->tag();
    }

    /**
     * In a practice run the person presides. The draw of a real panel names its presiding judge;
     * the sample panel of a practice gives that seat to the person, so the practice shows the call.
     * This changes sample rows only, inside the rehearsal, and only for a seated judge of the panel.
     */
    private function practicePresides(CourtCase $case, FlowHolder $holder): void
    {
        if (! Rehearsal::open() || $holder->user === null) {
            return;
        }
        $mine = PanelJudge::query()->whereHas('panel', fn ($q) => $q->where('case_id', (string) $case->id)->where('status', 'seated'))
            ->where('user_id', (string) $holder->user->getKey())->where('status', PanelJudge::STATUS_SEATED)->first();
        if ($mine === null || $mine->is_presiding) {
            return;
        }
        DB::table('panel_judges')->where('panel_id', $mine->panel_id)->update(['is_presiding' => false]);
        DB::table('panel_judges')->where('id', $mine->id)->update(['is_presiding' => true]);
        DB::table('panels')->where('id', $mine->panel_id)->update(['presiding_judge_seat_id' => $mine->judicial_seat_id]);
    }

    /** The presiding judge puts the first person who waits on the witness stand (RoomFloorService, action witness). */
    private function callStand(FlowHolder $holder, array $payload): array
    {
        $case = $this->caseOf($payload['case_id'] ?? null);
        if ($case === null || $holder->user === null) {
            return $this->refused('court.call', __('Unknown case.'));
        }
        $this->practicePresides($case, $holder);
        $floor = app(LiveFloorService::class);
        $first = in_array($case->status, CourtCase::TERMINAL_STATUSES, true) ? null
            : ($floor->state($floor->key('case', (string) $case->id))['queue'][0]['handle'] ?? null);
        if ($first === null) {
            return $this->refused('court.call', __('Nobody waits in this court room now.'), null, ['R-19', 'R-20']);
        }

        return ['service' => 'court.call'] + $this->floor($holder, ['case_id' => (string) $case->id, 'handle' => $first], 'witness');
    }

    /** A floor action of the court room, with the route's own gates (RoomFloorService::act). */
    private function floor(FlowHolder $holder, array $payload, string $action): array
    {
        $service = $action === 'raise' ? 'witness.hand' : 'witness.stand';
        $case = $this->caseOf($payload['case_id'] ?? null);
        if ($case === null || $holder->user === null) {
            return $this->refused($service, __('Unknown case.'));
        }
        $handle = $action === 'witness' ? (is_string($payload['handle'] ?? null) ? $payload['handle'] : null) : null;
        try {
            app(RoomFloorService::class)->act('court', (string) $case->id, $holder->user, $action, $handle);
        } catch (HttpExceptionInterface $e) {
            return $this->refused($service, $e->getMessage() !== '' ? $e->getMessage() : __('This institution is closed for live floor actions.'), null,
                $action === 'witness' ? ['R-19', 'R-20'] : ['R-01']);
        } catch (ValidationException $e) {
            return $this->refused($service, (string) collect($e->errors())->flatten()->first());
        }

        return ['service' => $service, 'status' => 'accepted'];
    }

    // ------------------------------------------------------------------ judge-verdict

    /** Where the person sits for this case: on its panel, on its court only, or on neither. */
    private function seatOf(CourtCase $case, ?User $user): string
    {
        if ($user === null) {
            return 'none';
        }
        $seat = JudicialSeat::query()->where('judiciary_id', (string) $case->judiciary_id)->where('user_id', (string) $user->getKey())
            ->where('status', JudicialSeat::STATUS_SEATED)->whereNull('deleted_at')->first();
        if ($seat === null) {
            return 'none';
        }
        $panel = $case->panel;
        $on = $panel !== null && PanelJudge::query()->where('panel_id', (string) $panel->id)->where('judicial_seat_id', (string) $seat->id)
            ->where('status', PanelJudge::STATUS_SEATED)->whereNull('deleted_at')->exists();

        return $on ? 'panel' : 'court';
    }

    private function judgeCase(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload);
        if ($case === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cr_jv_none'), self::line('cr_try_practice')], 'links' => [],
                'found' => false, 'may_act' => false, 'why' => 'none', 'offer_practice' => ! Rehearsal::open()] + $this->tag();
        }
        $lines = $this->caseLines($case);
        $panel = $case->panel;
        $lines[] = $panel !== null ? self::line('cr_panel', ['n' => (int) $panel->size]) : self::line('cr_panel_none');
        array_push($lines, ...$this->verdictLines($case));
        $next = [CourtCase::STATUS_HEARD => 'cr_jv_next_heard', CourtCase::STATUS_DELIBERATION => 'cr_jv_next_deliberation',
            CourtCase::STATUS_DECIDED => 'cr_jv_next_decided', CourtCase::STATUS_SENTENCED => 'cr_jv_next_decided'][$case->status] ?? null;
        if ($next !== null) {
            $lines[] = self::line($next);
        }
        $where = $this->seatOf($case, $holder->user);
        // Ruling 2026-12-19: each judge of the panel records a vote; the app counts them.
        if ($case->status === CourtCase::STATUS_DELIBERATION && $case->jury_id === null) {
            $votes = app(\App\Services\Judiciary\JudgmentVotes::class)->count($case);
            $lines[] = self::line('cr_jv_votes', ['cast' => $votes['cast'], 'n' => $votes['size']]);
            $mine = $holder->user === null ? null : collect($votes['rows'])->firstWhere('user_id', (string) $holder->userId());
            if ($mine !== null && $mine['outcome'] !== null) {
                $lines[] = self::line('cr_jv_voted');
            }
        }
        $lines[] = self::line('cr_seat_'.$where);
        if ($where === 'none') {
            $lines[] = self::line('cr_try_practice');
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => [], 'found' => true, 'may_act' => $where === 'panel',
            'why' => $where === 'panel' ? null : 'no_seat', 'offer_practice' => $where !== 'panel' && ! Rehearsal::open(),
            'case_status' => (string) $case->status, 'panel_size' => $panel !== null ? (int) $panel->size : null] + $this->tag();
    }

    // ------------------------------------------------------------------ file-appeal

    private function appealCase(FlowHolder $holder, array $payload): array
    {
        $case = $this->subject($payload);
        if ($case === null) {
            return ['status' => 'read', 'words' => '', 'lines' => [self::line('cr_ap_none'), self::line('cr_try_practice')], 'links' => [],
                'found' => false, 'may_act' => false, 'why' => 'none', 'offer_practice' => ! Rehearsal::open()] + $this->tag();
        }
        $lines = $this->caseLines($case);
        array_push($lines, ...$this->verdictLines($case));
        $party = $holder->user !== null && CaseParty::query()->where('case_id', (string) $case->id)
            ->where('party_user_id', (string) $holder->userId())->where('status', CaseParty::STATUS_ACTIVE)->exists();
        $lines[] = self::line($party ? 'cr_ap_party' : 'cr_ap_not_party');
        // Ruling 2026-12-19 (appeal-time-limit): the time to appeal a closed case is a setting. No limit by default.
        $period = app(\App\Services\Judiciary\AppealPeriod::class);
        $last = $period->lastDay($case);
        $ended = $period->hasEnded($case);
        $open = in_array($case->status, CaseService::APPEALABLE_STATUSES, true) && ! $ended;
        $lines[] = $ended
            ? self::line('cr_ap_time_ended', ['date' => $last->toDateString(), 'days' => (int) $period->daysFor($case), 'count' => (int) $period->daysFor($case)])
            : self::line($open ? 'cr_ap_open' : match ($case->status) {
                CourtCase::STATUS_APPEALED => 'cr_ap_appealed',
                // Row W-1009: the appeal ended and the verdict is in force.
                CourtCase::STATUS_VERDICT_STANDS => 'cr_ap_stands',
                default => 'cr_ap_closed',
            });
        if ($open && $last !== null) {
            $lines[] = self::line('cr_ap_last_day', ['date' => $last->toDateString(), 'days' => (int) $period->daysFor($case), 'count' => (int) $period->daysFor($case)]);
        }
        $links = [];
        foreach (CourtCase::query()->where('appeal_of_case_id', (string) $case->id)->orderBy('created_at')->limit(self::ENTRIES)->get() as $a) {
            // En banc: the same court hears the appeal (AppealFiling, no seated court above).
            $lines[] = self::line((string) $a->judiciary_id === (string) $case->judiciary_id ? 'cr_ap_filed_en_banc' : 'cr_ap_filed_parent', ['docket' => (string) $a->docket_no]);
            if (! Rehearsal::open()) {
                $links[] = ['key' => 'cr_link_case', 'args' => ['title' => (string) $a->docket_no], 'href' => '/cases/'.$a->id];
            }
        }
        $may = $party && $open;
        if (! $may && ! Rehearsal::open()) {
            $lines[] = self::line('cr_try_practice');
        }

        return ['status' => 'read', 'words' => '', 'lines' => $lines, 'links' => $links, 'found' => true, 'may_act' => $may,
            'why' => $may ? null : ($party ? 'closed' : 'none'), 'offer_practice' => ! $may && ! Rehearsal::open(),
            'case_status' => (string) $case->status, 'party' => $party] + $this->tag();
    }
}
