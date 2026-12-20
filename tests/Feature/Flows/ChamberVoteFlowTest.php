<?php

namespace Tests\Feature\Flows;

use App\Models\Bill;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use App\Services\Flows\Civic\ChamberVoteGuide;
use App\Services\Flows\Civic\CourtHearingGuide;
use App\Services\Flows\Offers\OfficeWork;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\RoleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF3-A: the guided flow `chamber-vote` (a legislator votes on the floor).
 *
 *   - the flow file and its scenario are sound, and every line key of the two guides is in the
 *     English catalogue of the lane;
 *   - practice, end to end: the sample chamber, the real numbers (5 serving, quorum 3, 3 yes needed
 *     of all serving), the person's vote through the real F-LEG-004 with its role gate and its
 *     training gate, the sample members voting by script, the vote closing adopted, the check
 *     questions, the completion. Then nothing stays: every table holds the same rows, the audit
 *     chain head is unchanged, the person holds no seat;
 *   - the second practice branch: too few members vote before the closing time, the vote fails on quorum;
 *   - real mode: a person with no seat is told so before the act, is refused by the engine with the
 *     reason and the roles that may vote, and no vote is recorded. A member whose training is
 *     published and not done is refused with the training. A trained member's vote is recorded.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class ChamberVoteFlowTest extends TestCase
{
    use CivicFlowFixture;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts']);
    }

    protected function tearDown(): void
    {
        SpokenLexicon::forget();
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_two_flows_and_their_scenarios_are_sound_and_every_line_key_has_its_words(): void
    {
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_civic_a.json')), true);
        foreach (['chamber-vote', 'court-hearing'] as $id) {
            $def = app(FlowRegistry::class)->get($id);
            $this->assertNotNull($def, $id);
            $this->assertSame([], app(FlowValidator::class)->validate($def), $id);
            $scenario = app(Scenarios::class)->get((string) $def['practice']);
            $this->assertNotNull($scenario, $id);
            $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)), $id);
            $this->assertNotContains('person', $def['audience'], 'the flow is for office holders');
            $this->assertNotEmpty($def['launch']);
        }
        foreach (array_merge(ChamberVoteGuide::KEYS, CourtHearingGuide::KEYS) as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_civic_a.'.$key);
        }
        foreach ($catalogue as $key => $text) {
            $this->assertStringNotContainsString('—', $text, $key);
            $this->assertDoesNotMatchRegularExpression('/\bnodes?\b/i', $text, $key);
        }
    }

    public function test_practice_walks_a_vote_that_passes_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->publishTraining('F-LEG-004'); // the training gate is armed: a sample office holder is a trained one
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        // What is on the floor: the sample bill, and the person holds a sample seat.
        $floor = $this->getJson('/api/flows/chamber-vote/steps/floor'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($floor['may_act']);
        $this->assertSame('Sample bill on the town garden', $this->line($floor, 'leg_floor_bill')['args']['title']);
        $this->assertContains('leg_floor_seat_yes', $this->keys($floor));
        $this->assertSame(1, $this->line($floor, 'leg_floor_session')['args']['n']);

        // Quorum with the real numbers of the vote's own lane row.
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'floor'])->assertOk()->assertJsonPath('at', 'quorum');
        $quorum = $this->getJson('/api/flows/chamber-vote/steps/quorum'.self::P)->assertOk()->json();
        $this->assertSame(['q' => 3, 'n' => 5], $this->line($quorum, 'leg_q_need')['args']);
        $this->assertSame(5, $this->line($quorum, 'leg_q_present_session')['args']['p']);
        $this->assertContains('leg_q_met', $this->keys($quorum));

        // The threshold: of all serving members.
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'quorum'])->assertOk()->assertJsonPath('at', 'threshold');
        $threshold = $this->getJson('/api/flows/chamber-vote/steps/threshold'.self::P)->assertOk()->json();
        $this->assertSame(['r' => 3, 'n' => 5], $this->line($threshold, 'leg_t_majority')['args']);
        $this->assertContains('leg_t_speaker', $this->keys($threshold));
        $this->assertContains('leg_t_one', $this->keys($threshold));

        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'threshold'])->assertOk()->assertJsonPath('at', 'branch');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'pass']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'branch'])->assertOk()->assertJsonPath('at', 'value');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'value'])->assertOk()->assertJsonPath('at', 'why');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'why', 'answer' => ['explanation' => 'The garden is good for the town.']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'why'])->assertOk()->assertJsonPath('at', 'cast');

        // The vote: the real form, the real gates. The sample members then vote by script.
        $act = $this->postJson('/api/flows/chamber-vote/acts/cast'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertTrue($act['practice']);
        $this->assertSame('F-LEG-004', $act['form']);
        $this->assertSame(['accepted', 'accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['Sample member A', 'Sample member B', 'Sample member C'], array_column($act['others'], 'by'));

        // The tally: 3 yes of 5 serving, the vote closed, the question passed.
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'cast'])->assertOk()->assertJsonPath('at', 'result');
        $result = $this->getJson('/api/flows/chamber-vote/steps/result'.self::P)->assertOk()->json();
        $this->assertSame('adopted', $result['outcome']);
        $this->assertSame(['yes' => 3, 'no' => 1, 'abstain' => 0], $this->line($result, 'leg_r_tally')['args']);
        $this->assertContains('leg_r_adopted', $this->keys($result));
        $this->assertNotContains('leg_r_two', $this->keys($result));

        // The check questions, graded on the server, and the completion.
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'result'])->assertOk()->assertJsonPath('at', 'check');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'check', 'answer' => ['values' => [
            'quorum' => 'three-of-five', 'absent' => 'same-as-no', 'short' => 'fails', 'two' => 'both-chambers']]])->assertOk()
            ->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/chamber-vote/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true)
            ->assertJsonPath('completion.flow', 'chamber-vote')->assertJsonPath('next', '/legislature');

        // Nothing stays: no sample person, place, chamber, bill, vote, record or chain entry.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(0, DB::table('chamber_votes')->count());
        $this->assertNotContains('R-09', app(RoleService::class)->rolesFor($ann));
        $this->assertSame(1, DB::table('flow_completions')->where('user_id', $ann->id)->count());
        // The page never gets the answers of the check.
        $this->assertStringNotContainsString('"answer"', json_encode(app(FlowRegistry::class)->forPage(app(FlowRegistry::class)->get('chamber-vote'))));
    }

    public function test_practice_shows_a_vote_that_fails_on_quorum(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();

        foreach (['floor', 'quorum', 'threshold'] as $from) {
            $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => $from])->assertOk();
        }
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'quorum']])->assertOk();
        // The screens before the choice read the first vote; after it, a Back reads the second one.
        $quorum = $this->getJson('/api/flows/chamber-vote/steps/quorum'.self::P)->assertOk()->json();
        $this->assertSame(2, $this->line($quorum, 'leg_q_present_session')['args']['p']);
        $this->assertSame(['more' => 1], $this->line($quorum, 'leg_q_short')['args']);

        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'branch'])->assertOk()->assertJsonPath('at', 'value');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'value'])->assertOk()->assertJsonPath('at', 'why');
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'why'])->assertOk()->assertJsonPath('at', 'cast-short');

        $act = $this->postJson('/api/flows/chamber-vote/acts/cast-short'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        // One sample member votes. Then the closing time passes and the sample Speaker closes the vote (F-SPK-012).
        $this->assertSame(['accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['leg_other_yes', 'leg_other_closed'], array_column($act['others'], 'label'));

        // Two yes votes of five serving, and the vote fails at its closing time: two members voted, quorum is three.
        // (Operator ruling vote-counts-as-present, 2026-12-19: a member who votes is present, so a vote
        // that every member votes on cannot fail on quorum. The old practice had four yes votes fail.)
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'cast-short'])->assertOk()->assertJsonPath('at', 'result');
        $result = $this->getJson('/api/flows/chamber-vote/steps/result'.self::P)->assertOk()->json();
        $this->assertSame('failed', $result['outcome']);
        $this->assertSame(['yes' => 2, 'no' => 0, 'abstain' => 0], $this->line($result, 'leg_r_tally')['args']);
        $this->assertSame(['p' => 2, 'n' => 5], $this->line($result, 'leg_r_no_quorum')['args']);
        $this->assertContains('leg_r_bill_failed', $this->keys($result));

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    /**
     * Work row W-0862: the practice branch with two chambers. Chamber A (the person practising and two
     * sample members) adopts the bill; chamber B (two sample members) votes no. Each chamber passes on
     * its own, so the act fails, and the result screen says so.
     */
    public function test_practice_shows_two_chambers_that_do_not_agree_and_the_act_fails(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();

        foreach (['floor', 'quorum', 'threshold'] as $from) {
            $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => $from])->assertOk();
        }
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'branch', 'answer' => ['value' => 'split']])->assertOk();
        // After the choice the screens read the vote of the legislature of two chambers.
        $threshold = $this->getJson('/api/flows/chamber-vote/steps/threshold'.self::P)->assertOk()->json();
        $this->assertContains('leg_lane_a', $this->keys($threshold));
        $this->assertContains('leg_lane_b', $this->keys($threshold));
        $this->assertContains('leg_t_two', $this->keys($threshold));

        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'branch'])->assertOk()->assertJsonPath('at', 'value');
        $this->putJson('/api/flows/chamber-vote/answer'.self::P, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'value'])->assertOk()->assertJsonPath('at', 'why');
        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'why'])->assertOk()->assertJsonPath('at', 'cast-split');

        $act = $this->postJson('/api/flows/chamber-vote/acts/cast-split'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame(['accepted', 'accepted', 'accepted', 'accepted'], array_column($act['others'], 'status'), $this->told($act['others']));
        $this->assertSame(['leg_other_yes', 'leg_other_yes', 'leg_other_no', 'leg_other_no'], array_column($act['others'], 'label'));

        $this->postJson('/api/flows/chamber-vote/next'.self::P, ['from' => 'cast-split'])->assertOk()->assertJsonPath('at', 'result');
        $result = $this->getJson('/api/flows/chamber-vote/steps/result'.self::P)->assertOk()->json();
        $this->assertSame('failed', $result['outcome']);
        $keys = $this->keys($result);
        // Chamber A: three yes of three. Chamber B: two no of two.
        $tallies = array_values(array_map(fn ($l) => (array) $l['args'], array_filter($result['lines'], fn ($l) => $l['key'] === 'leg_r_tally')));
        $this->assertSame([['yes' => 3, 'no' => 0, 'abstain' => 0], ['yes' => 0, 'no' => 2, 'abstain' => 0]], $tallies);
        $this->assertContains('leg_r_lane_passed', $keys);
        $this->assertContains('leg_r_lane_failed', $keys);
        $this->assertContains('leg_r_split', $keys, 'the result screen says the act fails');
        $this->assertContains('leg_r_bill_failed', $keys);
        $this->assertNotContains('leg_r_adopted', $keys);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$vote, $members] = $this->realChamber();
        $zed = $this->person('Zed');
        $q = '?subject=vote:'.$vote;
        $this->actingAs($zed);

        // Before the act: no seat, and the practice is offered.
        $floor = $this->getJson('/api/flows/chamber-vote/steps/floor'.$q)->assertOk()->json();
        $this->assertFalse($floor['may_act']);
        $this->assertTrue($floor['offer_practice']);
        $this->assertSame(['R-09'], $floor['who']);
        $this->assertContains('leg_floor_seat_no', $this->keys($floor));
        $this->assertContains('gate_practice', $this->keys($floor));

        foreach (['floor', 'quorum', 'threshold'] as $from) {
            $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => $from])->assertOk();
        }
        // A real run has no practice branch.
        $this->getJson('/api/flows/chamber-vote/steps/quorum'.$q)->assertOk();
        $this->putJson('/api/flows/chamber-vote/answer'.$q, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'value'])->assertOk()->assertJsonPath('at', 'why');
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'why'])->assertOk()->assertJsonPath('at', 'cast');

        // The act: the engine's role gate refuses, with the reason and the roles that may vote.
        $act = $this->postJson('/api/flows/chamber-vote/acts/cast'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertContains('R-09', $act['who']);
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('vote_casts')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-LEG-004')->where('rejected', true)->count());
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'cast'])->assertOk()->assertJsonPath('at', 'refused');

        // A member whose training is published and not done: refused, with the training to open.
        $this->publishTraining('F-LEG-004');
        $this->actingAs($members['bo']);
        foreach (['floor', 'quorum', 'threshold'] as $from) {
            $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => $from])->assertOk();
        }
        $this->assertTrue($this->getJson('/api/flows/chamber-vote/steps/floor'.$q)->assertOk()->json('may_act'));
        $this->putJson('/api/flows/chamber-vote/answer'.$q, ['step' => 'value', 'answer' => ['value' => 'no']])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'value'])->assertOk();
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'why'])->assertOk()->assertJsonPath('at', 'cast');
        $act = $this->postJson('/api/flows/chamber-vote/acts/cast'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotEmpty($act['training'] ?? null);
        $this->assertSame(0, DB::table('vote_casts')->count());

        // The same member with the training done: the vote is recorded, for real.
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'module' => 'education', 'event' => 'education.training_completed', 'ref' => 'F-EDU-001',
            'actor_user_id' => $members['bo']->id, 'payload' => json_encode(['track_key' => 'legislature']),
            'prev_hash' => str_repeat('0', 64), 'hash' => str_repeat('1', 64)]);
        $act = $this->postJson('/api/flows/chamber-vote/acts/cast'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('no', DB::table('vote_casts')->where('vote_id', $vote)->value('value'));
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'cast'])->assertOk()->assertJsonPath('at', 'result');
        $result = $this->getJson('/api/flows/chamber-vote/steps/result'.$q)->assertOk()->json();
        $this->assertSame(['left' => 4], $this->line($result, 'leg_r_open')['args']);
        // A real run ends with no check and no completion.
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'result'])->assertOk()->assertJsonPath('finished', true);
        $this->assertSame(0, DB::table('flow_completions')->count());
    }

    /**
     * Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a real floor vote by voice
     * alone. The box reads the vote back, and only a clear yes files it. The record of the filing
     * is the same record, with the mark that it was confirmed by voice.
     */
    public function test_a_real_floor_vote_is_read_back_and_filed_by_a_clear_spoken_yes_with_no_screen(): void
    {
        [$vote, $members] = $this->realChamber();
        $bo = $members['bo'];
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'module' => 'education', 'event' => 'education.training_completed', 'ref' => 'F-EDU-001',
            'actor_user_id' => $bo->id, 'payload' => json_encode(['track_key' => 'legislature']),
            'prev_hash' => str_repeat('0', 64), 'hash' => str_repeat('1', 64)]);
        $q = '?subject=vote:'.$vote;
        // The run is opened from the vote (a link, a notice). Every step after that is by voice.
        $this->actingAs($bo);
        $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => 'floor'])->assertOk()->assertJsonPath('at', 'quorum');
        $carry = null;
        $say = function (string $words) use ($bo, &$carry): array {
            $out = app(SpokenFlows::class)->turn($bo, $words, $carry);
            $carry = $out['carry'];
            $this->assertSame([], $this->reported, $words.': '.json_encode($this->reported));

            return $out;
        };
        $this->assertSame('quorum', $say('continue the guide')['step']);
        $this->assertSame('threshold', $say('next')['step']);
        $this->assertSame('value', $say('next')['step']);
        $this->assertSame('why', $say('two')['step']);
        $read = $say('skip');
        $this->assertSame(['cast', 'yes', false], [$read['step'], $read['wants'], $read['needs_screen']]);
        // The read-back names the question, the vote and asks for the yes.
        $this->assertStringContainsString('Clean Water Act', $read['speech']);
        $this->assertStringContainsString('I have: No.', $read['speech']);
        $this->assertStringContainsString('Say yes to file it, or no to stop.', $read['speech']);

        // Words that are not a clear yes file nothing.
        foreach (['okay', 'next', 'sure'] as $words) {
            $this->assertSame('cast', $say($words)['step'], $words);
        }
        $this->assertSame(0, DB::table('vote_casts')->count());
        $this->assertSame(0, DB::table('audit_log')->where('ref', 'F-LEG-004')->count());

        $done = $say('yes');
        $this->assertSame('result', $done['step'], $done['speech']);
        $this->assertSame('no', DB::table('vote_casts')->where('vote_id', $vote)->value('value'));
        $this->assertSame(1, DB::table('vote_casts')->where('vote_id', $vote)->count(), 'the vote was cast once');
        // The record of Bo's filing: accepted, in Bo's name, with the mark of the voice.
        $entries = DB::table('audit_log')->where('ref', 'F-LEG-004')->where('actor_user_id', $bo->id)->orderBy('seq')->get();
        $this->assertSame(['published', 'vote.cast'], $entries->pluck('event')->all(), 'one filing: the form and its vote');
        $this->assertSame([0, 0], $entries->map(fn ($e) => (int) $e->rejected)->all());
        $marks = $entries->map(fn ($e) => json_decode((string) $e->payload, true)['_confirmed_by'] ?? null)->filter()->values()->all();
        $this->assertSame(['voice'], $marks, 'the record of the filing says it was confirmed by voice');
    }

    public function test_a_real_run_with_no_vote_named_has_one_screen_that_offers_practice(): void
    {
        $this->actingAs($this->person('Ann'));
        $floor = $this->getJson('/api/flows/chamber-vote/steps/floor')->assertOk()->json();
        $this->assertFalse($floor['found']);
        $this->assertSame(['leg_floor_none', 'gate_practice'], $this->keys($floor));
        $this->assertTrue($floor['offer_practice']);
        $this->postJson('/api/flows/chamber-vote/next', ['from' => 'floor'])->assertOk()->assertJsonPath('finished', true);
    }

    /**
     * Work row W-0866: the office card of a member with an open floor vote has one row. It names the
     * bill and opens the chamber-vote flow on that vote at the step where the member chooses the vote.
     * After the member casts, the row is gone. A person with no seat has no row.
     */
    public function test_the_office_card_names_the_open_vote_and_opens_the_flow_at_the_vote_step(): void
    {
        [$vote, $members] = $this->realChamber();
        $work = app(OfficeWork::class)->for($members['bo']);
        $this->assertSame(['R-09'], array_keys($work));
        $this->assertCount(1, $work['R-09']);
        $row = $work['R-09'][0];
        $this->assertSame(['open-vote', strtolower($vote), 'Clean Water Act', 'bill', 'Riverton'],
            [$row['kind'], $row['vote_id'], $row['title'], $row['votable'], $row['place']]);
        $this->assertSame('/flows/chamber-vote?subject='.rawurlencode('vote:'.strtolower($vote)).'&at=value', $row['href']);
        $this->assertSame([], app(OfficeWork::class)->for($this->person('Zed')));

        // The link opens the real run on the vote at the step where the member chooses the vote.
        $this->actingAs($members['bo']);
        $this->get($row['href'])->assertOk()->assertInertia(fn (Assert $p) => $p->component('Flows/Run', false)
            ->where('run.mode', 'real')->where('run.subject', 'vote:'.strtolower($vote))->where('run.at', 'value'));
        // A step that is not on the path now is ignored: the run stays where it stands.
        $this->get('/flows/chamber-vote?subject='.rawurlencode('vote:'.strtolower($vote)).'&at=cast-split')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('run.at', 'value'));

        // The member votes through the flow; the row is gone.
        $q = '?subject=vote:'.$vote;
        $this->putJson('/api/flows/chamber-vote/answer'.$q, ['step' => 'value', 'answer' => ['value' => 'yes']])->assertOk();
        foreach (['value', 'why'] as $from) {
            $this->postJson('/api/flows/chamber-vote/next'.$q, ['from' => $from])->assertOk();
        }
        $act = $this->postJson('/api/flows/chamber-vote/acts/cast'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame([], app(OfficeWork::class)->for($members['bo']));
    }

    /**
     * A real chamber of five with one bill on the floor of an open session, every member present.
     *
     * @return array{string, array<string, User>}
     */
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
