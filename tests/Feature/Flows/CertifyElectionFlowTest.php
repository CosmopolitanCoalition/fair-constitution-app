<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CertifyElectionGuide;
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
 * Lane GF6-B: the guided flow `certify-election` (a member of the election board checks a
 * candidacy, reads the count and certifies).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end on the sample board: the sample ballots were cast through the real ballot
 *     form, the election clock path closed the vote and the real count job counted it. The person
 *     accepts the waiting candidacy (F-ELB-002, residency is the only ground), reads the rounds,
 *     certifies (F-ELB-004) and reads who takes a seat. Then nothing stays;
 *   - real mode: a person who holds no board seat is told so, the card offers practice only, and the
 *     engine refuses the decision with the reason and the roles that may file it.
 */
class CertifyElectionFlowTest extends TestCase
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
        $def = app(FlowRegistry::class)->get('certify-election');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame(CertifyElectionGuide::WHO, $def['audience']);
        foreach (CertifyElectionGuide::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_exo.'.$key);
        }
    }

    public function test_practice_checks_a_candidacy_reads_the_count_certifies_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-ELB-004');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walk('certify-election', self::P, [
            'decide' => ['value' => 'validate'],
            'check' => ['values' => ['ground' => 'residency', 'close' => 'clock', 'count' => 'box', 'seat' => 'automatic']],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $board = $walk['reads']['board'];
        $this->assertTrue($board['may_act'], json_encode($board));
        $this->assertContains('cert_you_member', $this->keys($board));
        $this->assertContains('cert_cand_home_yes', $this->keys($walk['reads']['candidate']), json_encode($walk['reads']['candidate']));
        $this->assertSame('accepted', $walk['acts']['validate']['status'], $this->told($walk['acts']['validate']));
        $this->assertSame('F-ELB-002', $walk['acts']['validate']['form']);
        $count = $walk['reads']['count'];
        $this->assertContains('cert_count_race', $this->keys($count), json_encode($count));
        $this->assertContains('cert_count_elected', $this->keys($count));
        $this->assertSame('accepted', $walk['acts']['certify']['status'], $this->told($walk['acts']['certify']));
        $this->assertSame('F-ELB-004', $walk['acts']['certify']['form']);
        $this->assertTrue($walk['acts']['certify']['practice']);
        $this->assertContains('cert_seated_who', $this->keys($walk['reads']['seated']), json_encode($walk['reads']['seated']));
        $this->postJson('/api/flows/certify-election/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('tabulations')->count());
        $this->assertNotContains('R-08', app(RoleService::class)->rolesFor($ann));
    }

    public function test_real_mode_tells_a_person_with_no_board_seat_and_the_engine_refuses_with_the_reason(): void
    {
        $now = now();
        $place = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $place, 'is_bootstrap' => false, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now]);
        $ann = $this->person('Ann');
        DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $board, 'user_id' => $ann->id,
            'status' => 'seated', 'term_starts_on' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        // One candidacy waits for the board, so the decision reaches the engine.
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => 'approval_open', 'trigger' => 'scheduled', 'election_board_id' => $board, 'approval_opens_at' => $now,
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'election_id' => $election, 'user_id' => $this->person('Cy')->id,
            'status' => 'registered', 'residency_attested_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $bo = $this->person('Bo');
        $q = '?subject=election_board:'.$board;

        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=elections.board&subject=election_board:'.$board)->assertOk()->json('flows.0');
        $this->assertSame('certify-election', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walk('certify-election', $q, ['decide' => ['value' => 'validate']], 'closed');
        $this->assertContains('cert_you_no_seat', $this->keys($walk['reads']['board']));
        $act = $walk['acts']['validate'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-08', $act['who']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-ELB-002')->where('rejected', true)->count());
        $this->assertSame(1, DB::table('candidacies')->where('status', 'registered')->count(), 'the candidacy still waits');

        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/api/flows?surface=elections.board&subject=election_board:'.$board)->assertOk()->json('flows.0.may_act'));
    }
}
