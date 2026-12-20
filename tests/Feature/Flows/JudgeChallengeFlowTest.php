<?php

namespace Tests\Feature\Flows;

use App\Services\AuditService;
use App\Services\Flows\Civic\JudgeChallengeGuide;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0886: the guided flow `judge-challenge` (a judge decides a challenge of a law, Art. IV §5).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample court: the judge accepts the case, records the finding
 *     (F-JDG-004) and the remedy (F-JDG-005), the sample legislature fails to override, and the
 *     judge applies the remedy (F-JDG-006). The practice ends with a judicial_remedy version of the
 *     law shown beside the original. Then nothing stays;
 *   - real mode: a judge of a real court accepts the real case of a real challenge through the
 *     guide. The practice move refuses outside a practice, and the engine refuses the judicial
 *     remedy while no window has run out.
 */
class JudgeChallengeFlowTest extends TestCase
{
    use RoleFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('judge-challenge', JudgeChallengeGuide::WHO, array_merge(JudgeChallengeGuide::KEYS, ['jc_move_override_failed']));
        $def = app(FlowRegistry::class)->get('judge-challenge');
        // The guide has an act step for the finding, the remedy and the judicial remedy.
        $acts = array_column(array_filter($def['steps'], fn ($s) => $s['kind'] === 'act'), 'act', 'id');
        $this->assertSame(['hear' => 'jc.hear', 'finding' => 'jc.finding', 'remedy' => 'jc.remedy', 'apply' => 'jc.apply'], array_map(fn ($a) => $a['service'], $acts));
        // A finding of no contradiction has no remedy step and no judicial remedy step.
        $path = FlowPath::path($def, ['contradiction' => ['value' => 'no']], ['mode' => 'real']);
        $this->assertSame([], array_values(array_intersect($path, ['remedy-text', 'remedy', 'window', 'apply'])));
    }

    public function test_practice_ends_with_a_judicial_remedy_version_of_the_law_beside_the_original(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('judge-challenge', self::P, $this->proofAnswers('judge-challenge') + ['check' => $this->checks('judge-challenge')]);
        $this->assertSame('', $walk['at'], 'the walk finished');

        // The challenge of the sample resident waits for the bench, and the person sits on it.
        $docket = $walk['reads']['docket'];
        $this->assertTrue($docket['found'], json_encode($docket));
        $this->assertTrue($docket['may_act']);
        $this->assertSame('under_review', $docket['state']);
        $this->assertContains('jc_you_judge', $this->keys($docket));
        $this->assertSame('Sample town court', $this->line($docket, 'jc_court')['args']['court']);

        // The four acts file their forms through the engine.
        foreach (['hear' => 'F-JDG-001', 'finding' => 'F-JDG-004', 'remedy' => 'F-JDG-005', 'apply' => 'F-JDG-006'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form'], $step);
            $this->assertTrue($act['practice'], $step);
        }
        // The sample legislature tried to override and failed.
        $others = $walk['acts']['remedy']['others'];
        $this->assertSame(['accepted'], array_column($others, 'status'), $this->told($others));
        $this->assertSame(['Sample member A'], array_column($others, 'by'));
        $window = $walk['reads']['window'];
        $this->assertSame('failed', $window['override'], json_encode($window));
        $this->assertSame('legislative_window_open', $window['state']);
        $this->assertFalse($window['applied']);
        $this->assertFalse($window['windows_closed']);
        $this->assertSame(['yes' => 0, 'serving' => 3, 'required' => 3], $this->line($window, 'jc_w_override_failed')['args']);
        $this->assertSame(60, $this->line($window, 'jc_w_remedy_due')['args']['days']);
        $this->assertSame(30, $this->line($window, 'jc_w_veto_closes')['args']['days']);
        $this->assertSame(now()->addDays(60)->toDateString(), $window['remedy_due']);

        // The practice ends with the judicial remedy version beside the original.
        $law = $walk['reads']['law'];
        $this->assertTrue($law['remedied'], json_encode($law));
        $this->assertSame([
            ['version_no' => 1, 'source' => 'enactment', 'in_force' => false],
            ['version_no' => 2, 'source' => 'judicial_remedy', 'in_force' => true],
        ], $law['versions']);
        $this->assertSame(2, $law['current_version_no']);
        $this->assertSame('amended', $law['law_status']);
        $versions = array_values(array_filter($law['lines'], fn ($l) => $l['key'] === 'jc_v_version'));
        $this->assertSame([['n' => 1], ['n' => 2]], array_column($versions, 'args'));
        $this->assertSame(['jc_src_enactment', 'jc_src_judicial_remedy'], array_map(fn ($l) => $l['keys']['source'], $versions));
        $texts = array_values(array_filter($law['lines'], fn ($l) => $l['key'] === 'jc_v_text'));
        $this->assertCount(2, $texts);
        $this->assertStringStartsWith('Sample corrected text.', $texts[1]['args']['text']);
        $this->assertNotSame($texts[0]['args']['text'], $texts[1]['args']['text']);
        $this->assertContains('jc_v_kept', $this->keys($law));
        $this->postJson('/api/flows/judge-challenge/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        // Nothing stays.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('constitutional_challenges')->count());
        $this->assertSame(0, DB::table('law_versions')->count());
    }

    public function test_a_real_judge_accepts_the_case_and_the_engine_refuses_the_remedy_before_the_windows_close(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $court = $this->realCourtOf($place);
        [$legislature] = $this->realChamber([], $place);
        $law = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => 'Act 2026-7', 'title' => 'Riverton square act',
            'kind' => 'ordinary', 'scale' => json_encode([$place]), 'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1,
            'effective_at' => now(), 'enacted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('law_versions')->insert(['id' => (string) Str::uuid(), 'law_id' => $law, 'version_no' => 1, 'text' => 'A resident needs a permit to speak in the square.',
            'text_hash' => hash('sha256', 'A resident needs a permit to speak in the square.'), 'source' => 'enactment', 'created_at' => now()]);
        // A court hears a case with three seated judges at least (Art. IV section 4).
        foreach ([$ann, $this->person('Cy'), $this->person('Di')] as $i => $judge) {
            DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => $court, 'user_id' => $judge->id, 'seat_number' => $i + 1, 'status' => 'seated',
                'seat_class' => 'committee_nominated', 'term_starts_on' => now()->toDateString(), 'term_ends_on' => now()->addYears(10)->toDateString(),
                'created_at' => now(), 'updated_at' => now()]);
        }
        app(AuditService::class)->append('education', 'education.training_completed', ['track_key' => 'judiciary'], 'F-EDU-001', (string) $ann->id);
        // Bo challenges the law through the real form.
        $filed = \App\Services\Flows\Civic\CivicFiling::file('F-IND-016', $bo, ['challenged_law_id' => $law, 'jurisdiction_id' => $place,
            'claim_text' => 'The permit limits the freedom of expression of Art. I.', 'claimed_basis' => 'constitution']);
        $this->assertSame('accepted', $filed['status'], json_encode($filed));
        $challenge = DB::table('constitutional_challenges')->sole();
        $q = '?subject=challenge:'.$challenge->id;

        // Bo holds no seat: the card of the page is not offered to Bo. It is offered to Ann.
        $this->actingAs($bo);
        $this->assertSame([], $this->getJson('/api/flows?surface=judiciary.challenge.judge&subject=challenge:'.$challenge->id)->assertOk()->json('flows'));
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=judiciary.challenge.judge&subject=challenge:'.$challenge->id)->assertOk()->json('flows.0');
        $this->assertSame('judge-challenge', $card['id'] ?? null, json_encode($card));

        $walk = $this->walkMore('judge-challenge', $q, [], 'contradiction');
        $this->assertTrue($walk['reads']['docket']['may_act'], json_encode($walk['reads']['docket']));
        $this->assertSame('Riverton Court', $this->line($walk['reads']['docket'], 'jc_court')['args']['court']);
        $act = $walk['acts']['hear'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-JDG-001', $act['form']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertGreaterThanOrEqual(1, DB::table('audit_log')->where('ref', 'F-JDG-001')->where('rejected', false)->where('actor_user_id', $ann->id)->count());
        $this->assertNotNull(DB::table('panels')->where('case_id', $challenge->case_id)->first(), 'the panel of the case is named');
        // A real run does not pass the hearing by itself: the case waits for its hearing.
        $this->assertNotContains(DB::table('cases')->where('id', $challenge->case_id)->value('status'), ['heard', 'deliberation', 'decided']);

        // The practice move refuses outside a practice. The engine refuses the remedy: no window has run out.
        $holder = FlowHolder::person($ann);
        $this->assertSame('refused', app(JudgeChallengeGuide::class)->run('jc.chamber', $holder, ['challenge_id' => (string) $challenge->id])['status']);
        $apply = app(JudgeChallengeGuide::class)->run('jc.apply', $holder, ['challenge_id' => (string) $challenge->id]);
        $this->assertSame('refused', $apply['status'], json_encode($apply));
        $this->assertSame(1, DB::table('law_versions')->where('law_id', $law)->count());
        $this->assertSame('under_review', DB::table('constitutional_challenges')->value('status'));
    }
}
