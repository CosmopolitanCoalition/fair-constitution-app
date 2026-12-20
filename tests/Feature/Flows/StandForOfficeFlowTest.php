<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CandidacyGuide;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-B: the guided flow `stand-for-office`.
 *
 *   - practice, end to end: the sample election in its approval phase as the one choice, the
 *     residency statement, the statement, the candidacy through the real F-IND-011, the two phases,
 *     endorsements, the candidacy read back, the check questions and the completion. Then nothing
 *     stays: no sample election, no residency, no candidacy, no chain entry;
 *   - real mode: a person with no residency is told so on the first screen, and a crafted
 *     declaration is refused by the engine with the reason and the role that may file. A resident
 *     who does not state residency is refused with the form's reason. A resident who does is
 *     registered, and the page link names the candidacy.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class StandForOfficeFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['election_races', 'legislature_district_jurisdictions']);
        // The board's validation reads the race footprint (RaceFootprint::bestRaceForUser), which joins the panel table of a later migration.
        \Illuminate\Support\Facades\Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        \Illuminate\Support\Facades\Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_declares_a_candidacy_in_the_sample_election_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();
        $next = fn (string $from, string $at) => $this->postJson('/api/flows/stand-for-office/next'.self::P, ['from' => $from])->assertOk()->assertJsonPath('at', $at);
        $answer = fn (string $step, array $a) => $this->putJson('/api/flows/stand-for-office/answer'.self::P, ['step' => $step, 'answer' => $a])->assertOk();

        $next('what', 'office');
        $open = $this->getJson('/api/flows/stand-for-office/steps/office'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($open['open']);
        $this->assertCount(1, $open['offices']);
        $office = $open['offices'][0];
        $this->assertSame(['Sample town', 'general'], [$office['place'], $office['kind']]);

        $answer('office', ['why' => 'open', 'election_id' => $office['election_id'], 'place' => $office['place']]);
        $next('office', 'attest');
        $answer('attest', ['value' => 'yes']);
        $next('attest', 'statement');
        $answer('statement', ['platform_statement' => 'Sample statement. I stand to keep the parks open.']);
        $next('statement', 'declare');

        $act = $this->postJson('/api/flows/stand-for-office/acts/declare'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-011', $act['form']);
        // Work row W-0872: the sample election board validates the candidacy through the real F-ELB-002.
        $this->assertSame(['accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['Sample election board member'], array_column($act['others'], 'by'));
        $this->assertSame(['F-ELB-002', 1, 'cand_board_validated'], [$act['others'][0]['form'], $act['others'][0]['validated'], $act['others'][0]['label']]);

        $next('declare', 'phases');
        $next('phases', 'endorse');
        $next('endorse', 'page');
        $page = $this->getJson('/api/flows/stand-for-office/steps/page'.self::P)->assertOk()->json();
        $this->assertSame('validated', $page['stage']);
        $this->assertSame(['place' => 'Sample town'], $this->line($page, 'cand_mine_validated')['args']);
        $this->assertContains('cand_phase_approval', $this->keys($page));
        $this->assertContains('cand_mine_practice', $this->keys($page));
        $this->assertSame([], $page['links']);

        $next('page', 'check');
        $answer('check', ['values' => ['need' => 'residency', 'when' => 'approval', 'finalists' => 'approvals', 'endorse' => 'not-a-vote']])
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/stand-for-office/next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/stand-for-office/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('candidacies')->count());
        $this->assertSame(0, DB::table('elections')->count());
        $this->assertSame(0, DB::table('residency_confirmations')->count());
        $this->assertSame(0, DB::table('election_boards')->count());
    }

    /** Work row W-0872: the board's validation move belongs to a practice world only. */
    public function test_the_board_move_is_refused_outside_a_practice_world(): void
    {
        $out = app(CandidacyGuide::class)->run('candidacy.board', FlowHolder::person($this->person('Ann')), []);
        $this->assertSame('refused', $out['status']);
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-ELB-002')->count());
    }

    public function test_real_mode_tells_a_person_with_no_residency_and_the_engine_refuses_with_the_reason(): void
    {
        [$place, $election] = $this->realElection();
        $zed = $this->person('Zed');
        $this->actingAs($zed);

        $open = $this->getJson('/api/flows/stand-for-office/steps/office')->assertOk()->json();
        $this->assertFalse($open['open']);
        $this->assertSame('not_resident', $open['why']);
        $this->putJson('/api/flows/stand-for-office/answer', ['step' => 'office', 'answer' => ['why' => 'not_resident']])->assertOk();
        // Nothing to declare: the flow goes to the screen that says so and offers practice.
        $this->postJson('/api/flows/stand-for-office/next', ['from' => 'office'])->assertOk()->assertJsonPath('at', 'closed');

        // A declaration sent anyway is the engine's to refuse: residency is the one requirement.
        $guide = app(CandidacyGuide::class);
        $refused = $guide->run('candidacy.declare', FlowHolder::person($zed), ['office' => ['election_id' => $election], 'attest' => 'yes']);
        $this->assertSame('refused', $refused['status']);
        $this->assertNotSame('', trim((string) $refused['reason']));
        $this->assertSame(['R-03'], $refused['who']);
        $this->assertSame(0, DB::table('candidacies')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-011')->where('rejected', true)->count());

        // A resident who does not state residency is refused by the form; one who does is registered.
        $ann = $this->person('Ann');
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0]);
        $this->actingAs($ann);
        $open = $this->getJson('/api/flows/stand-for-office/steps/office')->assertOk()->json();
        $this->assertTrue($open['open']);
        $this->assertSame($election, $open['offices'][0]['election_id']);
        $this->putJson('/api/flows/stand-for-office/answer', ['step' => 'office', 'answer' => ['why' => 'open', 'election_id' => $election, 'place' => 'Riverton']])->assertOk();
        $this->putJson('/api/flows/stand-for-office/answer', ['step' => 'attest', 'answer' => ['value' => 'no']])->assertOk();
        $act = $this->postJson('/api/flows/stand-for-office/acts/declare')->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertStringContainsString('resid', strtolower($act['reason']));
        $this->assertSame(0, DB::table('candidacies')->count());

        $this->putJson('/api/flows/stand-for-office/answer', ['step' => 'attest', 'answer' => ['value' => 'yes']])->assertOk();
        $act = $this->postJson('/api/flows/stand-for-office/acts/declare')->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $candidacy = DB::table('candidacies')->where('user_id', $ann->id)->sole();
        $this->assertSame([$election, 'registered'], [(string) $candidacy->election_id, (string) $candidacy->status]);
        // Work row W-0872: the real candidacy filed through the flow derives the candidate role.
        app(\App\Services\RoleService::class)->flush();
        $this->assertContains('R-06', app(\App\Services\RoleService::class)->rolesFor($ann->fresh()));
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-011')->where('rejected', false)->where('actor_user_id', $ann->id)->count());
        $page = $this->getJson('/api/flows/stand-for-office/steps/page')->assertOk()->json();
        $this->assertSame([['key' => 'cand_link_page', 'href' => '/candidates/'.$candidacy->id]], $page['links']);
        // The election is declared: the first screen now says so.
        $this->getJson('/api/flows/stand-for-office/steps/office')->assertOk()->assertJsonPath('why', 'declared');
    }

    /** @return array{string, string} a real place and its general election in the approval phase */
    private function realElection(): array
    {
        $place = (string) Str::uuid();
        $election = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => 'approval_open', 'trigger' => 'scheduled', 'approval_opens_at' => now(), 'finalist_cutoff_at' => now()->addDays(30)]);

        return [$place, $election];
    }
}
