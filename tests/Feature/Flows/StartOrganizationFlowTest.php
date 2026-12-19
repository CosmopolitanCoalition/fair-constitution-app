<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\OrganizationFoundingGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\ExoFlowSupport;
use Tests\TestCase;

/**
 * Lane GF6-B: the guided flow `start-organization` (a resident founds an organization and its
 * first board).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end in the sample town: a worker-owned business is registered through the
 *     real form (F-IND-012), its board is made with three empty owner seats (F-ORG-003), and the two
 *     worker thresholds are read from the settings of the place. Then nothing stays;
 *   - real mode: a person with no residency is told so, the card offers practice only, and the engine
 *     refuses the registration with the reason and the roles that may file it.
 */
class StartOrganizationFlowTest extends TestCase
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
        $def = app(FlowRegistry::class)->get('start-organization');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        foreach (OrganizationFoundingGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_exo.'.$key);
        }
    }

    public function test_practice_founds_a_business_and_its_board_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walk('start-organization', self::P, [
            'kind' => ['value' => 'business'],
            'structure' => ['value' => 'worker-owned'],
            'name' => ['name' => 'Bicycle workshop', 'purpose' => 'It mends bicycles.'],
            'seats' => ['owner_seats' => 3],
            'check' => ['values' => ['need' => 'residency', 'board' => 'vacant', 'workers' => 'settings', 'cgc' => 'chamber']],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertTrue($walk['reads']['place']['may_act'], json_encode($walk['reads']['place']));
        $this->assertSame('accepted', $walk['acts']['found']['status'], $this->told($walk['acts']['found']));
        $this->assertSame('F-IND-012', $walk['acts']['found']['form']);
        $this->assertSame(['name' => 'Bicycle workshop', 'place' => 'Sample town'], $this->line($walk['reads']['made'], 'org_made')['args']);
        $this->assertSame('accepted', $walk['acts']['board']['status'], $this->told($walk['acts']['board']));
        $this->assertSame('F-ORG-003', $walk['acts']['board']['form']);
        $codet = $walk['reads']['codet'];
        $this->assertSame(['n' => 3, 'vacant' => 3], $this->line($codet, 'org_board_seats')['args'], json_encode($codet));
        // The thresholds come from the settings of the place (the fixture's resolver answers each default).
        $this->assertSame(['min' => 100], $this->line($codet, 'org_codet_first')['args']);
        $this->assertSame(['par' => 2000], $this->line($codet, 'org_codet_parity')['args']);
        $this->postJson('/api/flows/start-organization/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_real_mode_tells_a_person_with_no_residency_and_the_engine_refuses_with_the_reason(): void
    {
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=organizations.start')->assertOk()->json('flows.0');
        $this->assertSame('start-organization', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walk('start-organization', '', [
            'kind' => ['value' => 'nonprofit'],
            'name' => ['name' => 'Reading club', 'purpose' => 'It reads books.'],
        ], 'codet'); // a refused founding skips the steps of a registered organization
        $this->assertContains('org_no_place', $this->keys($walk['reads']['place']));
        $act = $walk['acts']['found'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-03', $act['who']);
        $this->assertSame(0, DB::table('organizations')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-012')->where('rejected', true)->count());
    }
}
