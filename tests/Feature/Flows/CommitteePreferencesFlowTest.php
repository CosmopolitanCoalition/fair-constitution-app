<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CommitteePreferenceGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Practice\Worlds\MoreWorlds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `committee-preferences` (a member ranks the committees of the chamber).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end in the sample two-chamber legislature: the ranking files through the real
 *     form (F-LEG-010) and its gates, the sample Speaker runs the real assignment (F-SPK-005), and the
 *     person sees the seat it gave. Then nothing stays;
 *   - real mode: a person with no seat in the chamber is told so, and the engine refuses the ranking
 *     with the reason;
 *   - a member who holds a real seat and a real ranking still practises, and the practice adds nothing.
 */
class CommitteePreferencesFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
        $this->publishTraining('F-LEG-010');
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('committee-preferences');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(CommitteePreferenceGuide::KEYS);
    }

    public function test_practice_ranks_the_sample_committees_the_speaker_assigns_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('committee-preferences', self::P, [
            'rank' => fn (array $reads) => ['rankings' => array_column($reads['rank']['items'], 'id'), 'names' => array_column($reads['rank']['items'], 'name')],
            'check' => $this->checks('committee-preferences'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $chamber = $walk['reads']['chamber'];
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        $this->assertContains('cp_split', $this->keys($chamber));
        $this->assertSame(MoreWorlds::COMMITTEES, array_column($walk['reads']['rank']['items'], 'name'));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-LEG-010', $act['form']);
        $this->assertTrue($act['practice']);
        $assigned = $walk['reads']['assigned'];
        $this->assertTrue($assigned['seated'] ?? false, json_encode($assigned));
        $this->assertContains('cp_seat', $this->keys($assigned));
        $this->postJson('/api/flows/committee-preferences/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('committee_preferences')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann]);
        $committee = $this->realCommittee($legislature);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=legislature.committees.preferences&subject=legislature:'.$legislature)->assertOk()->json('flows.0');
        $this->assertSame('committee-preferences', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('committee-preferences', '?subject=legislature:'.$legislature, [
            'rank' => ['rankings' => [$committee], 'names' => ['Works committee']],
        ], 'assigned');
        $this->assertContains('cp_you_no_seat', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('committee_preferences')->count());
    }

    public function test_a_member_with_a_real_seat_and_ranking_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$legislature] = $this->realChamber([$ann, $this->person('Bo')]);
        $committee = $this->realCommittee($legislature);
        $member = (string) DB::table('legislature_members')->where('user_id', $ann->id)->value('id');
        DB::table('committee_preferences')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'member_id' => $member,
            'rankings' => json_encode([$committee]), 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/api/flows?surface=legislature.committees.preferences&subject=legislature:'.$legislature)->assertOk()->json('flows.0.may_act'));

        $before = $this->everything();
        $walk = $this->walkMore('committee-preferences', self::P, [
            'rank' => fn (array $reads) => ['rankings' => array_column($reads['rank']['items'], 'id'), 'names' => array_column($reads['rank']['items'], 'name')],
        ], 'check');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertNotSame($legislature, $walk['reads']['chamber']['legislature_id'], 'practice ranks in the sample chamber');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    private function realCommittee(string $legislature): string
    {
        $id = (string) Str::uuid();
        DB::table('committees')->insert(['id' => $id, 'legislature_id' => $legislature, 'name' => 'Works committee', 'purpose' => 'Public works.',
            'seats' => 2, 'status' => 'created', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
