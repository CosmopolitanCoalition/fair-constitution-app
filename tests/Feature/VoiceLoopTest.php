<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\ApprovalWindow;
use App\Services\Assistant\Voice\SpeechAccuracy;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Assistant\Voice\Transcriber;
use App\Services\Assistant\Voice\VoiceFailures;
use App\Services\Assistant\Voice\WavFile;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * W-0551 - voice loop quality.
 *
 * After an approval question the next yes or no needs no wake word, inside a short window and only
 * from the same listening session and key. Words without the wake word outside such a window run
 * nothing. The display shows the microphone open only while it records, closed after an answer, and
 * a loop that stopped reporting as not running. Every failure has one plain sentence that says
 * what to do. The accuracy measure reads synthetic test phrases through a faked speech to text.
 * Runs on the sqlite fixture connection with a minimal users table. No device and no service is used.
 */
class VoiceLoopTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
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
            '2026_12_27_160000_create_voice_accuracy_runs'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the fixture: the assistant answers from its own phrase router.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.voice.approval_window_s' => 8]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            File::deleteDirectory($this->tmp);
        }
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array{0: array<string, string>, 1: string} the request headers of a voice key and the key's id */
    private function voiceKey(User $u): array
    {
        $k = ApiKeys::issue($u->id, 'room', ['assistant:voice']);

        return [['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'], (string) $k['id']];
    }

    private function approval(User $u, string $risk = 'normal'): string
    {
        return (string) app(Approvals::class)->create($u->id, ['kind' => 'tool', 'title' => 'Run: Add a task', 'risk' => $risk])->id;
    }

    private function approvalStatus(string $id): string
    {
        return (string) DB::table('assistant_approvals')->where('id', $id)->value('status');
    }

    public function test_a_yes_inside_the_window_decides_the_approval_without_the_wake_word(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $id = $this->approval($ann);
        $this->assertSame(8, app(ApprovalWindow::class)->open($ann->id, 'sess-one', $keyId, $id, 'That needs your approval.'));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'Yes.', 'session' => 'sess-one', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['mode' => 'decision', 'speech' => 'Approved.', 'follow' => false]);
        $this->assertSame('approved', $this->approvalStatus($id));
        $this->assertSame('voice', DB::table('assistant_approvals')->where('id', $id)->value('decided_via'));

        // One answer closes the window: a second yes without the wake word runs nothing.
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-one', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['mode' => 'ignored', 'speech' => '']);
    }

    /** The words of the window are lists of the person's language (window_yes, window_no): "sí" and "no lo hagas" decide, "vale" does not. */
    public function test_the_window_hears_a_yes_and_a_no_in_spanish_and_no_weak_word(): void
    {
        app()->setLocale('es');
        $ann = $this->person('ann@example.test');
        [, $keyId] = $this->voiceKey($ann);
        $window = app(ApprovalWindow::class);
        foreach (['¡Sí!' => 'approved', 'apruébalo' => 'approved', 'No, gracias.' => 'rejected', 'no lo hagas' => 'rejected'] as $words => $status) {
            $id = $this->approval($ann);
            $window->open($ann->id, 'sess-one', $keyId, $id, 'Esto necesita su aprobación.');
            foreach (['vale', 'claro', 'bueno', 'ok', 'si no'] as $weak) {
                $this->assertNull($window->answer($ann->id, 'sess-one', $keyId, $weak), $weak);
            }
            $this->assertSame('pending', $this->approvalStatus($id));
            $this->assertNotNull($window->answer($ann->id, 'sess-one', $keyId, $words), $words);
            $this->assertSame($status, $this->approvalStatus($id), $words);
        }
    }

    public function test_a_no_inside_the_window_rejects_and_a_high_risk_yes_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        $window = app(ApprovalWindow::class);

        $id = $this->approval($ann);
        $window->open($ann->id, 'sess-one', $keyId, $id, 'That needs your approval.');
        $this->postJson('/api/v1/assistant/voice', ['message' => 'no', 'session' => 'sess-one', 'wakeless' => true], $h)->assertOk()->assertJson(['speech' => 'Rejected.']);
        $this->assertSame('rejected', $this->approvalStatus($id));

        $high = $this->approval($ann, 'high');
        $window->open($ann->id, 'sess-two', $keyId, $high, 'That needs your approval.');
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes please', 'session' => 'sess-two', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['speech' => 'That one is high risk. Approve it on the screen.']);
        $this->assertSame('pending', $this->approvalStatus($high));
    }

    /**
     * Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a form filing asked for by
     * voice is read back, and a clear yes in the window of that session and key files it. "Okay" is
     * not a clear yes. The card stays pending until the clear yes.
     */
    public function test_a_form_filing_is_read_back_and_only_a_clear_yes_of_the_same_session_and_key_approves_it(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        [$other] = $this->voiceKey($ann);
        $make = function () use ($ann): string {
            $id = (string) app(Approvals::class)->create($ann->id, ['kind' => 'tool', 'title' => 'Run: File a form', 'risk' => 'high',
                'detail' => "Form: Petition Signature (F-IND-010)\nFiled by: you, in your own name.\nPetition: 0b6f8a52-3c1d-4e7f-9a10-5d2c7e8f9a01"])->id;
            DB::table('assistant_approvals')->where('id', $id)->update(['tool' => 'frm_file_form', 'tool_args' => '{}']);

            return $id;
        };
        $id = $make();
        $this->mock(AssistantService::class, function ($m) use (&$id) {
            $m->shouldReceive('reply')->andReturnUsing(function () use (&$id) {
                return [
                    'text' => 'That needs your approval. It is waiting on your screen. You can also say approve or reject.',
                    'mode' => 'model', 'tool' => 'frm_file_form', 'denied' => 'approval-pending',
                    'approval' => ['id' => $id, 'title' => 'Run: File a form', 'detail' => null, 'risk' => 'high', 'expires_at' => (string) now()->addMinutes(30)],
                ];
            });
            $m->shouldReceive('runApproved')->andReturn('Filed: Petition Signature.');
        });

        // The answer is the read-back, and the window opens for the yes.
        $asked = $this->postJson('/api/v1/assistant/voice', ['message' => 'sign the library petition', 'session' => 'sess-one'], $h)->assertOk()->json();
        $this->assertSame('I am ready to do this: File a form. Form: Petition Signature. Filed by: you, in your own name. Petition: the item you named. Shall I do it?', $asked['speech']);
        $this->assertSame(8, $asked['approval_window']);
        // The room falls quiet after the read-back. Then: another key, and a word that is not a clear yes.
        $this->travel(12)->seconds();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-one', 'wakeless' => true], $other)->assertOk()->assertJson(['mode' => 'ignored']);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'okay', 'session' => 'sess-one', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['speech' => 'I did not hear a clear answer for that one. Nothing was done.']);
        $this->assertSame('pending', $this->approvalStatus($id));
        // The clear yes, said to the box with the wake word: approved by voice, and the tool files.
        $this->travel(10)->seconds();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'Yes.', 'session' => 'sess-two'], $h)
            ->assertOk()->assertJson(['mode' => 'decision', 'speech' => 'Approved. Filed: Petition Signature.']);
        $this->assertSame(['approved', 'voice'], [$this->approvalStatus($id), DB::table('assistant_approvals')->where('id', $id)->value('decided_via')]);

        // A second filing: the clear yes inside the window approves it with no wake word. A no rejects a third.
        $id = $make();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'sign the park petition', 'session' => 'sess-three'], $h)->assertOk()->assertJson(['approval_window' => 8]);
        $this->travel(12)->seconds();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-three', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['mode' => 'decision', 'speech' => 'Approved. Filed: Petition Signature.']);
        $this->assertSame('voice', DB::table('assistant_approvals')->where('id', $id)->value('decided_via'));
        $id = $make();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'sign the school petition', 'session' => 'sess-four'], $h)->assertOk();
        $this->travel(12)->seconds();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'no', 'session' => 'sess-four', 'wakeless' => true], $h)->assertOk()->assertJson(['speech' => 'Rejected.']);
        $this->assertSame('rejected', $this->approvalStatus($id));
    }

    public function test_words_from_another_session_another_key_or_after_the_window_are_ignored(): void
    {
        $ann = $this->person('ann@example.test');
        [$h, $keyId] = $this->voiceKey($ann);
        [$other] = $this->voiceKey($ann);
        $id = $this->approval($ann);
        app(ApprovalWindow::class)->open($ann->id, 'sess-one', $keyId, $id, 'That needs your approval.');

        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-other', 'wakeless' => true], $h)->assertOk()->assertJson(['mode' => 'ignored']);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-one', 'wakeless' => true], $other)->assertOk()->assertJson(['mode' => 'ignored']);
        // Other words inside the window are not an answer.
        $this->postJson('/api/v1/assistant/voice', ['message' => 'what is the weather', 'session' => 'sess-one', 'wakeless' => true], $h)->assertOk()->assertJson(['mode' => 'ignored']);
        $this->assertSame('pending', $this->approvalStatus($id));

        // "That needs your approval." is given six seconds to be said. Eight more seconds to answer, then the window is shut.
        $this->travel(15)->seconds();
        $this->postJson('/api/v1/assistant/voice', ['message' => 'yes', 'session' => 'sess-one', 'wakeless' => true], $h)->assertOk()->assertJson(['mode' => 'ignored']);
        $this->assertSame('pending', $this->approvalStatus($id));
    }

    public function test_words_without_the_wake_word_and_no_window_run_nothing_and_keep_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story', 'session' => 'sess-one', 'wakeless' => true], $h)
            ->assertOk()->assertJson(['mode' => 'ignored', 'speech' => '', 'follow' => false]);
        $this->assertSame(0, DB::table('assistant_messages')->where('user_id', $ann->id)->count());
    }

    public function test_an_approval_question_opens_the_window_for_that_session_only(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $id = $this->approval($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn([
            'text' => 'That needs your approval. It is waiting on your screen. You can also say approve or reject.',
            'mode' => 'router', 'tool' => 'tasks', 'denied' => 'approval-pending',
            'approval' => ['id' => $id, 'title' => 'Run: Add a task', 'detail' => null, 'risk' => 'normal', 'expires_at' => (string) now()->addMinutes(30)],
        ]));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story', 'session' => 'sess-one'], $h)
            ->assertOk()->assertJson(['approval_window' => 8, 'follow' => false, 'fault' => null]);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'no', 'session' => 'sess-two', 'wakeless' => true], $h)->assertOk()->assertJson(['mode' => 'ignored']);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'no', 'session' => 'sess-one', 'wakeless' => true], $h)->assertOk()->assertJson(['speech' => 'Rejected.']);
        $this->assertSame('rejected', $this->approvalStatus($id));
    }

    public function test_an_approval_question_without_a_session_opens_no_window(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $id = $this->approval($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn([
            'text' => 'That needs your approval.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'approval-pending', 'approval' => ['id' => $id],
        ]));
        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story'], $h)->assertOk()->assertJson(['approval_window' => 0]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function failedReplies(): array
    {
        return [
            'model down' => [['text' => 'The assistant model did not answer. Try again in a moment.', 'mode' => 'error', 'tool' => null, 'denied' => null], 'model_down'],
            'tool switched off' => [['text' => 'You switched that tool off.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'switched-off'], 'tool_refused'],
            'tool forbidden by the node' => [['text' => 'This box does not allow that tool.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'node-forbids'], 'tool_refused'],
            'no right on the store' => [['text' => 'You have not given the assistant that right on this store.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'missing-right:write'], 'no_permission'],
            'role not held' => [['text' => 'You do not hold the role that this needs right now.', 'mode' => 'router', 'tool' => 'tasks', 'denied' => 'role-not-held'], 'no_permission'],
        ];
    }

    #[DataProvider('failedReplies')]
    public function test_each_failure_of_the_node_is_said_in_one_sentence_with_what_to_do(array $reply, string $code): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn($reply));

        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story', 'session' => 'sess-one'], $h)
            ->assertOk()->assertJson(['fault' => $code, 'fault_text' => VoiceFailures::sentence($code), 'speech' => VoiceFailures::sentence($code), 'follow' => false]);
    }

    public function test_a_model_answer_keeps_its_words_and_an_ordinary_answer_is_no_failure(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->mock(AssistantService::class, fn ($m) => $m->shouldReceive('reply')->andReturn(
            ['text' => 'I cannot add that task, because you switched the tool off.', 'mode' => 'model', 'tool' => 'tasks', 'denied' => 'switched-off']));
        $this->postJson('/api/v1/assistant/voice', ['message' => 'tell me a story'], $h)
            ->assertOk()->assertJson(['fault' => 'tool_refused', 'speech' => 'I cannot add that task, because you switched the tool off.']);

        $this->assertNull(VoiceFailures::fromReply(['text' => 'Done.', 'mode' => 'router', 'denied' => null]));
        $this->assertNull(VoiceFailures::fromReply(['text' => 'Wait.', 'mode' => 'router', 'denied' => 'approval-pending']));
    }

    public function test_every_failure_sentence_is_one_plain_sentence_and_matches_the_loop_and_the_display(): void
    {
        $loop = (string) file_get_contents(base_path('voice-assistant/statecraft_voice/failures.py'));
        $en = json_decode((string) file_get_contents(base_path('resources/js/i18n/locales/en/c_personal.json')), true);
        foreach (VoiceFailures::SENTENCES as $code => $text) {
            $this->assertSame(1, substr_count($text, '.'), $code);
            $this->assertStringEndsWith('.', $text, $code);
            $this->assertStringContainsString(', so ', $text, $code.' says what to do');
            $this->assertStringContainsString('"'.$code.'": "'.$text.'"', $loop, $code.' matches the loop');
            $this->assertSame($text, $en['vlp_fault_'.$code] ?? null, $code.' matches the display');
        }
    }

    public function test_the_display_shows_the_microphone_truthfully(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $voice = fn () => $this->actingAs($ann)->getJson('/workspace/overlay')->assertOk()->json('voice');
        // The clock stands still between the steps, so the seconds left are exact.
        $this->travelTo(now());

        // No loop has reported yet.
        $this->assertSame('none', $voice()['state']);

        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening', 'mic' => 'open'], $h)->assertOk();
        $this->assertSame(['listening', 'open'], [$voice()['state'], $voice()['mic']]);

        // The loop cannot claim an open microphone while it speaks or after the answer.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'speaking', 'mic' => 'open'], $h)->assertOk();
        $this->assertSame(['speaking', 'closed'], [$voice()['state'], $voice()['mic']]);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle'], $h)->assertOk();
        $this->assertSame(['idle', 'closed'], [$voice()['state'], $voice()['mic']]);

        // The yes or no window shows its seconds and closes by itself when they run out.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'waiting', 'window' => 8], $h)->assertOk();
        $v = $voice();
        $this->assertSame(['waiting', 'open', 8], [$v['state'], $v['mic'], $v['left']]);
        $this->assertSame('listening', $this->actingAs($ann)->getJson('/workspace/overlay')->json('presence.state'));
        $this->travel(9)->seconds();
        $this->assertSame(['idle', 'closed'], [$voice()['state'], $voice()['mic']]);

        // A missing microphone stays shown, with its sentence.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'error', 'mic' => 'none', 'fault' => 'no_mic', 'reply' => VoiceFailures::sentence('no_mic')], $h)->assertOk();
        $v = $voice();
        $this->assertSame(['error', 'none', 'no_mic', VoiceFailures::sentence('no_mic')], [$v['state'], $v['mic'], $v['fault'], $v['fault_text']]);

        // Another failure stays shown for a short time after the loop goes back to idle, then it is gone.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'error', 'fault' => 'stt_down'], $h)->assertOk();
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle'], $h)->assertOk();
        $this->assertSame('stt_down', $voice()['fault']);
        $this->travel(31)->seconds();
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle'], $h)->assertOk();
        $this->assertNull($voice()['fault']);

        // A loop that stopped reporting is shown as not running, never as listening.
        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening'], $h)->assertOk();
        $this->travel(80)->seconds();
        $this->assertSame(['offline', 'closed'], [$voice()['state'], $voice()['mic']]);

        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening', 'fault' => 'not_a_code'], $h)->assertStatus(422);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'listening', 'mic' => 'maybe'], $h)->assertStatus(422);
    }

    public function test_a_repeat_of_the_state_keeps_the_loop_live_and_leaves_the_words_panel_alone(): void
    {
        $ann = $this->person('ann@example.test');
        [$h] = $this->voiceKey($ann);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'speaking', 'heard' => 'what time is it', 'reply' => 'It is noon.'], $h)->assertOk();
        $before = app(Approvals::class)->presence((string) $ann->id);

        $this->travel(60)->seconds();
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle', 'beat' => true], $h)->assertOk();
        $v = $this->actingAs($ann)->getJson('/workspace/overlay')->assertOk()->json('voice');
        $this->assertSame(['idle', 'closed', true], [$v['state'], $v['mic'], $v['live']]);
        $after = app(Approvals::class)->presence((string) $ann->id);
        $this->assertSame([$before['state'], $before['at'], $before['reply']], [$after['state'], $after['at'], $after['reply']]);
    }

    /** Writes a test phrase list and its WAV files. The audio bytes carry the phrase id, so the fake can tell them apart. */
    private function phrases(array $list, bool $audio = true): string
    {
        $this->tmp = storage_path('framework/testing/vlp-'.Str::random(8));
        File::ensureDirectoryExists($this->tmp.'/audio');
        file_put_contents($this->tmp.'/phrases.json', json_encode(array_map(fn ($id, $text) => ['id' => $id, 'text' => $text], array_keys($list), $list)));
        if ($audio) {
            foreach (array_keys($list) as $id) {
                file_put_contents($this->tmp.'/audio/'.$id.'.wav', WavFile::bytes(str_pad($id, 64, "\0"), 16000, 2, 1));
            }
        }

        return $this->tmp;
    }

    private function fakeTranscriber(array $heard): Transcriber
    {
        return new class($heard) implements Transcriber
        {
            public function __construct(private array $heard) {}

            public function transcribe(string $pcm, int $rate, int $width, int $channels): string
            {
                $id = rtrim($pcm, "\0");
                if (! array_key_exists($id, $this->heard) || $this->heard[$id] === null) {
                    throw new \RuntimeException('speech to text did not answer');
                }

                return $this->heard[$id];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    public function test_the_measure_command_stores_the_share_of_words_heard_right_and_the_system_page_shows_it(): void
    {
        $dir = $this->phrases(['timer_ten' => 'Set a timer for ten minutes', 'lights_on' => 'Turn on the kitchen lights', 'answer_yes' => 'Yes']);
        // "10" counts as "ten". "kitchen" heard as "chicken" is one wrong word of twelve.
        $this->app->instance(Transcriber::class, $this->fakeTranscriber(['timer_ten' => 'Set a timer for 10 minutes.', 'lights_on' => 'Turn on the chicken lights.', 'answer_yes' => 'Yes.']));

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->getJson('/node/health/voice-accuracy')->assertOk()->assertJson(['accuracy' => null]);

        $this->artisan('voice:measure-accuracy', ['--dir' => $dir])->assertExitCode(0);
        $row = DB::table(SpeechAccuracy::TABLE)->first();
        $this->assertSame([3, 0, 12, 1], [(int) $row->phrases, (int) $row->failed, (int) $row->words, (int) $row->errors]);
        $this->assertEqualsWithDelta(91.67, (float) $row->accuracy, 0.01);

        $r = $this->actingAs($ann)->getJson('/node/health/voice-accuracy')->assertOk();
        $this->assertEqualsWithDelta(91.67, $r->json('accuracy.accuracy'), 0.01);
        $this->assertNotEmpty($r->json('accuracy.measured_at'));
        $this->assertSame(3, $r->json('accuracy.phrases'));
    }

    public function test_the_measure_counts_a_phrase_it_could_not_read_and_stores_nothing_when_none_was_read(): void
    {
        $dir = $this->phrases(['answer_yes' => 'Yes', 'answer_no' => 'No']);
        $this->app->instance(Transcriber::class, $this->fakeTranscriber(['answer_yes' => 'yes', 'answer_no' => null]));
        $this->artisan('voice:measure-accuracy', ['--dir' => $dir])->assertExitCode(1);
        $row = DB::table(SpeechAccuracy::TABLE)->first();
        $this->assertSame([2, 1, 1], [(int) $row->phrases, (int) $row->failed, (int) $row->errors]);

        DB::table(SpeechAccuracy::TABLE)->delete();
        $this->app->instance(Transcriber::class, $this->fakeTranscriber(['answer_yes' => null, 'answer_no' => null]));
        $this->artisan('voice:measure-accuracy', ['--dir' => $dir])->assertExitCode(1);
        $this->assertSame(0, DB::table(SpeechAccuracy::TABLE)->count());
    }

    public function test_make_writes_synthetic_test_audio_with_the_speech_output_and_skips_what_exists(): void
    {
        $dir = $this->phrases(['answer_yes' => 'Yes', 'answer_no' => 'No'], false);
        $said = new \ArrayObject;
        $this->app->instance(Synthesizer::class, new class($said) implements Synthesizer
        {
            public function __construct(private \ArrayObject $said) {}

            public function synthesize(string $text): array
            {
                $this->said[] = $text;

                return ['pcm' => str_repeat("\1\0", 2205), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
        $made = app(SpeechAccuracy::class)->make(app(Synthesizer::class), $dir);
        $this->assertSame(['answer_yes', 'answer_no'], $made);
        $this->assertSame(['Yes', 'No'], $said->getArrayCopy());
        $wav = WavFile::read($dir.'/audio/answer_yes.wav');
        $this->assertSame([22050, 2, 1, 4410], [$wav['rate'], $wav['width'], $wav['channels'], strlen($wav['pcm'])]);
        $this->assertSame([], app(SpeechAccuracy::class)->make(app(Synthesizer::class), $dir), 'audio that exists is kept');
    }

    public function test_the_word_error_count(): void
    {
        $this->assertSame(0, SpeechAccuracy::errors(SpeechAccuracy::words('Set a timer for ten minutes'), SpeechAccuracy::words('set a timer for 10 minutes.')));
        $this->assertSame(1, SpeechAccuracy::errors(['a', 'b', 'c'], ['a', 'c']));
        $this->assertSame(2, SpeechAccuracy::errors(['a', 'b'], ['x', 'b', 'y']));
        $this->assertSame(3, SpeechAccuracy::errors(['a', 'b', 'c'], []));
        $this->assertSame(['turn', 'on', 'the', 'lights'], SpeechAccuracy::words('Turn on, the lights!'));
    }

    public function test_the_repository_phrase_list_is_valid(): void
    {
        $list = app(SpeechAccuracy::class)->phrases(base_path('voice-assistant/testphrases'));
        $this->assertGreaterThanOrEqual(10, count($list));
        $this->assertSame(count($list), count(array_unique(array_column($list, 'id'))));
    }
}
