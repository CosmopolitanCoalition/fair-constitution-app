<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Flows\Civic\AdvocateGuide;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-B: the guided flow `advocate-first-case`.
 *
 *   - practice, end to end (work row W-0885 added the first three and the brief): the gate (the
 *     lesson; not registered yet), the registration through the real F-IND-015, the case for the
 *     sample client through the real F-ADV-001 and the sample judge's acceptance by script
 *     (F-JDG-001), a motion through the real F-ADV-002 and the sample judge's ruling on it by
 *     script (F-JDG-014), evidence through the real F-ADV-003 and its ruling, the brief through
 *     the real F-ADV-004, the docket read back, the check questions and the completion.
 *   - real mode: a registered advocate with the training passed files a real motion and a real
 *     brief through the guide. The role gate and the training
 *     gate run. Then nothing stays;
 *   - real mode: a person who is not an advocate of the case's court is told so before the act, and
 *     the engine refuses the motion with the reason and the role that may file. With a lesson
 *     published, a registered advocate who has not passed it is refused by the training gate and
 *     told where the lesson is. The docket does not move in either case.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class AdvocateFirstCaseFlowTest extends TestCase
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

    public function test_practice_files_a_motion_and_evidence_on_the_sample_case_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-ADV-002');
        if (config('cga.education.gated_forms')['F-JDG-014'] !== config('cga.education.gated_forms')['F-ADV-002']) {
            $this->publishTraining('F-JDG-014');
        }
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $next = fn (string $from, string $at) => $this->postJson('/api/flows/advocate-first-case/next'.self::P, ['from' => $from])->assertOk()->assertJsonPath('at', $at);
        $answer = fn (string $step, array $a) => $this->putJson('/api/flows/advocate-first-case/answer'.self::P, ['step' => $step, 'answer' => $a])->assertOk();

        // The person starts as a resident with the sample lesson passed, and is not registered yet.
        $next('what', 'gate');
        $gate = $this->getJson('/api/flows/advocate-first-case/steps/gate'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertFalse($gate['registered']);
        $this->assertContains('adv_gate_not_registered', $this->keys($gate));
        $this->assertContains('adv_gate_register_next', $this->keys($gate));
        $this->assertContains('adv_gate_lesson_done', $this->keys($gate));
        $this->assertContains('adv_gate_practice', $this->keys($gate));
        $this->assertSame(['/learn/advocate'], array_column($gate['links'], 'href'));

        // Work row W-0885: the registration (F-IND-015), through the engine and its gates.
        $next('gate', 'register');
        $register = $this->postJson('/api/flows/advocate-first-case/acts/register'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $register['status'], $this->told($register));
        $this->assertSame('F-IND-015', $register['form']);
        $this->assertTrue($register['practice']);

        // Work row W-0885: the case for the client (F-ADV-001). The sample court accepts it and names its panel.
        $next('register', 'client-text');
        $this->postJson('/api/flows/advocate-first-case/next'.self::P, ['from' => 'client-text'])->assertStatus(422);
        $answer('client-text', ['title' => 'Sample case about a shared wall', 'claim' => 'Sample claim. The neighbour shares the cost of the wall.']);
        $next('client-text', 'client-case');
        $filed = $this->postJson('/api/flows/advocate-first-case/acts/client-case'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $filed['status'], $this->told($filed));
        $this->assertSame('F-ADV-001', $filed['form']);
        $this->assertSame([['by' => 'Sample judge A', 'status' => 'accepted', 'form' => 'F-JDG-001']],
            array_map(fn ($o) => ['by' => $o['by'], 'status' => $o['status'], 'form' => $o['form']], $filed['others']), $this->told($filed['others']));

        $next('client-case', 'case');
        $case = $this->getJson('/api/flows/advocate-first-case/steps/case'.self::P)->assertOk()->json();
        $this->assertContains($case['case_status'], AdvocateGuide::OPEN_STAGES, json_encode($case));
        $this->assertTrue($case['may_act']);
        $this->assertSame('Sample case about a shared wall', $this->line($case, 'adv_case_title')['args']['title']);
        $this->assertContains('adv_case_yours', $this->keys($case));
        $this->assertContains('adv_case_open', $this->keys($case));

        $next('case', 'motion-text');
        // A motion has a title and a body: the screen does not go on without them.
        $this->postJson('/api/flows/advocate-first-case/next'.self::P, ['from' => 'motion-text'])->assertStatus(422);
        $answer('motion-text', ['title' => 'Sample motion for more time', 'body' => 'Sample motion. Two more weeks to find a document.']);
        $next('motion-text', 'motion');
        $motion = $this->postJson('/api/flows/advocate-first-case/acts/motion'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $motion['status'], $this->told($motion));
        $this->assertSame('F-ADV-002', $motion['form']);
        $this->assertSame([['by' => 'Sample judge A', 'status' => 'accepted', 'form' => 'F-JDG-014']],
            array_map(fn ($o) => ['by' => $o['by'], 'status' => $o['status'], 'form' => $o['form']], $motion['others']), $this->told($motion['others']));

        $next('motion', 'evidence-text');
        $answer('evidence-text', ['title' => 'Sample letter about the wall', 'body' => 'Sample text of a sample letter.']);
        $next('evidence-text', 'evidence');
        $evidence = $this->postJson('/api/flows/advocate-first-case/acts/evidence'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $evidence['status'], $this->told($evidence));
        $this->assertSame('F-ADV-003', $evidence['form']);
        $this->assertSame(['accepted'], array_column($evidence['others'], 'status'));

        // Work row W-0885: the brief (F-ADV-004).
        $next('evidence', 'brief-text');
        $answer('brief-text', ['title' => 'Sample brief on the shared wall', 'body' => 'Sample brief. The letter shows the neighbours agreed to share the wall.']);
        $next('brief-text', 'brief');
        $brief = $this->postJson('/api/flows/advocate-first-case/acts/brief'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $brief['status'], $this->told($brief));
        $this->assertSame('F-ADV-004', $brief['form']);

        $next('brief', 'next');
        $docket = $this->getJson('/api/flows/advocate-first-case/steps/next'.self::P)->assertOk()->json();
        $rulings = array_values(array_filter($docket['lines'], fn ($l) => $l['key'] === 'adv_docket_ruling'));
        $this->assertSame(['adv_ruling_granted', 'adv_ruling_admitted'], array_map(fn ($l) => $l['keys']['ruling'], $rulings));
        $titles = array_map(fn ($l) => $l['args']['title'] ?? null, $docket['lines']);
        $this->assertContains('Sample brief on the shared wall', $titles);
        $this->assertContains('adv_next_paneled', $this->keys($docket));

        $next('next', 'check');
        $answer('check', ['values' => ['register' => 'resident', 'lesson' => 'first-filing', 'ruling' => 'reason', 'deliberation' => 'closed']])
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/advocate-first-case/next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/advocate-first-case/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('cases')->count());
        $this->assertSame(0, DB::table('advocates')->count());
        $this->assertNotContains('R-21', app(RoleService::class)->rolesFor($ann));
    }

    public function test_real_mode_tells_a_person_who_is_not_an_advocate_of_the_court_and_the_engine_refuses(): void
    {
        [$case, $court, $place] = $this->realCase();
        $zed = $this->person('Zed');
        $q = '?subject=case:'.$case;
        $this->actingAs($zed);

        $gate = $this->getJson('/api/flows/advocate-first-case/steps/gate'.$q)->assertOk()->json();
        $this->assertFalse($gate['may_act']);
        $this->assertSame('not_registered', $gate['why']);
        $this->assertTrue($gate['offer_practice']);
        $this->assertContains('adv_gate_not_registered', $this->keys($gate));
        $this->assertContains('/judiciary/advocate', array_column($gate['links'], 'href'));
        $read = $this->getJson('/api/flows/advocate-first-case/steps/case'.$q)->assertOk()->json();
        $this->assertContains('adv_case_not_registered', $this->keys($read));

        $this->putJson('/api/flows/advocate-first-case/answer'.$q, ['step' => 'motion-text', 'answer' => ['title' => 'A motion', 'body' => 'More time.']])->assertOk();
        $act = $this->postJson('/api/flows/advocate-first-case/acts/motion'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertSame(['R-21'], $act['who']);
        $this->assertSame(0, DB::table('case_filings')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-ADV-002')->where('rejected', true)->count());

        // A registered advocate of the court, with the advocate lesson published and not passed: the
        // training gate refuses and names the lesson. The guide shows the way to it.
        $bea = $this->advocate('Bea', $court, $place, $case);
        $this->publishTraining('F-ADV-002');
        $this->actingAs($bea);
        $gate = $this->getJson('/api/flows/advocate-first-case/steps/gate'.$q)->assertOk()->json();
        $this->assertTrue($gate['may_act']);
        $this->assertContains('adv_gate_lesson_needed', $this->keys($gate));
        $this->assertSame(['/learn/advocate'], array_column($gate['links'], 'href'));
        $this->putJson('/api/flows/advocate-first-case/answer'.$q, ['step' => 'motion-text', 'answer' => ['title' => 'A motion', 'body' => 'More time.']])->assertOk();
        $act = $this->postJson('/api/flows/advocate-first-case/acts/motion'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertArrayHasKey('training', $act);
        $this->assertSame(0, DB::table('case_filings')->count());
        $this->assertSame('paneled', DB::table('cases')->where('id', $case)->value('status'));
    }

    /**
     * Work row W-0885: a registered advocate with the advocate training passed files a REAL motion
     * through the guide. The motion is on the docket of the real case, filed with F-ADV-002 by the
     * advocate. Then the brief (F-ADV-004) is filed the same way. A real run shows no practice step.
     */
    public function test_a_registered_advocate_with_the_training_passed_files_a_real_motion_through_the_guide(): void
    {
        [$case, $court, $place] = $this->realCase();
        $bea = $this->advocate('Bea', $court, $place, $case);
        $track = $this->publishTraining('F-ADV-002');
        app(\App\Services\AuditService::class)->append('education', 'education.training_completed', ['track_key' => $track], 'F-EDU-001', (string) $bea->id);
        $this->actingAs($bea);
        $q = '?subject=case:'.$case;
        $next = fn (string $from, string $at) => $this->postJson('/api/flows/advocate-first-case/next'.$q, ['from' => $from])->assertOk()->assertJsonPath('at', $at);

        $next('what', 'gate');
        $gate = $this->getJson('/api/flows/advocate-first-case/steps/gate'.$q)->assertOk()->json();
        $this->assertTrue($gate['may_act'], json_encode($gate));
        $this->assertTrue($gate['registered']);
        $this->assertContains('adv_gate_lesson_done', $this->keys($gate));
        $this->assertArrayNotHasKey('practice', $gate);
        // A real run has no registration step and no client filing step: they are in the practice.
        $next('gate', 'case');
        $read = $this->getJson('/api/flows/advocate-first-case/steps/case'.$q)->assertOk()->json();
        $this->assertTrue($read['may_act'], json_encode($read));
        $next('case', 'motion-text');
        $this->putJson('/api/flows/advocate-first-case/answer'.$q, ['step' => 'motion-text',
            'answer' => ['title' => 'Motion for two more weeks', 'body' => 'The client asks for two more weeks to find the deed.']])->assertOk();
        $next('motion-text', 'motion');
        $act = $this->postJson('/api/flows/advocate-first-case/acts/motion'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-ADV-002', $act['form']);
        $this->assertArrayNotHasKey('practice', $act);

        // The real motion, on the docket of the real case.
        $filing = DB::table('case_filings')->where('case_id', $case)->sole();
        $this->assertSame('motion', $filing->filing_kind);
        $this->assertSame('F-ADV-002', $filing->filing_form);
        $this->assertSame('Motion for two more weeks', $filing->title);
        $this->assertSame((string) $bea->id, (string) $filing->filed_by_user_id);
        $this->assertSame('R-21', $filing->filed_by_role);
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ADV-002')->where('rejected', false)->exists());
        // A second press files nothing more.
        $again = $this->postJson('/api/flows/advocate-first-case/acts/motion'.$q)->assertOk()->json();
        $this->assertTrue($again['again']);
        $this->assertSame(1, DB::table('case_filings')->where('case_id', $case)->count());

        // The brief, on the same docket.
        $next('motion', 'evidence-text');
        $this->putJson('/api/flows/advocate-first-case/answer'.$q, ['step' => 'brief-text',
            'answer' => ['title' => 'Brief for the claimant', 'body' => 'The deed shows the wall is shared. The court should hold both owners to it.']])->assertOk();
        $brief = $this->postJson('/api/flows/advocate-first-case/acts/brief'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $brief['status'], $this->told($brief));
        $this->assertSame('F-ADV-004', $brief['form']);
        $this->assertSame(['motion', 'brief'], DB::table('case_filings')->where('case_id', $case)->orderBy('seq')->pluck('filing_kind')->all());
    }

    /** Work row W-0885: the guide has a step for the registration, for the client filing and for the brief, each with its form. */
    public function test_the_guide_has_steps_for_registration_the_client_filing_and_the_brief(): void
    {
        $def = app(\App\Services\Flows\FlowRegistry::class)->get('advocate-first-case');
        $this->assertSame([], app(\App\Services\Flows\FlowValidator::class)->validate($def));
        $scenario = app(\App\Services\Flows\Practice\Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(\App\Services\Flows\Practice\Scenarios::class)->validate($scenario, $def, app(\App\Services\Flows\Practice\RehearsalScan::class)));
        $acts = [];
        foreach ($def['steps'] as $step) {
            if ($step['kind'] === 'act') {
                $acts[$step['id']] = \App\Services\Flows\FlowActs::SERVICES[$step['act']['service']]['forms'];
            }
        }
        $this->assertSame(['register' => ['F-IND-015'], 'client-case' => ['F-ADV-001'], 'motion' => ['F-ADV-002'], 'evidence' => ['F-ADV-003'],
            'brief' => ['F-ADV-004']], $acts);
        $ids = array_column($def['steps'], 'id');
        $this->assertLessThan(array_search('client-case', $ids, true), array_search('register', $ids, true));
        $this->assertLessThan(array_search('motion', $ids, true), array_search('client-case', $ids, true));
        $this->assertLessThan(array_search('brief', $ids, true), array_search('evidence', $ids, true));
        // The court's own acts are a practice move: refused on a real box.
        $out = app(AdvocateGuide::class)->run('advocate.court', \App\Services\Flows\FlowHolder::person($this->person('Ann')), ['do' => 'accept']);
        $this->assertSame('refused', $out['status']);
    }

    public function test_without_a_case_the_guide_lists_the_advocates_own_cases(): void
    {
        [$case, $court, $place] = $this->realCase();
        $bea = $this->advocate('Bea', $court, $place, $case);
        $this->actingAs($bea);
        $read = $this->getJson('/api/flows/advocate-first-case/steps/case')->assertOk()->json();
        $this->assertSame(['n' => 1], $this->line($read, 'adv_case_choose')['args']);
        $this->assertSame([['key' => 'adv_link_case', 'args' => ['title' => 'Hale v. Orchard'], 'href' => '/flows/advocate-first-case?subject=case:'.$case]], $read['links']);
        // With no case named, the motion and evidence screens do not show.
        $this->postJson('/api/flows/advocate-first-case/next', ['from' => 'case'])->assertOk()->assertJsonPath('at', 'check');
    }

    /** @return array{string, string, string} a paneled civil case, its court and its place */
    private function realCase(): array
    {
        $place = (string) Str::uuid();
        $court = (string) Str::uuid();
        $case = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $court, 'jurisdiction_id' => $place, 'kind' => 'civil',
            'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-ADV-001', 'status' => 'paneled']);

        return [$case, $court, $place];
    }

    /** A person registered as an advocate with the court, named as the advocate of the case. */
    private function advocate(string $name, string $court, string $place, string $case): User
    {
        $user = $this->person($name);
        $id = (string) Str::uuid();
        DB::table('advocates')->insert(['id' => $id, 'user_id' => $user->id, 'judiciary_id' => $court, 'jurisdiction_id' => $place,
            'status' => 'registered', 'registered_at' => now()]);
        DB::table('cases')->where('id', $case)->update(['advocate_id' => $id]);
        app(RoleService::class)->flush();

        return $user;
    }
}
