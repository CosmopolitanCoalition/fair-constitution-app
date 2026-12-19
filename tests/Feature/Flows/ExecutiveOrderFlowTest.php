<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\ExecutiveOrderGuide;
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
 * Lane GF6-B: the guided flow `executive-order` (a principal of an executive issues an order).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end on the sample executive: the three checks pass on a public works order
 *     resting on the sample law, the order issues through the real form (F-EXE-005) with its role,
 *     training and scope gates, and the public record holds it. Then nothing stays;
 *   - practice: an order about how an election runs fails the checks before it is filed, and the
 *     engine refuses it with the reason. Nothing stays;
 *   - real mode: a person with no seat on the executive is told so, the card offers practice only,
 *     and the engine refuses the order with the reason and the roles that may file it.
 */
class ExecutiveOrderFlowTest extends TestCase
{
    use ExoFlowSupport;

    private const P = '?mode=practice';

    private const CHECK = ['values' => ['reach' => 'law', 'elections' => 'never', 'who' => 'principal', 'court' => 'review']];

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
        $def = app(FlowRegistry::class)->get('executive-order');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame(ExecutiveOrderGuide::WHO, $def['audience']);
        foreach (ExecutiveOrderGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_exo.'.$key);
        }
    }

    public function test_practice_issues_an_order_on_the_sample_law_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-EXE-005');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walk('executive-order', self::P, [
            'domain' => ['value' => 'public-works'],
            'draft' => ['title' => 'Repair the park benches', 'body' => 'The parks office repairs the benches of the town park.'],
            'basis' => fn (array $reads) => array_intersect_key($reads['basis']['items'][0], array_flip(['id', 'type', 'name'])),
            'check' => self::CHECK,
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $office = $walk['reads']['office'];
        $this->assertTrue($office['may_act'], json_encode($office));
        $this->assertContains('eo_you_principal', $this->keys($office));
        $this->assertContains('eo_state_delegated', $this->keys($office));
        $this->assertSame('law', $walk['reads']['basis']['items'][0]['type']);
        $this->assertSame('Sample public works act', $walk['reads']['basis']['items'][0]['name']);
        $this->assertContains('eo_check_pass', $this->keys($walk['reads']['scope']), json_encode($walk['reads']['scope']));
        $act = $walk['acts']['issue'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-EXE-005', $act['form']);
        $this->assertTrue($act['practice']);
        $published = $walk['reads']['published'];
        $this->assertContains('eo_pub_issued', $this->keys($published), json_encode($published));
        $this->assertContains('eo_pub_record', $this->keys($published));
        $this->assertMatchesRegularExpression('/^EO-\d{4}-\d+$/', (string) $published['order_no']);
        $this->postJson('/api/flows/executive-order/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('executive_orders')->count());
        $this->assertNotContains('R-14', app(RoleService::class)->rolesFor($ann));
    }

    public function test_practice_an_order_about_how_an_election_runs_fails_the_checks_and_the_engine_refuses_it(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();

        $walk = $this->walk('executive-order', self::P, [
            'domain' => ['value' => 'electoral-process'],
            'draft' => ['title' => 'Move the polling day', 'body' => 'The vote closes one day early.'],
            'basis' => fn (array $reads) => array_intersect_key($reads['basis']['items'][0], array_flip(['id', 'type', 'name'])),
        ], 'published');
        $scope = $walk['reads']['scope'];
        $this->assertContains('eo_check_fail', $this->keys($scope), json_encode($scope));
        $why = (array) $this->line($scope, 'eo_check_why')['args'];
        $this->assertNotSame('', (string) $why['reason']);
        // Lane Q2: the engine words reach the person in plain words: no form id, no "jurisdiction".
        $this->assertRecordInPlainWords('executive-order scope', $why);
        $act = $walk['acts']['issue'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertSame($before, $this->everything());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$executive, $ann] = $this->realExecutive();
        $bo = $this->person('Bo');
        $q = '?subject=executive:'.$executive;

        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=executive.actions.order&subject=executive:'.$executive)->assertOk()->json('flows.0');
        $this->assertSame('executive-order', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walk('executive-order', $q, [
            'domain' => ['value' => 'public-works'],
            'draft' => ['title' => 'Repair the benches', 'body' => 'The parks office repairs the benches.'],
            'basis' => fn (array $reads) => array_intersect_key($reads['basis']['items'][0], array_flip(['id', 'type', 'name'])),
        ], 'published');
        $this->assertFalse($walk['reads']['office']['may_act']);
        $this->assertContains('eo_you_no_seat', $this->keys($walk['reads']['office']));
        $act = $walk['acts']['issue'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-14', $act['who']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('executive_orders')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-EXE-005')->where('rejected', true)->count());

        // A seated principal may start it for real: the card says so.
        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/api/flows?surface=executive.actions.order&subject=executive:'.$executive)->assertOk()->json('flows.0.may_act'));
    }

    /**
     * The Actions page form (POST /executives/{executive}/orders, ExecutiveActionController::storeOrder):
     * the controller finds the issuing seat from the signed-in person's own seat (ExecutiveActor::seatOf),
     * so the pre-issuance check reads it. A seated principal issues the order. A person with no seat is
     * refused and no order issues.
     */
    public function test_the_actions_page_issues_an_order_for_an_office_holder_and_refuses_a_person_with_no_seat(): void
    {
        [$executive, $ann] = $this->realExecutive();
        $law = (string) DB::table('laws')->value('id');
        $form = ['title' => 'Repair the park benches', 'body' => 'The parks office repairs the benches of the town park.',
            'enabling_type' => 'law', 'enabling_id' => $law, 'target_domain' => 'public_works'];

        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $refused = $this->postJson('/executives/'.$executive.'/orders', $form);
        $this->assertContains($refused->status(), [403, 422], (string) $refused->getContent());
        $this->assertSame(0, DB::table('executive_orders')->where('status', 'issued')->count());
        $this->reported = [];

        $this->actingAs($ann);
        $this->from('/executives/'.$executive.'/actions')->post('/executives/'.$executive.'/orders', $form)
            ->assertRedirect('/executives/'.$executive.'/actions')->assertSessionHasNoErrors();
        $seat = (string) DB::table('executive_members')->where('executive_id', $executive)->where('user_id', $ann->id)->value('id');
        $order = DB::table('executive_orders')->where('status', 'issued')->first();
        $this->assertNotNull($order, json_encode(DB::table('executive_orders')->get()));
        $this->assertSame($seat, (string) $order->issued_by_member_id);
        $this->assertSame('Repair the park benches', $order->title);
        $this->assertSame([], $this->reported);
    }

    /** @return array{string, \App\Models\User} a delegated executive with one law in force; ann is a seated principal */
    private function realExecutive(): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        $executive = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'legislature_id' => $legislature,
            'act_number' => 'Act '.$now->year.'-1', 'title' => 'Public works act', 'kind' => 'ordinary', 'scale' => json_encode([$place]),
            'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => $now, 'enacted_at' => $now,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5, 'created_at' => $now, 'updated_at' => $now]);
        $ann = $this->person('Ann');
        DB::table('executive_members')->insert(['id' => (string) Str::uuid(), 'executive_id' => $executive, 'user_id' => $ann->id,
            'role' => 'principal', 'rank' => 0, 'joined_at' => $now->toDateString(), 'selection' => 'delegated_proportional', 'status' => 'seated',
            'created_at' => $now, 'updated_at' => $now]);

        return [$executive, $ann];
    }
}
