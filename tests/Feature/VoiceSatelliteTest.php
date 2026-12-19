<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\ApprovalWindow;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\Assistant\Voice\VoiceFailures;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * Lane voice-satellite (W-0726). The node side of a voice satellite: a board that hears the wake
 * word and sends the request to the node as audio, in pieces.
 *
 * Only the key of a paired device is taken, a removed device is refused at once, the pieces are
 * bounded in size, length and sample rate, a good request becomes text and an answer through the
 * same voice path, and the answer becomes a WAV file. The speech engines are faked. The satellite
 * shows on the devices page and is removed there. Runs on the sqlite fixture connection.
 */
class VoiceSatelliteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('screen_acts');
        Schema::dropIfExists('device_pairings');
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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_22_100000_one_conversation_turns',
            '2026_12_22_130000_create_screen_acts', '2026_12_27_180000_device_owner_room_level', '2027_01_06_160000_device_pairings_satellite'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        VoiceConfirm::forget();
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.voice.approval_window_s' => 8,
            'assistant.satellite.chunk_max_bytes' => 4096, 'assistant.satellite.max_seconds' => 1, 'assistant.satellite.rates' => '16000']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * A simulated board pairs by code for $room, the owner approves it for voice, and the board collects its key.
     *
     * @return array{id: string, key: string, key_id: string}
     */
    private function pairBoard(User $owner, string $room = 'Kitchen'): array
    {
        $d = $this->postJson('/api/v1/devices/pair', ['name' => 'Kitchen satellite', 'kind' => 'voice'])->assertStatus(201)->json();
        $this->actingAs($owner)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice', 'room' => $room])->assertStatus(201);
        $key = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('status', 'paired')->json('key');
        $keyId = (string) DB::table('api_keys')->where('key_hash', hash('sha256', $key))->value('id');

        return ['id' => (string) DB::table('device_pairings')->where('api_key_id', $keyId)->value('id'), 'key' => $key, 'key_id' => $keyId];
    }

    /** @return array<string, string> */
    private function bearer(string $key, array $extra = []): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'] + $extra;
    }

    /** Sends one piece of request audio, as the board does. */
    private function piece(string $key, string $utterance, int $seq, string $bytes, int $rate = 16000, array $extra = [])
    {
        $headers = $this->bearer($key, ['Content-Type' => 'application/octet-stream', 'X-Utterance' => $utterance, 'X-Seq' => (string) $seq, 'X-Rate' => (string) $rate] + $extra);

        return $this->call('POST', '/api/v1/assistant/satellite/audio', [], [], [], $this->transformHeadersToServerVars($headers), $bytes);
    }

    /** A fake speech to text that returns $text and keeps the length of the audio it got. */
    private function fakeEars(?string $text, \ArrayObject $got): void
    {
        $this->app->instance(Transcriber::class, new class($text, $got) implements Transcriber
        {
            public function __construct(private ?string $text, private \ArrayObject $got) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $this->got[] = [strlen($pcm), $rate, $width, $channels];
                if ($this->text === null) {
                    throw new RuntimeException('down');
                }

                return $this->text;
            }

            public function name(): string
            {
                return 'fake ears';
            }
        });
    }

    /** A fake text to speech that keeps the texts it said. */
    private function fakeMouth(\ArrayObject $said): void
    {
        $this->app->instance(Synthesizer::class, new class($said) implements Synthesizer
        {
            public function __construct(private \ArrayObject $said) {}

            public function synthesize(string $text): array
            {
                $this->said[] = $text;

                return ['pcm' => str_repeat("\x01\x00", 800), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
    }

    public function test_audio_without_a_key_or_with_a_key_that_is_not_a_paired_device_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $utt = str_repeat('a', 32);
        $this->call('POST', '/api/v1/assistant/satellite/audio', [], [], [], $this->transformHeadersToServerVars(['Accept' => 'application/json', 'X-Utterance' => $utt, 'X-Seq' => '0', 'X-Rate' => '16000']), "\x00\x00")
            ->assertStatus(401);
        // A voice key made by hand on the keys page is not a paired satellite.
        $hand = ApiKeys::issue($ann->id, 'room', ['assistant:voice'])['key'];
        $this->piece($hand, $utt, 0, "\x00\x00")->assertStatus(403);
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($hand))->assertStatus(403);
        // A key without the voice scope is refused before the device check.
        $other = ApiKeys::issue($ann->id, 'notes', ['notes:read'])['key'];
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($other))->assertStatus(403);
    }

    public function test_a_removed_satellite_is_refused_at_once(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($board['key']))->assertOk()->assertJsonPath('room', 'Kitchen');

        $this->actingAs($ann)->deleteJson('/settings/interfaces/devices/'.$board['id'])->assertOk();
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($board['key']))->assertStatus(401);
        $this->piece($board['key'], str_repeat('b', 32), 0, "\x00\x00")->assertStatus(401);
    }

    public function test_the_satellite_is_bound_to_the_room_it_was_paired_for(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann, 'Kitchen');
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($board['key'], ['X-Room' => 'Hall']))->assertStatus(403);
        $this->piece($board['key'], str_repeat('c', 32), 0, "\x00\x00", 16000, ['X-Room' => 'Hall'])->assertStatus(403);
        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($board['key'], ['X-Room' => 'kitchen']))->assertOk()
            ->assertJsonPath('chunk_max_bytes', 4096)->assertJsonPath('max_seconds', 1)->assertJsonPath('rates', [16000])
            ->assertJsonPath('sentences.node_down', VoiceFailures::sentence('node_down'));
    }

    public function test_a_piece_that_is_too_large_a_request_that_is_too_long_and_a_wrong_rate_are_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $utt = str_repeat('d', 32);
        $this->piece($board['key'], $utt, 0, str_repeat("\x00", 4098))->assertStatus(413);
        $this->piece($board['key'], $utt, 0, str_repeat("\x00", 3))->assertStatus(422);
        $this->piece($board['key'], $utt, 0, str_repeat("\x00", 4096), 44100)->assertStatus(422);
        $this->piece($board['key'], 'not-an-id', 0, str_repeat("\x00", 4096))->assertStatus(422);

        // One second at 16 kHz is 32000 bytes. The eighth piece of 4096 bytes passes it.
        for ($i = 0; $i < 7; $i++) {
            $this->piece($board['key'], $utt, $i, str_repeat("\x00", 4096))->assertStatus(202);
        }
        $this->piece($board['key'], $utt, 7, str_repeat("\x00", 4096))->assertStatus(413);
        // The pieces of the refused request are dropped.
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt], $this->bearer($board['key']))->assertStatus(410);

        // A piece out of order drops the request.
        $next = str_repeat('e', 32);
        $this->piece($board['key'], $next, 0, str_repeat("\x00", 100))->assertStatus(202);
        $this->piece($board['key'], $next, 2, str_repeat("\x00", 100))->assertStatus(409);
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $next], $this->bearer($board['key']))->assertStatus(410);

        // The text to speak is bounded too.
        config(['assistant.satellite.speak_max_chars' => 60]);
        $this->postJson('/api/v1/assistant/satellite/speak', ['text' => str_repeat('a', 61)], $this->bearer($board['key']))->assertStatus(422);
    }

    public function test_a_good_request_returns_the_text_the_answer_and_its_speech(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $got = new \ArrayObject;
        $said = new \ArrayObject;
        $this->fakeEars('Yes.', $got);
        $this->fakeMouth($said);
        // An approval question was asked on this board. The next yes, without the wake word, decides it.
        $approval = (string) app(Approvals::class)->create($ann->id, ['kind' => 'tool', 'title' => 'Run: Add a task', 'risk' => 'normal'])->id;
        app(ApprovalWindow::class)->open($ann->id, 'sess-one', $board['key_id'], $approval, 'That needs your approval.');

        $utt = str_repeat('f', 32);
        foreach ([4096, 4096, 1000] as $i => $n) {
            $this->piece($board['key'], $utt, $i, str_repeat("\x02\x00", intdiv($n, 2)))->assertStatus(202);
        }
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt, 'session' => 'sess-one', 'wakeless' => true], $this->bearer($board['key']))
            ->assertOk()->assertJson(['heard' => 'Yes.', 'mode' => 'decision', 'speech' => 'Approved.', 'follow' => false]);
        // The node's engine got the whole request, joined in order, as 16 kHz mono 16-bit audio.
        $this->assertSame([[9192, 16000, 2, 1]], $got->getArrayCopy());
        $this->assertSame('approved', DB::table('assistant_approvals')->where('id', $approval)->value('status'));
        // The pieces are gone once the request is sent.
        $this->assertNull(Cache::get('vst:'.$board['key_id'].':'.$utt.':meta'));
        $this->assertNull(Cache::get('vst:'.$board['key_id'].':'.$utt.':0'));
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt], $this->bearer($board['key']))->assertStatus(410);

        // The board asks for the speech of the answer and gets a WAV file made by the node's engine.
        $wav = $this->postJson('/api/v1/assistant/satellite/speak', ['text' => 'Approved.'], $this->bearer($board['key']))->assertOk();
        $this->assertStringStartsWith('audio/wav', (string) $wav->headers->get('Content-Type'));
        $this->assertStringStartsWith('RIFF', $wav->getContent());
        $this->assertSame(['Approved.'], $said->getArrayCopy());
    }

    public function test_a_request_with_the_wake_word_is_answered_by_the_assistant(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $got = new \ArrayObject;
        $this->fakeEars('Tell me a story.', $got);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['text' => 'Once upon a time there was a node. Shall I go on?', 'mode' => 'router', 'tool' => null, 'denied' => null]));

        $utt = str_repeat('1', 32);
        $this->piece($board['key'], $utt, 0, str_repeat("\x02\x00", 1000))->assertStatus(202);
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt, 'session' => 'sess-two'], $this->bearer($board['key']))
            ->assertOk()->assertJson(['heard' => 'Tell me a story.', 'follow' => true, 'approval_window' => 0])
            ->assertJsonPath('speech', 'Once upon a time there was a node. Shall I go on?');
    }

    public function test_the_answer_names_the_brain_that_answered_and_the_turn_keeps_it(): void
    {
        // Lane wb-turn-model: a satellite turn says which brain answered, and the stored answer keeps it without its words.
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $got = new \ArrayObject;
        $this->fakeEars('What is the capital of France?', $got);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(['text' => 'Paris.', 'mode' => 'program', 'tool' => null, 'denied' => null, 'answered_by' => 'program', 'answered_model' => null]));

        $utt = str_repeat('2', 32);
        $this->piece($board['key'], $utt, 0, str_repeat("\x02\x00", 1000))->assertStatus(202);
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt, 'session' => 'sess-by'], $this->bearer($board['key']))
            ->assertOk()->assertJsonPath('answered_by', 'program')->assertJsonPath('speech', 'Paris.');
        $meta = json_decode((string) DB::table('assistant_messages')->where('user_id', $ann->id)->where('role', 'assistant')->value('meta'), true);
        $this->assertSame(['answered_by' => 'program'], $meta);
    }

    public function test_speech_to_text_that_is_down_is_said_in_one_sentence_and_silence_is_ignored(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $got = new \ArrayObject;
        $this->fakeEars(null, $got);
        $utt = str_repeat('2', 32);
        $this->piece($board['key'], $utt, 0, str_repeat("\x00", 200))->assertStatus(202);
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt], $this->bearer($board['key']))
            ->assertOk()->assertJson(['fault' => 'stt_down', 'speech' => VoiceFailures::sentence('stt_down'), 'heard' => '']);

        $quiet = new \ArrayObject;
        $this->fakeEars('', $quiet);
        $utt = str_repeat('3', 32);
        $this->piece($board['key'], $utt, 0, str_repeat("\x00", 200))->assertStatus(202);
        $this->postJson('/api/v1/assistant/satellite/turn', ['utterance' => $utt], $this->bearer($board['key']))
            ->assertOk()->assertJson(['mode' => 'ignored', 'speech' => '', 'heard' => '']);
    }

    public function test_the_satellite_is_listed_on_the_devices_page_with_its_room_and_removed_there(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann);
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk()->assertJsonPath('devices.0.satellite', false);

        $this->getJson('/api/v1/assistant/satellite/hello', $this->bearer($board['key']))->assertOk();
        $list = $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk();
        $list->assertJsonPath('devices.0.id', $board['id'])->assertJsonPath('devices.0.satellite', true)->assertJsonPath('devices.0.room', 'Kitchen');
        $this->assertNotNull($list->json('devices.0.last_seen_at'));

        $this->actingAs($ann)->deleteJson('/settings/interfaces/devices/'.$board['id'])->assertOk()->assertJsonCount(0, 'devices');
        $this->assertNotNull(DB::table('api_keys')->where('id', $board['key_id'])->value('revoked_at'));
    }

    /**
     * Lane F29-W4: a guided flow by voice from a satellite opens a step that needs a screen on the
     * screen in the satellite's own room (SpokenRoom), found by the room stored on the devices. A
     * room with no screen has none, and a screen that is not online or shows nobody is not used.
     */
    public function test_the_screen_of_a_flow_from_a_satellite_is_the_screen_in_its_own_room(): void
    {
        $ann = $this->person('ann@example.test');
        $board = $this->pairBoard($ann, 'Test room');
        $d = $this->postJson('/api/v1/devices/pair', ['name' => 'Wall screen', 'kind' => 'tv'])->assertStatus(201)->json();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display', 'room' => 'test room'])->assertStatus(201);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('status', 'paired');
        $screen = (string) DB::table('device_pairings')->where('name', 'Wall screen')->value('id');
        $elsewhere = $this->pairBoard($ann, 'Another room');

        $rooms = app(\App\Services\Flows\Spoken\SpokenRoom::class);
        $this->assertSame(['room' => true, 'screen' => $screen], $rooms->of((string) $ann->id, $board['key_id']));
        $this->assertSame(['room' => true, 'screen' => null], $rooms->of((string) $ann->id, $elsewhere['key_id']), 'a room with no screen has none');
        $this->assertSame(['room' => false, 'screen' => null], $rooms->of((string) $ann->id, ''), 'a box in no room');
        $eve = $this->person('eve@example.test');
        $this->assertSame(['room' => false, 'screen' => null], $rooms->of((string) $eve->id, $board['key_id']), 'the key of another person');

        $href = '/flows/add-task?mode=practice';
        $this->assertFalse($rooms->open((string) $ann->id, $screen, $href), 'a screen that is not online opens nothing');
        Cache::put('sts:seen:'.$screen, ['at' => now()->getTimestamp(), 'who' => hash('sha256', 'screen-act-person:'.$eve->id)], 120);
        $this->assertFalse($rooms->open((string) $ann->id, $screen, $href), 'a screen that shows another person opens nothing');
        Cache::put('sts:seen:'.$screen, ['at' => now()->getTimestamp(), 'who' => hash('sha256', 'screen-act-person:'.$ann->id)], 120);
        $this->assertTrue($rooms->open((string) $ann->id, $screen, $href));
        $this->assertSame([[$screen, $href]], DB::table('screen_acts')->get(['device_id', 'href'])->map(fn ($r) => [(string) $r->device_id, (string) $r->href])->all());
    }
}

