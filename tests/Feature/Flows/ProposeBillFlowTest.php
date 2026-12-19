<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\BillProposalGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\ExoFlowSupport;
use Tests\TestCase;

/**
 * Lane GF6-B: the guided flow `propose-bill` (a member drafts and introduces a bill).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end in the sample chamber: the bill is introduced through the real form
 *     (F-LEG-003) with its role and training gates, as version 1 on the public record. Then nothing
 *     stays;
 *   - real mode: a person with no seat is told so, the card offers practice only, and the engine
 *     refuses the bill with the reason and the roles that may file it.
 */
class ProposeBillFlowTest extends TestCase
{
    use ExoFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootExo();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_exo.json')), true);
        $def = app(FlowRegistry::class)->get('propose-bill');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame(BillProposalGuide::WHO, $def['audience']);
        foreach (BillProposalGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_exo.'.$key);
        }
    }

    public function test_practice_introduces_a_bill_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-LEG-003');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walk('propose-bill', self::P, [
            'kind' => ['value' => 'ordinary'],
            'draft' => ['title' => 'Park hours', 'law_text' => 'The parks of the town open at seven.'],
            'check' => ['values' => ['who' => 'member', 'next' => 'motion', 'readings' => 'motion', 'both' => 'both', 'law' => 'version']],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertTrue($walk['reads']['chamber']['may_act'], json_encode($walk['reads']['chamber']));
        $this->assertContains('pb_you_member', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['introduce'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-LEG-003', $act['form']);
        $this->assertTrue($act['practice']);
        $mine = $walk['reads']['mine'];
        $this->assertSame(['title' => 'Park hours'], $this->line($mine, 'pb_bill_made')['args'], json_encode($mine));
        $this->assertSame(['n' => 1], $this->line($mine, 'pb_bill_version')['args']);
        $this->assertContains('pb_bill_record', $this->keys($mine));
        $this->postJson('/api/flows/propose-bill/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('bills')->count());
        $this->assertNotContains('R-09', app(RoleService::class)->rolesFor($ann));
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $ann = $this->person('Ann');
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $ann->id,
            'seat_type' => 'a', 'status' => 'seated', 'seat_no' => 1]);
        $bo = $this->person('Bo');
        $q = '?subject=legislature:'.$legislature;

        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=legislature.bills.introduce&subject=legislature:'.$legislature)->assertOk()->json('flows.0');
        $this->assertSame('propose-bill', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walk('propose-bill', $q, [
            'kind' => ['value' => 'ordinary'],
            'draft' => ['title' => 'Park hours', 'law_text' => 'The parks open at seven.'],
        ], 'mine');
        $this->assertContains('pb_you_no_seat', $this->keys($walk['reads']['chamber']));
        $act = $walk['acts']['introduce'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-09', $act['who']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('bills')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-LEG-003')->where('rejected', true)->count());

        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/api/flows?surface=legislature.bills.introduce&subject=legislature:'.$legislature)->assertOk()->json('flows.0.may_act'));
    }
}
