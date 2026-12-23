<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Domain\Counting\BallotSet;
use App\Domain\Counting\CountInput;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Elections\TabulateRaceJob;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\Tabulation;
use App\Services\Elections\PublishedCount;
use App\Services\VoteCountingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Concerns\BallotStore;
use Tests\TestCase;

/**
 * W-0760: the record published with a result lets a third party recount the race. The recount here
 * reads the downloaded file alone, with every table of the box gone.
 */
class PublishedCountRecountTest extends TestCase
{
    use BallotStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ballotStore(['endorsements', 'organizations']);
        Schema::dropIfExists('published_rankings');
        (require base_path('database/migrations/2027_01_30_131000_published_rankings.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, HandleInertiaRequests::class]);
    }

    /** Votes, closes and counts one race. @return array{0: ElectionRace, 1: list<string>, 2: Tabulation} */
    private function countedRace(int $seats = 2, string $seatKind = ElectionRace::SEAT_KIND_TYPE_A): array
    {
        [$election, $race, $ids] = $this->openRace(5, $seats);
        $race->forceFill(['seat_kind' => $seatKind])->save();
        $cast = [[[0, 1, 2], 7], [[1, 0], 6], [[2, 3], 5], [[3, 2, 4], 5], [[4], 2]];
        foreach ($cast as [$order, $times]) {
            for ($i = 0; $i < $times; $i++) {
                app(BallotBox::class)->commit($this->ballotVoter('Secret Voter'), $race, array_map(fn ($n) => $ids[$n], $order));
            }
        }
        $election->forceFill(['status' => Election::STATUS_TABULATING])->save();
        TabulateRaceJob::dispatchSync((string) $race->id);

        return [$race->refresh(), $ids, Tabulation::query()->where('race_id', $race->id)->where('status', Tabulation::STATUS_COMPLETE)->sole()];
    }

    private function download(ElectionRace $race): string
    {
        return $this->actingAs($this->ballotVoter('A Reader'))->get("/elections/{$race->election_id}/count-record.json?race={$race->id}")->assertOk()->streamedContent();
    }

    public function test_a_third_party_recounts_the_race_from_the_published_file_alone(): void
    {
        [$race, $ids, $count] = $this->countedRace();
        $text = $this->download($race);
        $voters = DB::table('users')->where('name', 'Secret Voter')->pluck('id')->all();
        $salts = DB::table('ballots')->pluck('salt')->all();
        $envelopes = DB::table('ballot_envelopes')->pluck('id')->all();
        $chain = json_decode((string) DB::table('audit_log')->where('event', 'race.tabulated')->value('payload'), true);
        $this->assertCount(25, $voters);

        // The box is gone: no table can be read from here on.
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
            Schema::dropIfExists($table->name);
        }
        $record = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $again = PublishedCount::recount($record);
        $this->assertSame($count->record_hash, $again->recordHash(), 'The recount gives the certified record, round by round.');
        $this->assertSame([2, 25, 9], [$again->seats, $again->totalValid, $again->quota]);
        $this->assertEqualsCanonicalizing($record['result']['elected'], array_column($again->elected, 'candidacy_id'));
        $this->assertSame($record['rankings_hash'], $chain['rankings_hash'], 'The audit entry of the count pins the rankings.');

        // A counter that is written from the file format alone: count the first choices by hand.
        $first = [];
        foreach ($record['rankings'] as $line) {
            [$n, $order] = explode(' ', $line);
            $top = explode('>', $order)[0];
            $first[$top] = ($first[$top] ?? 0) + (int) $n;
        }
        $this->assertEquals(array_combine($ids, [7, 6, 5, 5, 2]), $first);

        // The file names no voter and holds no salt and no envelope.
        foreach (array_merge($voters, $salts, $envelopes, ['Secret Voter']) as $secret) {
            $this->assertStringNotContainsString((string) $secret, $text);
        }

        // The command of the third party gives the same answer.
        $path = sys_get_temp_dir().'/fc-count-record-'.getmypid().'.json';
        file_put_contents($path, $text);
        try {
            $this->artisan('elections:recount', ['file' => $path])->expectsOutputToContain('The recount gives the published result.')->assertSuccessful();
            $record['result']['record_hash'] = str_repeat('0', 64);
            file_put_contents($path, json_encode($record));
            $this->artisan('elections:recount', ['file' => $path])->expectsOutputToContain('does not give the published result')->assertFailed();
        } finally {
            unlink($path);
        }
        $this->artisan('elections:recount', ['file' => $path])->assertFailed();
    }

    public function test_a_changed_file_is_refused(): void
    {
        [$race] = $this->countedRace();
        $record = json_decode($this->download($race), true);
        $changes = [
            'a changed ranking' => function (array $r) { $r['rankings'][0] = '99'.$r['rankings'][0]; return $r; },
            'a missing group' => function (array $r) { array_pop($r['rankings']); return $r; },
            'a missing fingerprint' => function (array $r) { array_pop($r['ballot_hashes']); return $r; },
            'a changed fingerprint' => function (array $r) { $r['ballot_hashes'][0] = str_repeat('a', 64); return $r; },
            'another tie seed' => function (array $r) { $r['tie_seed'] = str_repeat('b', 64); return $r; },
            'another file' => fn (array $r) => ['format' => 'something'],
        ];
        foreach ($changes as $what => $change) {
            try {
                PublishedCount::recount($change($record));
                $this->fail("The recount must refuse {$what}.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_single_seat_race_recounts_by_its_own_method_and_a_large_race_is_kept_in_parts(): void
    {
        [$race, $ids, $count] = $this->countedRace(1, ElectionRace::SEAT_KIND_SINGLE);
        $record = json_decode($this->download($race), true);
        $this->assertSame('rcv', $record['method']);
        $this->assertSame($count->record_hash, PublishedCount::recount($record)->recordHash());

        // 2500 different rankings give three parts and the same hash as one list.
        $groups = [];
        for ($i = 0; $i < 2500; $i++) {
            $groups[] = [[$ids[$i % 5], sprintf('%08d-0000-4000-8000-000000000000', $i)], 1 + $i % 3];
        }
        $input = new CountInput($ids, 1, BallotSet::fromGrouped($groups), [], str_repeat('c', 64));
        $result = (new VoteCountingService)->countRcv($input);
        DB::table('published_rankings')->delete();
        $hash = app(PublishedCount::class)->publish($count, $input, $result);
        $this->assertSame([1, 2, 3], DB::table('published_rankings')->orderBy('part_no')->pluck('part_no')->map(fn ($n) => (int) $n)->all());
        $lines = json_decode(implode('', iterator_to_array(app(PublishedCount::class)->stream($count->refresh()), false)), true)['rankings'];
        $this->assertCount(2500, $lines);
        $this->assertSame($hash, hash('sha256', implode("\n", $lines)."\n"));
    }

    public function test_the_results_page_links_the_file_and_an_older_count_has_none(): void
    {
        $this->withoutVite();
        [$race, , $count] = $this->countedRace();
        $this->assertTrue(PublishedCount::has($count));
        DB::table('tabulations')->update(['ballot_record' => null]);
        $this->assertFalse(PublishedCount::has($count->refresh()));
        $this->actingAs($this->ballotVoter())->get("/elections/{$race->election_id}/count-record.json?race={$race->id}")->assertNotFound();
        $page = (string) file_get_contents(resource_path('js/Pages/Elections/Results.vue'));
        $this->assertStringContainsString(':href="recordHref"', $page);
    }
}
