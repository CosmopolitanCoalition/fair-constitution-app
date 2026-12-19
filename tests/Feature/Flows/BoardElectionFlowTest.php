<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\BoardElectionGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Lane GF12: the guided flow `board-election` (a member of the owners, or a worker, ranks and casts
 * a secret ballot in the board election of their side).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample workshop: the sealed ranking goes through the real ballot
 *     form (F-IND-007) and its class gate, the sample members vote, the sample count runs. The run
 *     never keeps the ranking. Then nothing stays: no envelope, no ballot, no audit entry;
 *   - real mode: a person who is not a member of the owners is refused by the engine with the reason;
 *   - a member votes for real, and the practice still runs for them and adds nothing.
 */
class BoardElectionFlowTest extends TestCase
{
    use OrgFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOrg();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    private function race(): \Closure
    {
        return fn (array $reads) => ['id' => $reads['race']['items'][0]['id'], 'name' => $reads['race']['items'][0]['name']]
            + $reads['race']['items'][0]['keep'];
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('board-election');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(BoardElectionGuide::KEYS);
    }

    public function test_practice_casts_a_sealed_ranking_in_the_sample_board_election_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $walk = $this->walkMore('board-election', self::P, [
            'race' => $this->race(), 'rank' => ['ready' => true], 'check' => $this->checks('board-election'),
        ], null, ['cast' => fn (array $reads) => ['rankings' => [$reads['rank']['candidates'][1]['id'], $reads['rank']['candidates'][0]['id']]]]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertContains('be_seats_rule', $this->keys($walk['reads']['seats']));
        $this->assertCount(3, $walk['reads']['rank']['candidates']);
        $act = $walk['acts']['cast'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-007', $act['form']);
        $this->assertTrue($act['practice']);
        $this->assertCount(4, $act['others']);
        $this->assertSame(['accepted'], array_values(array_unique(array_column($act['others'], 'status'))), $this->told($act));
        $this->assertNotEmpty(end($act['others'])['count']['elected'] ?? [], $this->told($act));
        $this->assertStringNotContainsString($walk['reads']['rank']['candidates'][1]['id'], (string) DB::table('flow_runs')->value('answers'));
        $this->postJson('/api/flows/board-election/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_real_mode_refuses_a_person_who_is_not_a_member_of_the_owners_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $place = $this->realPlace('Riverton', [$ann, $bo]);
        $org = $this->realOrg($place, $ann, 'member_owned');
        $this->member($org, $ann);
        [$race, $candidacies] = $this->realBoardRace($org, $place, 'owners', 2, [$this->person('Cy'), $this->person('Di'), $this->person('Ed')]);
        $this->actingAs($bo);
        $q = '?subject=organization:'.$org;
        $card = $this->getJson('/api/flows?surface=organizations.detail&subject=organization:'.$org)->assertOk()->json('flows');
        $mine = collect($card)->firstWhere('id', 'board-election');
        $this->assertFalse($mine['may_act']);

        $walk = $this->walkMore('board-election', $q, [
            'race' => ['id' => $race, 'name' => 'Riverton Bakery', 'jurisdiction_id' => $place], 'rank' => ['ready' => true],
        ], 'count', ['cast' => ['rankings' => [$candidacies[0]]]]);
        $this->assertSame([], $walk['reads']['race']['items']);
        $act = $walk['acts']['cast'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertStringContainsString('owner class', (string) $act['reason']);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_a_member_votes_for_real_and_the_practice_still_runs_for_them_and_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'member_owned');
        $this->member($org, $ann);
        [$race, $candidacies] = $this->realBoardRace($org, $place, 'owners', 2, [$this->person('Cy'), $this->person('Di'), $this->person('Ed')]);
        $this->actingAs($ann);
        $real = $this->walkMore('board-election', '?subject=organization:'.$org, [
            'race' => $this->race(), 'rank' => ['ready' => true],
        ], 'count', ['cast' => ['rankings' => [$candidacies[2], $candidacies[0]]]]);
        $this->assertSame($race, $real['reads']['race']['items'][0]['id']);
        $this->assertSame('accepted', $real['acts']['cast']['status'], $this->told($real['acts']['cast']));
        $this->assertSame(1, DB::table('ballot_envelopes')->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('board-election', self::P, ['race' => $this->race(), 'rank' => ['ready' => true]], 'count',
            ['cast' => fn (array $reads) => ['rankings' => [$reads['rank']['candidates'][0]['id']]]]);
        $this->assertSame('accepted', $walk['acts']['cast']['status'], $this->told($walk['acts']['cast']));
        $this->assertNotSame($race, $walk['reads']['race']['items'][0]['id'], 'practice votes in the sample election');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
