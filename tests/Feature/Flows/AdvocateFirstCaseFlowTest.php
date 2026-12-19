<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-B: the guided flow `advocate-first-case`.
 *
 *   - practice, end to end: the gate (registered with the sample court, the lesson), the sample
 *     case at `paneled`, a motion through the real F-ADV-002 and the sample judge's ruling on it by
 *     script (F-JDG-014), evidence through the real F-ADV-003 and its ruling, the docket read back
 *     with both rulings, the check questions and the completion. The role gate and the training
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

        $next('what', 'gate');
        $gate = $this->getJson('/api/flows/advocate-first-case/steps/gate'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($gate['may_act']);
        $this->assertSame(['court' => 'Sample town court'], $this->line($gate, 'adv_gate_registered')['args']);
        $this->assertContains('adv_gate_lesson_done', $this->keys($gate));
        $this->assertContains('adv_gate_practice', $this->keys($gate));
        $this->assertSame(['/learn/advocate'], array_column($gate['links'], 'href'));

        $next('gate', 'case');
        $case = $this->getJson('/api/flows/advocate-first-case/steps/case'.self::P)->assertOk()->json();
        $this->assertSame('paneled', $case['case_status']);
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

        $next('evidence', 'next');
        $docket = $this->getJson('/api/flows/advocate-first-case/steps/next'.self::P)->assertOk()->json();
        $rulings = array_values(array_filter($docket['lines'], fn ($l) => $l['key'] === 'adv_docket_ruling'));
        $this->assertSame(['adv_ruling_granted', 'adv_ruling_admitted'], array_map(fn ($l) => $l['keys']['ruling'], $rulings));
        $this->assertContains('Sample motion for more time', array_map(fn ($l) => $l['args']['title'] ?? null, $docket['lines']));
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
