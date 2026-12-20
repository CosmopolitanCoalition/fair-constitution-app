<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Controllers\Rooms\RoomDirectoryController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\ClockTimer;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ClockService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Legislature\MinutesDraftBuilder;
use App\Services\Legislature\RecordCompleteness;
use App\Services\Rooms\InstitutionRooms;
use App\Services\SettingsResolver;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Lane minutes-rooms (W-0692, W-0696), on the sqlite fixture connection.
 *
 * Minutes: a closed session with a motion, a vote and a roll call gives a draft with the
 * recorded counts; the published minutes keep the Speaker's addendum and read the counts from
 * the record, never from an edited draft; the record check lists an act with no record.
 *
 * Rooms: the Speaker adds, renames, reorders and retires standing rooms through F-SPK-010; a
 * member without the office cannot; /rooms shows them in the new order after the formula room.
 *
 * Doubles, for the same reasons as AssistantFormToolsTest: the audit log insert is PostgreSQL
 * SQL, so the double writes each entry into a plain audit_log table; the role lookup reads
 * about thirty tables, so the double returns fixed roles per person. The clock and settings
 * services and the achievement award are doubles too. The engine, the handlers, the validator,
 * the public record service and the session service are the real ones.
 */
class SessionMinutesAndRoomsTest extends TestCase
{
    private string $place;

    private string $legislature;

    private string $session;

    private string $court;

    /** @var array<string, list<string>> roles per user id */
    private array $roleMap = [];

    /** @var array<string, string> user id per short name */
    private array $people = [];

