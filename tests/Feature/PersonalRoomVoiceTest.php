<?php

namespace Tests\Feature;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\MatrixRoom;
use App\Models\User;
use App\Services\Assistant\Voice\PersonalRoomVoice;
use App\Services\Assistant\Voice\RoomVoice;
use App\Services\Assistant\VoiceCommands;
use App\Services\Broadcast\Broadcasts;
use App\Services\Matrix\MatrixPostingGateService;
use App\Services\Matrix\MatrixRoomCreationService;
use App\Services\Social\PersonalRooms;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0545 (with W-0543 and W-0544): a person's own room by voice, end to end on the node side.
 *
 *   - "Start my personal room" makes the person's personal room the first time and opens the same
 *     room every time after. The display is told to open its page (act "personal_room").
 *   - The page /civic/rooms/mine opens the same room.
 *   - With the room in front, each phrase names one act and the act goes to the display (act
 *     "live_room"): camera, microphone, go live, stop, invite a guest, let them in, end the call.
 *   - With no private room in front the words go on, so "mute me" stays the command of a phone call
 *     and a live civic room keeps its own words.
 *   - "Go live" asks which connected accounts go live, by name and never by address or key, and
 *     starts after the answer only (operator ruling 2026-12-20). On a box with no stream server it
 *     says so and sends nothing to the display.
 *   - A stream target with the person's own address and key (the template "rtmp") is kept sealed,
 *     and the stream server is told to send to it: here a local test receiver address.
 *
 * The page side is pinned in tests/js/liveRoomActs.test.mjs. Runs on the sqlite fixture connection
 * with hand-made users, social_spaces, social_memberships and matrix_rooms tables. The Matrix
 * server is a stand-in. No outside service is called.
 */
class PersonalRoomVoiceTest extends TestCase
{
    /** A local test receiver: an RTMP address on this machine. No real service, no real key. */
    private const RECEIVER = 'rtmp://127.0.0.1:1935/receiver';

