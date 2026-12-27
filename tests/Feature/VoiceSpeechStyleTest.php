<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\SatelliteVoice;
use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Assistant\VoiceCommands;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Lane voice-quality - how the assistant's speech sounds: the speed, the speech volume and the voice.
 *
 * A person sets a speed, a speech volume and a voice on the Voice sounds page; the head or an adult sets a
 * speed and a volume for a room. The reply to a voice request carries "speech_style" with the choices in
 * force; the person's choice wins. "Hear it" says one sentence in a voice of the list. The voice names
 * are the names of wyoming_piper/voices.json.
 * Runs on the sqlite fixture connection with a minimal users table. No speech service is used.
 */
class VoiceSpeechStyleTest extends TestCase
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
            '2027_01_02_100000_add_voice_confirmations_to_home_rooms', '2027_01_11_100000_add_speech_style_to_home_rooms'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        VoiceConfirm::forget();
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.voice.piper_length_scale' => 1.0]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->mock(VoiceCommands::class, fn ($m) => $m->shouldReceive('handle')->andReturn(''));
    }

    protected function tearDown(): void
    {
        VoiceConfirm::forget();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue((string) $u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    private function roomWithMicrophone(User $u, string $keyId): string
    {
        $home = app(Households::class)->home((string) $u->id);
        $room = (string) Str::uuid();
        DB::table('home_rooms')->insert(['id' => $room, 'household_id' => $home->id, 'name' => 'Room A', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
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

    /** A speech service that keeps the voices it was asked for, and fails for the names in $fails. */
    private function fakeSpeech(array $fails = []): object
    {
        $tts = new class($fails) implements Synthesizer
        {
            public array $voices = [];

            public function __construct(private array $fails) {}

            public function synthesize(string $text): array
            {
                return $this->synthesizeVoice($text, null);
            }

            public function synthesizeVoice(string $text, ?string $voice): array
            {
                $this->voices[] = $voice;
                if ($voice !== null && in_array($voice, $this->fails, true)) {
                    throw new RuntimeException('no such voice');
                }

                return ['pcm' => str_repeat("\x00\x01", 800), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        };
        app()->instance(Synthesizer::class, $tts);

        return $tts;
    }

    public function test_the_speeds_map_to_the_piper_numbers_and_the_voice_names_are_of_the_piper_list(): void
    {
        $this->assertSame(['slower' => 1.15, 'normal' => 1.0, 'quicker' => 0.88, 'quick' => 0.78], SpeechStyle::SPEEDS);
        $names = SpeechStyle::voiceNames();
        foreach ($names as $n) {
            $this->assertMatchesRegularExpression('/^en_(US|GB)-[a-z_]+-(medium|high)$/', $n);
        }
        $this->assertContains('en_GB-northern_english_male-medium', $names);
        $this->assertContains('en_US-ljspeech-high', $names);
        // The loop keeps the same four numbers.
        $loop = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/speechout.py'));
        $this->assertStringContainsString('SPEEDS = {"slower": 1.15, "normal": 1.0, "quicker": 0.88, "quick": 0.78}', $loop);
    }

    public function test_with_no_choice_a_reply_has_no_speech_style(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->assertArrayNotHasKey('speech_style', $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()->json());
    }

    public function test_the_person_saves_a_speed_a_volume_and_a_voice_and_the_reply_carries_them(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->actingAs($ann)->putJson('/settings/voice-sounds/speech', ['speed' => 'quick', 'volume' => 130, 'voice' => 'en_US-ljspeech-high'])->assertOk()
            ->assertJson(['speech' => ['mine' => ['speed' => 'quick', 'volume' => 130, 'voice' => 'en_US-ljspeech-high']]]);

        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['speech_style' => ['speed' => 'quick', 'length_scale' => 0.78, 'base_length_scale' => 1.0, 'volume' => 130, 'voice' => 'en_US-ljspeech-high']]);

        // The other voice choices of the person are kept.
        $this->actingAs($ann)->putJson('/settings/voice-sounds', ['sounds' => false, 'speak_confirmations' => true])->assertOk()
            ->assertJson(['speech' => ['mine' => ['speed' => 'quick']], 'mine' => ['sounds' => false]]);
    }

    public function test_a_speed_a_volume_or_a_voice_off_the_list_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/settings/voice-sounds/speech', ['speed' => 'warp', 'volume' => null, 'voice' => null])->assertStatus(422);
        $this->actingAs($ann)->putJson('/settings/voice-sounds/speech', ['speed' => null, 'volume' => 400, 'voice' => null])->assertStatus(422);
        $this->actingAs($ann)->putJson('/settings/voice-sounds/speech', ['speed' => null, 'volume' => null, 'voice' => 'xx_XX-made-up-high'])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/voice-sounds/hear', ['voice' => '../../etc'])->assertStatus(422);
    }

    public function test_the_room_sets_speed_and_volume_and_the_person_wins(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $room = $this->roomWithMicrophone($ann, $keyId);

        $bob = $this->person('bob@example.test');
        $this->actingAs($bob)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => true, 'speak_confirmations' => false, 'speed' => 'slower'])->assertStatus(403);
        $this->actingAs($ann)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => true, 'speak_confirmations' => false, 'speed' => 'slower', 'volume' => 80])->assertOk()
            ->assertJson(['rooms' => [['id' => $room, 'speed' => 'slower', 'volume' => 80]], 'speech' => ['rooms_ready' => true]]);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()
            ->assertJson(['speech_style' => ['speed' => 'slower', 'length_scale' => 1.15, 'volume' => 80]]);

        // The two sound choices alone keep the room's speed.
        $this->actingAs($ann)->putJson("/settings/voice-sounds/rooms/$room", ['sounds' => false, 'speak_confirmations' => false])->assertOk()
            ->assertJson(['rooms' => [['speed' => 'slower', 'volume' => 80]]]);

        $this->actingAs($ann)->putJson('/settings/voice-sounds/speech', ['speed' => 'quicker', 'volume' => null, 'voice' => null])->assertOk();
        $style = $this->postJson('/api/v1/assistant/voice', ['message' => 'lights off'], $h)->assertOk()->json('speech_style');
        $this->assertSame('quicker', $style['speed']);
        $this->assertSame(80, $style['volume']);
        $this->assertArrayNotHasKey('voice', $style);
    }

    public function test_the_page_gives_the_tempo_of_each_speed_against_the_rate_the_service_started_with(): void
    {
        $ann = $this->person('ann@example.test');
        config(['assistant.voice.piper_length_scale' => 0.88]);
        $speeds = collect($this->actingAs($ann)->getJson('/settings/voice-sounds/data')->assertOk()->json('speech.speeds'))->pluck('tempo', 'key')->all();
        $this->assertEqualsWithDelta(1.0, $speeds['quicker'], 0.001);
        $this->assertEqualsWithDelta(0.88 / 0.78, $speeds['quick'], 0.001);
        $this->assertEqualsWithDelta(0.88 / 1.15, $speeds['slower'], 0.001);
    }

    public function test_hear_it_says_the_sample_in_the_chosen_voice(): void
    {
        $ann = $this->person('ann@example.test');
        $tts = $this->fakeSpeech(['en_GB-cori-high']);
        $r = $this->actingAs($ann)->post('/settings/voice-sounds/hear', ['voice' => 'en_US-ryan-high'])->assertOk();
        $this->assertSame('audio/wav', $r->headers->get('Content-Type'));
        $this->assertStringStartsWith('RIFF', $r->getContent());
        $this->actingAs($ann)->post('/settings/voice-sounds/hear', [])->assertOk();
        $this->assertSame(['en_US-ryan-high', null], $tts->voices);

        // A voice the service cannot give yet: a plain refusal, never a broken page.
        $this->actingAs($ann)->postJson('/settings/voice-sounds/hear', ['voice' => 'en_GB-cori-high'])->assertStatus(503);
    }

    public function test_a_satellite_gets_the_box_voice_when_the_named_voice_fails(): void
    {
        $tts = $this->fakeSpeech(['en_GB-cori-high']);
        $wav = app(SatelliteVoice::class)->speak('It is ten past four.', 'en_GB-cori-high');
        $this->assertStringStartsWith('RIFF', $wav);
        $this->assertSame(['en_GB-cori-high', null], $tts->voices);
    }
}
