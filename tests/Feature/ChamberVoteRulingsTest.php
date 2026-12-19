<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Legislature\SettingsController;
use App\Jobs\Clocks\CloseDueChamberVotesJob;
use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\ConstitutionalSettings;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use App\Services\ChamberVoteService;
use App\Services\ClockService;
use App\Services\ConstitutionalValidator;
use App\Services\SessionService;
use Database\Seeders\ClockRegistrySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * The operator's rulings of 2026-12-19 on chamber votes (rubric ids in each test name's comment).
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture): the tables are made from the
 * baseline and the migrations after it. The vote service, the session service and the bill service
 * run for real.
 */
class ChamberVoteRulingsTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    // ── vote-counts-as-present ──────────────────────────────────────────────────────────────────

    public function test_a_vote_where_every_member_votes_yes_never_fails_on_quorum(): void
    {
        // Five serving members, an open sitting, and nobody marked present.
        [$vote, $members, $session] = $this->chamber(present: []);
        $votes = app(ChamberVoteService::class);

        foreach ($members as $member) {
            $votes->cast($vote->fresh(), $member, 'yes');
        }

        $vote->refresh();
        $this->assertSame(ChamberVote::STATUS_CLOSED, $vote->status);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->outcome);
        $tally = $vote->tallies()->first();
        $this->assertSame(5, (int) $tally->present);
        $this->assertTrue((bool) $tally->quorate);
        // Each voter is marked present for the sitting, by the form of the vote.
        $this->assertSame(5, DB::table('session_attendance')->where('session_id', $session)->where('status', 'present')
            ->where('recorded_via_form', 'F-LEG-004')->count());
        $count = SessionService::quorumCount(LegislatureSession::query()->findOrFail($session));
        $this->assertSame(5, $count['present']);
        $this->assertTrue($count['met']);
    }

    public function test_a_voter_and_a_member_marked_present_are_each_counted_once(): void
    {
        // Ann and Bo are marked present. Ann and Cy vote. Present = Ann, Bo, Cy.
        [$vote, $members, $session] = $this->chamber(present: ['ann', 'bo']);
        $votes = app(ChamberVoteService::class);
        $votes->cast($vote->fresh(), $members['ann'], 'yes');
        $votes->cast($vote->fresh(), $members['cy'], 'no');

        $this->assertSame(3, $votes->presenceFor($vote->fresh(), 'all'));
        $this->assertSame(3, SessionService::quorumCount(LegislatureSession::query()->findOrFail($session))['present']);
        // The row of a member already present keeps its own record.
        $this->assertSame('F-LEG-002', DB::table('session_attendance')->where('session_id', $session)
            ->where('member_id', $members['ann']->id)->value('recorded_via_form'));
    }

    public function test_the_bulk_cast_marks_every_voter_present(): void
    {
        [$vote, $members, $session] = $this->chamber(present: []);
        $cast = app(ChamberVoteService::class)->castManyYes($vote, array_values($members));

        $this->assertSame(5, $cast);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->fresh()->outcome);
        $this->assertSame(5, DB::table('session_attendance')->where('session_id', $session)->where('status', 'present')->count());
    }

    // ── floor-vote-closing ──────────────────────────────────────────────────────────────────────

    public function test_a_floor_vote_opens_with_the_default_closing_time(): void
    {
        [$vote] = $this->chamber(present: []);

        $this->assertNotNull($vote->closes_at);
        $this->assertSame(ChamberVoteService::CLOSING_DEFAULT_HOURS * 3600, (int) $vote->opened_at->diffInSeconds($vote->closes_at));
        $this->assertSame(24, app(ChamberVoteService::class)->closingHours((string) $vote->jurisdiction_id));
        $bounds = ConstitutionalValidator::SETTING_BOUNDS[ChamberVoteService::CLOSING_SETTING];
        $this->assertSame([1, 168], [$bounds['min'], $bounds['max']]);
    }

    public function test_a_closing_time_asked_for_is_held_inside_the_range_of_the_setting(): void
    {
        [$first, $members] = $this->chamber(present: []);
        $votes = app(ChamberVoteService::class);
        $open = fn (\DateTimeInterface $at) => $votes->open(ChamberVote::BODY_LEGISLATURE, (string) $first->legislature_id, 'procedural_motion',
            closesAt: $at);

        $kept = $open(now()->addHours(3));
        $this->assertSame(3 * 3600, (int) $kept->opened_at->diffInSeconds($kept->closes_at));

        foreach ([now()->addMinutes(5), now()->addHours(169), now()->subHour()] as $at) {
            try {
                $open($at);
                $this->fail('A closing time outside the range was accepted.');
            } catch (ConstitutionalViolation $e) {
                $this->assertStringContainsString('1 to 168 hours', $e->getMessage());
            }
        }
    }

    public function test_the_clock_closes_a_due_vote_by_the_rule_of_all_serving_members(): void
    {
        // Two of five vote yes. At the closing time the vote fails: two present, quorum is three.
        [$short, $members] = $this->chamber(present: []);
        // Three of five vote yes. At the closing time the vote passes: three is more than half of ALL five.
        [$enough, $others] = $this->chamber(present: []);
        // A third vote is not due. The clock leaves it open.
        [$later] = $this->chamber(present: []);
        $votes = app(ChamberVoteService::class);
        foreach (['ann', 'bo'] as $name) {
            $votes->cast($short->fresh(), $members[$name], 'yes');
        }
        foreach (['ann', 'bo', 'cy'] as $name) {
            $votes->cast($enough->fresh(), $others[$name], 'yes');
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $enough->fresh()->status, 'three of five voted: the vote stays open until its closing time');
        $this->assertSame(2, $votes->votesLeft($enough->fresh()));
        DB::table('chamber_votes')->whereIn('id', [$short->id, $enough->id])->update(['closes_at' => now()->subMinute()]);

        $this->assertSame(['closed' => 2, 'failed' => 0], CloseDueChamberVotesJob::sweep($votes, 100, 1));

        $short->refresh();
        $this->assertSame([ChamberVote::STATUS_CLOSED, ChamberVote::OUTCOME_FAILED], [$short->status, $short->outcome]);
        $this->assertFalse((bool) $short->tallies()->first()->quorate);
        $this->assertSame(2, (int) $short->tallies()->first()->present);
        $enough->refresh();
        $this->assertSame([ChamberVote::STATUS_CLOSED, ChamberVote::OUTCOME_ADOPTED], [$enough->status, $enough->outcome]);
        $this->assertSame(ChamberVote::STATUS_OPEN, $later->fresh()->status);
        // The closing entry names the clock.
        $closing = DB::table('audit_log')->where('event', 'vote.closed')->orderByDesc('seq')->value('payload');
        $this->assertSame('CLK-23', json_decode((string) $closing, true)['closed_by'] ?? null);
        // A second sweep finds nothing: the pass may run again.
        $this->assertSame(['closed' => 0, 'failed' => 0], CloseDueChamberVotesJob::sweep($votes, 100, 1));
        $this->assertNull($votes->closeDue($later, 'CLK-23'), 'a vote that is not due is not closed');
    }

    public function test_a_vote_cast_after_the_closing_time_is_refused(): void
    {
        [$vote, $members] = $this->chamber(present: []);
        DB::table('chamber_votes')->where('id', $vote->id)->update(['closes_at' => now()->subMinute()]);

        try {
            app(ChamberVoteService::class)->cast($vote->fresh(), $members['ann'], 'yes');
            $this->fail('A vote was cast after the closing time.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('closing time of this vote has passed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('vote_casts')->where('vote_id', $vote->id)->count());
    }

    public function test_the_clock_and_the_setting_are_registered(): void
    {
        $this->assertSame(CloseDueChamberVotesJob::class, ClockService::HANDLERS['CLK-23'] ?? null);
        $row = collect(ClockRegistrySeeder::registry())->keyBy('id')['CLK-23'] ?? null;
        $this->assertSame(['value' => 24, 'unit' => 'hours', 'setting_key' => 'floor_vote_hours', 'mode' => 'amendable'], $row['default_value'] ?? null);
        $this->assertContains('floor_vote_hours', SettingsController::REGISTER_KEYS, 'the legislature changes it by the setting-change act');
        $this->assertContains('floor_vote_hours', (new ConstitutionalSettings)->getFillable());
        $this->assertStringContainsString('CloseDueChamberVotesJob::dispatch()', (string) file_get_contents(app_path('Jobs/EvaluateClocksJob.php')));
        // The range is enforced by the setting-change act (F-LEG-031).
        $validator = new ConstitutionalValidator;
        $validator->checkSettingChange(['setting_key' => 'floor_vote_hours', 'value' => 48]);
        foreach ([0, 169] as $value) {
            try {
                $validator->checkSettingChange(['setting_key' => 'floor_vote_hours', 'value' => $value]);
                $this->fail("floor_vote_hours accepted {$value}.");
            } catch (ConstitutionalViolation) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_migration_gives_open_floor_votes_the_default_from_their_opening_time_and_may_run_again(): void
    {
        [$vote] = $this->chamber(present: []);
        [$closed] = $this->chamber(present: []);
        $opened = now()->subHours(30)->startOfSecond();
        DB::table('chamber_votes')->where('id', $vote->id)->update(['closes_at' => null, 'opened_at' => $opened]);
        DB::table('chamber_votes')->where('id', $closed->id)->update(['closes_at' => null, 'status' => 'closed', 'outcome' => 'failed']);
        $migration = require database_path('migrations/2027_01_15_100000_floor_vote_closing_time.php');

        $migration->up();
        $migration->up();

        $this->assertSame($opened->copy()->addHours(24)->toDateTimeString(), ChamberVote::query()->findOrFail($vote->id)->closes_at->toDateTimeString());
        $this->assertNull(DB::table('chamber_votes')->where('id', $closed->id)->value('closes_at'), 'a closed vote is left as it is');
        // The vote is now past its time: the clock closes it at the next sweep.
        $this->assertSame(1, CloseDueChamberVotesJob::sweep(app(ChamberVoteService::class), 100, 50)['closed']);
    }

    /**
     * A chamber of five with one bill on the floor of an open sitting.
     *
     * @param  list<string>  $present  the members marked present by F-LEG-002
     * @return array{ChamberVote, array<string, LegislatureMember>, string}
     */
    protected function chamber(array $present, ?string $speaker = null): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $user = $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $members[$name] = LegislatureMember::query()->findOrFail($id);
        }
        if ($speaker !== null) {
            DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members[$speaker]->id]);
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'opened_at' => $now, 'serving_at_open' => 5, 'quorum_required' => 3, 'agenda' => '[]']);
        foreach ($members as $name => $member) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $member->id,
                'status' => in_array($name, $present, true) ? 'present' : 'absent',
                'recorded_via_form' => in_array($name, $present, true) ? 'F-LEG-002' : 'system']);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $members['ann']->id,
            'title' => 'Clean Water Act', 'act_type' => 'ordinary', 'scale' => json_encode([$place]), 'status' => 'introduced']);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Water is kept clean.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->moveToFloor(Bill::query()->findOrFail($bill), LegislatureSession::query()->findOrFail($session),
            $members['ann']);

        return [$vote, $members, $session];
    }

    protected function userOf(LegislatureMember $member): User
    {
        return User::query()->findOrFail($member->user_id);
    }
}