    protected function setUp(): void
    {
        parent::setUp();
        config(['room_broadcast.secret' => 'fixture-stream-server', 'room_broadcast.quality' => '720', 'assistant.endpoint' => null, 'assistant.model' => null]);
        Schema::dropIfExists('users');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_110000_create_room_broadcasts_table', '2027_01_29_160000_create_room_broadcast_refusals'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        foreach (['social_memberships', 'social_spaces', 'matrix_rooms', 'residency_confirmations', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->integer('adm_level')->default(0);
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('space_type');
            $t->string('title');
            $t->boolean('is_private')->default(true);
            $t->uuid('owner_user_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The real step adds the mark of a personal room.
        (require base_path('database/migrations/2027_01_27_100000_social_spaces_personal_room.php'))->up();
        Schema::create('social_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->string('role')->default('member');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'adm_level' => 0]);
        // The Matrix server stand-in: the room of a space gets a live channel.
        $this->mock(MatrixRoomCreationService::class, function ($m) {
            $m->shouldReceive('createPrivateRoom')->andReturnUsing(function ($space) {
                DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => '!'.$space->id.':fixture.test',
                    'entity_type' => MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => (string) $space->id, 'created_at' => now(), 'updated_at' => now()]);

                return new MatrixRoom;
            });
        });
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function showing(User $person, string $path): void
    {
        Cache::put('jarvis:ui:'.$person->id, ['path' => $path, 'title' => 'Room', 'text' => ''], 60);
    }

    private ?string $by = null;

    /** The room voice loop hears the words. The room and call steps run, in their order. */
    private function hears(User $person, string $words): ?string
    {
        Cache::forget('jarvis:act:'.$person->id);
        $commands = app(VoiceCommands::class);
        $said = $commands->handle((string) $person->id, $words, null, ['room', 'call']);
        $this->by = $commands->by;

        return $said;
    }

    private function act(User $person): ?array
    {
        $a = VoiceCommands::screenAct((string) $person->id);

        return $a ? [$a['act'], $a['arg']] : null;
    }

    public function test_start_my_personal_room_makes_the_room_once_and_opens_it_on_the_display(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/workspace');

        $said = $this->hears($ann, 'Start up my personal room.');

        $this->assertSame('room', $this->by);
        $this->assertSame('Opening your room. The camera and the microphone of this box go on.', $said);
        $room = DB::table('social_spaces')->where('owner_user_id', $ann->id)->get();
        $this->assertCount(1, $room);
        $this->assertTrue((bool) $room[0]->is_personal);
        $this->assertTrue((bool) $room[0]->is_private);
        $this->assertSame('group', $room[0]->space_type);
        $this->assertSame('Ann: personal room', $room[0]->title);
        $this->assertSame(1, DB::table('social_memberships')->where('space_id', $room[0]->id)->where('user_id', $ann->id)->where('role', 'owner')->count());
        $this->assertSame(1, DB::table('matrix_rooms')->where('entity_id', $room[0]->id)->count(), 'the room has its call channel');
        $this->assertSame([PersonalRoomVoice::OPEN_ACT, '/civic/rooms/'.$room[0]->id], $this->act($ann));
        $this->assertTrue(PersonalRoomVoice::inRoom('/civic/rooms/'.$room[0]->id));

        // Every later time: the same room, no second one.
        foreach (['start my personal room', 'open my room', 'please show me my personal room', 'Start my room call'] as $words) {
            $this->assertSame('Opening your room. The camera and the microphone of this box go on.', $this->hears($ann, $words), $words);
            $this->assertSame([PersonalRoomVoice::OPEN_ACT, '/civic/rooms/'.$room[0]->id], $this->act($ann), $words);
        }
        $this->assertSame(1, DB::table('social_spaces')->count());

        // Another person gets their own room.
        $bo = $this->person('bo@example.test');
        $this->hears($bo, 'start my personal room');
        $this->assertSame(2, DB::table('social_spaces')->count());
        $this->assertSame(1, DB::table('social_spaces')->where('owner_user_id', $bo->id)->where('is_personal', true)->count());
    }

    /** Work row W-0935, the real run on a new box of one person: the box holds no place, and the room is made all the same. */
    public function test_a_box_that_holds_no_place_makes_the_personal_room(): void
    {
        DB::table('jurisdictions')->delete();
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/workspace');

        $this->assertSame('Opening your room. The camera and the microphone of this box go on.', $this->hears($ann, 'start my personal room'));

        $room = DB::table('social_spaces')->where('owner_user_id', $ann->id)->first();
        $this->assertNotNull($room);
        $this->assertNull($room->jurisdiction_id, 'a private room on a box with no place has no place');
        $this->assertSame([PersonalRoomVoice::OPEN_ACT, '/civic/rooms/'.$room->id], $this->act($ann));
        $step = (string) file_get_contents(base_path('database/migrations/2027_01_29_090000_social_spaces_place_may_be_empty.php'));
        $this->assertStringContainsString('ALTER TABLE social_spaces ALTER COLUMN jurisdiction_id DROP NOT NULL', $step);
    }

    public function test_a_room_the_person_made_by_hand_is_not_taken_as_the_personal_room(): void
    {
        $ann = $this->person('ann@example.test');
        DB::table('social_spaces')->insert(['id' => (string) Str::uuid(), 'space_type' => 'group', 'title' => 'Family', 'is_private' => true,
            'owner_user_id' => $ann->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertNull(app(PersonalRooms::class)->find($ann));
        $room = app(PersonalRooms::class)->open($ann);

        $this->assertNotNull($room);
        $this->assertNotSame('Family', $room->title);
        $this->assertSame(2, DB::table('social_spaces')->where('owner_user_id', $ann->id)->count());
        $this->assertSame((string) $room->id, (string) app(PersonalRooms::class)->find($ann)->id);
    }

    public function test_the_page_of_my_room_opens_the_same_room_and_needs_a_signed_in_person(): void
    {
        $ann = $this->person('ann@example.test');
        $this->get('/civic/rooms/mine')->assertRedirect();
        $this->assertSame(0, DB::table('social_spaces')->count(), 'a visitor with no account makes no room');

        $first = $this->actingAs($ann)->get('/civic/rooms/mine');
        $id = DB::table('social_spaces')->where('owner_user_id', $ann->id)->value('id');
        $first->assertRedirect('/civic/rooms/'.$id);
        $this->actingAs($ann)->get('/civic/rooms/mine')->assertRedirect('/civic/rooms/'.$id);
        $this->assertSame(1, DB::table('social_spaces')->count());

        $this->hears($ann, 'start my personal room');
        $this->assertSame([PersonalRoomVoice::OPEN_ACT, '/civic/rooms/'.$id], $this->act($ann), 'the words and the page open one room');
    }

    public function test_a_box_without_the_mark_says_so_and_makes_no_room(): void
    {
        $ann = $this->person('ann@example.test');
        Schema::table('social_spaces', fn ($t) => $t->dropColumn('is_personal'));

        $this->assertSame('Your personal room could not be opened on this box.', $this->hears($ann, 'start my personal room'));
        $this->assertNull($this->act($ann));
        $this->assertSame(0, DB::table('social_spaces')->count());
        $this->actingAs($ann)->get('/civic/rooms/mine')->assertRedirect('/civic/rooms');

        // The answer is not kept: after the update of the box the same words work.
        (require base_path('database/migrations/2027_01_27_100000_social_spaces_personal_room.php'))->up();
        $this->assertSame('Opening your room. The camera and the microphone of this box go on.', $this->hears($ann, 'start my personal room'));
    }

    public function test_each_phrase_names_one_act_of_the_room(): void
    {
        $pins = [
            'Turn on my camera.' => 'camera_on', 'activate my camera' => 'camera_on', 'camera on' => 'camera_on', 'turn the webcam on' => 'camera_on',
            'turn off my camera' => 'camera_off', 'camera off' => 'camera_off', 'stop my video' => 'camera_off',
            'Mute me' => 'mute', 'mute' => 'mute', 'unmute me' => 'unmute', 'unmute' => 'unmute',
            'join the call' => 'start', 'start the call' => 'start',
            'end the call' => 'leave', 'hang up' => 'leave', 'leave the room' => 'leave',
            'Go live.' => 'go_live', 'go live now' => 'go_live', 'start the broadcast' => 'go_live', 'start streaming' => 'go_live', 'broadcast my room' => 'go_live',
            'stop the broadcast' => 'stop_live', 'end the stream' => 'stop_live', 'stop streaming' => 'stop_live', 'go off the air' => 'stop_live',
            'invite a guest' => 'invite', 'invite someone' => 'invite', 'make a guest link' => 'invite', 'show the invite link' => 'invite',
            'stop the other broadcasts' => 'refuse_live', "end other people's streams" => 'refuse_live', 'end the other broadcast' => 'refuse_live',
            'let them broadcast again' => 'allow_live', 'allow everyone to broadcast this room again' => 'allow_live', 'let her stream' => 'allow_live',
            'let them in' => 'admit', 'admit the guest' => 'admit', 'let everyone in' => 'admit',
        ];
        foreach ($pins as $words => $act) {
            $this->assertSame($act, PersonalRoomVoice::phrase($words), $words);
            $this->assertArrayHasKey($act, PersonalRoomVoice::ACTS);
        }
        foreach (['go', 'live', 'stop', 'start a timer', 'invite ann to dinner on friday', 'turn on the porch light', 'stop the music', 'go live and delete the room', 'let the dog in'] as $other) {
            $this->assertNull(PersonalRoomVoice::phrase($other), $other);
            $this->assertFalse(PersonalRoomVoice::opens($other), $other);
        }
        $this->assertTrue(PersonalRoomVoice::opens('Start up my personal room'));
        $this->assertFalse(PersonalRoomVoice::opens('start the room'));
        $this->assertFalse(PersonalRoomVoice::opens('open my room and call ann'));

        $this->assertTrue(PersonalRoomVoice::inRoom('/civic/rooms/ab12cd34ef'));
        $this->assertTrue(PersonalRoomVoice::inRoom('/civic/rooms/0b7c3d2e-1111-4a2b-9c3d-123456789abc?guests=1'));
        foreach (['/civic/rooms', '/civic/rooms/new', '/civic/rooms/mine', '/rooms/committee/0b7c3d2e-1111-4a2b-9c3d-123456789abc', '/workspace', null] as $path) {
            $this->assertFalse(PersonalRoomVoice::inRoom($path), (string) $path);
        }
    }

    public function test_with_the_room_in_front_each_act_goes_to_the_display(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        $said = [
            'turn on my camera' => ['camera_on', 'Your camera is on.'],
            'turn off my camera' => ['camera_off', 'Your camera is off.'],
            'mute me' => ['mute', 'Your microphone is off.'],
            'unmute me' => ['unmute', 'Your microphone is on.'],
            'join the call' => ['start', 'Joining the call of the room.'],
            'stop the broadcast' => ['stop_live', 'The broadcast is stopping.'],
            'invite a guest' => ['invite', 'A guest link is on the screen. A guest opens it and needs no account.'],
            'stop the other broadcasts' => ['refuse_live', 'Ending the other broadcasts of this room. Only the host of the room can do this.'],
            'let them broadcast again' => ['allow_live', 'Letting people broadcast this room again. Only the host of the room can do this.'],
            'let them in' => ['admit', 'Letting the guests in.'],
            'end the call' => ['leave', 'Leaving the call.'],
        ];
        foreach ($said as $words => [$act, $reply]) {
            $this->assertSame($reply, $this->hears($ann, $words), $words);
            $this->assertSame('room', $this->by, $words);
            $this->assertSame([PersonalRoomVoice::ROOM_ACT, $act], $this->act($ann), $words);
        }
    }

    /** W-0545, between two boxes: the co-host asks the host by voice, and the host refuses the requests by voice. */
    public function test_the_words_of_a_co_host_and_of_the_host_about_a_request_go_to_the_display(): void
    {
        $pins = [
            'ask the host to let me broadcast' => 'ask_live', 'Ask the host if I can go live.' => 'ask_live', 'ask to stream this room' => 'ask_live', 'may I broadcast this room' => 'ask_live',
            'refuse the requests' => 'refuse_ask', 'decline their broadcast request' => 'refuse_ask', 'do not let them broadcast' => 'refuse_ask', 'do not let him stream this room' => 'refuse_ask',
            // The words of the acts beside them keep their own act.
            'let them broadcast' => 'allow_live', 'stop the other broadcasts' => 'refuse_live', 'go live' => 'go_live', 'let them in' => 'admit',
        ];
        foreach ($pins as $words => $act) {
            $this->assertSame($act, PersonalRoomVoice::phrase($words), $words);
        }
        foreach (['ask ann to dinner', 'ask the host', 'refuse', 'do not let the dog in', 'ask the host to let me in'] as $other) {
            $this->assertNull(PersonalRoomVoice::phrase($other), $other);
        }
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        // A room of this box needs no question.
        $this->assertSame('This room is on this box. You do not need to ask. Say go live.', $this->hears($ann, 'ask the host to let me broadcast'));
        foreach ([
            'refuse the requests' => ['refuse_ask', 'Refusing the requests to broadcast this room. Only the host of the room can do this.'],
        ] as $words => [$act, $reply]) {
            $this->assertSame($reply, $this->hears($ann, $words), $words);
            $this->assertSame([PersonalRoomVoice::ROOM_ACT, $act], $this->act($ann), $words);
        }
        // With no room in front the page with the address field opens. A refusal goes on: nothing is refused.
        $this->showing($ann, '/workspace');
        $this->assertSame('Paste the address of the room on the other box, then press Ask the host.', $this->hears($ann, 'ask the host to let me broadcast'));
        $this->assertSame(['nav', '/broadcasts/rooms'], $this->act($ann));
        $this->assertNull(app(PersonalRoomVoice::class)->spoken((string) $ann->id, 'refuse the requests'));
        // The page of a room on another box takes the words of the call and of the own broadcast, and not the words of its host.
        $this->showing($ann, '/broadcasts/rooms/0b9d3b0e-6f0b-4c53-9a53-0d2f6a1c7e11');
        $this->hears($ann, 'mute me');
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'mute'], $this->act($ann));
        $this->hears($ann, 'ask the host to let me broadcast');
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'ask_live'], $this->act($ann));
        $this->assertNull(app(PersonalRoomVoice::class)->spoken((string) $ann->id, 'invite a guest'));
    }

    private function connect(User $person, string $provider, string $name): void
    {
        $secretId = app(\App\Services\Credentials\PersonalSecrets::class)->keep((string) $person->id, $name, $provider, 'fixture-stream-name');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'provider' => $provider, 'enabled' => true,
            'config' => json_encode(['server' => self::RECEIVER, '_label' => $name]), 'secret_id' => $secretId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_go_live_asks_first_and_starts_only_on_the_confirmed_accounts(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/civic/rooms/ab12cd34ef');

        // No account: this box alone is asked for. Nothing starts before the yes.
        $this->assertSame('Go live on this box?', $this->hears($ann, 'go live'));
        $this->assertNull($this->act($ann));
        $this->assertSame('The room is going live on this box. The watch link is on the screen.', $this->hears($ann, 'yes'));
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'go_live:box'], $this->act($ann));
        // One yes answers one question.
        $this->hears($ann, 'yes');
        $this->assertNull($this->act($ann));

        $this->connect($ann, 'youtube_key', 'My channel');
        $this->connect($ann, 'twitch_key', 'My games');
        $all = array_column(app(\App\Services\Broadcast\StreamTargets::class)->accounts((string) $ann->id), 'key');
        sort($all);
        $this->assertSame(['twitch_key', 'youtube_key'], $all);
        $answers = [
            'yes' => ['box', 'youtube_key', 'twitch_key'],
            'all of them' => ['box', 'youtube_key', 'twitch_key'],
            'only YouTube' => ['youtube_key'],
            'YouTube and this box' => ['box', 'youtube_key'],
            'just this box' => ['box'],
            'my channel' => ['youtube_key'],
            'all but Twitch' => ['box', 'youtube_key'],
            'no' => null,
            'cancel' => null,
        ];
        foreach ($answers as $words => $places) {
            $asked = $this->hears($ann, 'go live');
            $this->assertStringStartsWith('Go live on this box and on: ', $asked, $words);
            $this->assertStringContainsString('YouTube', $asked);
            $this->assertStringContainsString('Twitch', $asked);
            $this->assertNull($this->act($ann), $words);
            $said = $this->hears($ann, $words);
            $act = $this->act($ann);
            if ($places === null) {
                $this->assertSame('The room does not go live.', $said, $words);
                $this->assertNull($act, $words);

                continue;
            }
            $this->assertSame(PersonalRoomVoice::ROOM_ACT, $act[0] ?? null, $words);
            $this->assertStringStartsWith('go_live:', $act[1]);
            $this->assertEqualsCanonicalizing($places, explode(',', substr($act[1], 8)), $words);
        }

        // Other words start nothing and leave the question open.
        $this->hears($ann, 'go live');
        $this->hears($ann, 'turn on the porch light and YouTube');
        $this->assertNull($this->act($ann));
        $this->hears($ann, 'only Twitch');
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'go_live:twitch_key'], $this->act($ann));

        // "Go live on YouTube" asks for that account alone.
        $this->assertSame('Go live on: YouTube Live (stream key)?', $this->hears($ann, 'go live on YouTube'));
        $this->hears($ann, 'yes');
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'go_live:youtube_key'], $this->act($ann));

        // The question ends by itself.
        $this->hears($ann, 'go live');
        $this->travel(2)->minutes();
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        $this->hears($ann, 'yes');
        $this->assertNull($this->act($ann));
        $this->travelBack();

        // The person left the room before the yes: nothing starts. Another person's yes is no answer.
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        $this->hears($ann, 'go live');
        $bo = $this->person('bo@example.test');
        $this->showing($bo, '/civic/rooms/ab12cd34ef');
        $this->hears($bo, 'yes');
        $this->assertNull($this->act($bo));
        $this->showing($ann, '/workspace');
        $this->assertSame('Your room is not on the screen. Say: start my personal room.', $this->hears($ann, 'yes'));
        $this->assertNull($this->act($ann));

        // The box hears its own question: no answer, and the person's yes after it still counts.
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        $asked = $this->hears($ann, 'go live');
        \App\Services\Assistant\Voice\OwnSpeech::remember((string) $ann->id, $asked);
        $this->hears($ann, 'this box');
        $this->assertNull($this->act($ann));
        $this->hears($ann, 'yes');
        $this->assertNotNull($this->act($ann));
    }

    /** W-0545: the words never say that a room goes live when the host of the room refused this person. */
    public function test_go_live_says_so_when_the_host_ended_the_broadcast_of_this_person(): void
    {
        $ann = $this->person('ann@example.test');
        $host = $this->person('host@example.test');
        $space = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $space, 'space_type' => 'group', 'title' => 'Band', 'is_private' => true, 'owner_user_id' => $host->id, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('matrix_rooms')->insert(['id' => (string) Str::uuid(), 'matrix_room_id' => '!band:fixture.test', 'entity_type' => MatrixRoom::ENTITY_SOCIAL_SPACE, 'entity_id' => $space, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$ann, $host] as $p) {
            $this->showing($p, '/civic/rooms/'.$space);
        }
        $refused = 'The host of this room ended your broadcast. You can broadcast this room again when the host allows it.';

        // The host ends the broadcast between the question and the answer: the yes starts nothing.
        $this->assertSame('Go live on this box?', $this->hears($ann, 'go live'));
        $refusal = (string) Str::uuid();
        DB::table('room_broadcast_refusals')->insert(['id' => $refusal, 'room' => '!band:fixture.test', 'user_id' => $ann->id, 'refused_by_user_id' => $host->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame($refused, $this->hears($ann, 'yes'));
        $this->assertNull($this->act($ann));
        $this->assertSame($refused, $this->hears($ann, 'go live'));
        $this->assertSame('Go live on this box?', $this->hears($host, 'go live'), 'the refusal is of one person');

        $this->assertTrue(app(Broadcasts::class)->allow($host, $refusal));
        $this->assertSame('Go live on this box?', $this->hears($ann, 'go live'));
    }

    public function test_with_no_private_room_in_front_the_words_go_on(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/workspace/calendar');

        // "Mute me" and "hang up" stay the commands of a phone call.
        foreach (['mute me', 'hang up', 'end the call'] as $words) {
            $this->assertSame('The phone is not connected.', $this->hears($ann, $words), $words);
            $this->assertSame('call', $this->by, $words);
            $this->assertNull($this->act($ann), $words);
        }
        foreach (['turn on my camera', 'stop the broadcast', 'invite a guest', 'let them in', 'join the call'] as $words) {
            $this->assertNull($this->hears($ann, $words), $words);
            $this->assertNull($this->act($ann), $words);
        }
        // "Go live" says how to get to the room, and does nothing.
        $this->assertSame('Your room is not on the screen. Say: start my personal room.', $this->hears($ann, 'go live'));
        $this->assertNull($this->act($ann));

        // A live civic room keeps its own words: its act, not the act of a private room.
        $this->showing($ann, '/rooms/committee/0b7c3d2e-1111-4a2b-9c3d-123456789abc');
        $this->assertSame('Your microphone is off.', $this->hears($ann, 'mute me'));
        $this->assertSame(['room', 'mute'], $this->act($ann));
        $this->assertNotNull(RoomVoice::phrase('mute me'));
        $this->assertNull($this->hears($ann, 'turn on my camera'));
    }

    public function test_go_live_names_the_connected_services_and_a_box_with_no_stream_server_says_so(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/civic/rooms/ab12cd34ef');
        $key = 'fixture-stream-name';
        $secretId = app(\App\Services\Credentials\PersonalSecrets::class)->keep((string) $ann->id, 'Test receiver', 'rtmp', $key);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'rtmp', 'enabled' => true,
            'config' => json_encode(['server' => self::RECEIVER, '_label' => 'My test receiver']), 'secret_id' => $secretId, 'created_at' => now(), 'updated_at' => now()]);

        $asked = $this->hears($ann, 'go live');
        $this->assertSame('Go live on this box and on: Stream target (RTMP)? To choose, say only and the names.', $asked);
        $this->assertNull($this->act($ann), 'nothing starts before the answer');
        $said = $this->hears($ann, 'yes');

        $this->assertSame('The room is going live on this box and on: Stream target (RTMP).', $said);
        foreach ([$asked, $said] as $words) {
            $this->assertStringNotContainsString($key, $words);
            $this->assertStringNotContainsString('127.0.0.1', $words);
        }
        $this->assertSame([PersonalRoomVoice::ROOM_ACT, 'go_live:box,rtmp'], $this->act($ann));

        // The page then starts the broadcast with the same request as the button. The key is kept
        // sealed, no page gets it, and the stream server is told to send to the test receiver.
        $room = '!room:fixture.test';
        $this->mock(MatrixPostingGateService::class, fn ($m) => $m->shouldReceive('assertMayAccessPrivateRoom')->andReturnNull()->getMock()->shouldIgnoreMissing());
        $res = $this->actingAs($ann)->postJson('/broadcasts', ['room' => $room, 'accounts' => ['rtmp'], 'on_node' => true, 'title' => 'Ann: personal room'])->assertOk();
        $this->assertStringNotContainsString($key, $res->getContent());
        $this->assertStringNotContainsString(self::RECEIVER, $res->getContent());
        $this->assertSame([['key' => 'rtmp', 'name' => 'My test receiver']], $res->json('broadcast.targets'));
        $row = DB::table('room_broadcasts')->where('user_id', $ann->id)->first();
        $this->assertStringNotContainsString($key, (string) $row->sealed_addresses);
        $this->assertSame([self::RECEIVER.'/'.$key], json_decode(Crypt::decryptString($row->sealed_addresses), true));
        $jobs = app(Broadcasts::class)->jobs();
        $this->assertStringContainsString('[f=flv:onfail=ignore]'.self::RECEIVER.'/'.$key, $jobs);
        $this->assertStringContainsString('/out/'.$row->id, $jobs, 'this box carries the watch page too');

        // "Stop the broadcast": the page stops it with the same request as the button. The sealed address goes.
        $this->actingAs($ann)->postJson('/broadcasts/'.$row->id.'/stop')->assertOk();
        $this->assertNull(DB::table('room_broadcasts')->where('id', $row->id)->value('sealed_addresses'));
        $this->assertSame('', app(Broadcasts::class)->jobs());

        // A box with no stream server: the words say so and the display gets nothing.
        config(['room_broadcast.secret' => null]);
        $this->assertSame('Broadcasting is not set up on this box.', $this->hears($ann, 'go live'));
        $this->assertNull($this->act($ann));
    }
}
