<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Jobs\Elections\RankedStandingsRollupJob;
use App\Models\ElectionRace;
use App\Services\AuditService;
use App\Services\Elections\RankedProjectionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BallotStore;
use Tests\TestCase;

/**
 * W-0759: the daily preview of a race never shows the choice of one voter or of a few. No preview
 * is shown below BallotBox::SMALLEST_CROWD ballots, and no new one until that many more are in.
 */
class BallotPreviewHoldTest extends TestCase
{
    use BallotStore;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->ballotStore();
    }

    private function cast(ElectionRace $race, array $ranking, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            app(BallotBox::class)->commit($this->ballotVoter(), $race, $ranking);
        }
    }

    private function dailyRun(ElectionRace $race): ?array
    {
        (new RankedStandingsRollupJob((string) $race->election_id))->handle(app(RankedProjectionService::class), app(AuditService::class));

        return Cache::get(RankedStandingsRollupJob::CACHE_PREFIX.$race->id);
    }

    private function rolled(): int
    {
        return DB::table('audit_log')->where('event', 'ranked_standings.rolled')->count();
    }

    public function test_the_smallest_count_is_one_named_value_of_twenty(): void
    {
        $this->assertSame(20, BallotBox::SMALLEST_CROWD);
        $this->assertFalse(RankedProjectionService::mayShow(19, null));
        $this->assertTrue(RankedProjectionService::mayShow(20, null));
        $this->assertFalse(RankedProjectionService::mayShow(39, 20));
        $this->assertTrue(RankedProjectionService::mayShow(40, 20));
    }

    public function test_one_voter_gives_no_preview_and_no_entry_on_the_record(): void
    {
        [, $race, $ids] = $this->openRace();
        $this->cast($race, [$ids[1], $ids[0]]);

        $this->assertNull($this->dailyRun($race));
        $this->assertNull($race->refresh()->ranked_preview);
        $this->assertSame(0, $this->rolled(), 'The record does not say how many ballots are in.');

        $this->cast($race, [$ids[0]], 18);
        $this->assertNull($this->dailyRun($race), 'Nineteen ballots are below the smallest count.');
        $this->cast($race, [$ids[0]]);
        $this->assertSame(20, $this->dailyRun($race)['valid']);
        $this->assertSame(1, $this->rolled());
    }

    public function test_a_slow_day_keeps_the_last_preview_with_its_own_date(): void
    {
        [, $race, $ids] = $this->openRace();
        $this->travelTo(now('UTC')->setDate(2027, 3, 1)->setTime(0, 15));
        $this->cast($race, [$ids[0]], 20);
        $first = $this->dailyRun($race);
        $this->assertSame([20, '2027-03-01', [$ids[0] => 20]], [$first['valid'], $first['as_of'], $first['first_prefs']]);

        // A slow day: one person votes. The preview does not change, so the difference shows nothing.
        $this->travelTo(now('UTC')->setDate(2027, 3, 2)->setTime(0, 15));
        $this->cast($race, [$ids[2]]);
        $this->assertSame($first, $this->dailyRun($race));

        // A cleared cache does not lift the hold.
        $this->travelTo(now('UTC')->setDate(2027, 3, 3)->setTime(0, 15));
        Cache::flush();
        $this->cast($race, [$ids[2]], 18);
        $this->assertEquals($first, $this->dailyRun($race));
        $this->assertSame(1, $this->rolled());

        // The twentieth new ballot opens the next preview.
        $this->cast($race, [$ids[1]]);
        $next = $this->dailyRun($race);
        $this->assertSame([40, '2027-03-03'], [$next['valid'], $next['as_of']]);
        $this->assertEquals([$ids[0] => 20, $ids[2] => 19, $ids[1] => 1], $next['first_prefs']);
        $this->assertSame(2, $this->rolled());
        $this->travelBack();
    }
}
