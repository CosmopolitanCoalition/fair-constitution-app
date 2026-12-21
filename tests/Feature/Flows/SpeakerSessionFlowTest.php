<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\SpeakerSessionFlow;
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
 * Lane GF5-A: the guided flow `speaker-session` (the Speaker runs a sitting from opening to closing).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide is in the catalogue;
 *   - practice, end to end on the sample chamber: the Speaker opens the session (F-SPK-001), marks
 *     their own presence (F-LEG-002) and the sample members mark theirs, publishes the quorum count
 *     (F-SPK-003), moves the question (F-LEG-007), the members tie it 2 to 2 by script, the Speaker
 *     breaks the tie (F-SPK-004), writes the minutes and closes the session (F-SPK-009). Every act
 *     through the real engine with its role and training gates. Then nothing stays: every table
 *     holds the same rows, the audit chain head is unchanged, the person holds no office;
 *   - real mode: a person who is not the chamber's Speaker is told so before the act, and the
 *     engine refuses the call with the reason and the roles that may file it. No session is made.
 *
 * Runs on the sqlite fixture tables made from the baseline (Concerns/CivicFlowFixture, BaselineTables).
 */
class SpeakerSessionFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    private const F = '/api/flows/speaker-session/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['matrix_identities', 'social_profiles', 'legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'clock_timers']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_leg.json')), true);
        $def = app(FlowRegistry::class)->get('speaker-session');
        $this->assertNotNull($def);
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertNotNull($scenario);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame(['R-10'], $def['audience']);
        foreach (SpeakerSessionFlow::KEYS as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_leg.'.$key);
        }
    }

    public function test_practice_runs_a_sitting_from_opening_to_closing_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-SPK-001'); // the training gate is armed: a sample Speaker is a trained one
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $chamber = $this->getJson(self::F.'steps/chamber'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        $this->assertContains('sp_you_speaker', $this->keys($chamber));
        $this->assertSame(['q' => 3, 'n' => 5], $this->line($chamber, 'sp_quorum_rule')['args']);
        $this->assertContains('sp_session_none', $this->keys($chamber));

        $this->next('chamber', 'open');
        $this->accepted('open', 'F-SPK-001');
        $this->next('open', 'present');
        $act = $this->accepted('present', 'F-LEG-002');
        $this->assertSame(['accepted', 'accepted', 'accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame('sp_other_present', $act['others'][0]['label']);
        $this->next('present', 'count');
        // A sample member moves a question that waits for the Speaker (F-LEG-007 with no vote yet).
        $count = $this->accepted('count', 'F-SPK-003');
        // Work row W-0889: a sample member raises a hand first.
        $this->assertSame(['accepted', 'accepted'], array_column($count['others'], 'status'), $this->told($count['others']));
        $this->assertSame(['sp_other_hand', 'sp_other_moved'], array_column($count['others'], 'label'));

        $this->next('count', 'quorum');
        $quorum = $this->getJson(self::F.'steps/quorum'.self::P)->assertOk()->json();
        $this->assertSame(['p' => 5, 'n' => 5], $this->line($quorum, 'sp_q_present')['args']);
        $this->assertContains('sp_q_met', $this->keys($quorum));
        $this->assertSame(['have' => 5, 'need' => 3], $quorum['meter']);

        // The Speaker reads the waiting question and puts it to the vote (F-SPK-011). The Speaker writes no question.
        // Work row W-0889: the floor of the sitting, and the recognition of the hand that waits.
        $this->next('quorum', 'floor');
        $floor = $this->getJson(self::F.'steps/floor'.self::P)->assertOk()->json();
        $this->assertSame(['speaker', 1, 'sit_next_recognize'], [$floor['role'], $floor['queue'], $floor['next']], json_encode($floor));
        $this->next('floor', 'recognize');
        $act = $this->postJson(self::F.'acts/recognize'.self::P)->assertOk()->json('act');
        $this->assertSame(['accepted', true], [$act['status'], $act['practice']], $this->told($act));
        $this->next('recognize', 'question');
        $waiting = $this->getJson(self::F.'steps/question'.self::P)->assertOk()->json();
        $this->assertTrue($waiting['waiting']);
        $this->assertSame('Sample question: shall the chamber meet on Mondays?', $this->line($waiting, 'sp_w_one')['args']['text']);
        $this->assertSame(24, $this->line($waiting, 'sp_w_hours')['args']['hours']);
        $this->assertContains('sp_w_neutral', $this->keys($waiting));
        $this->next('question', 'put');
        $act = $this->accepted('put', 'F-SPK-011');
        $this->assertSame(['accepted', 'accepted', 'accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));

        // Two yes and two no of five serving: a tie one yes short of the majority. The Speaker breaks it.
        $this->next('put', 'result');
        $result = $this->getJson(self::F.'steps/result'.self::P)->assertOk()->json();
        $this->assertSame('tied', $result['outcome'], json_encode($result));
        $this->assertSame(['yes' => 2, 'no' => 2, 'abstain' => 0], $this->line($result, 'sp_r_tally')['args']);
        $this->assertSame('Sample question: shall the chamber meet on Mondays?', $this->line($result, 'sp_r_question')['args']['text']);
        $this->assertContains('sp_r_tied', $this->keys($result));
        $this->next('result', 'tie');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'tie', 'answer' => ['value' => 'yes']])->assertOk();
        $this->next('tie', 'break');
        $this->accepted('break', 'F-SPK-004');
        $this->next('break', 'decided');
        $decided = $this->getJson(self::F.'steps/decided'.self::P)->assertOk()->json();
        $this->assertSame('adopted', $decided['outcome']);
        $this->assertContains('sp_r_broke', $this->keys($decided));
        $this->assertSame(['yes' => 3, 'no' => 2, 'abstain' => 0], $this->line($decided, 'sp_r_tally')['args']);

        $this->next('decided', 'minutes');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'minutes', 'answer' => ['minutes' => 'The chamber met. The question passed on the tie-break.']])->assertOk();
        $this->next('minutes', 'close');
        $this->accepted('close', 'F-SPK-009');
        $this->next('close', 'closed');
        $closed = $this->getJson(self::F.'steps/closed'.self::P)->assertOk()->json();
        $this->assertContains('sp_c_adjourned', $this->keys($closed));
        $this->assertContains('sp_c_minutes', $this->keys($closed));
        $this->assertContains('sp_c_clock', $this->keys($closed));

        $this->next('closed', 'check');
        $this->putJson(self::F.'answer'.self::P, ['step' => 'check', 'answer' => ['values' => [
            'present' => 'self', 'speaker-vote' => 'tie-only', 'clock' => 'met-only', 'quorum' => 'all-serving']]])->assertOk()
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson(self::F.'next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson(self::F.'finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true)
            ->assertJsonPath('completion.flow', 'speaker-session');

        // Nothing stays: no sample person, place, chamber, session, motion, vote, record or chain entry.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(0, DB::table('legislature_sessions')->count());
        $this->assertNotContains('R-10', app(RoleService::class)->rolesFor($ann));
    }

    public function test_real_mode_tells_a_person_who_is_not_the_speaker_and_the_engine_refuses_with_the_reason(): void
    {
        [$legislature, $members] = $this->realChamber();
        $q = '?subject=legislature:'.$legislature;

        // A member who is not the Speaker: told so before the act; the launch card offers practice only.
        $this->actingAs($members['cy']);
        $chamber = $this->getJson(self::F.'steps/chamber'.$q)->assertOk()->json();
        $this->assertFalse($chamber['may_act']);
        $this->assertSame(['R-10'], $chamber['who']);
        $this->assertContains('sp_you_member', $this->keys($chamber));
        $card = $this->getJson('/api/flows?surface=legislature.session.speaker&subject=legislature:'.$legislature)->assertOk()->json('flows.0');
        $this->assertSame('speaker-session', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $this->postJson(self::F.'next'.$q, ['from' => 'chamber'])->assertOk()->assertJsonPath('at', 'open');
        $act = $this->postJson(self::F.'acts/open'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-10', $act['who']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('legislature_sessions')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-SPK-001')->where('rejected', true)->count());

        // The Speaker may start it for real: the card says so.
        $this->actingAs($members['ann']);
        $this->assertTrue($this->getJson('/api/flows?surface=legislature.session.speaker&subject=legislature:'.$legislature)->assertOk()->json('flows.0.may_act'));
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
     * A real chamber of five; ann is its Speaker.
     *
     * @return array{string, array<string, \App\Models\User>}
     */
    private function realChamber(): array
    {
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
        DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $ids['ann']]);

        return [$legislature, $members];
    }
}
