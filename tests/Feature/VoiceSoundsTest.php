<?php

namespace Tests\Feature;

use App\Http\Middleware\AttachVoiceConfirm;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Assistant\Voice\VoiceFailures;
use App\Services\Assistant\Voice\WakeWordReports;
use App\Services\Assistant\VoiceCommands;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane voice-sounds (W-0731, W-0743) - short sounds in place of spoken confirmations, and the wake words of a box.
 *
 * The reply to a voice request carries a "confirm" field. A device, media or screen action that
 * worked plays the done sound and says nothing. An answer with information is said. A failure plays
 * the error sound and then one sentence. "Speak confirmations" of the person or of the room says the
 * sentence too, and "sounds off" says the sentence with no sound. The room loop reports its wake
 * words, and the settings page shows which words work and says in plain words which do not.
 * Runs on the sqlite fixture connection with a minimal users table. No device and no service is used.
 */
class VoiceSoundsTest extends TestCase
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_22_100000_one_conversation_turns',
            '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_27_190000_create_home_rooms',
            '2027_01_02_100000_add_voice_confirmations_to_home_rooms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        VoiceConfirm::forget();
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array{0: array<string, string>, 1: string} the request headers of a voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue((string) $u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    /** A room of the person's own household, with the microphone of the key in it. Returns the room id. */
    private function roomWithMicrophone(User $u, string $keyId, array $choices = []): string
    {
        $home = app(Households::class)->home((string) $u->id);
        $room = (string) Str::uuid();
        DB::table('home_rooms')->insert(['id' => $room, 'household_id' => $home->id, 'name' => 'Room A', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()] + $choices);
        $device = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $device, 'user_id' => $u->id, 'name' => 'Room box', 'kind' => 'voice',
            'code_hash' => hash('sha256', $device.'code'), 'poll_hash' => hash('sha256', $device.'poll'),
            'status' => 'paired', 'allowed' => 'voice', 'api_key_id' => $keyId, 'layout' => 'standard',
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('home_room_devices')->insert(['id' => (string) Str::uuid(), 'room_id' => $room, 'household_id' => $home->id, 'kind' => 'microphone',
            'device_id' => $device, 'owner_id' => $u->id, 'name' => 'Room box', 'created_at' => now(), 'updated_at' => now()]);

        return $room;
    }

    /** The spoken command layer answers with these words, as a command that ran. */
    private function commandSays(string $words): void
    {
        $this->mock(VoiceCommands::class, fn ($m) => $m->shouldReceive('handle')->andReturn($words));
    }

    public function test_lights_off_gives_the_done_sound_and_no_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->commandSays('');

        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['mode' => 'command', 'speech' => '', 'confirm' => ['sound' => 'done', 'say' => false, 'sounds' => true, 'speak_confirmations' => false]]);
    }

    public function test_a_screen_command_with_no_model_gives_the_done_sound(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);

        $this->postJson('/api/v1/assistant/voice', ['message' => 'make it small'], $h)->assertOk()
            ->assertJson(['mode' => 'command', 'confirm' => ['sound' => 'done', 'say' => false]]);
    }

    public function test_a_question_gives_a_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['text' => 'It is sunny today.', 'mode' => 'model', 'tool' => null, 'denied' => null]));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'what is the weather'], $h)->assertOk()
            ->assertJson(['speech' => 'It is sunny today.', 'confirm' => ['sound' => null, 'say' => true, 'text' => 'It is sunny today.']]);
    }

    public function test_an_error_gives_the_error_sound_then_a_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->commandSays('The room devices did not answer.');
        $this->postJson('/api/v1/assistant/voice', ['message' => 'volume up'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => 'error', 'say' => true, 'text' => 'The room devices did not answer.']]);
    }

    public function test_a_failed_model_gives_the_error_sound_then_its_one_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['text' => 'The model did not answer.', 'mode' => 'error', 'tool' => null, 'denied' => null]));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story'], $h)->assertOk()
            ->assertJson(['fault' => 'model_down', 'confirm' => ['sound' => 'error', 'say' => true, 'text' => VoiceFailures::sentence('model_down')]]);
    }

    public function test_a_failure_with_reading_aloud_off_still_says_its_one_sentence(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        app(\App\Services\Node\NodeChoices::class)->put((string) $ann->id, 'voice', ['read_aloud' => false]);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(
            ['text' => 'I cannot add that task, because you switched the tool off.', 'mode' => 'model', 'tool' => 'tasks', 'denied' => 'switched-off']));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'add a task'], $h)->assertOk()
            ->assertJson(['speech' => '', 'fault' => 'tool_refused', 'confirm' => ['sound' => 'error', 'say' => true, 'text' => VoiceFailures::sentence('tool_refused')]]);
    }

    public function test_a_media_tool_that_worked_gives_the_done_sound_and_an_approval_question_is_said_after_the_notice(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['text' => 'Paused.', 'mode' => 'model', 'tool' => 'pause', 'denied' => null]));
        $this->postJson('/api/v1/assistant/voice', ['message' => 'pause the music in the kitchen'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => 'done', 'say' => false]]);

        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(
            ['text' => 'That needs your approval.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'approval-pending', 'approval' => ['id' => (string) Str::uuid()]]));
        $this->postJson('/api/v1/assistant/voice', ['message' => 'add a task'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => 'notice', 'say' => true, 'text' => 'That needs your approval.']]);
    }

    public function test_with_speak_confirmations_on_a_sentence_is_spoken(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->commandSays('');
        $this->actingAs($ann)->putJson('/settings/voice-sounds', ['sounds' => true, 'speak_confirmations' => true])->assertOk()
            ->assertJson(['mine' => ['sounds' => true, 'speak_confirmations' => true]]);

        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => 'done', 'say' => true, 'text' => 'Done.', 'speak_confirmations' => true]]);
    }

    public function test_the_room_turns_sentences_on_or_sounds_off_for_everyone_in_it(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $room = $this->roomWithMicrophone($ann, $keyId);
        $this->commandSays('');

        // The head of the household sets the room. A person of another household may not.
        $bob = $this->person('bob@example.test');
        $this->actingAs($bob)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => true, 'speak_confirmations' => true])->assertStatus(403);
        $this->actingAs($ann)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => true, 'speak_confirmations' => true])->assertOk()
            ->assertJson(['rooms' => [['id' => $room, 'may_edit' => true, 'speak_confirmations' => true, 'sounds' => true]]]);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => 'done', 'say' => true, 'text' => 'Done.']]);

        $this->actingAs($ann)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => false, 'speak_confirmations' => false])->assertOk();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['confirm' => ['sound' => null, 'say' => true, 'text' => 'Done.', 'sounds' => false]]);
    }

    public function test_a_spoken_turn_on_a_display_gets_the_field_and_a_typed_turn_does_not(): void
    {
        $ann = $this->person('ann@example.test');
        Route::middleware(AttachVoiceConfirm::class.':display')->post('/vsn-probe', fn () => response()->json(['text' => 'Paused.', 'mode' => 'model', 'tool' => 'pause', 'denied' => null]));

        $this->actingAs($ann)->postJson('/vsn-probe', ['channel' => 'spoken'])->assertOk()->assertJson(['text' => 'Paused.', 'confirm' => ['sound' => 'done', 'say' => false]]);
        $this->assertArrayNotHasKey('confirm', $this->actingAs($ann)->postJson('/vsn-probe', ['channel' => 'typed'])->assertOk()->json());
    }

    public function test_the_loop_reports_its_wake_words_and_the_page_says_which_work(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $this->roomWithMicrophone($ann, $keyId);

        $this->postJson('/api/v1/assistant/wake-words', ['active' => ['Hey Jarvis'], 'missing' => [['name' => 'Room box', 'reason' => 'not_found']]], $h)->assertOk();
        $this->postJson('/api/v1/assistant/wake-words', ['active' => [], 'missing' => [['name' => 'Room box', 'reason' => 'lost']]], $h)->assertStatus(422);

        $box = $this->actingAs($ann)->getJson('/settings/voice-sounds/data')->assertOk()->json('boxes.0');
        $this->assertSame('Room box', $box['box']);
        $this->assertSame(['Hey Jarvis'], $box['active']);
        $this->assertSame(WakeWordReports::problem('Room box', 'not_found'), $box['missing'][0]['text']);
        $this->assertStringContainsString('is missing, so', $box['missing'][0]['text']);
    }

    /** W-0743: the word of a box is a setting of the box. A person chooses it on the page and the box takes it. */
    public function test_a_person_chooses_the_word_of_a_box_and_the_box_takes_it_at_its_next_report(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $this->roomWithMicrophone($ann, $keyId);
        $shelf = [['name' => 'computer', 'word' => 'Computer'], ['name' => 'hey_jarvis', 'word' => 'Hey Jarvis']];
        $report = fn (string $model, array $active) => $this->postJson('/api/v1/assistant/wake-words',
            ['active' => $active, 'missing' => [], 'model' => $model, 'available' => $shelf], $h)->assertOk()->json();

        // The box tells its word and the words it holds. The node names no other word.
        $this->assertSame(['ok' => true], $report('computer', ['Computer', 'Hey Jarvis']));
        $box = $this->actingAs($ann)->getJson('/settings/voice-sounds/data')->assertOk()->json('boxes.0');
        $this->assertSame(['computer', $shelf, null], [$box['model'], $box['available'], $box['asked']]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $box['id']);
        $this->assertStringNotContainsString($keyId, json_encode($box), 'the id of the key is never on the page');
        $url = '/settings/voice-sounds/boxes/'.$box['id'].'/wake-word';

        // A word the box does not hold, a name that is no model name, and the box of another person: refused.
        $this->actingAs($ann)->putJson($url, ['word' => 'atlas'])->assertStatus(422);
        $this->actingAs($ann)->putJson($url, ['word' => '../x'])->assertStatus(422);
        $this->actingAs($bo)->putJson($url, ['word' => 'hey_jarvis'])->assertStatus(422);

        // Ann chooses Hey Jarvis. The page says the box has not taken it yet.
        $asked = $this->actingAs($ann)->putJson($url, ['word' => 'hey_jarvis'])->assertOk()->json('boxes.0');
        $this->assertSame(['computer', 'hey_jarvis'], [$asked['model'], $asked['asked']]);
        // The next report of the box gets the word. The box writes it and reports it: the wish is done.
        $this->assertSame(['ok' => true, 'wake_model' => 'hey_jarvis'], $report('computer', ['Computer', 'Hey Jarvis']));
        $this->assertSame(['ok' => true], $report('hey_jarvis', ['Hey Jarvis']));
        $done = $this->actingAs($ann)->getJson('/settings/voice-sounds/data')->json('boxes.0');
        $this->assertSame(['hey_jarvis', null, ['Hey Jarvis']], [$done['model'], $done['asked'], $done['active']]);

        // Back to the word computer, then no word of its own: the aliases still wake the box.
        $this->actingAs($ann)->putJson($url, ['word' => 'computer'])->assertOk();
        $this->assertSame(['ok' => true, 'wake_model' => 'computer'], $report('hey_jarvis', ['Hey Jarvis']));
        $this->assertSame(['ok' => true], $report('computer', ['Computer', 'Hey Jarvis']));
        $this->actingAs($ann)->putJson($url, ['word' => ''])->assertOk();
        $this->assertSame(['ok' => true, 'wake_model' => ''], $report('computer', ['Computer', 'Hey Jarvis']));
        $this->assertSame(['ok' => true], $report('', ['Hey Jarvis']));

        // An older loop tells no word: the page offers no choice for that box, and a choice is refused.
        $this->postJson('/api/v1/assistant/wake-words', ['active' => ['Hey Jarvis'], 'missing' => []], $h)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNull($this->actingAs($ann)->getJson('/settings/voice-sounds/data')->json('boxes.0.model'));
        $this->actingAs($ann)->putJson($url, ['word' => 'computer'])->assertStatus(422);

        // The loop and the node agree on what a model name is and on the most words of a box.
        $loop = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/wakewords.py'));
        $this->assertStringContainsString('NAME = re.compile(r"'.substr(WakeWordReports::NAME, 1, -1).'")', $loop);
        $this->assertStringContainsString('SHELF_MAX = '.WakeWordReports::MAX_AVAILABLE, $loop);
        // The word of a box is "computer" unless its owner changes it, and "hey_jarvis" stays as an alias.
        $config = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/config.py'));
        $this->assertStringContainsString('"wake_model": "computer",', $config);
        $this->assertStringContainsString('"wake_aliases": ["hey_jarvis"],', $config);
    }

    public function test_the_wake_word_sentences_match_the_loop_and_every_sound_file_is_served(): void
    {
        $loop = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/wakewords.py'));
        foreach (WakeWordReports::REASONS as $reason) {
            $this->assertStringContainsString(str_replace('Box name', '%s', WakeWordReports::problem('Box name', $reason)), $loop, $reason);
        }
        $ann = $this->person('ann@example.test');
        foreach (VoiceConfirm::SOUNDS as $name) {
            $this->assertFileExists(base_path("voice-assistant/sounds/$name.wav"));
            $this->actingAs($ann)->get("/voice-sounds/$name.wav")->assertOk();
        }
        $this->actingAs($ann)->get('/voice-sounds/other.wav')->assertNotFound();
    }
}
