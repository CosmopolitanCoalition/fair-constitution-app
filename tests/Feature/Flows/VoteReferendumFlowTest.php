<?php

namespace Tests\Feature\Flows;

use App\Models\Election;
use App\Models\Petition;
use App\Models\ReferendumQuestion;
use App\Models\User;
use App\Services\Flows\Civic\ReferendumGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `vote-referendum` (a resident votes yes or no on a referendum question).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample question: the sealed yes goes through the real form
 *     (F-IND-008) and its gates, the sample residents vote too, the result read shows the rule. Then
 *     nothing stays: no ballot, no envelope, no audit entry;
 *   - real mode: a person who does not live in the place is told so, the card offers practice only,
 *     and the engine refuses the vote with the reason;
 *   - a resident votes for real through the flow, and the practice still runs for that person
 *     afterwards: the real ballot stays and the practice adds nothing.
 */
class VoteReferendumFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('vote-referendum');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(ReferendumGuide::KEYS);
    }

    public function test_practice_casts_a_sealed_vote_on_the_sample_question_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('vote-referendum', self::P, [
            'choose' => fn (array $reads) => ['ready' => true, 'question_id' => $reads['choose']['question_id']],
            'check' => $this->checks('vote-referendum'),
        ], null, ['vote' => ['choice' => 'yes']]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $question = $walk['reads']['question'];
        $this->assertTrue($question['may_act'], json_encode($question));
        $this->assertContains('rf_you_resident', $this->keys($question));
        $this->assertContains('rf_need_majority', $this->keys($question));
        $this->assertTrue($walk['reads']['choose']['open']);
        $this->assertSame(['yes', 'no'], array_column($walk['reads']['choose']['items'], 'id'));
        $act = $walk['acts']['vote'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-008', $act['form']);
        $this->assertTrue($act['practice']);
        $this->assertContains('rf_count_absent', $this->keys($walk['reads']['result']));
        // The run never keeps the choice.
        $this->assertStringNotContainsString('"yes"', (string) DB::table('flow_runs')->value('answers'));
        $this->postJson('/api/flows/vote-referendum/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_real_mode_tells_a_person_who_does_not_live_there_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $question = $this->realQuestion($place, $ann);
        $bo = $this->person('Bo');
        $q = '?subject=referendum:'.$question;

        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=elections.ranked-ballot.referendum&subject=referendum:'.$question)->assertOk()->json('flows.0');
        $this->assertSame('vote-referendum', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walkMore('vote-referendum', $q, [
            'choose' => ['ready' => true, 'question_id' => $question],
        ], 'result', ['vote' => ['choice' => 'yes']]);
        $this->assertContains('rf_you_not_resident', $this->keys($walk['reads']['question']));
        $act = $walk['acts']['vote'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
    }

    public function test_a_resident_votes_for_real_and_the_practice_still_runs_for_them_and_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $question = $this->realQuestion($place, $ann);
        $this->actingAs($ann);

        $real = $this->walkMore('vote-referendum', '?subject=referendum:'.$question, [
            'choose' => ['ready' => true, 'question_id' => $question],
        ], 'result', ['vote' => ['choice' => 'no']]);
        $this->assertTrue($real['reads']['question']['may_act'], json_encode($real['reads']['question']));
        $this->assertSame('accepted', $real['acts']['vote']['status'], $this->told($real['acts']['vote']));
        $this->assertSame(1, DB::table('ballot_envelopes')->count());
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('vote-referendum', self::P, [
            'choose' => fn (array $reads) => ['ready' => true, 'question_id' => $reads['choose']['question_id']],
        ], 'result', ['vote' => ['choice' => 'yes']]);
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertNotSame($question, $walk['reads']['choose']['question_id'], 'practice votes on the sample question');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }

    /** A real question of a petition on the ballot of an election whose vote is open now. */
    private function realQuestion(string $place, User $creator): string
    {
        $now = now();
        $petition = (string) Str::uuid();
        DB::table('petitions')->insert(['id' => $petition, 'creator_user_id' => $creator->id, 'jurisdiction_id' => $place,
            'title' => 'Open the library on Sundays', 'law_text' => 'The library opens on Sundays.', 'act_type' => 'ordinary',
            'scale' => json_encode([$place]), 'population_basis' => 1, 'threshold_pct' => 5.00, 'threshold_count' => 1,
            'status' => Petition::STATUS_ON_BALLOT, 'created_at' => $now, 'updated_at' => $now]);
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled', 'ranked_opens_at' => $now->copy()->subDay(),
            'ranked_closes_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'jurisdiction_id' => $place, 'origin' => ReferendumQuestion::ORIGIN_PETITION,
            'petition_id' => $petition, 'question' => 'Shall the library open on Sundays?', 'law_text' => 'The library opens on Sundays.',
            'act_type' => 'ordinary', 'threshold' => ReferendumQuestion::THRESHOLD_MAJORITY, 'election_id' => $election,
            'status' => ReferendumQuestion::STATUS_SCHEDULED, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('petitions')->where('id', $petition)->update(['referendum_question_id' => $question]);

        return $question;
    }
}