    /** @var array<string, string> member id per short name */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
        $this->createTables();
        (require base_path('database/migrations/2027_01_04_160000_create_session_minutes_drafts_and_institution_rooms.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->seedChamber();

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(function (string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null) {
            return (new AuditEntry)->forceFill(['seq' => $this->chain($module, $event, $payload, $ref, $jurisdictionId, $rejected)]);
        });
        $this->app->instance(AuditService::class, $audit);
        $roles = new MapRoles($this->roleMap);
        $this->app->instance(ResolvesRoles::class, $roles);
        $this->app->instance(ConstitutionalEngine::class, new ConstitutionalEngine($audit, new ConstitutionalValidator, $roles, new TrainingGateService));

        $settings = $this->createMock(SettingsResolver::class);
        $settings->method('resolveInt')->willReturn(90);
        $this->app->instance(SettingsResolver::class, $settings);
        $clocks = $this->createMock(ClockService::class);
        $clocks->method('arm')->willReturn(new ClockTimer);
        $this->app->instance(ClockService::class, $clocks);
        $achievements = $this->createMock(AchievementService::class);
        $this->app->instance(AchievementService::class, $achievements);
    }

    // -------------------------------------------------------------------------
    // W-0692 minutes
    // -------------------------------------------------------------------------

    public function test_a_closed_session_gives_a_draft_with_the_recorded_counts_in_order(): void
    {
        $draft = app(MinutesDraftBuilder::class)->build($this->session);

        $this->assertSame(4, $draft['attendance']['present']);
        $this->assertSame(1, $draft['attendance']['absent']);
        $this->assertSame(['motion', 'vote', 'vote', 'act'], array_column($draft['events'], 'type'));
        $this->assertSame('Ann', $draft['events'][0]['mover']);
        $motionVote = $draft['events'][1];
        $this->assertSame('adopted', $motionVote['outcome']);
        $this->assertSame([3, 1, 0], [$motionVote['lanes'][0]['yes'], $motionVote['lanes'][0]['no'], $motionVote['lanes'][0]['abstain']]);
        $this->assertSame(['yes', 'yes', 'yes', 'no'], array_column($motionVote['roll_call'], 'value'));
        $this->assertSame('Clean Water Act', $draft['events'][3]['title']);
        $this->assertStringContainsString('yes 3, no 1, abstain 0', $draft['text']);
        $this->assertStringContainsString('Absent (1): Eve.', $draft['text']);

        // The adjourn form reads the same draft, and the job keeps it.
        $json = $this->getJson("/sessions/{$this->session}/minutes-draft")->assertOk()->json('draft');
        $this->assertStringContainsString('Act adopted: Clean Water Act', $json['text']);
        $this->assertSame(1, DB::table('session_minutes_drafts')->where('session_id', $this->session)->count());
    }

    public function test_the_minutes_count_the_guests_admitted_while_the_session_sat(): void
    {
        $builder = app(MinutesDraftBuilder::class);
        // No guest call table and no guest: no line.
        $this->assertStringNotContainsString('Guests present', $builder->build($this->session)['text']);

        (require base_path('database/migrations/2027_01_09_110000_create_guest_call_seats.php'))->up();
        $opened = Carbon::parse(DB::table('legislature_sessions')->where('id', $this->session)->value('opened_at'));
        $seat = function (string $name, ?Carbon $admitted, ?Carbon $ended, string $room) {
            DB::table('guest_call_seats')->insert(['id' => (string) Str::uuid(), 'room_kind' => 'legislature', 'room_entity_id' => $room,
                'display_name' => $name, 'status' => $ended === null ? 'admitted' : 'left', 'identity' => 'guest-'.Str::random(12),
                'browser_hash' => str_repeat('a', 64), 'admitted_at' => $admitted, 'ended_at' => $ended, 'created_at' => now(), 'updated_at' => now()]);
        };
        $seat('Ana', $opened->copy()->addMinutes(5), null, $this->legislature);
        $seat('Ben', $opened->copy()->subMinutes(30), $opened->copy()->addMinutes(10), $this->legislature);
        // Not counted: left before the session opened, never admitted, or the call of another room.
        $seat('Cal', $opened->copy()->subHours(3), $opened->copy()->subHours(2), $this->legislature);
        $seat('Dee', null, null, $this->legislature);
        $seat('Eli', $opened->copy()->addMinutes(5), null, (string) Str::uuid());

        $draft = $builder->build($this->session);
        $this->assertSame(2, $draft['session']['guests_present']);
        $this->assertStringContainsString("Guests present: 2.", $draft['text']);
        // A guest holds no act: the names are never in the minutes.
        $this->assertStringNotContainsString('Ana', $draft['text']);
    }

    public function test_the_addendum_is_kept_and_an_edited_draft_does_not_change_a_published_count(): void
    {
        $this->actingAs($this->user('ann'))->post("/sessions/{$this->session}/adjourn", [
            'from_record' => true,
            'addendum' => 'The chamber thanks the staff.',
            // An edited draft. The handler never reads it when the minutes come from the record.
            'minutes_body' => 'Vote on motion. yes 99, no 0, abstain 0.',
        ])->assertSessionHasNoErrors();

        $record = DB::table('public_records')->where('kind', 'minutes')->first();
        $this->assertNotNull($record);
        $this->assertStringContainsString('yes 3, no 1, abstain 0', $record->body);
        $this->assertStringNotContainsString('yes 99', $record->body);
        $this->assertStringEndsWith(MinutesDraftBuilder::ADDENDUM_HEADING."\nThe chamber thanks the staff.", $record->body);
        $this->assertSame('adjourned', DB::table('legislature_sessions')->where('id', $this->session)->value('status'));
        $this->assertSame((string) $record->id, DB::table('session_minutes_drafts')->where('session_id', $this->session)->value('published_record_id'));
    }

    public function test_a_member_who_is_not_the_speaker_cannot_publish_the_minutes(): void
    {
        $this->actingAs($this->user('bo'))->postJson("/sessions/{$this->session}/adjourn", ['from_record' => true, 'addendum' => 'x'])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('public_records')->where('kind', 'minutes')->count());
    }

