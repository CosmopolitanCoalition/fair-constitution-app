<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CaseFilingGuide;
use App\Services\Flows\Civic\ChallengeGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `file-case` (a resident files a civil or administrative case before a
 * court, F-IND-017).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample court: the case files through the real form and its gates
 *     and lands on the docket. Then nothing stays;
 *   - real mode: a person who is no resident is told so, and the engine refuses the filing with the reason;
 *   - a resident of a real place with a real court still practises, and the practice adds nothing.
 */
class FileCaseFlowTest extends TestCase
{
    use RoleFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
        // Work row W-0874: the tables of a constitutional challenge, its finding, its remedy and the override vote.
        $this->pgTables(['constitutional_challenges', 'constitutional_findings', 'remedy_recommendations', 'finding_offending_laws']);
        (require base_path('database/migrations/2027_01_04_120000_court_chain_multi_law_findings.php'))->up();
        // The remedy arms CLK-12 and then writes its days on the timer; the double hands back a timer that saves nowhere.
        $this->mock(\App\Services\ClockService::class, fn ($m) => $m->shouldReceive('arm')->andReturnUsing(function () {
            $timer = new \App\Models\ClockTimer;
            $timer->exists = true;

            return $timer;
        }));
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('file-case', CaseFilingGuide::WHO, array_merge(CaseFilingGuide::KEYS, ChallengeGuide::KEYS, ['chg_link_court']));
    }

    /**
     * Work row W-0874: the practice of a constitutional challenge. The person challenges the sample
     * law through the real F-IND-016, sees the court that hears it, and the practice walks the
     * finding (F-JDG-004), the remedy (F-JDG-005) and the override (F-LEG-035 and the votes). Then
     * nothing stays.
     */
    public function test_practice_challenges_a_law_and_walks_the_finding_the_remedy_and_the_override(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('file-case', self::P, self::challengeAnswers() + ['check' => $this->checks('file-case')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertArrayNotHasKey('file', $walk['acts'], 'a challenge files no civil case');
        $this->assertArrayNotHasKey('severity', $walk['reads']);
        $this->assertSame([['act' => 'Act '.now()->year.'-1', 'title' => 'Sample act: residents need a permit to speak in the town square']],
            array_map(fn ($i) => $i['line']['args'], $walk['reads']['law']['items']));
        $act = $walk['acts']['challenge'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-016', $act['form']);
        $this->assertTrue($act['practice']);
        $this->assertSame(['accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['Sample judge A', 'Sample member A'], array_column($act['others'], 'by'));

        // The person sees the court that hears the challenge.
        $court = $walk['reads']['heard'];
        $this->assertSame('Sample town court', $court['court']);
        $this->assertNotNull($court['case_id']);
        $this->assertContains('chg_court', $this->keys($court));
        $this->assertContains('chg_case', $this->keys($court));
        $this->assertSame([], $court['links']);
        // The finding, the remedy and the override.
        $this->assertTrue($walk['reads']['finding']['contradiction'], json_encode($walk['reads']['finding']));
        $this->assertContains('chg_f_yes', $this->keys($walk['reads']['finding']));
        $this->assertSame('modify', $walk['reads']['remedy']['kind']);
        $this->assertSame(['remedy' => 60, 'veto' => 30], $this->line($walk['reads']['remedy'], 'chg_r_windows')['args']);
        $override = $walk['reads']['override'];
        $this->assertSame([3, 3, 3, true, 'adopted'], [$override['yes'], $override['serving'], $override['required'], $override['overridden'], $override['outcome']], json_encode($override));
        $this->assertContains('chg_o_adopted', $this->keys($override));
        $this->postJson('/api/flows/file-case/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('constitutional_challenges')->count());
        $this->assertSame(0, DB::table('laws')->count());
    }

    /** Work row W-0874: a resident files a real challenge through the flow and sees its court. The practice moves refuse outside a practice world. */
    public function test_a_resident_files_a_real_challenge_and_sees_its_court(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $court = $this->realCourtOf($place);
        [$legislature] = $this->realChamber([], $place);
        $law = (string) \Illuminate\Support\Str::uuid();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'act_number' => 'Act 2026-7', 'title' => 'Riverton square act',
            'kind' => 'ordinary', 'scale' => json_encode([$place]), 'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1,
            'effective_at' => now(), 'enacted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);

        $walk = $this->walkMore('file-case', '?subject=judiciary:'.$court, self::challengeAnswers(), 'after');
        $this->assertSame($law, $walk['reads']['law']['items'][0]['id']);
        $act = $walk['acts']['challenge'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertArrayNotHasKey('practice', $act);
        $challenge = DB::table('constitutional_challenges')->sole();
        $this->assertSame([$law, $court, (string) $ann->id, 'under_review'],
            [(string) $challenge->challenged_law_id, (string) $challenge->judiciary_id, (string) $challenge->filed_by_user_id, (string) $challenge->status]);
        $this->assertGreaterThanOrEqual(1, DB::table('audit_log')->where('ref', 'F-IND-016')->where('rejected', false)->where('actor_user_id', $ann->id)->count());
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-IND-016')->where('rejected', true)->count());
        // The person sees the court that hears it, and its case.
        $heard = $walk['reads']['heard'];
        $this->assertSame(['Riverton Court', $court, (string) $challenge->case_id], [$heard['court'], $heard['judiciary_id'], $heard['case_id']]);
        $this->assertSame([['key' => 'chg_link_court', 'href' => '/judiciaries/'.$court]], $heard['links']);
        $this->assertSame('constitutional', DB::table('cases')->where('id', $challenge->case_id)->value('kind'));
        // The steps of practice only are not on a real walk.
        $this->assertArrayNotHasKey('finding', $walk['reads']);

        $holder = \App\Services\Flows\FlowHolder::person($ann);
        foreach (['ch.bench', 'ch.overrule'] as $svc) {
            $this->assertSame('refused', app(ChallengeGuide::class)->run($svc, $holder, [])['status']);
        }
        $this->assertSame('under_review', DB::table('constitutional_challenges')->value('status'));
    }

    /** The answers of the challenge walk. */
    private static function challengeAnswers(): array
    {
        return [
            'kind' => ['value' => 'challenge'],
            'law' => fn (array $reads) => ['id' => $reads['law']['items'][0]['id'], 'name' => $reads['law']['items'][0]['name']],
            'claim' => ['title' => 'Sample challenge of the permit act',
                'statement' => 'Sample statement. A permit to speak in the town square limits the freedom of expression of Art. I.'],
        ];
    }

    public function test_practice_files_a_case_on_the_sample_court_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('file-case', self::P, $this->proofAnswers('file-case') + ['check' => $this->checks('file-case')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $court = $walk['reads']['court'];
        $this->assertTrue($court['may_act'], json_encode($court));
        $this->assertContains('fc_resident', $this->keys($court));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-017', $act['form']);
        $this->assertTrue($act['practice']);
        $this->assertContains('fc_doc_filed', $this->keys($walk['reads']['docket']), json_encode($walk['reads']['docket']));
        $this->postJson('/api/flows/file-case/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('cases')->count());
    }

    public function test_real_mode_tells_a_person_who_is_no_resident_and_the_engine_refuses_with_the_reason(): void
    {
        $place = $this->realPlace('Riverton');
        $court = $this->realCourtOf($place);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=judiciary.docket.file&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertSame('file-case', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walkMore('file-case', '?subject=judiciary:'.$court, $this->proofAnswers('file-case'), 'after');
        $this->assertContains('fc_not_resident', $this->keys($walk['reads']['court']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('cases')->count());
    }

    public function test_a_resident_with_a_real_court_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $court = $this->realCourtOf($place);
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=judiciary.docket.file&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('file-case', self::P, $this->proofAnswers('file-case'), 'after');
        $this->assertNotSame($court, $walk['reads']['court']['judiciary_id'], 'practice files before the sample court');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
