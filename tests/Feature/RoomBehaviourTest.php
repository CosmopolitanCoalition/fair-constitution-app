<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\DevicePairing;
use App\Services\HomeRooms\HomeRooms;
use App\Services\HomeRooms\RoomRules;
use App\Services\HomeRooms\RoomTurns;
use App\Services\HomeRooms\WakeArbiter;
use App\Services\Household\Households;
use App\Services\Media\SpeakerOutput;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Room behaviour (room-behaviour lane, W-0560, W-0562, W-0563).
 *
 * Rooms of a household hold screens, microphones, speakers and a TV. While the assistant listens in
 * a room, that room's sound goes down and comes back to the level it had, also after a failure or a
 * time-out. Two microphones that hear one wake word give one answer: the loudest, then the room of
 * the last active person, then the lowest id. A room in quiet hours stays silent. The answer shows
 * on the screen of the room that took the turn, for the person it is for only.
 *
 * No real device or service is used. A fake speaker output stands for Home Assistant and the direct
 * connectors. One test drives the real Home Assistant connector against a faked Home Assistant.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RoomBehaviourTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['home_room_turns', 'home_wake_reports', 'home_wake_windows', 'home_room_devices', 'home_rooms', 'device_pairings', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_13_120000_create_households', '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings',
            '2026_12_27_190000_create_home_rooms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => null]);
        // Time stands still, so a wake window of 700 milliseconds does not depend on the speed of the test box.
        Carbon::setTestNow(Carbon::parse('2027-01-05 12:00:00', 'UTC'));
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** $member joins the household as an active member with the role. */
    private function join(string $householdId, User $member, string $role = 'adult'): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $member->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A paired device of $owner. Returns its id, its key and the id of the key. */
    private function device(User $owner, string $name, string $allowed): array
    {
        $kind = $allowed === 'voice' ? 'voice' : 'tv';
        $key = ApiKeys::issue((string) $owner->id, 'Device: '.$name, DevicePairing::ALLOW[$allowed]);
        $id = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $id, 'user_id' => $owner->id, 'name' => $name, 'kind' => $kind,
            'code_hash' => hash('sha256', $id.'code'), 'poll_hash' => hash('sha256', $id.'poll'),
            'status' => 'paired', 'allowed' => $allowed, 'api_key_id' => $key['id'], 'layout' => 'standard',
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'key' => $key['key'], 'key_id' => $key['id']];
    }

    /**
     * A speaker output that keeps the level of each speaker and every call. It stands for Home
     * Assistant and the direct connectors. $failing names speakers whose calls throw.
     */
    private function fakeOutput(array $volumes): object
    {
        $fake = new class($volumes) implements SpeakerOutput
        {
            public array $calls = [];

            public array $failing = [];

            public function __construct(public array $volumes) {}

            public function connected(string $userId): bool
            {
                return true;
            }

            public function speakers(string $userId): array
            {
                $out = [];
                foreach ($this->volumes as $id => $v) {
                    $out[] = ['id' => $id, 'name' => ucwords(str_replace('_', ' ', substr($id, 16))), 'source' => 'Test', 'group' => false, 'members' => 1, 'state' => 'playing', 'volume' => $v, 'title' => null];
                }

                return $out;
            }

            public function find(string $userId, string $spoken): ?array
            {
                return null;
            }

            public function byId(string $userId, string $speakerId): ?array
            {
                foreach ($this->speakers($userId) as $s) {
                    if ($s['id'] === $speakerId) {
                        return $s;
                    }
                }

                return null;
            }

            public function act(string $userId, string $speakerId, string $action, ?int $value = null): string
            {
                if (in_array($speakerId, $this->failing, true)) {
                    throw new \RuntimeException('The speaker did not answer.');
                }
                $this->calls[] = [$speakerId, $action, $value];
                if ($action === 'volume') {
                    $this->volumes[$speakerId] = $value;
                }

                return '';
            }

            public function playMedia(string $userId, string $speakerId, string $url, string $title, bool $queue = false): string
            {
                return '';
            }
        };
        $this->app->instance(SpeakerOutput::class, $fake);

        return $fake;
    }

    /**
     * A household of Ann with Bo as an adult, a kitchen on floor 0 and a hall on floor 1. The kitchen
     * has the TV and a speaker. The hall has its own speaker. Ann's microphone is in the kitchen and
     * Bo's microphone is in the hall.
     */
    private function home(): array
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        $this->join($hid, $bo);
        $rooms = app(HomeRooms::class);
        $this->assertNull($rooms->create((string) $ann->id, $hid, 'Kitchen', 0));
        $this->assertNull($rooms->create((string) $ann->id, $hid, 'Hall', 1));
        $kitchen = (string) DB::table('home_rooms')->where('name', 'Kitchen')->value('id');
        $hall = (string) DB::table('home_rooms')->where('name', 'Hall')->value('id');
        $this->assertNull($rooms->addDevice((string) $ann->id, $kitchen, 'tv', 'ha:media_player.kitchen_tv'));
        $this->assertNull($rooms->addDevice((string) $ann->id, $kitchen, 'speaker', 'ha:media_player.kitchen_sonos'));
        $this->assertNull($rooms->addDevice((string) $ann->id, $hall, 'speaker', 'ha:media_player.hall_speaker'));
        $annMic = $this->device($ann, 'Kitchen microphone', 'voice');
        $boMic = $this->device($bo, 'Hall microphone', 'voice');
        $this->assertNull($rooms->addDevice((string) $ann->id, $kitchen, 'microphone', $annMic['id']));
        $this->assertNull($rooms->addDevice((string) $bo->id, $hall, 'microphone', $boMic['id']));

        return compact('ann', 'bo', 'hid', 'kitchen', 'hall', 'annMic', 'boMic');
    }

    private function sounds(): object
    {
        return $this->fakeOutput(['ha:media_player.kitchen_tv' => 40, 'ha:media_player.kitchen_sonos' => 30, 'ha:media_player.hall_speaker' => 50]);
    }

    private static function auth(string $key): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'];
    }

    private function wake(array $mic, float $level): array
    {
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/rooms/wake', ['level' => $level], self::auth($mic['key']))->assertOk()->json();
    }

    private function decide(array $mic, string $report): array
    {
        app('auth')->forgetGuards();

        return $this->postJson("/api/v1/rooms/wake/$report/decide", [], self::auth($mic['key']))->assertOk()->json();
    }

    /** The kiosk session of a paired screen. */
    private static function screenSession(array $screen, array $display = []): array
    {
        return ['kiosk' => true, 'kiosk_key' => $screen['key_id'], 'display' => ['device' => $screen['key_id']] + $display];
    }

    public function test_the_room_sound_goes_down_while_the_assistant_listens_and_returns_to_its_level(): void
    {
        $out = $this->sounds();
        $h = $this->home();
        $quiet = $this->device($h['ann'], 'Spare', 'voice');
        $out->volumes['ha:media_player.kitchen_tv'] = 40;
        // A speaker already below the listening level is left as it is.
        $out->volumes['ha:media_player.kitchen_sonos'] = 10;

        $first = $this->wake($h['annMic'], 30.0);
        $this->assertNull($first['take']);
        $this->assertSame('Kitchen', $first['room']);
        $this->assertGreaterThan(0, $first['wait_ms']);
        // Before the window closes the microphone is told to wait.
        $this->assertNull($this->decide($h['annMic'], $first['report'])['take']);

        $this->travel(1)->seconds();
        $won = $this->decide($h['annMic'], $first['report']);
        $this->assertTrue($won['take']);
        $this->assertSame('Kitchen', $won['room']);
        $this->assertSame(15, $out->volumes['ha:media_player.kitchen_tv'], 'The TV goes down to the room level.');
        $this->assertSame(10, $out->volumes['ha:media_player.kitchen_sonos']);
        $this->assertSame(50, $out->volumes['ha:media_player.hall_speaker'], 'Another room is not touched.');

        // Only the person whose microphone took the turn can end it.
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/end", ['status' => 'done'], self::auth($h['boMic']['key']))->assertNotFound();
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/end", ['status' => 'done'], self::auth($h['annMic']['key']))->assertOk()->assertJsonPath('closed', true);
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv'], 'The TV returns to the level it had.');
        $this->assertSame(10, $out->volumes['ha:media_player.kitchen_sonos']);
        // A second end returns nothing again.
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/end", [], self::auth($h['annMic']['key']))->assertOk()->assertJsonPath('closed', false);
        $this->assertSame('done', DB::table('home_room_turns')->where('id', $won['turn'])->value('status'));
        // A microphone placed in no room answers by itself, as before. Nothing is lowered.
        $alone = $this->wake($quiet, 30.0);
        $this->assertTrue($alone['take']);
        $this->assertTrue($alone['alone']);
        // No row holds words or audio: the report holds a level only.
        $this->assertSame(['created_at', 'device_id', 'household_id', 'id', 'level', 'outcome', 'room_id', 'user_id', 'window_id'], collect(Schema::getColumnListing('home_wake_reports'))->sort()->values()->all());
    }

    public function test_the_sound_returns_after_a_failure_and_after_a_time_out(): void
    {
        $out = $this->sounds();
        $h = $this->home();
        $room = DB::table('home_rooms')->where('id', $h['kitchen'])->first();
        $turns = app(RoomTurns::class);

        // The work of the turn throws. The return step still runs.
        try {
            $turns->during($room, $h['annMic']['id'], (string) $h['ann']->id, function () use ($out) {
                $this->assertSame(15, $out->volumes['ha:media_player.kitchen_tv']);
                throw new \RuntimeException('The model did not answer.');
            });
            $this->fail('The failure is passed on.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The model did not answer.', $e->getMessage());
        }
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv']);
        $this->assertSame(30, $out->volumes['ha:media_player.kitchen_sonos']);
        $this->assertSame('failed', DB::table('home_room_turns')->orderByDesc('started_at')->value('status'));

        // A microphone that never ends its turn: the sweep closes it after its time and returns the sound.
        $id = $turns->begin($room, $h['annMic']['id'], (string) $h['ann']->id);
        $this->assertSame(15, $out->volumes['ha:media_player.kitchen_tv']);
        $this->assertSame(0, $turns->restoreStale(), 'A turn inside its time stays open.');
        $this->travel(RoomTurns::MAX_SECONDS + 5)->seconds();
        $this->assertSame(1, $turns->restoreStale());
        $this->assertSame('timed_out', DB::table('home_room_turns')->where('id', $id)->value('status'));
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv']);

        // One speaker fails while the sound is lowered. The other is still lowered and returned.
        $out->failing = ['ha:media_player.kitchen_tv'];
        $id = $turns->begin($room, $h['annMic']['id'], (string) $h['ann']->id);
        $this->assertSame(15, $out->volumes['ha:media_player.kitchen_sonos']);
        $out->failing = [];
        $this->assertTrue($turns->end($id, 'done'));
        $this->assertSame(30, $out->volumes['ha:media_player.kitchen_sonos']);
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv']);

        // A level the person set during the turn is kept.
        $id = $turns->begin($room, $h['annMic']['id'], (string) $h['ann']->id);
        $out->volumes['ha:media_player.kitchen_tv'] = 60;
        $turns->end($id);
        $this->assertSame(60, $out->volumes['ha:media_player.kitchen_tv']);
        $this->assertSame(30, $out->volumes['ha:media_player.kitchen_sonos']);
    }

    public function test_two_microphones_give_one_answer_and_the_loudest_takes_it(): void
    {
        $out = $this->sounds();
        $h = $this->home();
        $a = $this->wake($h['annMic'], 22.0);
        $b = $this->wake($h['boMic'], 31.5);
        $this->travel(1)->seconds();
        $da = $this->decide($h['annMic'], $a['report']);
        $db = $this->decide($h['boMic'], $b['report']);

        $this->assertFalse($da['take'], 'The quieter microphone stays silent.');
        $this->assertSame('Hall', $da['answered_in']);
        $this->assertTrue($db['take']);
        $this->assertSame('loudest', $db['decided_by']);
        $this->assertSame(1, DB::table('home_room_turns')->count(), 'One turn for one wake word.');
        $this->assertSame(15, $out->volumes['ha:media_player.hall_speaker']);
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv'], 'The room that stays silent keeps its sound.');
        // Asking again gives the same answer.
        $this->assertFalse($this->decide($h['annMic'], $a['report'])['take']);
        $this->assertTrue($this->decide($h['boMic'], $b['report'])['take']);
        // Another person's report cannot be read.
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/wake/{$a['report']}/decide", [], self::auth($h['boMic']['key']))->assertNotFound();
    }

    public function test_equal_levels_go_to_the_room_of_the_last_active_person_then_the_lowest_id(): void
    {
        $this->sounds();
        $h = $this->home();
        // The last turn of the household was in the hall, five minutes ago.
        DB::table('home_room_turns')->insert(['id' => (string) Str::uuid(), 'household_id' => $h['hid'], 'room_id' => $h['hall'], 'device_id' => $h['boMic']['id'],
            'user_id' => $h['bo']->id, 'status' => 'done', 'started_at' => now()->subMinutes(5), 'ends_by' => now()->subMinutes(2), 'ended_at' => now()->subMinutes(4), 'sound' => '[]']);
        // The kitchen is half a decibel louder: within the tolerance, so the levels count as equal.
        $a = $this->wake($h['annMic'], 25.5);
        $b = $this->wake($h['boMic'], 25.0);
        $this->travel(1)->seconds();
        $db = $this->decide($h['boMic'], $b['report']);
        $this->assertTrue($db['take']);
        $this->assertSame('nearest', $db['decided_by']);
        $this->assertFalse($this->decide($h['annMic'], $a['report'])['take']);

        // The rule itself: a room on the floor of the last room comes before a room on another floor.
        $reports = [
            ['id' => 'r1', 'device_id' => 'b-device', 'room_id' => 'upstairs', 'level' => 20.0],
            ['id' => 'r2', 'device_id' => 'c-device', 'room_id' => 'den', 'level' => 20.4],
            ['id' => 'r3', 'device_id' => 'a-device', 'room_id' => 'cellar', 'level' => 12.0],
        ];
        $pick = WakeArbiter::pick($reports, 'study', ['upstairs' => 2, 'den' => 1, 'study' => 1, 'cellar' => -1]);
        $this->assertSame(['r2', 'nearest'], [$pick['winner']['id'], $pick['by']]);
        // With no last active person, equal levels go to the lowest microphone id.
        $pick = WakeArbiter::pick($reports, null, []);
        $this->assertSame(['r1', 'lowest-id'], [$pick['winner']['id'], $pick['by']]);
        // A clearly louder report wins whatever the rooms.
        $pick = WakeArbiter::pick([$reports[0], ['id' => 'r4', 'device_id' => 'z-device', 'room_id' => 'cellar', 'level' => 30.0]], 'upstairs', []);
        $this->assertSame(['r4', 'loudest'], [$pick['winner']['id'], $pick['by']]);
        $this->assertNull(WakeArbiter::pick([], null, []));
    }

    public function test_a_room_in_quiet_hours_or_with_no_listening_stays_silent(): void
    {
        $out = $this->sounds();
        $h = $this->home();
        Carbon::setTestNow(Carbon::parse('2027-01-05 23:30:00', 'UTC'));
        $this->actingAs($h['ann'])->patchJson("/household/rooms/{$h['kitchen']}", ['quiet_from' => '22:00', 'quiet_to' => '07:00'])->assertOk();
        // Only one of the two quiet hours is refused.
        $this->actingAs($h['ann'])->patchJson("/household/rooms/{$h['kitchen']}", ['quiet_from' => '22:00'])->assertStatus(422);

        $k = $this->wake($h['annMic'], 40.0);
        $this->assertFalse($k['take']);
        $this->assertTrue($k['silent']);
        $this->assertSame('quiet-hours', $k['reason']);
        $hall = $this->wake($h['boMic'], 10.0);
        $this->travel(1)->seconds();
        $this->assertTrue($this->decide($h['boMic'], $hall['report'])['take'], 'The quiet room takes no part, so the hall answers.');
        $this->assertSame(40, $out->volumes['ha:media_player.kitchen_tv']);

        // The window passes midnight: 06:59 is quiet, 07:00 is not.
        $room = DB::table('home_rooms')->where('id', $h['kitchen'])->first();
        $this->assertTrue(RoomRules::quietNow($room, Carbon::parse('2027-01-06 06:59:00', 'UTC')));
        $this->assertFalse(RoomRules::quietNow($room, Carbon::parse('2027-01-06 07:00:00', 'UTC')));
        $this->assertFalse(RoomRules::quietNow($room, Carbon::parse('2027-01-06 12:00:00', 'UTC')));

        // No listening holds at every hour.
        $this->actingAs($h['ann'])->patchJson("/household/rooms/{$h['kitchen']}", ['quiet_from' => null, 'quiet_to' => null, 'no_listening' => true])->assertOk();
        Carbon::setTestNow(Carbon::parse('2027-01-06 12:00:00', 'UTC'));
        $k = $this->wake($h['annMic'], 40.0);
        $this->assertFalse($k['take']);
        $this->assertSame('no-listening', $k['reason']);
    }

    public function test_the_answer_goes_to_the_room_that_took_the_turn_and_to_its_person_only(): void
    {
        $this->sounds();
        $h = $this->home();
        $rooms = app(HomeRooms::class);
        $kitchenTv = $this->device($h['ann'], 'Kitchen screen', 'display');
        $hallTv = $this->device($h['ann'], 'Hall screen', 'display');
        $this->assertNull($rooms->addDevice((string) $h['ann']->id, $h['kitchen'], 'screen', $kitchenTv['id']));
        $this->assertNull($rooms->addDevice((string) $h['ann']->id, $h['hall'], 'screen', $hallTv['id']));

        $a = $this->wake($h['annMic'], 30.0);
        $b = $this->wake($h['boMic'], 12.0);
        $this->travel(1)->seconds();
        $won = $this->decide($h['annMic'], $a['report']);
        $this->assertTrue($won['take']);
        $this->assertFalse($this->decide($h['boMic'], $b['report'])['take']);
        // The microphone that stayed silent cannot answer for the turn.
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/answer", ['reply' => 'Hello.'], self::auth($h['boMic']['key']))->assertNotFound();
        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/answer", ['reply' => 'It is sunny today.'], self::auth($h['annMic']['key']))->assertOk()->assertJsonPath('room', 'Kitchen');

        app('auth')->forgetGuards();
        $kitchen = $this->actingAs($h['ann'])->withSession(self::screenSession($kitchenTv))->getJson('/household/rooms/screen')->assertOk()->json();
        $this->assertSame('Kitchen', $kitchen['room']['name']);
        $this->assertSame('speaking', $kitchen['state']['state']);
        $this->assertSame('It is sunny today.', $kitchen['state']['reply']);

        app('auth')->forgetGuards();
        $hall = $this->actingAs($h['ann'])->withSession(self::screenSession($hallTv))->getJson('/household/rooms/screen')->assertOk()->json();
        $this->assertSame('elsewhere', $hall['state']['state']);
        $this->assertSame('Kitchen', $hall['state']['answered_in']);
        $this->assertNull($hall['state']['reply']);

        // Another member signed in on the kitchen screen sees that the kitchen answers, not the words.
        app('auth')->forgetGuards();
        $asBo = $this->actingAs($h['bo'])->withSession(self::screenSession($kitchenTv))->getJson('/household/rooms/screen')->assertOk()->json();
        $this->assertSame('speaking', $asBo['state']['state']);
        $this->assertNull($asBo['state']['reply']);
        // A guest on the screen never gets the words.
        app('auth')->forgetGuards();
        $guest = $this->actingAs($h['ann'])->withSession(self::screenSession($kitchenTv, ['mode' => 'guest']))->getJson('/household/rooms/screen');
        $this->assertStringNotContainsString('It is sunny today.', (string) $guest->getContent());
        // A browser that is not a paired screen has no room. The test session keeps its values from
        // one request to the next, so the kiosk and guest values of the requests above are taken off.
        app('auth')->forgetGuards();
        $this->actingAs($h['ann'])->withSession(['kiosk' => false, 'kiosk_key' => '', 'display' => []])->getJson('/household/rooms/screen')->assertOk()->assertJsonPath('room', null);

        app('auth')->forgetGuards();
        $this->postJson("/api/v1/rooms/turns/{$won['turn']}/end", ['status' => 'done'], self::auth($h['annMic']['key']))->assertOk()->assertJsonPath('closed', true);
    }

    public function test_the_household_sets_the_rooms_and_a_person_places_only_their_own_things(): void
    {
        $this->sounds();
        $h = $this->home();
        $guest = $this->person('cy@example.test');
        $this->join($h['hid'], $guest, 'guest');
        $stranger = $this->person('di@example.test');

        // Every member reads the rooms. A guest changes nothing.
        $view = $this->actingAs($guest)->getJson('/household/rooms')->assertOk()->json();
        $mine = collect($view['households'])->firstWhere('id', $h['hid']);
        $this->assertFalse($mine['may_edit']);
        $this->assertSame(['Hall', 'Kitchen'], array_column($mine['rooms'], 'name'));
        $this->actingAs($guest)->postJson('/household/rooms', ['household_id' => $h['hid'], 'name' => 'Attic'])->assertStatus(422);
        $this->actingAs($stranger)->postJson('/household/rooms', ['household_id' => $h['hid'], 'name' => 'Attic'])->assertStatus(422);
        $this->actingAs($guest)->patchJson("/household/rooms/{$h['kitchen']}", ['no_camera' => true])->assertStatus(422);
        $this->actingAs($h['bo'])->postJson('/household/rooms', ['household_id' => $h['hid'], 'name' => 'Attic', 'floor' => 2])->assertOk();

        // A person cannot place another person's paired microphone.
        $this->actingAs($h['bo'])->postJson("/household/rooms/{$h['kitchen']}/devices", ['kind' => 'microphone', 'ref' => $h['annMic']['id']])->assertStatus(422);
        // A speaker that no connected service lists cannot be placed.
        $this->actingAs($h['ann'])->postJson("/household/rooms/{$h['kitchen']}/devices", ['kind' => 'speaker', 'ref' => 'ha:media_player.nowhere'])->assertStatus(422);
        // Placing a microphone in another room moves it.
        $attic = (string) DB::table('home_rooms')->where('name', 'Attic')->value('id');
        $this->actingAs($h['ann'])->postJson("/household/rooms/$attic/devices", ['kind' => 'microphone', 'ref' => $h['annMic']['id']])->assertOk();
        $this->assertSame([$attic], DB::table('home_room_devices')->where('device_id', $h['annMic']['id'])->pluck('room_id')->all());
        // A guest cannot take a thing out. The person who placed it can.
        $row = (string) DB::table('home_room_devices')->where('device_id', $h['annMic']['id'])->value('id');
        $this->actingAs($guest)->deleteJson("/household/rooms/$attic/devices/$row")->assertStatus(422);
        $this->actingAs($h['ann'])->deleteJson("/household/rooms/$attic/devices/$row")->assertOk();
        $this->actingAs($h['ann'])->deleteJson("/household/rooms/$attic")->assertOk();
        $this->assertNotNull(DB::table('home_rooms')->where('id', $attic)->value('deleted_at'));
    }

    public function test_a_screen_in_a_room_with_no_camera_does_not_turn_the_camera_on(): void
    {
        $this->sounds();
        $h = $this->home();
        $screen = $this->device($h['ann'], 'Kitchen screen', 'display');
        $this->assertNull(app(HomeRooms::class)->addDevice((string) $h['ann']->id, $h['kitchen'], 'screen', $screen['id']));
        $this->assertNull(app(HomeRooms::class)->update((string) $h['ann']->id, $h['kitchen'], ['no_camera' => true]));
        config(['services.device.url' => 'http://device.example.test', 'services.device.token' => 'x', 'services.device.user' => (string) $h['ann']->id]);
        Http::fake(['device.example.test/*' => Http::response(['camera' => ['present' => true, 'enabled' => false]])]);

        $this->actingAs($h['ann'])->withSession(self::screenSession($screen))->postJson('/workspace/device', ['action' => 'camera', 'value' => true])->assertStatus(422);
        Http::assertNothingSent();
        // Turning the camera off is always allowed.
        $this->actingAs($h['ann'])->withSession(self::screenSession($screen))->postJson('/workspace/device', ['action' => 'camera', 'value' => false])->assertOk();
        $state = $this->actingAs($h['ann'])->withSession(self::screenSession($screen))->getJson('/household/rooms/screen')->assertOk()->json('room');
        $this->assertFalse($state['camera_allowed']);
    }

    public function test_home_assistant_lowers_and_returns_the_tv_through_its_media_player_service(): void
    {
        $ann = $this->person('ann@example.test');
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'home_assistant',
            'config' => json_encode(['base_url' => 'http://ha.example.test:8123']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $tv = fn (float $level) => [['entity_id' => 'media_player.living_room_tv', 'state' => 'playing', 'attributes' => ['friendly_name' => 'Living Room TV', 'volume_level' => $level]]];
        Http::fake([
            // Home Assistant reports the TV at 40 before the turn and at the lowered 15 after it.
            'ha.example.test:8123/api/states' => Http::sequence()->push($tv(0.4))->push($tv(0.15)),
            'ha.example.test:8123/api/services/media_player/*' => Http::response([]),
        ]);
        $this->assertNull(app(HomeRooms::class)->create((string) $ann->id, $hid, 'Living room', 0));
        $room = DB::table('home_rooms')->where('name', 'Living room')->first();
        DB::table('home_room_devices')->insert(['id' => (string) Str::uuid(), 'room_id' => $room->id, 'household_id' => $hid, 'kind' => 'tv',
            'speaker_id' => 'ha:media_player.living_room_tv', 'owner_id' => $ann->id, 'name' => 'Living Room TV', 'created_at' => now(), 'updated_at' => now()]);

        $turns = app(RoomTurns::class);
        $id = $turns->begin($room, (string) Str::uuid(), (string) $ann->id);
        $this->assertTrue($turns->end($id));

        $levels = [];
        Http::assertSent(function (OutRequest $r) use (&$levels) {
            if (str_ends_with($r->url(), '/api/services/media_player/volume_set') && $r['entity_id'] === 'media_player.living_room_tv') {
                $levels[] = round((float) $r['volume_level'], 2);
            }

            return true;
        });
        $this->assertSame([0.15, 0.4], $levels);
    }

    /**
     * W-0562: a TV reports its new level some seconds late. The room also holds a speaker that is already
     * quiet, so it is read after the TV was lowered and never lowered itself. That late list is not kept, and
     * a TV that still reports its old level is set back too.
     */
    public function test_a_tv_that_reports_its_level_late_is_returned_in_a_room_with_a_quiet_speaker(): void
    {
        $ann = $this->person('ann@example.test');
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'home_assistant',
            'config' => json_encode(['base_url' => 'http://ha.example.test:8123']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $reported = 0.4;
        $levels = [];
        Http::fake(function (OutRequest $r) use (&$reported, &$levels) {
            if (str_ends_with($r->url(), '/api/states')) {
                return Http::response([
                    ['entity_id' => 'media_player.tv', 'state' => 'playing', 'attributes' => ['friendly_name' => 'TV', 'volume_level' => $reported]],
                    ['entity_id' => 'media_player.sonos', 'state' => 'paused', 'attributes' => ['friendly_name' => 'Sonos', 'volume_level' => 0.1]],
                ]);
            }
            $levels[] = [(string) $r['entity_id'], (int) round($r['volume_level'] * 100)];

            return Http::response([]);
        });
        $this->assertNull(app(HomeRooms::class)->create((string) $ann->id, $hid, 'Living room', 0));
        $room = DB::table('home_rooms')->where('name', 'Living room')->first();
        foreach ([['tv', 'tv', '1'], ['speaker', 'sonos', '2']] as [$kind, $entity, $n]) {
            DB::table('home_room_devices')->insert(['id' => "00000000-0000-4000-8000-00000000000$n", 'room_id' => $room->id, 'household_id' => $hid, 'kind' => $kind,
                'speaker_id' => 'ha:media_player.'.$entity, 'owner_id' => $ann->id, 'name' => $entity, 'created_at' => now(), 'updated_at' => now()]);
        }
        $turns = app(RoomTurns::class);
        $turn = fn () => $turns->begin($room, (string) Str::uuid(), (string) $ann->id);

        // The TV reports the old level for the whole short turn.
        $id = $turn();
        $this->assertTrue($turns->end($id));
        $this->assertSame([['media_player.tv', 15], ['media_player.tv', 40]], $levels);

        // The TV reports the new level only after the quiet speaker was read.
        $levels = [];
        $this->travel(4)->seconds();
        $id = $turn();
        $reported = 0.15;
        $this->travel(4)->seconds();
        $this->assertTrue($turns->end($id));
        $this->assertSame([['media_player.tv', 15], ['media_player.tv', 40]], $levels);

        // A level the person set with the remote during the turn stays, and it is read fresh.
        $levels = [];
        $reported = 0.4;
        $this->travel(4)->seconds();
        $id = $turn();
        $reported = 0.25;
        $this->travel(4)->seconds();
        $this->assertTrue($turns->end($id));
        $this->assertSame([['media_player.tv', 15]], $levels);
    }
}