    public function test_the_record_check_lists_an_act_with_no_published_record(): void
    {
        $lost = (string) Str::uuid();
        $kept = (string) Str::uuid();
        $before = now()->subHours(3);
        $during = now()->subMinutes(30);
        // Outside the session: never read.
        $this->chain('legislature', 'statement.published', ['legislature_id' => $this->legislature], 'F-LEG-006', $this->place, false, $before);
        // A statement with its record, a statement whose record was removed, and a motion the minutes carry.
        $this->chain('records', 'published', ['record_id' => $kept], 'F-LEG-006', $this->place, false, $during);
        $this->publicRecord($kept, 'statement');
        $this->chain('legislature', 'statement.published', ['legislature_id' => $this->legislature], 'F-LEG-006', $this->place, false, $during);
        $this->chain('records', 'published', ['record_id' => $lost], 'F-LEG-006', $this->place, false, $during);
        $lostSeq = $this->chain('legislature', 'statement.published', ['legislature_id' => $this->legislature], 'F-LEG-006', $this->place, false, $during);
        $this->chain('legislature', 'motion.submitted', ['session_id' => $this->session], 'F-LEG-007', $this->place, false, $during);
        // Another place's act in the same minutes: filtered out.
        $this->chain('legislature', 'statement.published', [], 'F-LEG-006', (string) Str::uuid(), false, $during);

        $this->actingAs($this->user('ann'))->post("/sessions/{$this->session}/adjourn", ['from_record' => true])->assertSessionHasNoErrors();

        $check = $this->getJson("/sessions/{$this->session}/record-check")->assertOk()->json('check');
        $this->assertSame(4, $check['acts']);
        $this->assertSame([$lostSeq], array_column($check['missing'], 'seq'));
        $this->assertSame('F-LEG-006', $check['missing'][0]['form']);
        $this->assertFalse($check['complete']);

        // Remove the minutes record: the minutes filing and the motion it carried are flagged too.
        $minutes = DB::table('legislature_sessions')->where('id', $this->session)->value('minutes_record_id');
        DB::table('public_records')->where('id', $minutes)->delete();
        $again = app(RecordCompleteness::class)->forSession($this->session);
        $this->assertEqualsCanonicalizing(['F-LEG-006', 'F-LEG-007', 'F-SPK-009'], array_column($again['missing'], 'form'));

        $this->artisan('legislature:check-records', ['--legislature' => $this->legislature])
            ->expectsOutputToContain('no record: F-LEG-006')
            ->assertFailed();
    }

    public function test_the_session_record_page_of_the_legislature_lists_every_act_and_flags_a_removed_record(): void
    {
        $this->withoutVite();
        $during = now()->subMinutes(30);
        $statement = (string) Str::uuid();
        // A statement with its own record, and a motion the minutes carry.
        $this->chain('records', 'published', ['record_id' => $statement], 'F-LEG-006', $this->place, false, $during);
        $this->publicRecord($statement, 'statement');
        $statementSeq = $this->chain('legislature', 'statement.published', ['legislature_id' => $this->legislature], 'F-LEG-006', $this->place, false, $during);
        $this->chain('legislature', 'motion.submitted', ['session_id' => $this->session], 'F-LEG-007', $this->place, false, $during);

        // The Speaker seals the minutes from the record with an added line.
        $this->actingAs($this->user('ann'))->post("/sessions/{$this->session}/adjourn", ['from_record' => true, 'addendum' => 'Next sitting in May.'])
            ->assertSessionHasNoErrors();

        $url = "/legislatures/{$this->legislature}/session?session={$this->session}";
        $check = $this->get($url, ['X-Inertia' => 'true'])->assertOk()->json('props.recordCheck');
        $events = collect($check['events'])->keyBy('form');
        $this->assertSame(['F-LEG-006', 'F-LEG-007', 'F-SPK-009'], $events->keys()->sort()->values()->all(), 'Every governance act of the session is listed.');
        $this->assertSame([true, 'record'], [$events['F-LEG-006']['published'], $events['F-LEG-006']['via']]);
        $this->assertSame([true, 'minutes'], [$events['F-LEG-007']['published'], $events['F-LEG-007']['via']]);
        $this->assertTrue($events['F-SPK-009']['published']);
        $this->assertSame([], $check['missing'], 'No act is without a public record.');
        $this->assertTrue($check['complete']);

        // Remove one record: the page flags that act.
        DB::table('public_records')->where('id', $statement)->delete();
        $again = $this->get($url, ['X-Inertia' => 'true'])->assertOk()->json('props.recordCheck');
        $this->assertFalse($again['complete']);
        $this->assertSame([$statementSeq], array_column($again['missing'], 'seq'));
        $flagged = collect($again['events'])->firstWhere('seq', $statementSeq);
        $this->assertSame([false, null], [$flagged['published'], $flagged['via']]);
    }

    // -------------------------------------------------------------------------
    // W-0696 standing rooms
    // -------------------------------------------------------------------------

