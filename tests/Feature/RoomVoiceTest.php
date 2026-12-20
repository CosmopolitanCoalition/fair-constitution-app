<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\RoomVoice;
use App\Services\Assistant\VoiceCommands;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0914: "raise my hand", "lower my hand", "join the hearing", "leave the room" and "mute me"
 * act in a live civic room, from the room voice loop and from the drawer.
 *
 *   - Each phrase names one act (RoomVoice::phrase).
 *   - The room voice loop: with a live civic room on the person's display, the act goes to that display
 *     (act "room"). With no room in front the words go on: "mute me" stays the command of a phone call.
 *   - The drawer: typed on the page of a live civic room, the answer carries room_act for the page.
 *     Typed on another page, the answer carries none.
 * The page does each act with its own controls (pinned in tests/js/roomActs.test.mjs and
 * tests/js/committeeRoom.test.mjs). Runs on the sqlite fixture connection with a minimal users table.
 */
class RoomVoiceTest extends TestCase
{
    private const ROOM = '/rooms/committee/0b7c3d2e-1111-4a2b-9c3d-123456789abc';

    protected function setUp(): void
    {
        parent::setUp();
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_120000_create_assistant_tool_switches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model is connected: only the rules answer.
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The person's room display reports the page it shows, as the overlay poll does. */
    private function showing(User $person, string $path): void
    {
        Cache::put('jarvis:ui:'.$person->id, ['path' => $path, 'title' => 'Hearing', 'text' => ''], 60);
    }

    /** The step that answered the last words heard. */
    private ?string $by = null;

    /** The room voice loop hears the words. Only the room and call steps run, in their order. */
    private function hears(User $person, string $words): ?string
    {
        Cache::forget('jarvis:act:'.$person->id);
        $commands = app(VoiceCommands::class);
        $said = $commands->handle((string) $person->id, $words, null, ['room', 'call']);
        $this->by = $commands->by;

        return $said;
    }

    public function test_each_phrase_names_one_room_act(): void
    {
        $pins = [
            'Raise my hand.' => 'raise', 'raise my hand please' => 'raise', 'I want to speak' => 'raise',
            'Lower my hand' => 'lower', 'put my hand down' => 'lower',
            'Join the hearing' => 'join', 'join the call' => 'join',
            'Leave the room.' => 'leave', 'leave the call' => 'leave',
            'Mute me' => 'mute', 'mute my microphone' => 'mute',
            'Unmute me' => 'unmute',
        ];
        foreach ($pins as $words => $act) {
            $this->assertSame($act, RoomVoice::phrase($words), $words);
        }
        foreach (['raise the volume', 'join my family call', 'leave', 'mute the tv', 'raise my hand and vote yes'] as $other) {
            $this->assertNull(RoomVoice::phrase($other), $other);
        }
        $this->assertTrue(RoomVoice::inRoom(self::ROOM));
        $this->assertTrue(RoomVoice::inRoom(self::ROOM.'?tab=floor'));
        $this->assertFalse(RoomVoice::inRoom('/rooms'));
        $this->assertFalse(RoomVoice::inRoom('/workspace/calendar'));
        $this->assertFalse(RoomVoice::inRoom(null));
    }

    public function test_the_room_voice_loop_sends_each_act_to_the_display_that_shows_the_room(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, self::ROOM);
        $said = [
            'raise my hand' => ['raise', 'Raising your hand.'],
            'lower my hand' => ['lower', 'Lowering your hand.'],
            'join the hearing' => ['join', 'Joining the call of the room.'],
            'leave the room' => ['leave', 'Leaving the call.'],
            'mute me' => ['mute', 'Your microphone is off.'],
        ];
        foreach ($said as $words => [$act, $answer]) {
            $this->assertSame($answer, $this->hears($ann, $words), $words);
            $this->assertSame('room', $this->by, $words);
            $sent = VoiceCommands::screenAct((string) $ann->id);
            $this->assertSame(['room', $act], [$sent['act'], $sent['arg']], $words);
        }
    }

    public function test_with_no_room_in_front_the_words_go_on_and_mute_me_stays_with_the_phone_call(): void
    {
        $ann = $this->person('ann@example.test');
        $this->showing($ann, '/workspace/calendar');
        $this->assertNull($this->hears($ann, 'raise my hand'));
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
        // "mute me" goes on to the call step. No phone is connected, so that step says so.
        $this->assertSame('The phone is not connected.', $this->hears($ann, 'mute me'));
        $this->assertSame('call', $this->by);
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
        // No display reported a page at all: the same.
        Cache::forget('jarvis:ui:'.$ann->id);
        $this->assertNull($this->hears($ann, 'join the hearing'));
    }

    public function test_the_drawer_on_the_room_page_carries_the_act_for_the_page(): void
    {
        $ann = $this->person('ann@example.test');
        foreach (['Raise my hand' => 'raise', 'Lower my hand' => 'lower', 'Join the hearing' => 'join', 'Leave the room' => 'leave', 'Mute me' => 'mute'] as $words => $act) {
            $reply = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => $words, 'screen' => ['path' => self::ROOM, 'title' => 'Hearing', 'text' => '']])
                ->assertOk()->json();
            $this->assertSame($act, $reply['room_act'] ?? null, $words);
            $this->assertNull($reply['denied'], $words);
            $this->assertSame('command', $reply['mode'], $words);
        }
        // On another page the drawer carries no room act.
        $reply = $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'Raise my hand', 'screen' => ['path' => '/workspace/calendar', 'title' => 'Calendar', 'text' => '']])
            ->assertOk()->json();
        $this->assertArrayNotHasKey('room_act', $reply);
        // The drawer path sends no act to a room display: the page in the drawer does it.
        $this->assertNull(VoiceCommands::screenAct((string) $ann->id));
    }
}
