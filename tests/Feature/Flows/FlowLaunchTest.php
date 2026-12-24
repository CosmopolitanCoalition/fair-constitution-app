<?php

namespace Tests\Feature\Flows;

use App\Models\Bill;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Services\BillService;
use App\Services\Flows\FlowLaunch;
use App\Services\Flows\FlowRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF4: the launch cards of the guided flows (GET /api/flows, App\Services\Flows\FlowLaunch).
 *
 *   - the list holds every flow file a person runs on the flow page, with its words, minutes and group;
 *   - may act now comes from the flow's own first read: a person with no seat sees practice only,
 *     with the reason; a seated member may start the real vote with its subject;
 *   - a person who finished a practice sees it marked;
 *   - a guest sees practice only; a card shown only while the person may act stays hidden.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class FlowLaunchTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'election_races', 'legislature_district_jurisdictions',
            'ballot_envelopes', 'cases', 'panels', 'panel_judges',
            // Lane GF9: the first reads of the referendum, committee, emergency and governor guides.
            'referendum_questions', 'committee_preferences', 'emergency_powers', 'chamber_vote_proposals', 'departments']);
        // A table and a column of a dated migration (2026_07_29 Type B grouping), not in the baseline:
        // the ballot read joins them.
        if (! Schema::hasColumn('election_races', 'type_b_panel_id')) {
            Schema::table('election_races', fn ($t) => $t->uuid('type_b_panel_id')->nullable());
        }
        // W-0527: the first read of the set-up-bundle guide asks which tools a person has on.
        Schema::dropIfExists('node_choices');
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        // The first read of the first-broadcast guide asks for the stream accounts of the person.
        Schema::dropIfExists('user_integrations');
        (require base_path('database/migrations/2026_12_03_140000_create_user_integrations_table.php'))->up();
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('user_integrations');
        Schema::dropIfExists('node_choices');
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_list_holds_every_flow_file_with_its_card_words(): void
    {
        $this->actingAs($this->person('Zed'));
        $flows = collect($this->getJson('/api/flows')->assertOk()->json('flows'))->keyBy('id');

        $want = collect(app(FlowRegistry::class)->all())->filter(fn ($d) => ($d['listed'] ?? true) !== false)->keys()->sort()->values()->all();
        $this->assertSame($want, $flows->keys()->sort()->values()->all());
        $this->assertNotContains('first-start', $flows->keys()->all(), 'the first start has no card: a box starts it by itself');
        foreach ($flows as $id => $card) {
            $this->assertIsString($card['learn'], $id);
            $this->assertIsInt($card['minutes'], $id);
            $this->assertNotSame('error', $card['why'], $id.': the first read answered '.json_encode($this->reported));
            $this->assertSame('/flows/'.$id.'?mode=practice', $card['practice_href']);
            $this->assertNull($card['practice_done'], $id);
        }
        $this->assertSame('voter', $flows['ranked-ballot']['group']);
        $this->assertSame('judge', $flows['court-hearing']['group']);
        // Add a task reads nothing before its act: any signed-in person may start it.
        $this->assertTrue($flows['add-task']['may_act']);
        // A ballot with no race open, a board with no seat: practice only, with the reason.
        $this->assertFalse($flows['ranked-ballot']['may_act']);
        $this->assertSame('none', $flows['ranked-ballot']['why']);
        $this->assertSame('none', $flows['board-chair-vote']['why']);
        $this->assertSame([], $this->reported);
    }

    public function test_a_person_with_no_seat_sees_practice_only_and_a_member_may_start_the_real_vote(): void
    {
        [$vote, $members] = $this->realChamber();
        $q = '/api/flows?surface=legislature.session.open-vote&subject=vote:'.$vote;

        $this->actingAs($this->person('Zed'));
        $cards = $this->getJson($q)->assertOk()->json('flows');
        $this->assertCount(1, $cards);
        $card = $cards[0];
        $this->assertSame('chamber-vote', $card['id']);
        $this->assertFalse($card['may_act'], 'no seat: no Start');
        $this->assertSame('no_seat', $card['why']);
        $this->assertTrue($card['practice'], 'practice is always offered');
        $this->assertSame('/flows/chamber-vote?mode=practice', $card['practice_href']);

        $this->actingAs($members['bo']);
        $card = $this->getJson($q)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], 'a seated member who has not voted may start');
        $this->assertNull($card['why']);
        $this->assertSame('vote:'.$vote, $card['subject']);
        $this->assertSame('/flows/chamber-vote?subject='.rawurlencode('vote:'.$vote), $card['href']);

        // The same read as the flow's first screen: the gate is the guide's, never a second copy.
        [$may, $why] = app(FlowLaunch::class)->mayAct(app(FlowRegistry::class)->get('chamber-vote'), $members['bo'], 'vote:'.$vote);
        $floor = $this->getJson('/api/flows/chamber-vote/steps/floor?subject=vote:'.$vote)->assertOk()->json();
        $this->assertSame($floor['may_act'], $may);
        $this->assertNull($why);

        // A subject of another kind is not passed.
        $this->assertSame('', $this->getJson('/api/flows?surface=legislature.session.open-vote&subject=case:'.$vote)->json('flows.0.subject'));
        $this->assertSame([], $this->reported);
    }

    public function test_a_finished_practice_is_marked_on_its_card(): void
    {
        $ann = $this->person('Ann');
        DB::table('flow_completions')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'flow_id' => 'chamber-vote',
            'flow_version' => 1, 'passed' => true, 'right_count' => 4, 'question_count' => 4, 'finished_at' => now(), 'passed_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann);
        $flows = collect($this->getJson('/api/flows')->assertOk()->json('flows'))->keyBy('id');
        $this->assertTrue($flows['chamber-vote']['practice_done']['passed']);
        $this->assertSame(4, $flows['chamber-vote']['practice_done']['right']);
        $this->assertNull($flows['court-hearing']['practice_done'], 'one completion marks one flow');

        // Another person's completion is not theirs.
        $this->actingAs($this->person('Bea'));
        $this->assertNull($this->getJson('/api/flows')->json('flows.'.$flows->keys()->search('chamber-vote').'.practice_done'));
    }

    /** Lane F29-W5: a run left open shows on its card as "Continue" at the chapter of its step. */
    public function test_an_open_run_shows_where_to_continue(): void
    {
        $ann = $this->person('Ann');
        $run = fn (string $flow, string $mode, ?string $at, $finished = null) => DB::table('flow_runs')->insert([
            'id' => (string) Str::uuid(), 'flow_id' => $flow, 'flow_version' => 1, 'holder' => 'user:'.$ann->id, 'user_id' => $ann->id,
            'mode' => $mode, 'subject_ref' => '', 'at' => $at, 'answers' => '{}', 'acts' => '{}', 'pass' => 1, 'variant' => null,
            'finished_at' => $finished, 'created_at' => now(), 'updated_at' => now()]);
        $run('add-task', 'real', 'title');
        $run('chamber-vote', 'practice', 'floor');
        $run('court-hearing', 'practice', 'docket', now());
        $run('ranked-ballot', 'practice', null);
        $this->actingAs($ann);
        $flows = collect($this->getJson('/api/flows')->assertOk()->json('flows'))->keyBy('id');

        $task = collect(app(FlowRegistry::class)->get('add-task')['steps'])->firstWhere('id', 'title');
        $this->assertSame(['mode' => 'real', 'at' => 'title', 'chapter' => 'ch_'.$task['chapter'], 'href' => '/flows/add-task'], $flows['add-task']['open']);
        $this->assertSame('practice', $flows['chamber-vote']['open']['mode']);
        $this->assertSame('/flows/chamber-vote?mode=practice', $flows['chamber-vote']['open']['href']);
        $this->assertNull($flows['court-hearing']['open'], 'a finished run is not open');
        $this->assertNull($flows['ranked-ballot']['open'], 'a run with no step yet is not open');

        // Another person's run is not theirs.
        $this->actingAs($this->person('Bea'));
        $this->assertNull(collect($this->getJson('/api/flows')->json('flows'))->keyBy('id')['add-task']['open']);
    }

    public function test_a_guest_sees_practice_only_and_a_may_act_card_stays_hidden(): void
    {
        $flows = $this->getJson('/api/flows')->assertOk()->json('flows');
        $this->assertNotEmpty($flows);
        foreach ($flows as $card) {
            $this->assertFalse($card['may_act'], $card['id']);
            $this->assertSame('sign_in', $card['why'], $card['id']);
        }
        // The Community home shows the ballot card only while a race is open to the person.
        $this->actingAs($this->person('Zed'));
        $this->assertSame([], $this->getJson('/api/flows?surface=community.home')->assertOk()->json('flows'));
        // A practice-only place shows no real start.
        $card = collect($this->getJson('/api/flows?surface=learn.legislature')->assertOk()->json('flows'))->firstWhere('id', 'chamber-vote');
        $this->assertNotNull($card);
        $this->assertFalse($card['real']);
        $this->getJson('/api/flows?surface=Not%20A%20Place')->assertStatus(422);
    }

    /** One open floor vote in a chamber of five seated members (as ChamberVoteFlowTest makes it). */
    private function realChamber(): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        $ids = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $members[$name] = $this->person(ucfirst($name));
            $ids[$name] = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $ids[$name], 'legislature_id' => $legislature, 'user_id' => $members[$name]->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'opened_at' => $now, 'serving_at_open' => 5, 'quorum_required' => 3, 'agenda' => '[]']);
        foreach ($ids as $memberId) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $memberId, 'status' => 'present']);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $ids['ann'],
            'title' => 'Clean Water Act', 'act_type' => 'ordinary', 'scale' => json_encode([$place]), 'status' => 'introduced']);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Water is kept clean.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->moveToFloor(Bill::query()->findOrFail($bill), LegislatureSession::query()->findOrFail($session),
            LegislatureMember::query()->findOrFail($ids['ann']));

        return [(string) $vote->id, $members];
    }
}
