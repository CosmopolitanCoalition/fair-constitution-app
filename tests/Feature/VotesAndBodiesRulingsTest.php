<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\EmergencyPower;
use App\Services\ChamberVoteService;
use App\Services\EmergencyPowerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\ChamberFixture;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * The operator's rulings of 2026-12-19, night, on votes and bodies (rubric ids in the comments).
 * Runs on the sqlite fixture connection, like ChamberVoteRulingsTest. The services run for real.
 */
class VotesAndBodiesRulingsTest extends TestCase
{
    use ChamberFixture;
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'committee_reports',
            'chamber_vote_proposals', 'emergency_powers', 'emergency_power_renewals', 'clock_timers']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->dropCivic();
        parent::tearDown();
    }

    // ── emergency-renewal-total ─────────────────────────────────────────────────────────────────

    public function test_three_renewals_of_90_days_voted_on_day_15_end_on_day_105(): void
    {
        $start = Carbon::parse('2027-03-01 12:00:00', 'UTC');
        Carbon::setTestNow($start);
        [$floor, $members] = $this->chamber(present: []);
        $powerId = (string) Str::uuid();
        DB::table('emergency_powers')->insert(['id' => $powerId, 'legislature_id' => $floor->legislature_id,
            'jurisdiction_id' => $floor->jurisdiction_id, 'cause' => 'natural_disaster', 'label' => 'The flood',
            'declared_duration_days' => 90, 'area_jurisdiction_id' => $floor->jurisdiction_id, 'methods' => 'Boats.',
            'invoke_vote_id' => $floor->id, 'status' => 'active', 'starts_at' => $start, 'expires_at' => $start->copy()->addDays(90)]);
        $service = app(EmergencyPowerService::class);
        $votes = app(ChamberVoteService::class);

        Carbon::setTestNow($start->copy()->addDays(15));
        $power = EmergencyPower::query()->findOrFail($powerId);
        $filed = [];
        foreach ([1, 2, 3] as $n) {
            $filed[] = $service->proposeRenewal($power, $members['ann'], 90);
        }
        foreach ($filed as $renewal) {
            $vote = ChamberVote::query()->findOrFail($renewal['vote_id']);
            foreach ($members as $member) {
                $votes->cast($vote->fresh(), $member, 'yes');
            }
            $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->fresh()->outcome);
        }

        $power->refresh();
        $this->assertTrue($power->expires_at->equalTo($start->copy()->addDays(105)), 'the end is day 105, not day 360: '.$power->expires_at);
        $this->assertSame(3, DB::table('emergency_power_renewals')->where('emergency_power_id', $powerId)->count());

        // A renewal that would not move the end later is refused before the vote, with the reason.
        try {
            $service->proposeRenewal($power, $members['ann'], 90);
            $this->fail('A renewal that moves nothing was put to the vote.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('would not move the end of the powers', $e->getMessage());
            $this->assertStringContainsString('at most 90 days after the day of its vote', $e->getMessage());
        }

        // Ten days later the same renewal moves the end again: to day 115.
        Carbon::setTestNow($start->copy()->addDays(25));
        $again = $service->proposeRenewal($power->fresh(), $members['ann'], 90);
        foreach ($members as $member) {
            $votes->cast(ChamberVote::query()->findOrFail($again['vote_id']), $member, 'yes');
        }
        $this->assertTrue($power->fresh()->expires_at->equalTo($start->copy()->addDays(115)));
    }
}
