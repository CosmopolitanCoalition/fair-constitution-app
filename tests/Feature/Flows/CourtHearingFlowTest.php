<?php

namespace Tests\Feature\Flows;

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
 *   - practice, end to end: the sample court and its paneled case, the witness screen, the hearing
 *     order through the real F-JDG-011, the sample advocate filing a motion by script through the
 *     real F-ADV-002, the ruling with its reason (F-JDG-014), the deliberation order (F-JDG-012), a
 *     panel count that does not sum refused with the reason, the decision recorded, the check
 *     questions and the completion. The role gate and the training gate run. Then nothing stays;
 *   - real mode: a person with no seat on the court is told so before the act, is refused by the
 *     engine with the reason and the roles that may file, and the case does not move. A judge of
 *     the court who does not sit on the panel cannot record its decision.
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
        $this->bootCivic(['cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts']);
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

        // The case before the judge: paneled, a panel of three, the person sits on it.
        $case = $this->getJson('/api/flows/court-hearing/steps/case'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($case['may_act']);
        $this->assertTrue($case['on_panel']);
        $this->assertSame('paneled', $case['case_status']);
        $this->assertSame('Sample case about a fence', $this->line($case, 'court_case')['args']['title']);
        $this->assertSame(['n' => 3], $this->line($case, 'court_panel')['args']);
        $this->assertContains('court_seat_panel', $this->keys($case));

        $next('case', 'room');
        $next('room', 'witness'); // one screen says a witness speaks in the live room; no form exists for it
        $next('witness', 'open');

        // The hearing order: the real form. Then the sample advocate files a motion, by script, through the real form.
        $open = $this->postJson('/api/flows/court-hearing/acts/open'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $open['status'], $this->told($open));
        $this->assertSame('F-JDG-011', $open['form']);
        $this->assertSame([['by' => 'Sample advocate', 'status' => 'accepted', 'form' => 'F-ADV-002']],
            array_map(fn ($o) => ['by' => $o['by'], 'status' => $o['status'], 'form' => $o['form']], $open['others']), $this->told($open['others']));

        $next('open', 'motion');
        $docket = $this->getJson('/api/flows/court-hearing/steps/motion'.self::P)->assertOk()->json();
        $this->assertSame('heard', $docket['case_status']);
        $this->assertContains('Sample motion for more time', array_map(fn ($l) => $l['args']['title'] ?? null, $docket['lines']));
        $this->assertSame(['n' => 3], $this->line($docket, 'court_docket_count')['args']); // the case, the hearing order, the motion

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

        // The decision. A count that does not sum to the panel is refused with the reason; then the right count.
        $next('deliberate', 'votes');
        $answer('votes', ['panel_vote_for' => 2, 'panel_vote_against' => 2]);
        $next('votes', 'outcome');
        $answer('outcome', ['value' => 'liable']);
        $next('outcome', 'decide');
        $refused = $this->postJson('/api/flows/court-hearing/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('refused', $refused['status']);
        $this->assertStringContainsString('must sum to the panel size of 3', $refused['reason']);
        $this->assertSame(['R-19', 'R-20'], $refused['who']);

        $this->postJson('/api/flows/court-hearing/back'.self::P, ['from' => 'decide'])->assertOk();
        $this->postJson('/api/flows/court-hearing/back'.self::P, ['from' => 'outcome'])->assertOk()->assertJsonPath('at', 'votes');
        $answer('votes', ['panel_vote_for' => 2, 'panel_vote_against' => 1]);
        $next('votes', 'outcome');
        $next('outcome', 'decide');
        $decide = $this->postJson('/api/flows/court-hearing/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $decide['status'], $this->told($decide));
        $this->assertSame('liable', $decide['outcome']);

        $next('decide', 'decided');
        $decided = $this->getJson('/api/flows/court-hearing/steps/decided'.self::P)->assertOk()->json();
        $this->assertSame('decided', $decided['case_status']);
        $this->assertSame(['for' => 2, 'against' => 1], $this->line($decided, 'court_verdict')['args']);
        $this->assertSame(['outcome' => 'court_outcome_liable'], $this->line($decided, 'court_verdict')['keys']);
        $this->assertContains('court_next_decided', $this->keys($decided));
        // The ruling is on the docket with its word.
        $this->assertSame(['ruling' => 'court_ruling_granted'], $this->line($decided, 'court_docket_ruling')['keys']);

        $next('decided', 'check');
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

        foreach (['case', 'room', 'witness'] as $from) {
            $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => $from])->assertOk();
        }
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
        foreach (['case', 'room', 'witness'] as $from) {
            $this->postJson('/api/flows/court-hearing/next'.$q, ['from' => $from])->assertOk();
        }
        $act = $this->postJson('/api/flows/court-hearing/acts/open'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('heard', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame('F-JDG-011', DB::table('case_filings')->where('case_id', $case)->value('filing_form'));
        // A second press files nothing more.
        $this->postJson('/api/flows/court-hearing/acts/open'.$q)->assertOk()->assertJsonPath('again', true);
        $this->assertSame(1, DB::table('case_filings')->count());
    }

    public function test_a_judge_of_the_court_who_is_not_on_the_panel_cannot_record_its_decision(): void
    {
        [$case, $judges] = $this->realCourt('deliberation');
        $guide = app(CourtHearingGuide::class);
        $payload = ['case_id' => $case, 'outcome' => 'not-liable', 'panel_vote_for' => 1, 'panel_vote_against' => 2];

        $read = $guide->read($judges['di'], ['subject' => ['id' => $case]]);
        $this->assertTrue($read['may_act']);
        $this->assertFalse($read['on_panel']);
        $this->assertContains('court_seat_court', array_column($read['lines'], 'key'));

        $off = $guide->verdict($judges['di'], $payload);
        $this->assertSame('refused', $off['status']);
        $this->assertNotSame('', trim((string) $off['reason']));
        $none = $guide->verdict($this->person('Zed'), $payload);
        $this->assertSame('refused', $none['status']);
        $this->assertSame(0, DB::table('verdicts')->count());
        $this->assertSame('deliberation', DB::table('cases')->where('id', $case)->value('status'));

        // A judge of the panel records it. The kebab-case choice is the verdict's own word.
        $on = $guide->verdict($judges['bo'], $payload);
        $this->assertSame('accepted', $on['status'], $this->told($on));
        $verdict = DB::table('verdicts')->where('case_id', $case)->sole();
        $this->assertSame(['not_liable', 'panel', 1, 2], [$verdict->outcome, $verdict->decided_by, (int) $verdict->panel_vote_for, (int) $verdict->panel_vote_against]);
        $this->assertSame('decided', DB::table('cases')->where('id', $case)->value('status'));
    }

    /**
     * A real appointed court with four seated judges and one civil case. Ann, Bo and Cy sit on its
     * panel; Di is a judge of the court and is not on the panel.
     *
     * @return array{string, array<string, User>}
     */
    private function realCourt(string $status): array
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
            'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-IND-017', 'status' => $status, 'panel_id' => $panel]);
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => 3, 'severity_basis' => 'minor',
            'presiding_judge_seat_id' => $seats['ann'], 'status' => 'seated']);
        foreach (['ann', 'bo', 'cy'] as $name) {
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seats[$name],
                'user_id' => $judges[$name]->id, 'is_presiding' => $name === 'ann', 'status' => 'seated']);
        }

        return [$case, $judges];
    }
}