    public function test_the_speaker_adds_renames_and_reorders_rooms_and_rooms_shows_the_new_order(): void
    {
        $url = "/rooms/institution/legislature/{$this->legislature}";
        $ann = $this->user('ann');
        $this->actingAs($ann)->postJson($url, ['action' => 'add', 'name' => 'Committee Room A', 'category' => 'committees'])->assertOk();
        $rooms = $this->actingAs($ann)->postJson($url, ['action' => 'add', 'name' => 'Press Room', 'category' => 'chambers'])->assertOk()->json('rooms');
        $this->assertSame(['Testland chamber', 'Committee Room A', 'Press Room'], array_column($rooms, 'name'));
        $this->assertTrue($rooms[0]['formula']);

        [$a, $b] = [$rooms[1]['id'], $rooms[2]['id']];
        $this->actingAs($ann)->postJson($url, ['action' => 'reorder', 'order' => [$b, $a]])->assertOk();
        $rooms = $this->actingAs($ann)->postJson($url, ['action' => 'rename', 'room_id' => $a, 'name' => 'Committee Room 1'])->assertOk()->json('rooms');
        $this->assertSame(['Testland chamber', 'Press Room', 'Committee Room 1'], array_column($rooms, 'name'));

        // The formula room is listed once and never stored.
        $this->assertSame(2, DB::table('institution_rooms')->where('institution_id', $this->legislature)->count());

        // /rooms lists the rooms under the institution, in the new order.
        $request = Request::create('/rooms?jurisdiction=testland&section=chambers');
        $request->setUserResolver(fn () => null);
        $response = (new RoomDirectoryController)->index($request);
        $props = (new ReflectionProperty($response, 'props'))->getValue($response);
        $legislature = collect($props['standingRooms'])->firstWhere('type', 'legislature');
        $this->assertSame(['Testland chamber', 'Press Room', 'Committee Room 1'], array_column($legislature['rooms'], 'name'));

        // A room in use cannot be retired. An empty room can.
        DB::table('institution_rooms')->where('id', $b)->update(['in_use_by' => 'hearing']);
        $this->actingAs($ann)->postJson($url, ['action' => 'retire', 'room_id' => $b])->assertStatus(422);
        DB::table('institution_rooms')->where('id', $b)->update(['in_use_by' => null]);
        $rooms = $this->actingAs($ann)->postJson($url, ['action' => 'retire', 'room_id' => $b])->assertOk()->json('rooms');
        $this->assertSame(['Testland chamber', 'Committee Room 1'], array_column($rooms, 'name'));

        // Every accepted change is one F-SPK-010 filing in the audit log: two adds, a reorder, a rename, a retire.
        $this->assertSame(5, DB::table('audit_log')->where('ref', 'F-SPK-010')->where('rejected', false)->count());
    }

