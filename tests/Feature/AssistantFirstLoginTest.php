<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\NodeAssistant;
use App\Services\Assistant\NodeModelKey;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0519 - the assistant from the first login. The operator gives the node one model and a daily
 * number of requests a person. A new person then gets an answer from that model. With no model the
 * assistant runs set requests and says what is not set up. Only the operator reads or sets the model.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class AssistantFirstLoginTest extends TestCase
{
    private const KEY = 'node-model-key-0123456789';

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
            '2026_12_16_140000_create_node_assistant_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // No model in the node's settings file. The vault needs an application key.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The operator saves the node's model with a daily number of requests. */
    private function shareModel(User $operator, int $daily = 2, bool $enabled = true): void
    {
        $this->actingAs($operator)->postJson('/node/assistant/shared', ['enabled' => $enabled, 'endpoint' => 'http://model.test/v1',
            'model' => 'test-model', 'key' => self::KEY, 'daily_requests' => $daily])->assertOk();
    }

    private function fakeModel(): void
    {
        Http::fake(['model.test/*' => Http::response(['choices' => [['message' => ['content' => 'Hello from the model.']]]])]);
    }

    public function test_a_new_person_gets_an_answer_from_the_node_model(): void
    {
        $op = $this->person('op@example.test', true);
        $new = $this->person('new@example.test');
        $this->shareModel($op);
        $this->fakeModel();

        $reply = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json();
        $this->assertSame('model', $reply['mode']);
        $this->assertSame('Hello from the model.', $reply['text']);
        // The call went to the address the operator gave, with the key from the vault.
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://model.test/v1/chat/completions')
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY) && $request['model'] === 'test-model');
        $this->assertSame(1, app(NodeAssistant::class)->used($new->id));
        // The key is sealed in the vault. The settings row holds only the id of the vault row.
        $row = DB::table('node_assistant_settings')->first();
        $this->assertNotNull($row->secret_id);
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($row));
        $this->assertStringNotContainsString(self::KEY, (string) json_encode(DB::table('user_secrets')->where('id', $row->secret_id)->first()));
        // The one interface for the node-level key gives the same model.
        $this->assertSame(['endpoint' => 'http://model.test/v1', 'model' => 'test-model', 'key' => self::KEY], app(NodeModelKey::class)->model());
    }

    public function test_the_daily_number_applies_to_each_person(): void
    {
        $op = $this->person('op@example.test', true);
        $new = $this->person('new@example.test');
        $other = $this->person('other@example.test');
        $this->shareModel($op, 2);
        $this->fakeModel();

        foreach ([1, 2] as $n) {
            $this->assertSame('model', $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json('mode'));
        }
        // The third request of the day does not reach the model. The answer says why and what still works.
        $third = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json();
        $this->assertSame('router', $third['mode']);
        $this->assertStringContainsString("used today's requests", $third['text']);
        $this->assertStringContainsString('own model key', $third['text']);
        Http::assertSentCount(2);
        $this->assertSame(2, app(NodeAssistant::class)->used($new->id));
        // A set request still runs by phrase.
        $task = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Add a task buy milk'])->assertOk()->json();
        // Lane wj-typed-acts: a typed command runs the task command first, as a spoken one does.
        $this->assertSame('command', $task['mode']);
        $this->assertSame('tasks', $task['tool']);
        // The number is per person: another person still gets the model.
        $this->assertSame('model', $this->actingAs($other)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json('mode'));
        // A count from another day does not hold today's requests back.
        DB::table('node_assistant_usage')->where('user_id', $new->id)->update(['day' => '2000-01-01']);
        $this->assertSame('ok', app(NodeAssistant::class)->admit($new->id));
    }

    public function test_with_no_model_the_set_requests_answer_and_the_rest_says_what_is_missing(): void
    {
        $new = $this->person('new@example.test');
        Http::fake();

        $task = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Add a task buy milk'])->assertOk()->json();
        // Lane wj-typed-acts: a typed command runs the task command first, as a spoken one does.
        $this->assertSame('command', $task['mode']);
        $this->assertSame('tasks', $task['tool']);
        $free = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json();
        $this->assertSame('router', $free['mode']);
        $this->assertStringContainsString('No model is connected to this box', $free['text']);
        Http::assertNothingSent();
        $this->assertNull(app(NodeModelKey::class)->model());
        $this->assertSame('none', app(NodeAssistant::class)->statusFor($new->id)['source']);
    }

    public function test_a_model_the_operator_does_not_share_answers_the_operator_only(): void
    {
        $op = $this->person('op@example.test', true);
        $new = $this->person('new@example.test');
        $this->shareModel($op, 5, false);
        $this->fakeModel();

        $held = $this->actingAs($new)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json();
        $this->assertSame('router', $held['mode']);
        $this->assertStringContainsString('does not share a model', $held['text']);
        // A guest turn on a shared display does not reach the unshared model either.
        $guest = app(\App\Services\Assistant\AssistantService::class)->reply($new->id, 'Tell me something about tides', [], ['guest_household' => (string) Str::uuid()]);
        $this->assertSame('router', $guest['mode']);
        $this->assertStringContainsString('does not share a model with guests', $guest['text']);
        Http::assertNothingSent();
        $this->assertSame('model', $this->actingAs($op)->postJson('/node/assistant/chat', ['message' => 'Tell me something about tides'])->assertOk()->json('mode'));
        $this->assertFalse(app(NodeAssistant::class)->offersFirstStep());
    }

    public function test_a_person_who_is_not_the_operator_cannot_read_or_set_the_node_key(): void
    {
        $op = $this->person('op@example.test', true);
        $new = $this->person('new@example.test');
        $this->shareModel($op, 3);

        // Reading: the page opens, with no address, no model name and no key.
        $seen = $this->actingAs($new)->getJson('/node/assistant/shared/data')->assertOk()->json();
        $this->assertSame(['ready', 'can_manage', 'enabled', 'model_set', 'daily_requests', 'saved'], array_keys($seen));
        $this->assertFalse($seen['can_manage']);
        $this->assertTrue($seen['model_set']);
        $this->actingAs($new)->get('/node/assistant/shared')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/AssistantShared')
            ->where('can_manage', false)->missing('endpoint')->missing('model')->missing('has_key'));
        // Setting and removing: refused, and nothing changes.
        $this->actingAs($new)->postJson('/node/assistant/shared', ['enabled' => true, 'endpoint' => 'http://other.test/v1', 'model' => 'x', 'key' => 'k', 'daily_requests' => 9])->assertForbidden();
        $this->actingAs($new)->deleteJson('/node/assistant/shared')->assertForbidden();
        $row = DB::table('node_assistant_settings')->first();
        $this->assertSame('http://model.test/v1', $row->endpoint);
        $this->assertSame(3, (int) $row->daily_requests);
        $this->assertSame(1, DB::table('user_secrets')->where('provider', 'node_model')->count());

        // The operator reads the address and that a key is stored. The key itself is never sent back.
        $own = $this->actingAs($op)->getJson('/node/assistant/shared/data')->assertOk();
        $own->assertJson(['can_manage' => true, 'endpoint' => 'http://model.test/v1', 'model' => 'test-model', 'has_key' => true]);
        $this->assertStringNotContainsString(self::KEY, $own->getContent());
        // The operator removes the model: the vault row goes with it.
        $this->actingAs($op)->deleteJson('/node/assistant/shared')->assertOk()->assertJson(['model_set' => false, 'has_key' => false]);
        $this->assertSame(0, DB::table('user_secrets')->where('provider', 'node_model')->count());
        $this->assertNull(app(NodeModelKey::class)->model());
    }

    public function test_the_first_login_step_shows_the_status_and_is_finished_once(): void
    {
        $op = $this->person('op@example.test', true);
        $new = $this->person('new@example.test');

        // Before the operator saves anything, the page says that no model is set up.
        $this->actingAs($new)->get('/node/assistant/start')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/AssistantStart')
            ->where('status.source', 'none')->where('finished', false)->has('examples', 3));
        // W-0776: a node with no saved setting offers the step, the same as summary() reads it enabled.
        $this->assertTrue(app(NodeAssistant::class)->offersFirstStep());
        $this->assertFalse(app(NodeAssistant::class)->isSetUp());

        $this->shareModel($op, 4);
        $this->assertTrue(app(NodeAssistant::class)->offersFirstStep());
        $this->actingAs($new)->get('/node/assistant/start')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/AssistantStart')
            ->where('status.source', 'node')->where('status.daily_requests', 4)->where('status.used', 0)->where('finished', false));

        $this->actingAs($new)->postJson('/node/assistant/start/done')->assertOk()->assertJson(['finished' => true]);
        $this->assertTrue(app(NodeAssistant::class)->firstStepDone($new->id));
        $this->assertFalse(app(NodeAssistant::class)->firstStepDone($op->id));
        $this->actingAs($new)->get('/node/assistant/start')->assertInertia(fn (Assert $p) => $p->where('finished', true));
    }

    public function test_the_operator_must_give_an_address_and_a_model_name_together(): void
    {
        $op = $this->person('op@example.test', true);

        $this->actingAs($op)->postJson('/node/assistant/shared', ['enabled' => true, 'endpoint' => 'http://model.test/v1', 'model' => '', 'key' => '', 'daily_requests' => 5])
            ->assertStatus(422)->assertJsonValidationErrors('model');
        $this->actingAs($op)->postJson('/node/assistant/shared', ['enabled' => true, 'endpoint' => 'ftp://model.test', 'model' => 'm', 'key' => '', 'daily_requests' => 5])
            ->assertStatus(422)->assertJsonValidationErrors('endpoint');
        $this->assertSame(0, DB::table('node_assistant_settings')->count());
        // The choice alone can be saved before a model exists.
        $this->actingAs($op)->postJson('/node/assistant/shared', ['enabled' => true, 'endpoint' => '', 'model' => '', 'key' => '', 'daily_requests' => 5])
            ->assertOk()->assertJson(['saved' => true, 'model_set' => false, 'daily_requests' => 5]);
    }
}
