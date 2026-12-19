<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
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
use App\Services\RoleService;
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
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'committee_meetings', 'committee_reports']);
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

    // ── committee-vote-needs-meeting ────────────────────────────────────────────────────────────

    public function test_a_committee_vote_is_cast_only_while_a_meeting_of_the_committee_is_open(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee, $vote] = $this->committee($floor, $members, ['ann', 'bo', 'cy']);
        $votes = app(ChamberVoteService::class);
        $engine = app(ConstitutionalEngine::class);

        // No meeting is open: the vote is refused with the reason, by the form and by the bulk path.
        try {
            $engine->file('F-LEG-005', $this->userOf($members['bo']), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
            $this->fail('A committee vote was cast with no meeting open.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('No meeting of this committee is open', $e->getMessage());
            $this->assertStringContainsString('The chair opens a meeting', $e->getMessage());
        }
        try {
            $votes->castManyYes($vote, [$members['bo']], 'F-LEG-005');
            $this->fail('The bulk path cast a committee vote with no meeting open.');
        } catch (ConstitutionalViolation) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(0, DB::table('vote_casts')->where('vote_id', $vote->id)->count());

        // A member who is not the chair cannot open a meeting.
        try {
            $engine->file('F-CHR-005', $this->userOf($members['bo']), ['committee_id' => $committee]);
            $this->fail('A member who is not the chair opened a meeting.');
        } catch (\Throwable) {
            $this->assertFalse(ChamberVoteService::committeeMeetingOpen($committee));
        }

        // The chair opens a meeting only for the vote: one act, no call before it.
        $opened = $engine->file('F-CHR-005', $this->userOf($members['ann']), ['committee_id' => $committee]);
        $this->assertTrue(ChamberVoteService::committeeMeetingOpen($committee));
        $this->assertSame(1, DB::table('committee_meetings')->where('committee_id', $committee)->where('status', 'open')->count());
        // The same act again opens no second meeting.
        $engine->file('F-CHR-005', $this->userOf($members['ann']), ['committee_id' => $committee]);
        $this->assertSame(1, DB::table('committee_meetings')->where('committee_id', $committee)->count());

        foreach (['ann', 'bo', 'cy'] as $name) {
            $engine->file('F-LEG-005', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
        }
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->fresh()->outcome);

        // A committee vote has no closing time of its own: the meeting rule holds it.
        $this->assertNull($vote->fresh()->closes_at);
    }

    public function test_a_meeting_that_was_called_opens_for_the_vote_and_a_closed_meeting_does_not_count(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee, $vote] = $this->committee($floor, $members, ['ann', 'bo', 'cy']);
        $engine = app(ConstitutionalEngine::class);
        $chair = $this->userOf($members['ann']);

        $called = $engine->file('F-CHR-001', $chair, ['committee_id' => $committee, 'agenda' => ['The bill']]);
        $this->assertFalse(ChamberVoteService::committeeMeetingOpen($committee), 'a called meeting is not open');
        $engine->file('F-CHR-005', $chair, ['committee_id' => $committee]);
        $this->assertSame('open', DB::table('committee_meetings')->where('committee_id', $committee)->value('status'));
        $this->assertSame(1, DB::table('committee_meetings')->where('committee_id', $committee)->count(), 'the called meeting opened; no second one was made');

        $engine->file('F-LEG-005', $this->userOf($members['bo']), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
        $meeting = (string) DB::table('committee_meetings')->where('committee_id', $committee)->value('id');
        $engine->file('F-CHR-006', $chair, ['meeting_id' => $meeting, 'minutes_body' => 'One vote was cast.']);

        $this->expectException(ConstitutionalViolation::class);
        $engine->file('F-LEG-005', $this->userOf($members['cy']), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
    }

    // ── speaker-puts-question ───────────────────────────────────────────────────────────────────

    public function test_a_question_waits_and_the_speaker_puts_it_to_the_vote_with_a_closing_time(): void
    {
        [$floor, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $floor->jurisdiction_id;

        // A member's motion starts the question. With no word about the vote, the vote opens at once.
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'procedural', 'text' => 'Meet on Fridays.']);
        $this->assertNotNull(DB::table('motions')->where('text', 'Meet on Fridays.')->value('vote_id'));

        // The member lets the question wait: no vote yet.
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'procedural', 'text' => 'Meet on Mondays.', 'open_vote' => false]);
        $motion = DB::table('motions')->where('text', 'Meet on Mondays.')->first();
        $this->assertNull($motion->vote_id);
        $this->assertSame('submitted', $motion->status);

        // A member who is not the Speaker cannot put it.
        try {
            $engine->file('F-SPK-011', $this->userOf($members['bo']), ['motion_id' => $motion->id, 'jurisdiction_id' => $place]);
            $this->fail('A member who is not the Speaker put the question.');
        } catch (\Throwable) {
            $this->assertNull(DB::table('motions')->where('id', $motion->id)->value('vote_id'));
        }

        // A closing time outside the range of the setting is refused. The question still waits.
        try {
            $engine->file('F-SPK-011', $this->userOf($members['eve']), ['motion_id' => $motion->id, 'jurisdiction_id' => $place,
                'closes_at' => now()->addMinutes(5)->toIso8601String()]);
            $this->fail('The Speaker set a closing time below the range.');
        } catch (ConstitutionalViolation) {
            $this->assertNull(DB::table('motions')->where('id', $motion->id)->value('vote_id'));
        }

        // The Speaker puts it, with a closing time of 3 hours. The question text is not changed.
        $engine->file('F-SPK-011', $this->userOf($members['eve']), ['motion_id' => $motion->id, 'jurisdiction_id' => $place,
            'closes_at' => now()->addHours(3)->toIso8601String()]);
        $after = DB::table('motions')->where('id', $motion->id)->first();
        $this->assertSame('Meet on Mondays.', $after->text);
        $this->assertSame('voted', $after->status);
        $vote = ChamberVote::query()->findOrFail($after->vote_id);
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->status);
        $this->assertEqualsWithDelta(3 * 3600, now()->diffInSeconds($vote->closes_at), 5);

        // Put two times: the second act is refused.
        $this->expectException(ConstitutionalViolation::class);
        $engine->file('F-SPK-011', $this->userOf($members['eve']), ['motion_id' => $motion->id, 'jurisdiction_id' => $place]);
    }

    public function test_the_speaker_closes_a_vote_only_when_it_is_due(): void
    {
        [$vote, $members] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $vote->jurisdiction_id;
        $file = fn (string $who) => $engine->file('F-SPK-012', $this->userOf($members[$who]), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place]);

        foreach (['ann', 'bo', 'cy'] as $name) {
            $engine->file('F-LEG-004', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'value' => 'yes']);
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status, 'one member has not voted and the closing time has not passed');

        // Not due: the Speaker cannot end the vote early.
        try {
            $file('eve');
            $this->fail('The Speaker closed a vote that was not due.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('not due to close', $e->getMessage());
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status);

        // The closing time passes. A member who is not the Speaker cannot close it. The Speaker can.
        DB::table('chamber_votes')->where('id', $vote->id)->update(['closes_at' => now()->subMinute()]);
        try {
            $file('bo');
            $this->fail('A member who is not the Speaker closed the vote.');
        } catch (\Throwable) {
            $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status);
        }
        $file('eve');
        $closed = $vote->fresh();
        $this->assertSame(ChamberVote::STATUS_CLOSED, $closed->status);
        // The result is the one rule: 3 yes of 5 serving members is a majority of all serving.
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $closed->outcome);
        $closing = DB::table('audit_log')->where('event', 'vote.closed')->orderByDesc('seq')->value('payload');
        $this->assertSame('F-SPK-012', json_decode((string) $closing, true)['closed_by'] ?? null);

        // The Speaker holds no act that changes or removes a question: the two forms take no such field.
        $this->assertSame(['R-10'], \App\Domain\Forms\FormRegistry::FORMS['F-SPK-011']['roles']);
        $this->assertSame(['R-10'], \App\Domain\Forms\FormRegistry::FORMS['F-SPK-012']['roles']);
    }

    /**
     * A seated committee of the chamber with one bill before it and its committee vote open.
     *
     * @param  list<string>  $seats  the members who sit on it; the first chairs it
     * @return array{string, ChamberVote}
     */
    protected function committee(ChamberVote $floor, array $members, array $seats): array
    {
        $now = now();
        $committee = (string) Str::uuid();
        DB::table('committees')->insert(['id' => $committee, 'legislature_id' => $floor->legislature_id, 'name' => 'Parks', 'purpose' => 'Parks.',
            'seats' => count($seats), 'chair_member_id' => $members[$seats[0]]->id, 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($seats as $name) {
            DB::table('committee_seats')->insert(['id' => (string) Str::uuid(), 'committee_id' => $committee, 'member_id' => $members[$name]->id,
                'status' => 'seated', 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $floor->legislature_id, 'jurisdiction_id' => $floor->jurisdiction_id,
            'sponsor_member_id' => $members[$seats[0]]->id, 'title' => 'Park Benches Act', 'act_type' => 'ordinary',
            'scale' => json_encode([(string) $floor->jurisdiction_id]), 'status' => 'in_committee', 'committee_id' => $committee]);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Benches.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->openCommitteeVote(Bill::query()->findOrFail($bill), $committee, $members[$seats[0]]);
        app(RoleService::class)->flush();

        return [$committee, $vote];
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
