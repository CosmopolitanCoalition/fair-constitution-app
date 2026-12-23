<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Models\Election;
use App\Models\ReferendumQuestion;
use App\Services\TabulationRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BallotStore;
use Tests\TestCase;

/**
 * W-0757: the waiting room and the mixer of the ballot box. The proof on PostgreSQL, with the places
 * and the transactions of the rows, is in BallotMixerPostgresTest.
 */
class BallotMixerTest extends TestCase
{
    use BallotStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ballotStore();
    }

    private function box(): BallotBox
    {
        return app(BallotBox::class);
    }

    public function test_a_vote_is_mixed_in_groups_of_twenty_or_more_and_twenty_stay_behind(): void
    {
        [$election, $race, $ids] = $this->openRace(4);
        $receipts = [];
        $cast = function (int $n) use (&$receipts, $race, $ids): void {
            for ($i = 0; $i < $n; $i++) {
                $k = count($receipts);
                $receipts[] = $this->box()->commit($this->ballotVoter(), $race, [$ids[$k % 4], $ids[($k + 1) % 4]])->ballotHash;
            }
        };
        $state = fn (): array => [DB::table('ballots')->count(), DB::table('ballot_pool')->count()];

        $cast(39);
        $this->artisan('ballots:mix')->assertSuccessful();
        $this->assertSame([0, 39], $state(), 'With 39 ballots a group of twenty would leave fewer than twenty behind.');
        $cast(1);
        $waiting = DB::table('ballot_pool')->pluck('id')->all();
        $this->artisan('ballots:mix')->assertSuccessful();
        $this->assertSame([20, 20], $state());
        $this->artisan('ballots:mix')->assertSuccessful();
        $this->assertSame([20, 20], $state(), 'Nothing more moves before twenty new ballots.');

        // The ballot rows are in hash order, under new ids.
        $hashes = DB::table('ballots')->orderBy('rowid')->pluck('ballot_hash')->all();
        $sorted = $hashes;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $hashes);
        $this->assertSame([], array_intersect($waiting, DB::table('ballots')->pluck('id')->all()));

        // Every reader sees the mixed and the waiting ballots, once each.
        sort($receipts, SORT_STRING);
        $this->assertSame($receipts, $this->box()->hashesForCount($race));
        $this->assertCount(40, iterator_to_array($this->box()->decryptForCount($race), false));
        $this->assertCount(40, app(TabulationRecorder::class)->countInput($race)->ballots);
        $this->assertSame([20, 20], $state(), 'A count while the vote is open does not empty the room.');
        foreach ([DB::table('ballots')->value('ballot_hash'), array_values(array_diff($receipts, $hashes))[0]] as $hash) {
            $this->postJson('/receipt-check', ['hash' => $hash])->assertOk()->assertJson(['found' => true, 'counted' => false]);
        }

        // The close empties the room, whatever is in it.
        $cast(3);
        $this->assertSame(0, $this->box()->drain($race));
        $election->forceFill(['status' => Election::STATUS_VOTING_CLOSED])->save();
        $this->assertSame(23, $this->box()->drain($race->fresh()));
        $this->assertSame([43, 0], $state());
    }

    public function test_races_and_questions_are_mixed_apart(): void
    {
        [$election, $race, $ids] = $this->openRace();
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'election_id' => $election->id, 'jurisdiction_id' => $election->jurisdiction_id, 'status' => 'scheduled',
            'origin' => 'delegation', 'delegating_vote_id' => (string) Str::uuid(), 'question' => 'Shall the park open later?', 'law_text' => 'The park opens later.',
            'act_type' => 'ordinary', 'threshold' => 'majority', 'created_at' => now(), 'updated_at' => now()]);
        $q = ReferendumQuestion::query()->findOrFail($question);
        for ($i = 0; $i < 40; $i++) {
            $voter = $this->ballotVoter();
            $this->box()->commitReferendumForEngine($voter, $q, $i % 4 === 0 ? 'no' : 'yes');
            if ($i < 25) {
                $this->box()->commit($voter, $race, [$ids[0]]);
            }
        }
        $this->assertSame(['groups' => 1, 'mixed' => 20, 'stuck' => 0], $this->box()->mix());
        $this->assertSame([20, 0], [DB::table('ballots')->where('referendum_question_id', $question)->where('kind', 'referendum')->whereNull('race_id')->count(), DB::table('ballots')->whereNotNull('race_id')->count()]);
        $this->assertEqualsCanonicalizing(['no' => 10, 'yes' => 30], array_count_values(iterator_to_array($this->box()->decryptReferendumForCount($q), false)));
    }

    public function test_the_copy_of_a_waiting_ballot_on_another_box_is_found_and_is_never_counted_twice(): void
    {
        [, $race, $ids] = $this->openRace();
        for ($i = 0; $i < 40; $i++) {
            $last = $this->box()->commit($this->ballotVoter(), $race, [$ids[$i % 3]])->ballotHash;
        }
        $copy = $this->box()->meshCopyRows('ballot_pool', DB::table('ballot_pool')->pluck('id')->all());
        $this->assertCount(40, $copy);
        $this->assertArrayNotHasKey('seek', $copy[0]);
        $this->box()->mix();
        $mixed = $this->box()->meshCopyRows('ballots', DB::table('ballots')->pluck('id')->all());

        // The other box: it gets the 40 waiting rows, then the 20 mixed ballots, which it already holds closed.
        DB::table('ballot_pool')->delete();
        DB::table('ballots')->delete();
        $this->assertSame(40, $this->box()->meshCopyRestore('ballot_pool', $copy));
        $this->assertSame(0, $this->box()->meshCopyRestore('ballot_pool', $copy));
        $this->assertSame(20, $this->box()->meshCopyRestore('ballots', $mixed));
        $this->assertCount(40, $this->box()->hashesForCount($race));
        $this->assertCount(40, iterator_to_array($this->box()->decryptForCount($race), false));
        $this->box()->mix();
        $this->assertNotNull($this->box()->receipt($last), 'The receipt of a copied ballot is found.');
        $this->assertSame(40, DB::table('ballots')->count() + DB::table('ballot_pool')->count(), 'The ballots that came twice leave the room.');
        $this->assertSame(20, DB::table('ballots')->count(), 'No group smaller than twenty is written.');
        $this->assertSame(40, count($this->box()->hashesForCount($race)));
        $this->assertSame(1, $this->box()->meshCopyUndo('ballot_pool', [DB::table('ballot_pool')->value('id')]));
    }

    public function test_a_waiting_ballot_stays_until_its_copy_has_gone_out(): void
    {
        foreach (['2027_01_18_100000_mesh_copy_and_mesh_settings', '2027_01_28_110000_mesh_copy_ballot_batches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        [$election, $race, $ids] = $this->openRace();
        for ($i = 0; $i < 45; $i++) {
            $this->box()->commit($this->ballotVoter(), $race, [$ids[0]]);
        }
        foreach (DB::table('ballot_pool')->limit(10)->pluck('id') as $id) {
            DB::table('mesh_copy_held')->insert(['bucket' => now()->startOfHour(), 'table_name' => 'ballot_pool', 'row_pk' => $id]);
        }
        DB::table('mesh_copy_peers')->insert(['id' => (string) Str::uuid(), 'peer_server_id' => (string) Str::uuid(), 'active' => true]);
        $this->assertSame(0, $this->box()->mix()['mixed'], '35 of the 45 ballots are free to mix.');
        DB::table('mesh_copy_held')->delete();
        $this->assertSame(25, $this->box()->mix()['mixed']);

        // The close does not wait for the copy: the count needs every ballot.
        DB::table('mesh_copy_held')->insert(['bucket' => now()->startOfHour(), 'table_name' => 'ballot_pool', 'row_pk' => DB::table('ballot_pool')->value('id')]);
        $election->forceFill(['status' => Election::STATUS_VOTING_CLOSED])->save();
        $this->assertSame(20, $this->box()->drain($race->fresh()));
    }
}
