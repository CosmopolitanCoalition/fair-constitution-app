<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\CommitteeMeetingFlow;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF5-A: the guided flow `committee-meeting` (a committee chair runs a meeting).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end on the sample committee: the chair calls the meeting (F-CHR-001) and
 *     opens it (F-CHR-005), votes on the bill as a member (F-LEG-005) and the sample members vote
 *     by script, the committee passes the bill, the chair files the report (F-CHR-004), sends the
 *     bill to the floor (F-CHR-003) and closes the meeting with its minutes (F-CHR-006). Every act
 *     through the real engine with its gates. Then nothing stays;
 *   - real mode: a person who does not chair the committee is told so before the act, and the
 *     engine refuses the call with the reason and the roles that may file it. No meeting is made.
 *
 * Runs on the sqlite fixture tables made from the baseline (Concerns/CivicFlowFixture, BaselineTables).
 */
class CommitteeMeetingFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    private const F = '/api/flows/committee-meeting/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'committee_reports']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_leg.json')), true);
        $def = app(FlowRegistry::class)->get('committee-meeting');
        $this->assertNotNull($def);
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertNotNull($scenario);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        foreach (CommitteeMeetingFlow::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_leg.'.$key);
        }
    }

    public function test_practice_runs_a_meeting_from_the_call_to_the_minutes_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-CHR-001');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $room = $this->getJson(self::F.'steps/room'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($room['may_act'], json_encode($room));
        $this->assertContains('cm_you_chair', $this->keys($room));
        $this->assertSame(['n' => 3], $this->line($room, 'cm_seats')['args']);
        $this->assertSame(['n' => 1], $this->line($room, 'cm_bills')['args']);

        $this->next('room', 'agenda');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'agenda', 'answer' => ['item' => 'The bill on park benches']])->assertOk();
        $this->next('agenda', 'call');
        $this->accepted('call', 'F-CHR-001');
        $this->next('call', 'open');
        $this->accepted('open', 'F-CHR-005');

        $this->next('open', 'bill');
        $bill = $this->getJson(self::F.'steps/bill'.self::P)->assertOk()->json();
        $this->assertSame('Sample bill on park benches', $this->line($bill, 'cm_b_title')['args']['title']);
        $this->assertSame(['r' => 2, 'n' => 3], $this->line($bill, 'cm_b_need')['args']);
        $this->assertSame(['left' => 3], $this->line($bill, 'cm_b_open')['args']);

        $this->next('bill', 'value');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $this->next('value', 'vote');
        $act = $this->accepted('vote', 'F-LEG-005');
        $this->assertSame(['accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));

        $this->next('vote', 'tally');
        $tally = $this->getJson(self::F.'steps/tally'.self::P)->assertOk()->json();
        $this->assertSame('reported', $tally['bill_status'], json_encode($tally));
        $this->assertSame(['yes' => 3, 'no' => 0, 'abstain' => 0], $this->line($tally, 'cm_b_tally')['args']);
        $this->assertContains('cm_b_reported', $this->keys($tally));

        $this->next('tally', 'report');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'report', 'answer' => ['title' => 'Benches', 'body' => 'The committee passed the bill.']])->assertOk();
        $this->next('report', 'file');
        $this->accepted('file', 'F-CHR-004');
        $this->next('file', 'refer');
        $this->accepted('refer', 'F-CHR-003');
        $this->next('refer', 'minutes');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'minutes', 'answer' => ['minutes' => 'The committee met and passed the bill.']])->assertOk();
        $this->next('minutes', 'adjourn');
        $this->accepted('adjourn', 'F-CHR-006');

        $this->next('adjourn', 'closed');
        $closed = $this->getJson(self::F.'steps/closed'.self::P)->assertOk()->json();
        $this->assertContains('cm_c_adjourned', $this->keys($closed));
        $this->assertSame('Sample bill on park benches', $this->line($closed, 'cm_c_floor')['args']['title']);

        $this->next('closed', 'check');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'check', 'answer' => ['values' => [
            'who' => 'chair', 'meeting' => 'in-meeting', 'floor' => 'after-pass', 'report' => 'public']]])->assertOk()
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson(self::F.'next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson(self::F.'finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('committee_meetings')->count());
        $this->assertNotContains('R-12', app(RoleService::class)->rolesFor($ann));
    }

    public function test_real_mode_tells_a_person_who_does_not_chair_and_the_engine_refuses_with_the_reason(): void
    {
        [$committee, $people] = $this->realCommittee();
        $q = '?subject=committee:'.$committee;

        // A committee member who is not its chair.
        $this->actingAs($people['bo']);
        $room = $this->getJson(self::F.'steps/room'.$q)->assertOk()->json();
        $this->assertFalse($room['may_act']);
        $this->assertContains('cm_you_member', $this->keys($room));
        $this->assertContains('gate_practice', $this->keys($room));
        $this->assertFalse($this->getJson('/api/flows?surface=legislature.committee.chair&subject=committee:'.$committee)->assertOk()->json('flows.0.may_act'));

        $this->postJson(self::F.'next'.$q, ['from' => 'room'])->assertOk()->assertJsonPath('at', 'agenda');
        $this->putJson(self::F.'answer'.$q, ['step' => 'agenda', 'answer' => ['item' => 'Roads']])->assertOk();
        $this->postJson(self::F.'next'.$q, ['from' => 'agenda'])->assertOk()->assertJsonPath('at', 'call');
        $act = $this->postJson(self::F.'acts/call'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-12', $act['who']);
        $this->assertSame(0, DB::table('committee_meetings')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-CHR-001')->where('rejected', true)->count());

        // The chair may start it for real.
        $this->actingAs($people['ann']);
        $this->assertTrue($this->getJson('/api/flows?surface=legislature.committee.chair&subject=committee:'.$committee)->assertOk()->json('flows.0.may_act'));
    }

    private function next(string $from, string $at): void
    {
        $this->postJson(self::F.'next'.self::P, ['from' => $from])->assertOk()->assertJsonPath('at', $at);
    }

    private function accepted(string $step, string $form): array
    {
        $act = $this->postJson(self::F.'acts/'.$step.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'] ?? null, $step.': '.$this->told($act));
        $this->assertTrue($act['practice']);
        $this->assertSame($form, $act['form']);

        return $act;
    }

    /**
     * A real chamber of three and its seated committee; ann chairs it.
     *
     * @return array{string, array<string, \App\Models\User>}
     */
    private function realCommittee(): array
    {
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        $committee = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton']);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $people = [];
        $ids = [];
        foreach (['ann', 'bo', 'cy'] as $i => $name) {
            $people[$name] = $this->person(ucfirst($name));
            $ids[$name] = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $ids[$name], 'legislature_id' => $legislature, 'user_id' => $people[$name]->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
        }
        DB::table('committees')->insert(['id' => $committee, 'legislature_id' => $legislature, 'name' => 'Roads', 'seats' => 3,
            'chair_member_id' => $ids['ann'], 'status' => 'seated']);
        foreach ($ids as $memberId) {
            DB::table('committee_seats')->insert(['id' => (string) Str::uuid(), 'committee_id' => $committee, 'member_id' => $memberId, 'status' => 'seated']);
        }

        return [$committee, $people];
    }
}