    public function test_a_member_without_the_office_cannot_arrange_rooms_and_reading_stays_open(): void
    {
        $url = "/rooms/institution/legislature/{$this->legislature}";
        // A plain member: the role gate refuses.
        $this->actingAs($this->user('bo'))->postJson($url, ['action' => 'add', 'name' => 'Side Room', 'category' => 'committees'])->assertStatus(422);
        // A judge of the court holds an office, but not this legislature's: the handler refuses.
        $this->actingAs($this->user('jo'))->postJson($url, ['action' => 'add', 'name' => 'Side Room', 'category' => 'committees'])->assertStatus(422);
        $this->assertSame(0, DB::table('institution_rooms')->count());

        // The judge arranges the court's own rooms. Making a room creates no court.
        $this->actingAs($this->user('jo'))->postJson("/rooms/institution/judiciary/{$this->court}", ['action' => 'add', 'name' => 'Courtroom 2', 'category' => 'courts'])->assertOk();
        $this->assertSame(1, DB::table('judiciaries')->count());

        // Anyone reads the page.
        app('auth')->forgetGuards();
        $this->withoutVite();
        $this->get("/rooms/institution/judiciary/{$this->court}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Rooms/StandingRooms')->where('canArrange', false)->where('rooms.0.name', 'Courtroom 2'));
    }

    /**
     * W-0696, the court path of the done-when. A seated judge opens the court's rooms page, adds a
     * second courtroom with a name and a category, adds a third and reorders them. /rooms lists
     * the new rooms under that court. A member of the legislature holds no office of the court
     * and cannot add a room there.
     */
    public function test_a_judge_opens_the_court_page_adds_a_second_courtroom_and_reorders(): void
    {
        $url = "/rooms/institution/judiciary/{$this->court}";
        $jo = $this->user('jo');
        $this->withoutVite();

        // The officer opens the institution page: the controls are on, and the category list is there.
        $this->actingAs($jo)->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('Rooms/StandingRooms')
            ->where('canArrange', true)->where('institution.title', 'Testland Court')->where('categories', InstitutionRooms::categories()));
        $this->assertContains('courts', InstitutionRooms::categories());

        $this->actingAs($jo)->postJson($url, ['action' => 'add', 'name' => 'Courtroom 1', 'category' => 'courts'])->assertOk();
        $rooms = $this->actingAs($jo)->postJson($url, ['action' => 'add', 'name' => 'Courtroom 2', 'category' => 'courts'])->assertOk()->json('rooms');
        $this->assertSame(['Courtroom 1', 'Courtroom 2'], array_column($rooms, 'name'));
        $this->assertSame(['courts', 'courts'], array_column($rooms, 'category'));
        // A category outside the list is refused before anything is filed.
        $this->actingAs($jo)->postJson($url, ['action' => 'add', 'name' => 'Vault', 'category' => 'boards'])->assertStatus(422);

        $rooms = $this->actingAs($jo)->postJson($url, ['action' => 'reorder', 'order' => [$rooms[1]['id'], $rooms[0]['id']]])->assertOk()->json('rooms');
        $this->assertSame(['Courtroom 2', 'Courtroom 1'], array_column($rooms, 'name'));

        // /rooms lists the new rooms under that court, in the new order.
        $request = Request::create('/rooms?jurisdiction=testland&section=chambers');
        $request->setUserResolver(fn () => null);
        $response = (new RoomDirectoryController)->index($request);
        $props = (new ReflectionProperty($response, 'props'))->getValue($response);
        $court = collect($props['standingRooms'])->firstWhere('type', 'judiciary');
        $this->assertSame($this->court, $court['id']);
        $this->assertSame('Testland Court', $court['title']);
        $this->assertSame(['Courtroom 2', 'Courtroom 1'], array_column($court['rooms'], 'name'));

        // A person without that role: the Speaker of the legislature is no judge of this court.
        $this->actingAs($this->user('ann'))->postJson($url, ['action' => 'add', 'name' => 'Courtroom 3', 'category' => 'courts'])->assertStatus(422);
        // A plain resident with no office at all.
        $this->actingAs($this->user('bo'))->postJson($url, ['action' => 'add', 'name' => 'Courtroom 3', 'category' => 'courts'])->assertStatus(422);
        $this->assertSame(2, DB::table('institution_rooms')->where('institution_id', $this->court)->count());
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-SPK-010')->where('rejected', true)->exists(), 'The refusal is recorded.');
        // The same person sees the page with no controls.
        $this->actingAs($this->user('bo'))->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('canArrange', false));
    }

    // -------------------------------------------------------------------------
    // Fixture
    // -------------------------------------------------------------------------

    /** Append one entry to the plain audit_log table. Returns its seq. */
    private function chain(string $module, string $event, array $payload, ?string $ref, ?string $jurisdictionId, bool $rejected = false, $at = null): int
    {
        return (int) DB::table('audit_log')->insertGetId([
            'id' => (string) Str::uuid(), 'occurred_at' => $at ?? now(), 'module' => $module, 'event' => $event, 'ref' => $ref,
            'jurisdiction_id' => $jurisdictionId, 'payload' => json_encode($payload), 'rejected' => $rejected,
        ], 'seq');
    }

    private function publicRecord(string $id, string $kind): void
    {
        DB::table('public_records')->insert(['id' => $id, 'kind' => $kind, 'title' => 'Statement', 'body' => 'Words',
            'legislature_id' => $this->legislature, 'jurisdiction_id' => $this->place, 'published_at' => now(), 'created_at' => now()]);
    }

    private function user(string $short): User
    {
        return User::query()->findOrFail($this->people[$short]);
    }

    private function seedChamber(): void
    {
        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        $this->session = (string) Str::uuid();
        $this->court = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Testland', 'slug' => 'testland', 'adm_level' => 1]);
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('judiciaries')->insert(['id' => $this->court, 'jurisdiction_id' => $this->place, 'court_name' => 'Testland Court', 'status' => 'appointed']);

        foreach (['ann' => 1, 'bo' => 2, 'cy' => 3, 'di' => 4, 'eve' => 5, 'jo' => null] as $short => $seat) {
            $uid = (string) Str::uuid();
            $this->people[$short] = $uid;
            DB::table('users')->insert(['id' => $uid, 'name' => ucfirst($short), 'display_name' => ucfirst($short), 'email' => $short.'@example.test',
                'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
            if ($seat !== null) {
                $mid = (string) Str::uuid();
                $this->members[$short] = $mid;
                DB::table('legislature_members')->insert(['id' => $mid, 'legislature_id' => $this->legislature, 'user_id' => $uid,
                    'status' => 'seated', 'seat_type' => 'a', 'seat_no' => $seat, 'created_at' => now(), 'updated_at' => now()]);
                $this->roleMap[$uid] = ['R-01', 'R-09'];
            }
        }
        $this->roleMap[$this->people['ann']][] = 'R-10';
        $this->roleMap[$this->people['jo']] = ['R-01', 'R-19'];
        DB::table('legislatures')->where('id', $this->legislature)->update(['speaker_id' => $this->members['ann']]);
        DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => $this->court, 'user_id' => $this->people['jo'], 'seat_number' => 1, 'status' => 'seated']);

        $opened = now()->subHour();
        DB::table('legislature_sessions')->insert(['id' => $this->session, 'legislature_id' => $this->legislature, 'session_no' => 1,
            'scheduled_for' => $opened, 'opened_at' => $opened, 'serving_at_open' => 5, 'quorum_required' => 3, 'quorum_met' => true,
            'status' => 'open', 'created_at' => $opened, 'updated_at' => $opened]);
        foreach (['ann' => 'present', 'bo' => 'present', 'cy' => 'present', 'di' => 'present', 'eve' => 'absent'] as $short => $status) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $this->session, 'member_id' => $this->members[$short], 'status' => $status]);
        }

        $motion = (string) Str::uuid();
        $vote = (string) Str::uuid();
        $billVote = (string) Str::uuid();
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'title' => 'Clean Water Act']);
        DB::table('motions')->insert(['id' => $motion, 'session_id' => $this->session, 'moved_by_member_id' => $this->members['ann'],
            'text' => 'Adopt the rules of order.', 'kind' => 'procedural', 'status' => 'adopted', 'vote_id' => $vote,
            'created_at' => $opened->copy()->addMinutes(5), 'updated_at' => $opened->copy()->addMinutes(5)]);
        foreach ([[$vote, 'motion', $motion, 'procedural_motion', 10, [3, 1]], [$billVote, 'bill', $bill, 'bill_floor', 20, [4, 0]]] as [$id, $type, $subject, $voteType, $minute, [$yes, $no]]) {
            DB::table('chamber_votes')->insert(['id' => $id, 'body_type' => 'legislature', 'body_id' => $this->legislature, 'legislature_id' => $this->legislature,
                'jurisdiction_id' => $this->place, 'votable_type' => $type, 'votable_id' => $subject, 'vote_type' => $voteType, 'vote_method' => 'yes_no',
                'threshold_basis' => 'majority', 'serving_snapshot' => 5, 'held_in_session_id' => $this->session,
                'opened_at' => $opened->copy()->addMinutes($minute - 1), 'decided_at' => $opened->copy()->addMinutes($minute), 'outcome' => 'adopted', 'status' => 'closed']);
            DB::table('chamber_vote_tallies')->insert(['id' => (string) Str::uuid(), 'vote_id' => $id, 'lane' => 'all', 'serving' => 5, 'quorum_required' => 3,
                'required_yes' => 3, 'present' => 4, 'yes' => $yes, 'no' => $no, 'abstain' => 0, 'passed' => true]);
        }
        $i = 0;
        foreach (['ann' => 'yes', 'bo' => 'yes', 'cy' => 'yes', 'di' => 'no'] as $short => $value) {
            DB::table('vote_casts')->insert(['id' => (string) Str::uuid(), 'vote_id' => $vote, 'member_id' => $this->members[$short], 'lane' => 'all',
                'value' => $value, 'cast_via_form' => 'F-LEG-004', 'cast_at' => $opened->copy()->addMinutes(6)->addSeconds($i++)]);
        }
    }

    private function createTables(): void
    {
        foreach (['users', 'instance_settings', 'jurisdictions', 'legislatures', 'legislature_members', 'legislature_sessions', 'session_attendance',
            'motions', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts', 'bills', 'public_records', 'audit_log', 'clock_timers',
            'judiciaries', 'judicial_seats', 'session_minutes_drafts', 'institution_rooms', 'guest_call_seats', 'guest_call_rooms'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('instance_class')->default('production');
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->string('slug');
            $t->integer('adm_level')->default(0);
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('legislatures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('speaker_id')->nullable();
            $t->string('status')->default('active');
            $t->integer('type_b_seats')->default(0);
            $t->date('last_met_on')->nullable();
            $t->date('next_meeting_due_by')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status');
            $t->string('seat_type')->default('a');
            $t->integer('seat_no')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->integer('session_no');
            $t->uuid('called_by_member_id')->nullable();
            foreach (['scheduled_for', 'opened_at', 'adjourned_at'] as $c) {
                $t->timestampTz($c)->nullable();
            }
            $t->integer('serving_at_open')->nullable();
            $t->integer('quorum_required')->nullable();
            $t->json('serving_by_kind')->nullable();
            $t->json('quorum_required_by_kind')->nullable();
            $t->boolean('quorum_met')->nullable();
            $t->json('agenda')->nullable();
            $t->uuid('minutes_record_id')->nullable();
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('session_attendance', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('session_id');
            $t->uuid('member_id');
            $t->string('status');
            $t->string('recorded_via_form')->nullable();
            $t->timestampTz('recorded_at')->nullable();
        });
        Schema::create('motions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('session_id');
            $t->uuid('bill_id')->nullable();
            $t->uuid('moved_by_member_id');
            $t->text('text');
            $t->string('kind');
            $t->string('status');
            $t->uuid('vote_id')->nullable();
            $t->text('amendment_text')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('chamber_votes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('body_type');
            $t->uuid('body_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('votable_type')->nullable();
            $t->uuid('votable_id')->nullable();
            $t->string('vote_type');
            $t->string('vote_method');
            $t->string('threshold_basis');
            $t->integer('serving_snapshot');
            $t->uuid('held_in_session_id')->nullable();
            $t->timestampTz('opened_at')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->string('outcome')->nullable();
            $t->boolean('speaker_tiebreak')->default(false);
            $t->string('status')->default('open');
        });
        Schema::create('chamber_vote_tallies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->string('lane');
            $t->integer('serving');
            $t->integer('quorum_required');
            $t->integer('required_yes');
            $t->integer('present')->nullable();
            $t->integer('yes')->default(0);
            $t->integer('no')->default(0);
            $t->integer('abstain')->default(0);
            $t->boolean('passed')->nullable();
        });
        Schema::create('vote_casts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->uuid('member_id')->nullable();
            $t->string('lane');
            $t->string('value')->nullable();
            $t->boolean('is_tiebreak')->default(false);
            $t->string('cast_via_form');
            $t->timestampTz('cast_at')->nullable();
        });
        Schema::create('bills', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title');
        });
        Schema::create('public_records', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->uuid('id')->unique();
            $t->string('kind');
            $t->string('title');
            $t->text('body')->nullable();
            foreach (['actor_user_id', 'jurisdiction_id', 'legislature_id', 'subject_id', 'supersedes_record_id', 'source_server_id'] as $c) {
                $t->uuid($c)->nullable();
            }
            foreach (['actor_display', 'via_form', 'via_workflow', 'via_clock', 'subject_type'] as $c) {
                $t->string($c)->nullable();
            }
            $t->bigInteger('audit_seq')->nullable();
            $t->json('translations')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('audit_log', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->uuid('id');
            $t->timestampTz('occurred_at');
            $t->uuid('actor_user_id')->nullable();
            $t->string('module');
            $t->string('event');
            $t->string('ref')->nullable();
            $t->uuid('jurisdiction_id')->nullable();
            $t->text('payload');
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        Schema::create('clock_timers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('clock_id');
            $t->string('subject_type');
            $t->uuid('subject_id');
            $t->string('state');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('judiciaries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('court_name')->nullable();
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
        Schema::create('judicial_seats', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('judiciary_id');
            $t->uuid('user_id')->nullable();
            $t->integer('seat_number');
            $t->string('status');
            $t->timestampTz('deleted_at')->nullable();
        });
    }
}

/** Fixed roles per person. The engine's role gate reads these; the handlers do their own office checks. */
class MapRoles implements ResolvesRoles
{
    /** @param array<string, list<string>> $map */
    public function __construct(private readonly array $map) {}

    public function rolesFor(?User $user): array
    {
        return $user === null ? [] : ($this->map[(string) $user->getKey()] ?? ['R-01']);
    }
}
