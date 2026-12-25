<?php

namespace Tests\Feature\Flows;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Lane GF6-A: the guided flow `file-appeal`.
 *
 *   - practice, end to end: the sample case decided by its panel with a finding, the person a party
 *     and a resident; the appeal through the real F-IND-027 (role gate, the party check, the grounds,
 *     the case transition, the check of the cases table that names the forms that open a case);
 *     the judgement read back as appealed, heard by the same court as a full bench; the check and
 *     the completion. Then nothing stays;
 *   - real mode: a resident who is not a party is told so and the engine refuses the appeal with the
 *     reason. A party's appeal opens the appeal case and the original moves to appealed.
 */
class FileAppealFlowTest extends TestCase
{
    use CourtRoomFixture;

    private const F = 'file-appeal';

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCourtRoom();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_files_an_appeal_on_the_decided_sample_case_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $case = $this->getJson('/api/flows/file-appeal/steps/case'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($case['may_act'], $this->told($case));
        $this->assertSame('decided', $case['case_status']);
        $this->assertSame(['for' => 3, 'count' => 3, 'against' => 0], $this->line($case, 'cr_verdict_panel')['args']);
        $this->assertNotNull($this->line($case, 'cr_finding'));
        $this->assertContains('cr_ap_party', $this->keys($case));
        $this->assertContains('cr_ap_open', $this->keys($case));

        $this->walk(self::F, ['case', 'rule', 'jeopardy', 'grounds']); // ruling 2026-12-19, typed: the guide states the double jeopardy claim
        $this->postJson('/api/flows/file-appeal/next'.self::P, ['from' => 'grounds'])->assertStatus(422);
        $this->answerPractice(self::F, 'grounds', ['grounds' => 'Sample grounds. The court read the wrong map.', 'statement' => '']);
        $this->walk(self::F, ['grounds', 'file']);
        $act = $this->postJson('/api/flows/file-appeal/acts/file'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-027', $act['form']);

        $this->walk(self::F, ['file', 'filed']);
        $filed = $this->getJson('/api/flows/file-appeal/steps/filed'.self::P)->assertOk()->json();
        $this->assertSame('appealed', $filed['case_status']);
        $this->assertContains('cr_ap_appealed', $this->keys($filed));
        $this->assertContains('cr_ap_filed_en_banc', $this->keys($filed));
        $this->walk(self::F, ['filed', 'higher']);
        $this->passCheck(self::F, 'higher');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('cases')->count());
    }

    public function test_real_mode_refuses_a_resident_who_is_not_a_party_and_opens_a_partys_appeal(): void
    {
        [$case, $place] = $this->realCourt('decided');
        $q = '?subject=case:'.$case;
        $zed = $this->person('Zed');
        $this->resident($zed, $place);
        $this->actingAs($zed);

        $read = $this->getJson('/api/flows/file-appeal/steps/case'.$q)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertContains('cr_ap_not_party', $this->keys($read));
        $this->assertContains('cr_ap_open', $this->keys($read));
        $this->putJson('/api/flows/file-appeal/answer'.$q, ['step' => 'grounds', 'answer' => ['grounds' => 'The court erred.']])->assertOk();
        $act = $this->postJson('/api/flows/file-appeal/acts/file'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertSame('An appeal is filed by a party to the original case.', $act['reason']);
        $this->assertSame(1, DB::table('cases')->count());
        $this->assertSame('decided', DB::table('cases')->where('id', $case)->value('status'));

        // A party to the case: the appeal opens a new case, heard by the same court as a full bench.
        $bea = $this->person('Bea');
        $this->resident($bea, $place);
        DB::table('case_parties')->insert(['id' => (string) Str::uuid(), 'case_id' => $case, 'party_role' => 'respondent', 'party_type' => 'individual',
            'party_user_id' => $bea->id, 'status' => 'active']);
        $this->actingAs($bea);
        $this->putJson('/api/flows/file-appeal/answer'.$q, ['step' => 'grounds', 'answer' => ['grounds' => 'The court read the wrong map.']])->assertOk();
        $act = $this->postJson('/api/flows/file-appeal/acts/file'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('appealed', DB::table('cases')->where('id', $case)->value('status'));
        $appeal = DB::table('cases')->where('appeal_of_case_id', $case)->sole();
        $this->assertSame('F-IND-027', $appeal->filed_via_form);
        $read = $this->getJson('/api/flows/file-appeal/steps/case'.$q)->assertOk()->json();
        $this->assertContains('cr_ap_filed_en_banc', $this->keys($read));
        $this->assertContains('cr_ap_appealed', $this->keys($read));
    }
}
