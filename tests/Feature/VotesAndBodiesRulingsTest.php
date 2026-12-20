<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\FormRegistry;
use App\Jobs\Clocks\CloseDueChamberVotesJob;
use App\Models\ChamberVote;
use App\Models\Committee;
use App\Models\EmergencyPower;
use App\Models\LegislatureMember;
use App\Models\Motion;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\EmergencyPowerService;
use App\Services\Legislature\CommitteeService;
use App\Services\SessionService;
use App\Services\SettingsResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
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
        // The table of the day's presence at a committee. The fixture reads the column adds of the
        // migration; a new table is made by the migration itself.
        Schema::dropIfExists('committee_attendance');
        Schema::create('committee_attendance', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('member_id');
            $t->date('present_on');
            $t->timestampTz('created_at')->nullable();
            $t->unique(['committee_id', 'member_id', 'present_on']);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('committee_attendance');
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

    // ── vote-closing-committee-board ────────────────────────────────────────────────────────────

    public function test_a_committee_vote_has_a_closing_time_and_the_clock_closes_it_with_one_member_silent(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee, $vote] = $this->committee($floor, $members, ['ann', 'bo', 'cy']);
        $votes = app(ChamberVoteService::class);
        $engine = app(ConstitutionalEngine::class);

        // No vote of any body opens with no closing time: the body vote setting, 72 hours by default.
        $this->assertNotNull($vote->closes_at);
        $this->assertSame(72 * 3600, (int) $vote->opened_at->diffInSeconds($vote->closes_at));
        $this->assertSame(72, $votes->closingHoursFor(ChamberVote::BODY_COMMITTEE, (string) $vote->jurisdiction_id));
        $this->assertSame(72, $votes->closingHoursFor(ChamberVote::BODY_BOARD, null), 'a body with no place takes the default');
        $this->assertSame([1, 720], [ConstitutionalValidator::SETTING_BOUNDS['body_vote_hours']['min'], ConstitutionalValidator::SETTING_BOUNDS['body_vote_hours']['max']]);

        $engine->file('F-CHR-005', $this->userOf($members['ann']), ['committee_id' => $committee]);
        foreach (['ann', 'bo'] as $name) {
            $engine->file('F-LEG-005', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status, 'one member is silent');
        $this->assertSame(0, CloseDueChamberVotesJob::sweep($votes, 100, 50)['closed'], 'not due yet');

        // The clock passes the closing time: the vote closes by the one rule, 2 yes of 3 members.
        Carbon::setTestNow(now()->addHours(73));
        // Two votes are due: this committee vote and the floor vote of the fixture.
        $this->assertSame(['closed' => 2, 'failed' => 0], CloseDueChamberVotesJob::sweep($votes, 100, 50));
        $closed = $vote->fresh();
        $this->assertSame([ChamberVote::STATUS_CLOSED, ChamberVote::OUTCOME_ADOPTED], [$closed->status, $closed->outcome]);
        $closing = DB::table('audit_log')->where('event', 'vote.closed')->orderByDesc('seq')->pluck('payload')
            ->map(fn ($p) => json_decode((string) $p, true))->firstWhere('vote_id', (string) $vote->id);
        $this->assertSame('CLK-23', $closing['closed_by'] ?? null);
    }

    public function test_an_open_vote_from_before_the_rule_gets_its_closing_time_from_the_clock(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [, $vote] = $this->committee($floor, $members, ['ann', 'bo', 'cy']);
        $votes = app(ChamberVoteService::class);
        $opened = now()->subHours(10)->startOfSecond();
        DB::table('chamber_votes')->where('id', $vote->id)->update(['closes_at' => null, 'opened_at' => $opened]);

        $this->assertSame(0, CloseDueChamberVotesJob::sweep($votes, 100, 50)['closed']);
        $this->assertSame($opened->copy()->addHours(72)->toDateTimeString(), $vote->fresh()->closes_at->toDateTimeString());
        $this->assertSame(0, $votes->giveMissingClosingTimes(50), 'the pass may run again');
    }

    // ── speaker-early-close ─────────────────────────────────────────────────────────────────────

    public function test_the_speaker_ends_an_open_vote_with_one_silent_member_and_moves_a_closing_time(): void
    {
        [$vote, $members] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $vote->jurisdiction_id;
        foreach (['ann', 'bo', 'cy'] as $name) {
            $engine->file('F-LEG-004', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'value' => 'yes']);
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status, 'di is silent and the closing time has not passed');

        // A member who is not the Speaker cannot end it.
        try {
            $engine->file('F-SPK-012', $this->userOf($members['bo']), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'action' => 'end']);
            $this->fail('A member who is not the Speaker ended the vote.');
        } catch (\Throwable) {
            $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status);
        }

        $engine->file('F-SPK-012', $this->userOf($members['eve']), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'action' => 'end']);
        $closed = $vote->fresh();
        // The one close rule, against ALL serving members: 3 yes of 5. The silent member counts as a no.
        $this->assertSame([ChamberVote::STATUS_CLOSED, ChamberVote::OUTCOME_ADOPTED], [$closed->status, $closed->outcome]);
        $this->assertNotNull($closed->decided_at, 'the record names the time');
        $record = json_decode((string) DB::table('audit_log')->where('event', 'vote.closed')->orderByDesc('seq')->value('payload'), true);
        $this->assertSame('F-SPK-012', $record['closed_by']);
        $this->assertSame((string) $members['eve']->id, $record['closed_by_member_id'], 'the record names the Speaker');
        $filed = json_decode((string) DB::table('audit_log')->where('event', 'vote.closing_filed')->orderByDesc('seq')->value('payload'), true);
        $this->assertSame('end', $filed['action']);
        $this->assertNotNull($filed['closed_at']);

        // A new closing time for a second open vote.
        [$second, $others] = $this->chamber(present: [], speaker: 'eve');
        $other = (string) $second->jurisdiction_id;
        $to = now()->addHours(2)->startOfSecond();
        $engine->file('F-SPK-012', $this->userOf($others['eve']), ['vote_id' => (string) $second->id, 'jurisdiction_id' => $other, 'action' => 'move',
            'closes_at' => $to->toIso8601String()]);
        $this->assertSame($to->toDateTimeString(), $second->fresh()->closes_at->toDateTimeString());
        $this->assertSame(ChamberVote::STATUS_OPEN, $second->fresh()->status);
        $moved = json_decode((string) DB::table('audit_log')->where('event', 'vote.closing_moved')->orderByDesc('seq')->value('payload'), true);
        $this->assertSame((string) $others['eve']->id, $moved['moved_by_member_id']);
        $this->assertSame('F-SPK-012', $moved['moved_by']);
        $this->assertNotNull($moved['moved_at']);

        // A time in the past, or past the top of the range counted from the opening, is refused.
        foreach ([now()->subHour(), now()->addHours(169)] as $at) {
            try {
                $engine->file('F-SPK-012', $this->userOf($others['eve']), ['vote_id' => (string) $second->id, 'jurisdiction_id' => $other, 'action' => 'move',
                    'closes_at' => $at->toIso8601String()]);
                $this->fail('A closing time outside the range was accepted.');
            } catch (ConstitutionalViolation $e) {
                $this->assertStringContainsString('hours after the vote opened', $e->getMessage());
            }
        }
        $this->assertSame($to->toDateTimeString(), $second->fresh()->closes_at->toDateTimeString());
    }

    public function test_a_vote_of_the_legislature_ends_an_open_vote_and_moves_a_closing_time(): void
    {
        [$vote, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $vote->jurisdiction_id;
        $cast = fn (string $name, string $voteId, string $value) => $engine->file('F-LEG-004', $this->userOf($members[$name]),
            ['vote_id' => $voteId, 'jurisdiction_id' => $place, 'value' => $value]);
        foreach (['ann', 'bo', 'cy'] as $name) {
            $cast($name, (string) $vote->id, 'yes');
        }

        // A motion names a vote that is not an open floor vote of this chamber: refused.
        try {
            $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
                'kind' => 'end_vote', 'text' => 'End the vote.', 'target_vote_id' => (string) Str::uuid()]);
            $this->fail('A motion on no vote was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('names an open floor vote of this chamber', $e->getMessage());
        }

        // A member moves that the open vote ends. The chamber votes on the motion.
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'end_vote', 'text' => 'End the vote on the Clean Water Act now.', 'target_vote_id' => (string) $vote->id]);
        $motion = Motion::query()->where('kind', 'end_vote')->sole();
        $this->assertSame((string) $vote->id, (string) $motion->target_vote_id);
        foreach (['ann', 'bo', 'cy'] as $name) {
            $cast($name, (string) $motion->vote_id, 'yes');
        }
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->fresh()->status, 'the motion is not adopted yet');
        $cast('di', (string) $motion->vote_id, 'no');

        $this->assertSame(Motion::STATUS_ADOPTED, $motion->fresh()->status);
        $closed = $vote->fresh();
        $this->assertSame([ChamberVote::STATUS_CLOSED, ChamberVote::OUTCOME_ADOPTED], [$closed->status, $closed->outcome], 'di was silent on it: 3 yes of 5 serving');
        $record = DB::table('audit_log')->where('event', 'vote.closed')->orderBy('seq')->pluck('payload')
            ->map(fn ($p) => json_decode((string) $p, true))->firstWhere('vote_id', (string) $vote->id);
        $this->assertSame('F-LEG-007 motion '.$motion->id, $record['closed_by'], 'the record names the motion');

        // A motion sets a new closing time for another open vote.
        [$second, $others, $sitting] = $this->chamber(present: [], speaker: 'eve');
        $other = (string) $second->jurisdiction_id;
        $to = now()->addHours(5)->startOfSecond();
        $engine->file('F-LEG-007', $this->userOf($others['bo']), ['session_id' => $sitting, 'jurisdiction_id' => $other,
            'kind' => 'move_vote', 'text' => 'Close the vote in five hours.', 'target_vote_id' => (string) $second->id,
            'target_closes_at' => $to->toIso8601String()]);
        $move = Motion::query()->where('kind', 'move_vote')->sole();
        foreach (['ann', 'bo', 'cy', 'di'] as $name) {
            $engine->file('F-LEG-004', $this->userOf($others[$name]), ['vote_id' => (string) $move->vote_id, 'jurisdiction_id' => $other, 'value' => 'yes']);
        }
        $this->assertSame(Motion::STATUS_ADOPTED, $move->fresh()->status);
        $this->assertSame(ChamberVote::STATUS_OPEN, $second->fresh()->status);
        $this->assertSame($to->toDateTimeString(), $second->fresh()->closes_at->toDateTimeString());
    }

    public function test_the_legislature_limits_or_removes_the_power_of_the_speaker_and_the_act_is_then_refused(): void
    {
        $this->settingsAre([]);
        // The legislature changes the power by the setting-change act; the range is 0 to 2.
        $this->assertContains('speaker_open_vote_power', \App\Http\Controllers\Legislature\SettingsController::REGISTER_KEYS);
        $this->assertSame([0, 2], [ConstitutionalValidator::SETTING_BOUNDS['speaker_open_vote_power']['min'], ConstitutionalValidator::SETTING_BOUNDS['speaker_open_vote_power']['max']]);

        [$vote, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $vote->jurisdiction_id;
        $speaker = $this->userOf($members['eve']);
        $this->assertSame(2, app(ChamberVoteService::class)->speakerPower($place), 'the default: the Speaker ends or moves');

        // Limited to 1: the Speaker moves the closing time and does not end the vote.
        $this->settings = ['speaker_open_vote_power' => 1];
        try {
            $engine->file('F-SPK-012', $speaker, ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'action' => 'end']);
            $this->fail('The Speaker ended a vote after the rule.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('the Speaker does not end an open vote', $e->getMessage());
        }
        $engine->file('F-SPK-012', $speaker, ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'action' => 'move',
            'closes_at' => now()->addHours(3)->toIso8601String()]);

        // Removed (0): both acts are refused. The vote stays open with its time.
        $this->settings = ['speaker_open_vote_power' => 0];
        $before = $vote->fresh()->closes_at->toDateTimeString();
        foreach (['end' => 'does not end an open vote', 'move' => 'does not move the closing time'] as $action => $words) {
            try {
                $engine->file('F-SPK-012', $speaker, ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'action' => $action,
                    'closes_at' => now()->addHours(4)->toIso8601String()]);
                $this->fail("The Speaker did [{$action}] after the rule.");
            } catch (ConstitutionalViolation $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
        $this->assertSame([ChamberVote::STATUS_OPEN, $before], [$vote->fresh()->status, $vote->fresh()->closes_at->toDateTimeString()]);

        // The vote of the legislature keeps the power: a motion still ends the vote.
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'end_vote', 'text' => 'End the vote.', 'target_vote_id' => (string) $vote->id]);
        $motion = Motion::query()->where('kind', 'end_vote')->sole();
        foreach (['ann', 'bo', 'cy', 'di'] as $name) {
            $engine->file('F-LEG-004', $this->userOf($members[$name]), ['vote_id' => (string) $motion->vote_id, 'jurisdiction_id' => $place, 'value' => 'yes']);
        }
        $this->assertSame(ChamberVote::STATUS_CLOSED, $vote->fresh()->status);
    }

    // ── committee-no-chair ──────────────────────────────────────────────────────────────────────

    public function test_a_majority_present_meets_with_the_next_member_in_rank_order_as_chair_for_the_day(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee, $vote] = $this->committee($floor, $members, ['ann', 'bo', 'cy', 'di', 'eve']);
        DB::table('committees')->where('id', $committee)->update(['alternate_member_id' => $members['bo']->id]);
        app(\App\Services\RoleService::class)->flush();
        $engine = app(ConstitutionalEngine::class);
        $service = app(CommitteeService::class);
        $model = Committee::query()->findOrFail($committee);
        $present = fn (string $name) => $engine->file('F-LEG-002', $this->userOf($members[$name]), ['committee_id' => $committee]);
        $open = fn (string $name) => $engine->file('F-CHR-005', $this->userOf($members[$name]), ['committee_id' => $committee]);

        // The rank order: the chair, the alternate, then the other members.
        $order = $service->rankOrder($model);
        $this->assertSame([(string) $members['ann']->id, (string) $members['bo']->id], array_slice($order, 0, 2));
        $this->assertCount(5, $order);
        $nameOf = fn (string $id) => array_search($id, array_map(fn (LegislatureMember $m) => (string) $m->id, $members), true);
        [$third, $fourth, $fifth] = array_map($nameOf, array_slice($order, 2));

        // The chair and the alternate are absent. One member of five is present: less than a majority, refused.
        $present($third);
        try {
            $open($third);
            $this->fail('A meeting opened with less than a majority present.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('A majority of the members of the committee must be present', $e->getMessage());
            $this->assertStringContainsString('1 of 5 are present today. 3 must be present', $e->getMessage());
        }
        $this->assertFalse(ChamberVoteService::committeeMeetingOpen($committee));

        // Three of five are present. A member who is not the next in rank order is refused.
        $present($fourth);
        $present($fifth);
        $present($fifth); // a second filing on the same day changes nothing
        $this->assertCount(3, $service->presentToday($model));
        try {
            $open($fourth);
            $this->fail('A member who is not the next in rank order opened the meeting.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('next member in the rank order', $e->getMessage());
        }

        // The next member in rank order opens the meeting and is the chair for the day.
        $open($third);
        $this->assertTrue(ChamberVoteService::committeeMeetingOpen($committee));
        $meeting = DB::table('committee_meetings')->where('committee_id', $committee)->sole();
        $this->assertSame((string) $members[$third]->id, (string) $meeting->chair_for_day_member_id, 'the record names the chair for the day');
        $filed = (string) DB::table('audit_log')->where('event', 'committee.meeting_opened')->orderByDesc('seq')->value('payload');
        $this->assertStringContainsString('chair_for_the_day', $filed);
        $this->assertStringContainsString((string) $members[$third]->id, $filed);

        // The vote is put in that meeting: the three members present vote.
        foreach ([$third, $fourth, $fifth] as $name) {
            $engine->file('F-LEG-005', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'value' => 'yes']);
        }
        $this->assertSame(3, DB::table('vote_casts')->where('vote_id', $vote->id)->count());

        // The chair for the day closes the meeting. The power ends with it.
        $engine->file('F-CHR-006', $this->userOf($members[$third]), ['meeting_id' => (string) $meeting->id, 'minutes_body' => 'Three members met and voted.']);
        $this->assertNull(CommitteeService::chairForTheDayOf($committee));
        $this->assertFalse(ChamberVoteService::committeeMeetingOpen($committee));
    }

    /**
     * Work row W-1060 (the chosen rule: presence is the own mark of each member). Nobody confirms a
     * mark. The committee page states the rule and names the members who marked today, and the
     * record of the meeting names the members who marked on the day it opened.
     */
    public function test_presence_is_the_own_mark_of_each_member_and_the_page_and_the_meeting_record_name_who_marked(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee] = $this->committee($floor, $members, ['ann', 'bo', 'cy', 'di', 'eve']);
        $engine = app(ConstitutionalEngine::class);
        $service = app(CommitteeService::class);
        $model = Committee::query()->findOrFail($committee);
        $nameOf = fn (string $name) => $this->userOf($members[$name])->display_name ?: $this->userOf($members[$name])->name;

        // Each member files the own mark. No second member takes part, and each mark counts at once.
        foreach (['ann', 'cy', 'di'] as $name) {
            $engine->file('F-LEG-002', $this->userOf($members[$name]), ['committee_id' => $committee]);
        }
        $today = now()->toDateString();
        $marked = $service->markedOn($model, $today);
        $this->assertEqualsCanonicalizing([(string) $members['ann']->id, (string) $members['cy']->id, (string) $members['di']->id], $marked);
        $this->assertCount(3, $service->presentToday($model));
        $this->assertSame([], $service->markedOn($model, now()->subDay()->toDateString()));

        // The page and the meeting record name the members who marked (CommitteeController).
        $controller = app(\App\Http\Controllers\Legislature\CommitteeController::class);
        $seats = \App\Models\CommitteeSeat::query()->where('committee_id', $committee)->live()->with('member.user:id,name,display_name')->get();
        $names = (fn () => $this->namesOf($service->presentToday($model), $seats))->call($controller);
        $this->assertEqualsCanonicalizing([$nameOf('ann'), $nameOf('cy'), $nameOf('di')], $names);
        $engine->file('F-CHR-005', $this->userOf($members['ann']), ['committee_id' => $committee]);
        $opened = \App\Models\CommitteeMeeting::query()->where('committee_id', $committee)->sole();
        $record = (fn () => $this->markedPresent($service, $model, $seats, $opened->opened_at?->toDateString()))->call($controller);
        $this->assertSame($today, $record['on']);
        $this->assertEqualsCanonicalizing([$nameOf('ann'), $nameOf('cy'), $nameOf('di')], $record['names']);

        // A member whose seat ended since the day is still named on the record of that day.
        DB::table('committee_seats')->where('committee_id', $committee)->where('member_id', $members['di']->id)->update(['status' => 'vacated', 'vacated_at' => now()]);
        $seats = \App\Models\CommitteeSeat::query()->where('committee_id', $committee)->live()->with('member.user:id,name,display_name')->get();
        $record = (fn () => $this->markedPresent($service, $model, $seats, $today))->call($controller);
        $this->assertContains($nameOf('di'), $record['names']);

        // The page states the rule in words (the English catalogue).
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_civic_leg.json')), true);
        $this->assertStringContainsString('marks their own presence', $words['cd_presence_own_mark']);
        $this->assertStringContainsString('No other member confirms', $words['cd_presence_own_mark']);
    }

    public function test_the_chair_who_is_present_opens_the_meeting_and_vacant_seats_do_not_count(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee] = $this->committee($floor, $members, ['ann', 'bo', 'cy', 'di', 'eve']);
        $engine = app(ConstitutionalEngine::class);
        $present = fn (string $name) => $engine->file('F-LEG-002', $this->userOf($members[$name]), ['committee_id' => $committee]);

        foreach (['ann', 'cy', 'di'] as $name) {
            $present($name);
        }
        try {
            $engine->file('F-CHR-005', $this->userOf($members['cy']), ['committee_id' => $committee]);
            $this->fail('A member opened the meeting while the chair was present.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('The chair or the alternate is present today', $e->getMessage());
        }

        // The seats of the chair and of one more member become vacant: three members are left, two make a majority.
        DB::table('committee_seats')->where('committee_id', $committee)->whereIn('member_id', [$members['ann']->id, $members['bo']->id])
            ->update(['status' => 'vacated', 'vacated_at' => now()]);
        app(\App\Services\RoleService::class)->flush();
        $service = app(CommitteeService::class);
        $model = Committee::query()->findOrFail($committee);
        $this->assertCount(3, $service->rankOrder($model));
        $this->assertCount(2, $service->presentToday($model));
        $next = collect($service->rankOrder($model))->first(fn (string $id) => in_array($id, $service->presentToday($model), true));
        $opener = collect($members)->first(fn (LegislatureMember $m) => (string) $m->id === $next);
        $engine->file('F-CHR-005', $this->userOf($opener), ['committee_id' => $committee]);
        $this->assertSame($next, CommitteeService::chairForTheDayOf($committee));
    }

    // ── waiting-question-timer ──────────────────────────────────────────────────────────────────

    public function test_the_two_numbers_of_a_waiting_question_are_settings_with_first_values_30_days_and_one_fifth(): void
    {
        $this->assertSame(30, SessionService::WAITING_DEFAULT_DAYS);
        $this->assertSame(20, SessionService::WAITING_DEFAULT_MINORITY_PCT);
        foreach (['waiting_question_days', 'waiting_question_minority_pct', 'body_vote_hours', 'speaker_open_vote_power'] as $key) {
            $this->assertContains($key, \App\Http\Controllers\Legislature\SettingsController::REGISTER_KEYS);
            $this->assertContains($key, (new \App\Models\ConstitutionalSettings)->getFillable());
        }
        // One fifth of ALL serving members, rounded up, never less than one.
        foreach ([[5, 1], [4, 1], [6, 2], [10, 2], [11, 3], [439, 88], [1, 1], [0, 1]] as [$serving, $needed]) {
            $this->assertSame($needed, SessionService::demandsNeeded($serving, 20), "one fifth of {$serving}");
        }
        $this->assertSame(3, SessionService::demandsNeeded(5, 50));
        $this->assertStringContainsString('ExpireWaitingQuestionsJob::dispatch', (string) file_get_contents(app_path('Jobs/EvaluateClocksJob.php')));
    }

    public function test_a_significant_minority_forces_a_waiting_question_to_the_vote(): void
    {
        // Two of five members must ask (40 percent), so the count is seen before the question is put.
        $this->settingsAre(['waiting_question_minority_pct' => 40]);
        [$floor, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $floor->jurisdiction_id;
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'procedural', 'text' => 'Meet on Mondays.', 'open_vote' => false]);
        $motion = Motion::query()->where('text', 'Meet on Mondays.')->sole();

        // The waiting question shows the day it expires: 30 days from its filing.
        $this->assertTrue($motion->isWaiting());
        $this->assertSame(now()->addDays(30)->toDateString(), $motion->expires_at->toDateString());

        $demand = fn (string $name) => $engine->file('F-LEG-053', $this->userOf($members[$name]), ['motion_id' => (string) $motion->id, 'jurisdiction_id' => $place]);
        $demand('bo');
        $this->assertNull($motion->fresh()->vote_id, 'one of five asked; two are needed');
        $this->assertSame([(string) $members['bo']->id], $motion->fresh()->put_demands);
        try {
            $demand('bo');
            $this->fail('A member asked two times.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('You already asked', $e->getMessage());
        }

        // The second member asks: the question goes to the vote with no act of the Speaker.
        $demand('cy');
        $after = $motion->fresh();
        $this->assertSame(Motion::STATUS_VOTED, $after->status);
        $vote = ChamberVote::query()->findOrFail($after->vote_id);
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->status);
        $this->assertSame((string) $members['cy']->id, (string) $vote->opened_by_member_id);
        $this->assertNotNull($vote->closes_at);
        $this->assertSame('Meet on Mondays.', $after->text);
        $record = json_decode((string) DB::table('audit_log')->where('event', 'motion.put_demanded')->orderByDesc('seq')->value('payload'), true);
        $this->assertTrue($record['forced']);
        $this->assertSame([2, 2], [$record['demands'], $record['needed']]);

        // A question that has its vote takes no more demands.
        $this->expectException(ConstitutionalViolation::class);
        $demand('di');
    }

    public function test_with_the_first_value_one_member_of_five_is_one_fifth_and_forces_the_question(): void
    {
        [$floor, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $place = (string) $floor->jurisdiction_id;
        $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'procedural', 'text' => 'Meet on Mondays.', 'open_vote' => false]);
        $motion = Motion::query()->where('text', 'Meet on Mondays.')->sole();
        $engine->file('F-LEG-053', $this->userOf($members['bo']), ['motion_id' => (string) $motion->id, 'jurisdiction_id' => $place]);
        $this->assertSame(Motion::STATUS_VOTED, $motion->fresh()->status);
    }

    public function test_a_waiting_question_not_put_by_its_day_expires_on_the_record(): void
    {
        [$floor, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $sessions = app(SessionService::class);
        $place = (string) $floor->jurisdiction_id;
        $file = fn (string $text) => $engine->file('F-LEG-007', $this->userOf($members['ann']), ['session_id' => $session, 'jurisdiction_id' => $place,
            'kind' => 'procedural', 'text' => $text, 'open_vote' => false]);
        $file('Meet on Mondays.');
        $file('Meet on Tuesdays.');
        $monday = Motion::query()->where('text', 'Meet on Mondays.')->sole();
        $tuesday = Motion::query()->where('text', 'Meet on Tuesdays.')->sole();
        // A waiting question from before the rule has no day yet.
        DB::table('motions')->where('id', $tuesday->id)->update(['expires_at' => null]);

        // Put by the Speaker inside its time: it does not expire.
        $file('Meet on Fridays.');
        $friday = Motion::query()->where('text', 'Meet on Fridays.')->sole();
        $engine->file('F-SPK-011', $this->userOf($members['eve']), ['motion_id' => (string) $friday->id, 'jurisdiction_id' => $place]);
        $this->assertSame(Motion::STATUS_VOTED, $friday->fresh()->status);

        // Before the day nothing expires; the old question gets its day, counted from its filing.
        $this->assertSame(['expired' => 0, 'dated' => 1], $sessions->expireWaitingQuestions(50));
        $this->assertSame($tuesday->created_at->copy()->addDays(30)->toDateTimeString(), $tuesday->fresh()->expires_at->toDateTimeString());

        // Day 31: the two questions expire. The one that has its vote does not.
        Carbon::setTestNow(now()->addDays(31));
        try {
            $engine->file('F-SPK-011', $this->userOf($members['eve']), ['motion_id' => (string) $monday->id, 'jurisdiction_id' => $place]);
            $this->fail('A question past its day was put to the vote.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('This question expired on', $e->getMessage());
        }
        $this->assertSame(['expired' => 2, 'dated' => 0], $sessions->expireWaitingQuestions(50));
        $this->assertSame(Motion::STATUS_EXPIRED, $monday->fresh()->status);
        $this->assertSame(Motion::STATUS_EXPIRED, $tuesday->fresh()->status);
        $this->assertSame(Motion::STATUS_VOTED, $friday->fresh()->status);
        $this->assertSame('Meet on Mondays.', $monday->fresh()->text, 'the question stays on the record');
        $this->assertSame(2, DB::table('audit_log')->where('event', 'motion.expired')->count());
        $this->assertSame(['expired' => 0, 'dated' => 0], $sessions->expireWaitingQuestions(50), 'the pass may run again');

        // An expired question takes no demand.
        try {
            $engine->file('F-LEG-053', $this->userOf($members['bo']), ['motion_id' => (string) $monday->id, 'jurisdiction_id' => $place]);
            $this->fail('An expired question took a demand.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('not waiting for a vote', $e->getMessage());
        }
    }

    public function test_the_speaker_joins_two_waiting_questions_orders_the_pile_and_puts_the_joined_question(): void
    {
        // Two of five must ask, so a demand made on an original is seen to carry to the joined question.
        $this->settingsAre(['waiting_question_minority_pct' => 40]);
        $start = Carbon::parse('2027-03-01 12:00:00', 'UTC');
        Carbon::setTestNow($start);
        [$floor, $members, $session] = $this->chamber(present: [], speaker: 'eve');
        $engine = app(ConstitutionalEngine::class);
        $sessions = app(SessionService::class);
        $place = (string) $floor->jurisdiction_id;
        $minute = 0;
        $file = function (string $who, string $text, string $kind = 'procedural') use (&$minute, $start, $engine, $members, $session, $place) {
            Carbon::setTestNow($start->copy()->addMinutes(++$minute));
            $engine->file('F-LEG-007', $this->userOf($members[$who]),
                ['session_id' => $session, 'jurisdiction_id' => $place, 'kind' => $kind, 'text' => $text, 'open_vote' => false]);
        };
        $file('ann', 'Meet on Mondays.');
        $file('bo', 'Meet on the first day of the week.');
        $file('cy', 'Adjourn for the summer.', 'adjourn');
        Carbon::setTestNow($start->copy()->addMinutes(10));
        $a = Motion::query()->where('text', 'Meet on Mondays.')->sole();
        $b = Motion::query()->where('text', 'Meet on the first day of the week.')->sole();
        $c = Motion::query()->where('kind', 'adjourn')->sole();
        $engine->file('F-LEG-053', $this->userOf($members['di']), ['motion_id' => (string) $b->id, 'jurisdiction_id' => $place]);
        $speaker = $this->userOf($members['eve']);
        $arrange = fn ($who, array $payload) => $engine->file('F-SPK-013', $who, ['jurisdiction_id' => $place] + $payload);
        $pile = fn () => $sessions->waitingQuestions((string) $floor->legislature_id)->pluck('id')->map(fn ($id) => (string) $id)->all();

        // A member who is not the Speaker cannot join or order. Questions of two kinds are not joined.
        try {
            $arrange($this->userOf($members['ann']), ['join' => [(string) $a->id, (string) $b->id]]);
            $this->fail('A member who is not the Speaker joined questions.');
        } catch (\Throwable) {
            $this->assertTrue($a->fresh()->isWaiting());
        }
        try {
            $arrange($speaker, ['join' => [(string) $a->id, (string) $c->id]]);
            $this->fail('Questions of two kinds were joined.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Only questions of the same kind', $e->getMessage());
        }

        // The Speaker joins the two similar questions into one.
        $arrange($speaker, ['join' => [(string) $b->id, (string) $a->id]]);
        $joined = Motion::query()->where('status', Motion::STATUS_SUBMITTED)->where('kind', 'procedural')->sole();
        $this->assertSame("1. Meet on Mondays.\n\n2. Meet on the first day of the week.", $joined->text, 'each text word for word, in the order of filing');
        $this->assertTrue($joined->isWaiting());
        $this->assertSame([(string) $members['di']->id], $joined->put_demands, 'the demand made on an original counts on the joined question');
        // Each original stays on the record with its mover and its text, and names the joined question.
        foreach ([[$a, 'ann', 'Meet on Mondays.'], [$b, 'bo', 'Meet on the first day of the week.']] as [$original, $mover, $text]) {
            $row = $original->fresh();
            $this->assertSame(Motion::STATUS_CONSOLIDATED, $row->status);
            $this->assertSame((string) $joined->id, (string) $row->consolidated_into_id);
            $this->assertSame((string) $members[$mover]->id, (string) $row->moved_by_member_id);
            $this->assertSame($text, $row->text);
        }
        // An original that was joined is not put to the vote.
        try {
            $engine->file('F-SPK-011', $speaker, ['motion_id' => (string) $a->id, 'jurisdiction_id' => $place]);
            $this->fail('A joined original was put to the vote.');
        } catch (ConstitutionalViolation) {
            $this->assertNull($a->fresh()->vote_id);
        }

        // The Speaker sets the order of the pile. The page reads that order.
        $this->assertSame([(string) $c->id, (string) $joined->id], $pile(), 'with no order set: the day of filing');
        $arrange($speaker, ['order' => [(string) $joined->id, (string) $c->id]]);
        $this->assertSame([(string) $joined->id, (string) $c->id], $pile());
        $this->assertSame([1, 2], [$joined->fresh()->priority, $c->fresh()->priority]);
        $this->assertSame('Adjourn for the summer.', $c->fresh()->text);

        // The Speaker cannot change the text of a question and cannot remove one: the form takes join and order only.
        $this->assertSame(['R-10'], FormRegistry::FORMS['F-SPK-013']['roles']);
        $this->assertSame(['R-09'], FormRegistry::FORMS['F-LEG-053']['roles']);
        $handler = (string) file_get_contents(app_path('Domain/Forms/Handlers/WaitingQuestionsArrangement.php'));
        preg_match_all('/\$payload\[\'([a-z_]+)\'\]/', $handler, $read);
        $this->assertEqualsCanonicalizing(['join', 'order'], array_values(array_unique($read[1])));

        // The Speaker puts the joined question to the vote.
        $engine->file('F-SPK-011', $speaker, ['motion_id' => (string) $joined->id, 'jurisdiction_id' => $place]);
        $vote = ChamberVote::query()->findOrFail($joined->fresh()->vote_id);
        $this->assertSame(ChamberVote::STATUS_OPEN, $vote->status);
        foreach (['ann', 'bo', 'cy', 'di'] as $name) {
            $engine->file('F-LEG-004', $this->userOf($members[$name]), ['vote_id' => (string) $vote->id, 'jurisdiction_id' => $place, 'value' => 'yes']);
        }
        $this->assertSame(Motion::STATUS_ADOPTED, $joined->fresh()->status);
        $this->assertSame(Motion::STATUS_CONSOLIDATED, $a->fresh()->status, 'the originals stay as they are');
    }

    /** @var array<string, int> the settings of the place of the test; a key not named reads its default */
    private array $settings = [];

    /** Call first in a test, before a service is made: the services then read these values. */
    private function settingsAre(array $values): void
    {
        $this->settings = $values;
        $this->mock(SettingsResolver::class, function (MockInterface $m) {
            $m->shouldReceive('resolveInt')->andReturnUsing(fn ($place, $column, $default) => $this->settings[$column] ?? $default);
            $m->shouldReceive('resolve')->andReturnNull();
            $m->shouldReceive('warm')->andReturnNull();
        });
    }
}
