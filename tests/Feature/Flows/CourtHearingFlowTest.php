<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\User;
use App\Services\Flows\Civic\CourtHearingGuide;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF3-A: the guided flow `court-hearing` (a judge on a panel holds a hearing).
 *
 *   - practice, end to end: the sample court and its filed case, accepted by the person with the
 *     panel drawn through the real F-JDG-001 (work row W-0863), the witness screen, the hearing
 *     order through the real F-JDG-011, the sample advocate filing a motion by script through the
 *     real F-ADV-002, the ruling with its reason (F-JDG-014), the deliberation order (F-JDG-012), the
 *     person's vote on the judgment (F-JDG-015) with an unlawful outcome refused first, the votes
 *     of the two sample judges by script, the decision the app counted, the check questions and
 *     the completion. The role gate and the training gate run. Then nothing stays;
 *   - real mode: a person with no seat on the court is told so before the act, is refused by the
 *     engine with the reason and the roles that may file, and the case does not move. Each judge
 *     of the panel votes once (ruling 2026-12-19); a judge of the court who does not sit on the
 *     panel is refused; the third vote makes the app count, and the majority carries.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture). The flow file, its scenario
 * and its line keys are checked in ChamberVoteFlowTest and FlowLinterTest.
 */
class CourtHearingFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts', 'matrix_identities', 'social_profiles']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_walks_a_hearing_to_its_decision_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        // The training gate is armed for the judge and for the advocate: a sample office holder is a trained one.
        $this->publishTraining('F-JDG-011');
        if (config('cga.education.gated_forms')['F-ADV-002'] !== config('cga.education.gated_forms')['F-JDG-011']) {
            $this->publishTraining('F-ADV-002');
        }
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $next = fn (string $from, string $at) => $this->postJson('/api/flows/court-hearing/next'.self::P, ['from' => $from])->assertOk()->assertJsonPath('at', $at);
        $answer = fn (string $step, array $a) => $this->putJson('/api/flows/court-hearing/answer'.self::P, ['step' => $step, 'answer' => $a])->assertOk();

        // Work row W-0863: the case before the judge is filed and has no panel. The person, a judge of
        // the court, may accept it.
        $case = $this->getJson('/api/flows/court-hearing/steps/case'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($case['may_act']);
        $this->assertFalse($case['on_panel']);
        $this->assertSame('filed', $case['case_status']);
        $this->assertSame('Sample case about a fence', $this->line($case, 'court_case')['args']['title']);
        $this->assertContains('court_panel_none', $this->keys($case));
        $this->assertContains('court_next_filed', $this->keys($case));
        $this->assertContains('court_seat_court', $this->keys($case));

        // The first act: accept the case and form its panel (F-JDG-001). The court fixes the severity.
        $next('case', 'severity');
        $answer('severity', ['value' => 'minor']);
        $next('severity', 'accept');
        $accept = $this->postJson('/api/flows/court-hearing/acts/accept'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $accept['status'], $this->told($accept));
        $this->assertSame('F-JDG-001', $accept['form']);
        $next('accept', 'panel');
        $panel = $this->getJson('/api/flows/court-hearing/steps/panel'.self::P)->assertOk()->json();
        $this->assertSame('paneled', $panel['case_status']);
        $this->assertSame(3, $panel['panel_size']);
        $this->assertTrue($panel['on_panel'], 'three seated judges: the panel is all three, the person among them');
        $this->assertSame(['n' => 3], $this->line($panel, 'court_panel')['args']);
        $this->assertContains('court_seat_panel', $this->keys($panel));
        $this->assertContains('court_next_paneled', $this->keys($panel));

        $next('panel', 'room');
        $next('room', 'witness'); // one screen says a witness speaks in the live room; no form exists for it
        $next('witness', 'open');

        // The hearing order: the real form. Then the sample advocate files a motion, by script, through the real form.
        $open = $this->postJson('/api/flows/court-hearing/acts/open'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $open['status'], $this->told($open));
        $this->assertSame('F-JDG-011', $open['form']);
        // Work row W-0891: the sample advocate then raises a hand in the court room.
        $this->assertSame([['by' => 'Sample advocate', 'status' => 'accepted'], ['by' => 'Sample advocate', 'status' => 'accepted']],
            array_map(fn ($o) => ['by' => $o['by'], 'status' => $o['status']], $open['others']), $this->told($open['others']));
        $this->assertSame(['F-ADV-002', 'court_other_hand'], [$open['others'][0]['form'], $open['others'][1]['label']]);

        // Work row W-0891: the court room as the bench sees it, and the call to the witness stand.
        $next('open', 'stand-room');
        $bench = $this->getJson('/api/flows/court-hearing/steps/stand-room'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertSame([1, true, null], [$bench['waiting'], $bench['may_act'], $bench['stand']], json_encode($bench));
        $next('stand-room', 'call-stand');
        $call = $this->postJson('/api/flows/court-hearing/acts/call-stand'.self::P)->assertOk()->json('act');
        $this->assertSame(['accepted', true], [$call['status'], $call['practice']], $this->told($call));
        $next('call-stand', 'motion');
        $docket = $this->getJson('/api/flows/court-hearing/steps/motion'.self::P)->assertOk()->json();
        $this->assertSame('heard', $docket['case_status']);
        $this->assertContains('Sample motion for more time', array_map(fn ($l) => $l['args']['title'] ?? null, $docket['lines']));
        $this->assertSame(['n' => 4], $this->line($docket, 'court_docket_count')['args']); // the case, the panel order, the hearing order, the motion

        $next('motion', 'motion-now');
        $answer('motion-now', ['value' => 'rule']);
        $next('motion-now', 'ruling');
        $answer('ruling', ['value' => 'granted']);
        $next('ruling', 'reason');
        // A ruling has a reason: the screen does not go on without it.
        $this->postJson('/api/flows/court-hearing/next'.self::P, ['from' => 'reason'])->assertStatus(422);
        $answer('reason', ['ruling_reason' => 'Two more weeks harm no party.']);
        $next('reason', 'rule');
        $rule = $this->postJson('/api/flows/court-hearing/acts/rule'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $rule['status'], $this->told($rule));

        $next('rule', 'deliberate');
        $deliberate = $this->postJson('/api/flows/court-hearing/acts/deliberate'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $deliberate['status'], $this->told($deliberate));

        // The decision (ruling 2026-12-19): each judge of the panel records a vote and the app counts.
        // An outcome that is not one of a civil case is refused with the reason; then the person's vote.
        $next('deliberate', 'outcome');
        $answer('outcome', ['value' => 'guilty']);
        $next('outcome', 'decide');
        $refused = $this->postJson('/api/flows/court-hearing/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('refused', $refused['status']);
        $this->assertStringContainsString('not a lawful civil verdict', $refused['reason']);
        $this->assertSame(['R-19', 'R-20'], $refused['who']);

        $this->postJson('/api/flows/court-hearing/back'.self::P, ['from' => 'decide'])->assertOk()->assertJsonPath('at', 'outcome');
        $answer('outcome', ['value' => 'liable']);
        $next('outcome', 'decide');
        $decide = $this->postJson('/api/flows/court-hearing/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $decide['status'], $this->told($decide));
        $this->assertSame('F-JDG-015', $decide['form']);
        // The two sample judges vote by script through the same form: one for, one against.
        $this->assertSame([['Sample judge B', 'accepted', 'F-JDG-015', 'court_other_vote_liable'], ['Sample judge C', 'accepted', 'F-JDG-015', 'court_other_vote_not_liable']],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['form'], $o['label']], $decide['others']), $this->told($decide['others']));

        $next('decide', 'decided');
        $decided = $this->getJson('/api/flows/court-hearing/steps/decided'.self::P)->assertOk()->json();
        $this->assertSame('decided', $decided['case_status']);
        $this->assertSame(['for' => 2, 'count' => 2, 'against' => 1], $this->line($decided, 'court_verdict')['args']);
        $this->assertSame(['outcome' => 'court_outcome_liable'], $this->line($decided, 'court_verdict')['keys']);
        $this->assertContains('court_next_decided', $this->keys($decided));
        // The ruling is on the docket with its word.
        $this->assertSame(['ruling' => 'court_ruling_granted'], $this->line($decided, 'court_docket_ruling')['keys']);

        // Rulings 2026-12-19, typed: the guide states the double jeopardy claim and the orders for a jury that does not agree.
        $next('decided', 'jeopardy');
        $next('jeopardy', 'jury-split');
        $next('jury-split', 'check');
        $answer('check', ['values' => ['witness' => 'live-room', 'reason' => 'reason', 'after' => 'no', 'votes' => 'two-one']])
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/court-hearing/next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/court-hearing/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true)
            ->assertJsonPath('completion.flow', 'court-hearing');

        // Nothing stays: no sample person, court, seat, case, docket entry, verdict, record or chain entry.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(0, DB::table('cases')->count());
        $this->assertSame([], array_values(array_intersect(['R-19', 'R-20', 'R-21'], app(RoleService::class)->rolesFor($ann))));
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$case, $judges] = $this->realCourt('paneled');
        $zed = $this->person('Zed');
        $q = '?subject=case:'.$case;
        $this->actingAs($zed);

        $read = $this->getJson('/api/flows/court-hearing/steps/case'.$q)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertTrue($read['offer_practice']);
        $this->assertSame(['R-19', 'R-20'], $read['who']);
        $this->assertContains('court_seat_no', $this->keys($read));
        $this->assertContains('gate_practice', $this->keys($read));

        $this->walkToOpen($q);
        $act = $this->postJson('/api/flows/court-hearing/acts/open'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertSame(['R-19', 'R-20'], $act['who']);
        $this->assertSame('paneled', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame(0, DB::table('case_filings')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-JDG-011')->where('rejected', true)->count());
        // The next screen says where the person stands; the screens of the hearing do not show.
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'open'])->assertOk()->assertJsonPath('at', 'open-refused');
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'open-refused'])->assertOk()->assertJsonPath('finished', true);

        // A judge of the panel opens the hearing for real: the case moves and the docket holds the order.
        $this->actingAs($judges['ann']);
        $this->walkToOpen($q);
        $act = $this->postJson('/api/flows/court-hearing/acts/open'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('heard', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame('F-JDG-011', DB::table('case_filings')->where('case_id', $case)->value('filing_form'));
        // A second press files nothing more.
        $this->postJson('/api/flows/court-hearing/acts/open'.$q)->assertOk()->assertJsonPath('again', true);
        $this->assertSame(1, DB::table('case_filings')->count());
    }

    public function test_each_judge_of_the_panel_votes_once_and_the_app_counts_the_judgment(): void
    {
        [$case, $judges] = $this->realCourt('deliberation');
        $guide = app(CourtHearingGuide::class);
        $vote = function (User $who, string $outcome, ?string $reason = null) use ($case): array {
            try {
                return app(ConstitutionalEngine::class)->file('F-JDG-015', $who, ['case_id' => $case, 'outcome' => $outcome, 'reason' => $reason])->recorded;
            } catch (\Throwable $e) {
                return ['refused' => $e->getMessage()];
            }
        };

        $read = $guide->read($judges['di'], ['subject' => ['id' => $case]]);
        $this->assertFalse($read['on_panel']);
        $this->assertContains('court_seat_court', array_column($read['lines'], 'key'));
        $this->assertSame(['cast' => 0, 'n' => 3], (array) $this->line($read, 'court_votes_cast')['args']);

        // A judge of the court who is not on the panel is refused. So is a person with no seat.
        $this->assertStringContainsString('panel', $vote($judges['di'], 'not-liable')['refused']);
        $this->assertArrayHasKey('refused', $vote($this->person('Zed'), 'not-liable'));
        $this->assertSame(0, DB::table('judgment_votes')->count());

        // Bo votes. The kebab-case choice of a guide is the verdict's own word. One vote decides nothing.
        $bo = $vote($judges['bo'], 'not-liable', 'The fence stands on the land of the respondent.');
        $this->assertSame(['not_liable', 1, 3, false], [$bo['outcome'], $bo['votes_cast'], $bo['panel_size'], $bo['decided']], json_encode($bo));
        $this->assertSame(0, DB::table('verdicts')->count());
        $this->assertSame('deliberation', DB::table('cases')->where('id', $case)->value('status'));
        // A judge votes once.
        $this->assertStringContainsString('votes once', $vote($judges['bo'], 'liable')['refused']);
        // An outcome of a criminal case is not a vote of a civil case.
        $this->assertStringContainsString('not a lawful civil verdict', $vote($judges['cy'], 'guilty')['refused']);

        $cy = $vote($judges['cy'], 'liable');
        $this->assertFalse($cy['decided']);
        // The third vote: the app counts. Two against (not liable), one for (liable): the majority carries.
        $ann = $vote($judges['ann'], 'not_liable');
        $this->assertSame([true, 'not_liable', 1, 2], [$ann['decided'], $ann['verdict_outcome'], $ann['votes_for'], $ann['votes_against']], json_encode($ann));
        $verdict = DB::table('verdicts')->where('case_id', $case)->sole();
        $this->assertSame(['not_liable', 'panel', 1, 2], [$verdict->outcome, $verdict->decided_by, (int) $verdict->panel_vote_for, (int) $verdict->panel_vote_against]);
        $this->assertSame('The fence stands on the land of the respondent.', $verdict->summary);
        $this->assertSame('decided', DB::table('cases')->where('id', $case)->value('status'));
        // The record shows the vote of each judge: one row and one chain entry for each.
        $this->assertSame(['liable' => 1, 'not_liable' => 2], DB::table('judgment_votes')->where('case_id', $case)->get()->countBy('outcome')->sortKeys()->all());
        $entries = DB::table('audit_log')->where('event', 'case.judgment_vote')->orderBy('seq')->get()->map(fn ($e) => json_decode((string) $e->payload, true));
        $this->assertSame([[$judges['bo']->id, 'not_liable'], [$judges['cy']->id, 'liable'], [$judges['ann']->id, 'not_liable']],
            $entries->map(fn ($p) => [$p['judge_user_id'], $p['outcome']])->all());
        // The case is decided: no vote is taken after it.
        $this->assertStringContainsString('in deliberation', $vote($judges['ann'], 'liable')['refused']);
    }

    public function test_testimony_given_in_a_hearing_is_filed_on_the_case_and_shows_in_its_docket(): void
    {
        // Operator ruling 2026-12-19 (rubric witness-testimony-record, work row W-0899): the court path.
        [$case, $judges] = $this->realCourt('paneled');
        $witness = $this->person('Wim');
        $file = function (User $who, array $payload) use ($case): array {
            try {
                return app(ConstitutionalEngine::class)->file('F-JDG-017', $who, ['case_id' => $case] + $payload)->recorded;
            } catch (\Throwable $e) {
                return ['refused' => $e->getMessage()];
            }
        };
        $said = 'The fence stood on the same line for ten years.';

        // The hearing is not open: no testimony is recorded.
        $this->assertStringContainsString('hearing of the case is open', $file($judges['ann'], ['witness_user_id' => $witness->id, 'body' => $said])['refused']);
        DB::table('cases')->where('id', $case)->update(['status' => 'heard']);
        // A judge of the court who is not on the panel does not file it. A record names the witness and holds the words.
        $this->assertStringContainsString('panel of THIS case', $file($judges['di'], ['witness_user_id' => $witness->id, 'body' => $said])['refused']);
        $this->assertStringContainsString('names the witness', $file($judges['ann'], ['body' => $said])['refused']);
        $this->assertStringContainsString('what the witness said', $file($judges['ann'], ['witness_name' => 'Wim', 'body' => ' '])['refused']);
        $this->assertSame(0, DB::table('case_filings')->count());

        $filed = $file($judges['bo'], ['witness_user_id' => $witness->id, 'body' => $said]);
        $this->assertSame(['testimony', 'Wim'], [$filed['filing_kind'] ?? null, $filed['witness_name'] ?? null], json_encode($filed));
        // On the docket of the case, with the public record every docket entry has.
        $entry = DB::table('case_filings')->where('case_id', $case)->sole();
        $this->assertSame(['F-JDG-017', 'testimony', 'Testimony of Wim', $said, 'heard'],
            [$entry->filing_form, $entry->filing_kind, $entry->title, $entry->body, $entry->accepted_at_state]);
        $record = DB::table('public_records')->where('id', $entry->record_id)->sole();
        $this->assertSame(['cases', $case, $said], [$record->subject_type, $record->subject_id, $record->body]);
        // The guide of the hearing reads the docket: the entry is in it.
        $read = app(CourtHearingGuide::class)->read($judges['ann'], ['subject' => ['id' => $case]]);
        $this->assertContains('Testimony of Wim', array_map(fn ($l) => ((array) $l['args'])['title'] ?? null, $read['lines']));
        // A witness with no account on this box is named in words.
        $this->assertSame('Testimony of Ms Orchard', DB::table('case_filings')->where('id', $file($judges['cy'], ['witness_name' => 'Ms Orchard', 'body' => 'I saw it.'])['filing_id'])->value('title'));
    }

    /**
     * A real appointed court with four seated judges and one civil case. Ann, Bo and Cy sit on its
     * panel; Di is a judge of the court and is not on the panel.
     *
     * @return array{string, array<string, User>}
     */
    /** Real mode: the case screen, the stage (the case has its panel), the room and the witness screens. */
    private function walkToOpen(string $q): void
    {
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'case'])->assertOk()->assertJsonPath('at', 'intake');
        $this->putJson('/api/flows/court-hearing/answer'.$q, ['step' => 'intake', 'answer' => ['value' => 'formed']])->assertOk();
        foreach (['intake', 'room', 'witness'] as $from) {
            $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => $from])->assertOk();
        }
    }

    /**
     * Work row W-0863, real mode: a judge of the court accepts a filed case through the guide. The
     * real F-JDG-001 draws a panel of three from the four seated judges and the case is paneled.
     */
    public function test_real_mode_a_judge_of_the_court_accepts_a_filed_case_and_the_panel_forms(): void
    {
        [$case, $judges] = $this->realCourt('filed', false);
        $q = '?subject=case:'.$case;
        $this->actingAs($judges['di']);
        $read = $this->getJson('/api/flows/court-hearing/steps/case'.$q)->assertOk()->json();
        $this->assertTrue($read['may_act'], $this->told($read));
        $this->assertSame('filed', $read['case_status']);
        $this->assertContains('court_next_filed', $this->keys($read));

        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'case'])->assertOk()->assertJsonPath('at', 'intake');
        $this->putJson('/api/flows/court-hearing/answer'.$q, ['step' => 'intake', 'answer' => ['value' => 'new']])->assertOk();
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'intake'])->assertOk()->assertJsonPath('at', 'severity');
        $this->putJson('/api/flows/court-hearing/answer'.$q, ['step' => 'severity', 'answer' => ['value' => 'minor']])->assertOk();
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'severity'])->assertOk()->assertJsonPath('at', 'accept');
        $act = $this->postJson('/api/flows/court-hearing/acts/accept'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('paneled', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame('minor', DB::table('cases')->where('id', $case)->value('court_severity'));
        $panel = DB::table('panels')->where('case_id', $case)->first();
        $this->assertSame(3, (int) $panel->size);
        $this->assertSame(3, DB::table('panel_judges')->where('panel_id', $panel->id)->where('status', 'seated')->count());
        $this->assertSame('F-JDG-001', DB::table('case_filings')->where('case_id', $case)->value('filing_form'));
        $this->assertGreaterThanOrEqual(1, DB::table('audit_log')->where('ref', 'F-JDG-001')->where('rejected', false)->count());

        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'accept'])->assertOk()->assertJsonPath('at', 'panel');
        $read = $this->getJson('/api/flows/court-hearing/steps/panel'.$q)->assertOk()->json();
        $this->assertSame(['n' => 3], $this->line($read, 'court_panel')['args']);
        $this->assertContains('court_next_paneled', $this->keys($read));
    }

    /**
     * W-0863: the severity choice offers every severity F-JDG-001 takes. The option value
     * constitutional-major is filed as constitutional_major, and the whole court sits (en banc):
     * four seated judges give a bench of three, kept odd.
     */
    public function test_real_mode_a_constitutional_question_is_filed_as_constitutional_major_and_the_whole_court_sits(): void
    {
        [$case, $judges] = $this->realCourt('filed', false);
        $q = '?subject=case:'.$case;
        $this->actingAs($judges['ann']);
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'case'])->assertOk()->assertJsonPath('at', 'intake');
        $this->putJson('/api/flows/court-hearing/answer'.$q, ['step' => 'intake', 'answer' => ['value' => 'new']])->assertOk();
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'intake'])->assertOk()->assertJsonPath('at', 'severity');
        $this->putJson('/api/flows/court-hearing/answer'.$q, ['step' => 'severity', 'answer' => ['value' => 'constitutional-major']])->assertOk();
        $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => 'severity'])->assertOk()->assertJsonPath('at', 'accept');
        $act = $this->postJson('/api/flows/court-hearing/acts/accept'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('constitutional_major', DB::table('cases')->where('id', $case)->value('court_severity'));
        $panel = DB::table('panels')->where('case_id', $case)->first();
        $this->assertSame(3, (int) $panel->size);
        $this->assertTrue((bool) $panel->is_en_banc);
    }

    private function realCourt(string $status, bool $withPanel = true): array
    {
        $place = (string) Str::uuid();
        $court = (string) Str::uuid();
        $case = (string) Str::uuid();
        $panel = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        $judges = [];
        $seats = [];
        foreach (['ann', 'bo', 'cy', 'di'] as $i => $name) {
            $judges[$name] = $this->person(ucfirst($name));
            $seats[$name] = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seats[$name], 'judiciary_id' => $court, 'user_id' => $judges[$name]->id, 'seat_number' => $i + 1, 'status' => 'seated']);
        }
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'kind' => 'civil',
            'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-IND-017', 'status' => $status, 'panel_id' => $withPanel ? $panel : null]);
        if (! $withPanel) {
            return [$case, $judges];
        }
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => 3, 'severity_basis' => 'minor',
            'presiding_judge_seat_id' => $seats['ann'], 'status' => 'seated']);
        foreach (['ann', 'bo', 'cy'] as $name) {
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seats[$name],
                'user_id' => $judges[$name]->id, 'is_presiding' => $name === 'ann', 'status' => 'seated']);
        }

        return [$case, $judges];
    }
}
