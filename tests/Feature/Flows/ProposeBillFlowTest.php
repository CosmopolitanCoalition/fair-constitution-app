<?php

namespace Tests\Feature\Flows;

use App\Models\Bill;
use App\Models\Law;
use App\Models\LawVersion;
use App\Services\EnactmentService;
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
 *     refuses the bill with the reason and the roles that may file it;
 *   - work row W-0878: a member amends a real bill through the flow (F-LEG-007, kind amendment), and
 *     the chamber's adopted motion makes the new text version 2. The practice run carries the sample
 *     bill through the amendment and the floor vote to an enacted law with its first version.
 */
class ProposeBillFlowTest extends TestCase
{
    use ExoFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootExo();
        // Work row W-0878: the enactment writes the law and its first version from the bill's current
        // version, as EnactmentService::enact does. Only the act number differs: the real one is
        // numbered by a Postgres expression, which the sqlite fixture connection cannot run.
        $this->mock(EnactmentService::class, fn ($m) => $m->shouldReceive('enact')->andReturnUsing(function (Bill $bill) {
            $now = now();
            $law = (string) Str::uuid();
            $text = (string) $bill->currentVersion()->law_text;
            DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $bill->jurisdiction_id, 'legislature_id' => $bill->legislature_id,
                'act_number' => 'Act '.$now->year.'-01', 'title' => $bill->title, 'kind' => Law::KIND_ORDINARY, 'scale' => json_encode($bill->scale ?? []),
                'origin' => Law::ORIGIN_BILL, 'enacting_bill_id' => $bill->id, 'status' => Law::STATUS_IN_FORCE, 'current_version_no' => 1,
                'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('law_versions')->insert(['id' => (string) Str::uuid(), 'law_id' => $law, 'version_no' => 1, 'text' => $text,
                'text_hash' => hash('sha256', $text), 'source' => LawVersion::SOURCE_ENACTMENT, 'source_ref_type' => 'bill',
                'source_ref_id' => $bill->id, 'created_at' => $now]);
            $bill->forceFill(['status' => Bill::STATUS_ENACTED, 'enacted_at' => $now, 'enacted_law_id' => $law])->save();

            return Law::query()->findOrFail($law);
        }));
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
            'amendment' => ['amendment_text' => 'The parks of the town open at seven and close at ten.'],
            'check' => ['values' => ['next' => 'motion', 'readings' => 'motion', 'both' => 'both', 'law' => 'version']],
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
        // Work row W-0878: the amendment is a motion of the member; the sample chamber adopts it,
        // sends the bill to the floor and enacts it. The law starts at version 1 with the amended text.
        $amend = $walk['acts']['amend'];
        $this->assertSame('accepted', $amend['status'], $this->told($amend));
        $this->assertSame('F-LEG-007', $amend['form']);
        $this->assertTrue($amend['practice']);
        $enacted = $walk['reads']['enacted'];
        $this->assertTrue($enacted['enacted'], json_encode($enacted).$this->told($amend));
        $this->assertSame(2, $enacted['bill_versions']);
        $this->assertSame(1, $enacted['law_version']);
        $this->assertSame('The parks of the town open at seven and close at ten.', $enacted['law_text']);
        $this->assertSame(['title' => 'Park hours'], $this->line($enacted, 'pb_law_made')['args']);
        $this->postJson('/api/flows/propose-bill/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('bills')->count());
        $this->assertSame(0, DB::table('laws')->count());
        $this->assertSame(0, DB::table('motions')->count());
        $this->assertNotContains('R-09', app(RoleService::class)->rolesFor($ann));
    }

    /**
     * Work row W-0878: a member introduces a real bill and amends it through the flow in the open
     * sitting of the chamber. The motion is filed as F-LEG-007, kind amendment, with the new text.
     * When the chamber adopts the motion, the new text is version 2 of the bill, and the flow shows it.
     */
    public function test_a_member_amends_a_real_bill_through_the_flow(): void
    {
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'total_seats' => 3,
            'type_a_seats' => 3, 'type_b_seats' => 0, 'quorum_required' => 2]);
        $people = ['ann' => $this->person('Ann'), 'bo' => $this->person('Bo'), 'cy' => $this->person('Cy')];
        $members = [];
        foreach (array_values($people) as $i => $p) {
            $members[] = $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => $p->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1, 'seated_at' => now()]);
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'scheduled_for' => now(), 'opened_at' => now(), 'serving_at_open' => 3, 'quorum_required' => 2, 'agenda' => '[]',
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $m) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $m,
                'status' => 'present', 'recorded_via_form' => 'F-LEG-002', 'recorded_at' => now()]);
        }
        $q = '?subject=legislature:'.$legislature;
        $this->actingAs($people['ann']);

        $walk = $this->walk('propose-bill', $q, [
            'kind' => ['value' => 'ordinary'],
            'draft' => ['title' => 'Park hours', 'law_text' => 'The parks open at seven.'],
            'amendment' => ['amendment_text' => 'The parks open at seven and close at ten.'],
        ], 'readings');
        $this->assertSame('accepted', $walk['acts']['introduce']['status'], $this->told($walk['acts']['introduce']));
        $amend = $walk['acts']['amend'];
        $this->assertSame('accepted', $amend['status'], $this->told($amend));
        $this->assertSame('F-LEG-007', $amend['form']);
        $this->assertArrayNotHasKey('practice', $amend);
        $bill = DB::table('bills')->where('legislature_id', $legislature)->first();
        $motion = DB::table('motions')->where('bill_id', $bill->id)->first();
        $this->assertSame('amendment', $motion->kind);
        $this->assertSame('The parks open at seven and close at ten.', $motion->amendment_text);
        $this->assertSame($session, (string) $motion->session_id);
        $this->assertSame($members[0], (string) $motion->moved_by_member_id);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-LEG-007')->where('rejected', false)->where('actor_user_id', $people['ann']->id)->count());
        $this->assertContains('pb_amend_waits', $this->keys($this->getJson('/api/flows/propose-bill/steps/enacted'.$q)->assertOk()->json()));

        // The chamber votes on the motion; adopted, the new text is version 2 of the bill.
        foreach ($people as $p) {
            app(\App\Domain\Engine\ConstitutionalEngine::class)->file('F-LEG-004', $p, ['vote_id' => (string) $motion->vote_id, 'value' => 'yes']);
        }
        $vote = \App\Models\ChamberVote::query()->findOrFail((string) $motion->vote_id);
        if ($vote->status === \App\Models\ChamberVote::STATUS_OPEN) {
            app(\App\Services\ChamberVoteService::class)->close($vote);
        }
        $this->assertSame(2, (int) DB::table('bills')->where('id', $bill->id)->value('current_version_no'));
        $this->assertSame('The parks open at seven and close at ten.', DB::table('bill_versions')->where('bill_id', $bill->id)->where('version_no', 2)->value('law_text'));
        $read = $this->getJson('/api/flows/propose-bill/steps/enacted'.$q)->assertOk()->json();
        $this->assertSame(2, $read['bill_versions']);
        $this->assertFalse($read['enacted']);
        $this->assertSame([], $this->reported);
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
