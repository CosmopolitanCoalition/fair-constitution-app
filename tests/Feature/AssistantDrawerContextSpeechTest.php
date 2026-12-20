<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Node\NodeChoices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0524. The drawer's context and its read-aloud button.
 *
 * The one item in front (a task, an event or a contact) goes with the drawer's turn, and the model
 * reads its kind, id and name. The bill in front is ThisItemTest (W-0598). The approval card inside
 * the drawer is AssistantDrawerApprovalTest. Speech to text in the browser is useAssistant.test.mjs.
 *
 * Here: the read-aloud address answers a WAV from the box's speech service, in the voice of the
 * language of the screens. A box with no speech service answers 503 and a language with no box
 * voice answers 409, so the drawer reads with the browser's own voice. The speech service is a double.
 */
class AssistantDrawerContextSpeechTest extends TestCase
{
    /** @var list<array{text: string, voice: ?string}> what the speech service was asked */
    private array $said = [];

    /** @var list<array<string, mixed>> what the model received */
    private array $asked = [];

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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $said = &$this->said;
        $this->app->instance(Synthesizer::class, new class($said) implements Synthesizer
        {
            public function __construct(private array &$said) {}

            public function synthesize(string $text): array
            {
                return $this->synthesizeVoice($text, null);
            }

            public function synthesizeVoice(string $text, ?string $voice): array
            {
                $this->said[] = ['text' => $text, 'voice' => $voice];

                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    public function test_the_task_event_or_contact_in_front_reaches_the_model_with_the_turn(): void
    {
        $u = $this->person('a@example.org');
        app(NodeChoices::class)->put($u->id, 'stores', ['stores' => ['tasks' => ['assistant' => ['read']], 'calendar' => ['assistant' => ['read']], 'contacts' => ['assistant' => ['read']]]]);
        $task = $this->row('personal_tasks', ['user_id' => $u->id, 'title' => 'Renew the passport', 'status' => 'open']);
        $cal = $this->row('personal_calendars', ['user_id' => $u->id, 'name' => 'Home']);
        $event = $this->row('personal_events', ['user_id' => $u->id, 'calendar_id' => $cal, 'title' => 'Dentist', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $contact = $this->row('crm_contacts', ['user_id' => $u->id, 'name' => 'Sam Rivera']);
        config(['assistant.endpoint' => 'http://model.example.org/v1', 'assistant.model' => 'test-model']);
        Http::fake(function (OutRequest $r) {
            $this->asked[] = $r->data();

            return Http::response(['choices' => [['message' => ['content' => 'Noted.']]]]);
        });

        foreach ([['task', $task, 'Renew the passport', '/workspace/tasks'], ['event', $event, 'Dentist', '/workspace/calendar'], ['contact', $contact, 'Sam Rivera', '/workspace/contacts']] as [$kind, $id, $name, $path]) {
            $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'What about this one?',
                'screen' => ['path' => $path, 'title' => ucfirst($kind), 'text' => '', 'item' => ['kind' => $kind, 'id' => $id]]])->assertOk()->assertJsonPath('text', 'Noted.');
            $system = (string) (end($this->asked)['messages'][0]['content'] ?? '');
            $this->assertStringContainsString("The one item in front of the person is a $kind (id $id)", $system);
            $this->assertStringContainsString("<item>$name</item>", $system);
        }

        // An item of another person is not named to the model.
        $other = $this->person('b@example.org');
        $theirs = $this->row('personal_tasks', ['user_id' => $other->id, 'title' => 'Private errand', 'status' => 'open']);
        $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => 'What about this one?',
            'screen' => ['path' => '/workspace/tasks', 'title' => 'Tasks', 'text' => '', 'item' => ['kind' => 'task', 'id' => $theirs]]])->assertOk();
        $this->assertStringNotContainsString('Private errand', json_encode(end($this->asked)));
        $this->assertStringNotContainsString('The one item in front', (string) (end($this->asked)['messages'][0]['content'] ?? ''));
    }

    public function test_a_reply_is_read_aloud_in_the_box_voice_on_request(): void
    {
        $u = $this->person('a@example.org');
        $wav = $this->actingAs($u)->post('/node/assistant/speak', ['text' => "You have  two tasks.\nThe first is due today.", 'lang' => 'en']);
        $wav->assertOk()->assertHeader('Content-Type', 'audio/wav');
        $this->assertStringStartsWith('RIFF', (string) $wav->getContent());
        $this->assertSame('You have two tasks. The first is due today.', $this->said[0]['text']);

        // Nothing to read, and a text past the limit, are refused before the speech service is asked.
        $this->actingAs($u)->postJson('/node/assistant/speak', ['text' => '   '])->assertStatus(422);
        $this->actingAs($u)->postJson('/node/assistant/speak', ['text' => str_repeat('a', 2001)])->assertStatus(422);
        $this->assertCount(1, $this->said);
    }

    public function test_the_drawer_falls_back_to_the_browser_voice_when_the_box_has_none(): void
    {
        $u = $this->person('a@example.org');
        // A speech service that takes no named voice cannot say another language: 409 with a plain line.
        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
        $this->actingAs($u)->postJson('/node/assistant/speak', ['text' => 'Guten Tag.', 'lang' => 'de'])->assertStatus(409)->assertJsonPath('no_voice', true);

        // A box whose speech service does not answer says so with 503.
        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                throw new \RuntimeException('no speech service');
            }
        });
        $this->actingAs($u)->postJson('/node/assistant/speak', ['text' => 'Hello.'])->assertStatus(503);
    }

    public function test_only_a_signed_in_person_has_the_read_aloud_address(): void
    {
        $this->postJson('/node/assistant/speak', ['text' => 'Hello.'])->assertUnauthorized();
        $this->assertSame([], $this->said);
    }
}
