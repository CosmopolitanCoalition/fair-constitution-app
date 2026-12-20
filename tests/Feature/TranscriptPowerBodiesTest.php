<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\Organization;
use App\Models\User;
use App\Services\Rooms\GuestCalls;
use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\TranscriptPower;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\ChamberFixture;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-1076: a committee, a court and a public board give their presiding person the power
 * to stop the transcript by their own recorded decision, and take it back the same way.
 *
 * Runs on the sqlite fixture connection with the tables of the baseline. The engine, the form
 * F-CHR-007, the vote service and TranscriptPower run for real. The check "is this person the
 * presiding person of the room" (GuestCalls::isHost) is stood in: it is not under test here.
 */
class TranscriptPowerBodiesTest extends TestCase
{
    use ChamberFixture;
    use CivicFlowFixture;

    private const TRANSCRIPT_TABLES = ['meeting_caption_choices', 'meeting_transcript_translations', 'meeting_transcript_chunks', 'meeting_transcript_segments',
        'meeting_transcripts', 'transcript_off_powers', 'transcript_service_choices', 'transcript_service_offers', 'transcript_power_questions', 'committee_attendance'];

    private const NO_POWER = 'This body gave no such power.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes', 'chamber_vote_tallies',
            'vote_casts', 'committee_meetings', 'committee_reports', 'chamber_vote_proposals', 'clock_timers', 'cases', 'panels', 'panel_judges']);
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('committee_attendance', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('committee_id');
            $t->uuid('member_id');
            $t->date('present_on');
            $t->timestampTz('created_at')->nullable();
            $t->unique(['committee_id', 'member_id', 'present_on']);
        });
        foreach (['2027_01_17_100000_create_meeting_transcripts_tables', '2027_01_19_110000_transcript_off_power_and_service_choices',
            '2027_01_21_110000_transcript_power_questions'] as $migration) {
            (require base_path("database/migrations/$migration.php"))->up();
        }
        $this->partialMock(GuestCalls::class, fn ($m) => $m->shouldReceive('isHost')->andReturn(true));
    }

    protected function tearDown(): void
    {
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropCivic();
        parent::tearDown();
    }

    /** The facts of a public room, as GuestCalls::room gives them. */
    private function room(string $kind, string $id, string $place): array
    {
        return ['kind' => $kind, 'id' => $id, 'title' => 'Meeting', 'path' => '/rooms/'.$kind.'/'.$id, 'private' => false, 'open' => true,
            'encrypted' => false, 'matrix_room_id' => null, 'jurisdiction_id' => $place, 'formal' => true];
    }

    private function file(User $actor, array $payload): array
    {
        return app(ConstitutionalEngine::class)->file('F-CHR-007', $actor->fresh(), $payload)->recorded;
    }

    /** The presiding person cannot stop the transcript: the body gave no power. */
    private function assertStopRefused(User $presider, array $room): void
    {
        try {
            app(MeetingTranscripts::class)->turnOff($presider, $room, 'A private matter is next.');
            $this->fail('The transcript was stopped with no power of the body.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(self::NO_POWER, $e->getMessage());
        }
    }

    /** The presiding person stops the transcript with a written reason, and the reason is kept. */
    private function assertStops(User $presider, array $room, string $question): void
    {
        $power = DB::table('transcript_off_powers')->orderByDesc('seq')->first();
        $this->assertSame(['transcript_power_questions', $question, true], [$power->source_type, $power->source_id, (bool) $power->given], 'the power names the act that decided it');
        app(MeetingTranscripts::class)->turnOff($presider, $room, 'A private matter is next.');
        $stopped = DB::table('meeting_transcripts')->where('room_kind', $room['kind'])->where('room_id', $room['id'])->sole();
        $this->assertSame(['closed', 'A private matter is next.'], [$stopped->status, $stopped->off_reason]);
    }

    public function test_a_committee_gives_the_power_by_its_vote_and_takes_it_back_by_its_vote(): void
    {
        [$floor, $members] = $this->chamber(present: []);
        [$committee] = $this->committee($floor, $members, ['ann', 'bo', 'cy']);
        $engine = app(ConstitutionalEngine::class);
        $ann = $this->userOf($members['ann']);
        $engine->file('F-CHR-005', $ann, ['committee_id' => $committee]);
        $meeting = (string) DB::table('committee_meetings')->where('committee_id', $committee)->value('id');
        $this->assertNotSame('', $meeting);
        $room = $this->room('committee', $meeting, (string) $floor->jurisdiction_id);
        $this->assertStopRefused($ann, $room);

        // A member of the chamber with no seat on the committee opens no vote of the committee.
        try {
            $this->file($this->userOf($members['di']), ['action' => 'open', 'body_kind' => 'committee', 'body_id' => $committee, 'give' => true]);
            $this->fail('A person with no seat opened a vote of the committee.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Only a seated member of this committee', $e->getMessage());
        }

        // The committee decides: a seated member opens the vote and the members cast (F-LEG-005).
        $opened = $this->file($this->userOf($members['bo']), ['action' => 'open', 'body_kind' => 'committee', 'body_id' => $committee, 'give' => true]);
        $engine->file('F-LEG-005', $ann, ['vote_id' => $opened['vote_id'], 'value' => 'yes']);
        $this->assertFalse(app(TranscriptPower::class)->given($room), 'one yes of three gives nothing');
        $engine->file('F-LEG-005', $this->userOf($members['bo']), ['vote_id' => $opened['vote_id'], 'value' => 'yes']);
        $engine->file('F-LEG-005', $this->userOf($members['cy']), ['vote_id' => $opened['vote_id'], 'value' => 'no']);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, ChamberVote::query()->findOrFail($opened['vote_id'])->outcome);
        $this->assertTrue(app(TranscriptPower::class)->given($room));
        $this->assertStops($ann, $room, $opened['question_id']);

        // The committee takes the power back the same way. A vote that fails changes nothing.
        $failed = $this->file($ann, ['action' => 'open', 'body_kind' => 'committee', 'body_id' => $committee, 'give' => false]);
        foreach (['ann', 'bo', 'cy'] as $name) {
            $engine->file('F-LEG-005', $this->userOf($members[$name]), ['vote_id' => $failed['vote_id'], 'value' => $name === 'ann' ? 'yes' : 'no']);
        }
        $this->assertTrue(app(TranscriptPower::class)->given($room), 'a failed vote takes nothing back');
        $back = $this->file($ann, ['action' => 'open', 'body_kind' => 'committee', 'body_id' => $committee, 'give' => false]);
        foreach (['ann', 'bo', 'cy'] as $name) {
            $engine->file('F-LEG-005', $this->userOf($members[$name]), ['vote_id' => $back['vote_id'], 'value' => 'yes']);
        }
        $this->assertFalse(app(TranscriptPower::class)->given($room));
        $this->assertStopRefused($ann, $room);
    }

    public function test_a_court_gives_the_power_by_an_order_of_its_presiding_judge_and_takes_it_back(): void
    {
        $place = (string) Str::uuid();
        $court = (string) Str::uuid();
        $case = (string) Str::uuid();
        $panel = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => 'Riverton Court', 'type' => 'appointed', 'status' => 'appointed']);
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-2027-001', 'judiciary_id' => $court, 'jurisdiction_id' => $place,
            'kind' => 'civil', 'title' => 'Hale v. Orchard', 'filed_via_form' => 'F-IND-017', 'status' => 'paneled', 'panel_id' => $panel]);
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => 3, 'severity_basis' => 'minor', 'status' => 'seated']);
        $judges = [];
        foreach (['ann', 'bo'] as $i => $name) {
            $judges[$name] = $this->person(ucfirst($name));
            $seat = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seat, 'judiciary_id' => $court, 'user_id' => $judges[$name]->id, 'seat_number' => $i + 1, 'status' => 'seated']);
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $seat,
                'user_id' => $judges[$name]->id, 'is_presiding' => $name === 'ann', 'status' => 'seated', 'screening_result' => 'cleared']);
        }
        $room = $this->room('court', $case, $place);
        $this->assertStopRefused($judges['ann'], $room);

        // A judge of the panel who does not preside files no such order.
        try {
            $this->file($judges['bo'], ['action' => 'order', 'case_id' => $case, 'give' => true]);
            $this->fail('A judge who does not preside filed the order.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Only the presiding judge', $e->getMessage());
        }

        $order = $this->file($judges['ann'], ['action' => 'order', 'case_id' => $case, 'give' => true]);
        $this->assertSame($court, $order['body_id']);
        $this->assertTrue(app(TranscriptPower::class)->given($room));
        $this->assertStops($judges['ann'], $room, $order['question_id']);
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-CHR-007')->where('rejected', false)->count(), 'the order is in the audit chain');

        $this->file($judges['ann'], ['action' => 'order', 'case_id' => $case, 'give' => false]);
        $this->assertFalse(app(TranscriptPower::class)->given($room));
        $this->assertStopRefused($judges['ann'], $room);
    }

    public function test_a_public_board_gives_the_power_by_its_vote_and_takes_it_back_by_its_vote(): void
    {
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton', 'adm_level' => 4]);
        $org = Organization::create(['name' => 'Riverton Water', 'slug' => 'riverton-water', 'jurisdiction_id' => $place, 'type' => 'common_good_corp',
            'status' => 'active', 'is_cgc' => true]);
        $board = Board::create(['boardable_type' => 'organizations', 'boardable_id' => $org->id, 'status' => 'active', 'owner_seats' => 3, 'worker_seats' => 0]);
        $seats = [];
        foreach (['ann', 'bo', 'cy'] as $i => $name) {
            $seats[$name] = $this->person(ucfirst($name));
            BoardSeat::create(['board_id' => $board->id, 'seat_class' => 'owner_elected', 'seat_no' => $i + 1, 'holder_user_id' => $seats[$name]->id, 'status' => 'seated']);
        }
        $room = $this->room('board', (string) $board->id, $place);
        $this->assertStopRefused($seats['ann'], $room);

        // A person with no seat on the board opens no vote of the board.
        try {
            $this->file($this->person('Zed'), ['action' => 'open', 'body_kind' => 'board', 'body_id' => (string) $board->id, 'give' => true]);
            $this->fail('A person with no seat opened a vote of the board.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Only a seated member of this board', $e->getMessage());
        }

        $opened = $this->file($seats['ann'], ['action' => 'open', 'body_kind' => 'board', 'body_id' => (string) $board->id, 'give' => true]);
        $this->file($seats['ann'], ['action' => 'cast', 'question_id' => $opened['question_id'], 'value' => 'yes']);
        $this->assertFalse(app(TranscriptPower::class)->given($room), 'one yes of three gives nothing');
        $this->file($seats['bo'], ['action' => 'cast', 'question_id' => $opened['question_id'], 'value' => 'yes']);
        $last = $this->file($seats['cy'], ['action' => 'cast', 'question_id' => $opened['question_id'], 'value' => 'no']);
        $this->assertSame(['closed', 'adopted'], [$last['vote_status'], $last['vote_outcome']]);
        $this->assertTrue(app(TranscriptPower::class)->given($room));
        $this->assertStops($seats['ann'], $room, $opened['question_id']);

        $back = $this->file($seats['bo'], ['action' => 'open', 'body_kind' => 'board', 'body_id' => (string) $board->id, 'give' => false]);
        foreach (['ann', 'bo', 'cy'] as $name) {
            $this->file($seats[$name], ['action' => 'cast', 'question_id' => $back['question_id'], 'value' => 'yes']);
        }
        $this->assertFalse(app(TranscriptPower::class)->given($room));
        $this->assertStopRefused($seats['ann'], $room);
    }
}
