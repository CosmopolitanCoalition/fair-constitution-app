<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Models\Election;
use App\Models\Law;
use App\Models\Petition;
use App\Models\ReferendumQuestion;
use App\Services\EnactmentService;
use App\Services\ReferendumService;
use App\Support\CivicPopulation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0941, operator ruling 2026-12-19 (rubric `referendum-non-voter`): a non-vote is
 * neither a yes nor a no. It is not counted.
 *
 *   - a majority question in a place of 100 residents, 30 sealed yes and 10 sealed no, is counted
 *     and certified by the real services: it passes on 21 of the 40 votes cast and becomes law;
 *   - the same place with 20 yes and 20 no does not pass (a majority of 40 is 21);
 *   - the two lines of the petition page (pd_ballot_note, ra_pd_ballot_body) and the page's
 *     own explanation (pd_about) state the votes-cast rule.
 */
class ReferendumVotesCastTest extends TestCase
{
    use MoreFlowSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
        // The law number is given under a PostgreSQL lock (EnactmentService). The stand-in writes the law row.
        $this->mock(EnactmentService::class, fn (MockInterface $m) => $m->shouldReceive('enactFromReferendum')
            ->andReturnUsing(function (ReferendumQuestion $question) {
                $id = (string) Str::uuid();
                $legislature = DB::table('elections')->where('id', $question->election_id)->value('legislature_id');
                DB::table('laws')->insert(['id' => $id, 'jurisdiction_id' => $question->jurisdiction_id, 'legislature_id' => $legislature,
                    'act_number' => 'Act '.now()->year.'-1', 'title' => $question->question, 'kind' => 'referendum_act',
                    'scale' => json_encode([(string) $question->jurisdiction_id]), 'origin' => 'referendum', 'status' => 'in_force',
                    'current_version_no' => 1, 'effective_at' => now(), 'enacted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

                return Law::query()->findOrFail($id);
            }));
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_a_majority_question_with_100_residents_30_yes_and_10_no_is_certified_as_passed(): void
    {
        [$question, $election, $place] = $this->countedQuestion(30, 10);

        $outcomes = app(ReferendumService::class)->certifyForElection(Election::query()->findOrFail($election), null);

        $this->assertCount(1, $outcomes);
        $outcome = $outcomes[0];
        $this->assertSame(100, $outcome['eligible_population'], 'The place holds 100 residents.');
        $this->assertSame(30, $outcome['yes']);
        $this->assertSame(10, $outcome['no']);
        $this->assertSame(40, $outcome['votes_cast']);
        $this->assertSame(21, $outcome['required_yes'], 'A majority of the 40 votes cast, not of the 100 residents.');
        $this->assertTrue($outcome['passed']);

        $row = DB::table('referendum_questions')->where('id', $question)->first();
        $this->assertSame(ReferendumQuestion::STATUS_PASSED, $row->status);
        $this->assertNotNull($row->resulting_law_id);
        $this->assertSame(1, DB::table('laws')->where('id', $row->resulting_law_id)->where('jurisdiction_id', $place)->count());
        $this->assertSame(Petition::STATUS_ADOPTED, DB::table('petitions')->where('referendum_question_id', $question)->value('status'));
    }

    public function test_the_same_place_with_20_yes_and_20_no_does_not_pass(): void
    {
        [$question, $election] = $this->countedQuestion(20, 20);

        $outcome = app(ReferendumService::class)->certifyForElection(Election::query()->findOrFail($election), null)[0];

        $this->assertSame(40, $outcome['votes_cast']);
        $this->assertSame(21, $outcome['required_yes']);
        $this->assertFalse($outcome['passed']);
        $this->assertSame(ReferendumQuestion::STATUS_FAILED, DB::table('referendum_questions')->where('id', $question)->value('status'));
        $this->assertSame(0, DB::table('laws')->count());
    }

    public function test_the_petition_page_states_the_votes_cast_rule(): void
    {
        $leg = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_civic_leg.json')), true);
        $frame = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_civic_frame.json')), true);

        foreach ([$leg['pd_ballot_note'], $frame['ra_pd_ballot_body'], $leg['pd_about']] as $line) {
            $this->assertStringContainsString('votes cast', $line);
            $this->assertStringContainsString('A person who does not vote is not counted', $line);
            $this->assertStringNotContainsString('counts as a no', $line);
        }
        // The page shows the first key; the tasks list shows the second.
        $this->assertStringContainsString("t('c_civic_leg.pd_ballot_note')", (string) file_get_contents(resource_path('js/Pages/Civic/PetitionDetail.vue')));
    }

    /**
     * A place of 100 residents with one majority question on a closed ballot. $yes and $no residents
     * cast a sealed ballot through the ballot store, and the real tally counts them.
     *
     * @return array{string, string, string} the question, the election and the place
     */
    private function countedQuestion(int $yes, int $no): array
    {
        $now = now();
        $residents = [];
        for ($i = 0; $i < 100; $i++) {
            $residents[] = $this->person('Resident '.$i);
        }
        $place = $this->realPlace('Riverton', $residents);
        [$legislature] = $this->realChamber([$residents[99]], $place);
        $this->assertSame(100, CivicPopulation::of($place));

        $petition = (string) Str::uuid();
        DB::table('petitions')->insert(['id' => $petition, 'creator_user_id' => $residents[0]->id, 'jurisdiction_id' => $place,
            'title' => 'Open the library on Sundays', 'law_text' => 'The library opens on Sundays.', 'act_type' => 'ordinary',
            'scale' => json_encode([$place]), 'population_basis' => 100, 'threshold_pct' => 5.00, 'threshold_count' => 5,
            'status' => Petition::STATUS_ON_BALLOT, 'created_at' => $now, 'updated_at' => $now]);
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'kind' => 'general',
            'voting_method' => 'stv_droop', 'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled',
            'ranked_opens_at' => $now->copy()->subDay(), 'ranked_closes_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'jurisdiction_id' => $place, 'origin' => ReferendumQuestion::ORIGIN_PETITION,
            'petition_id' => $petition, 'question' => 'Shall the library open on Sundays?', 'law_text' => 'The library opens on Sundays.',
            'act_type' => 'ordinary', 'threshold' => ReferendumService::deriveThreshold('ordinary'), 'election_id' => $election,
            'status' => ReferendumQuestion::STATUS_SCHEDULED, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('petitions')->where('id', $petition)->update(['referendum_question_id' => $question]);

        $box = app(BallotBox::class);
        $model = ReferendumQuestion::query()->findOrFail($question);
        foreach (array_slice($residents, 0, $yes + $no) as $i => $voter) {
            $box->commitReferendumForEngine($voter, $model, $i < $yes ? 'yes' : 'no');
        }
        // The other residents cast nothing.
        DB::table('elections')->where('id', $election)->update(['status' => Election::STATUS_TABULATING, 'ranked_closes_at' => $now->copy()->subMinute()]);
        $this->assertSame(1, app(ReferendumService::class)->tallyForElection(Election::query()->findOrFail($election)));

        return [$question, $election, $place];
    }
}
