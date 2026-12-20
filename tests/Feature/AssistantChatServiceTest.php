<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantKeyset;
use App\Services\Node\NodeChoices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0523. The assistant chat service behind the drawer.
 *
 * One drawer turn, end to end: the drawer posts the words and the page in front to the node.
 * The brain router picks the tier (the person's own local model, the node's model, or the built-in
 * rules). The context pack holds only what the person allows: the tools of permitted stores and the
 * page in front. The chosen brain answers. The usage of the turn is stored on the conversation.
 * The reply comes back to the drawer with the name of what answered it. No stub sentence is left.
 * Runs on the sqlite fixture connection with a minimal users table. The model is an HTTP fake.
 */
class AssistantChatServiceTest extends TestCase
{
    /** @var list<array<string, mixed>> what each model endpoint received */
    private array $asked = [];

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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_16_130000_create_assistant_keyset', '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // Each model endpoint answers one plain sentence that names itself, with the token counts of the turn.
        Http::fake(function (OutRequest $r) {
            $this->asked[] = ['url' => $r->url(), 'body' => $r->data()];
            $who = str_contains($r->url(), 'local.example.org') ? 'local' : 'node';

            return Http::response(['choices' => [['message' => ['content' => "Answer from the $who model."]]],
                'usage' => ['prompt_tokens' => 321, 'completion_tokens' => 45]]);
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'A', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The person's own self-hosted model (no key). */
    private function localModel(User $u): void
    {
        DB::table('user_integrations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => 'local_model',
            'config' => json_encode(['endpoint' => 'http://local.example.org/v1', 'model' => 'small-local']),
            'secret_id' => null, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function turn(User $u, string $words): array
    {
        return $this->actingAs($u)->postJson('/node/assistant/chat', [
            'message' => $words, 'channel' => 'typed', 'device' => ['id' => 'desk-1', 'kind' => 'desktop'],
            'screen' => ['path' => '/workspace/tasks', 'title' => 'Tasks', 'text' => 'Buy milk', 'trail' => ['/workspace']],
        ])->assertOk()->json();
    }

    /** @return list<string> the tool names the model was offered on its last call */
    private function offeredTools(): array
    {
        $last = end($this->asked);

        return array_map(fn ($t) => (string) ($t['function']['name'] ?? ''), (array) ($last['body']['tools'] ?? []));
    }

    public function test_with_no_model_the_rules_answer_and_no_stub_sentence_is_left(): void
    {
        $ann = $this->person('ann@example.org');
        app(NodeChoices::class)->put($ann->id, 'stores', ['stores' => ['tasks' => ['assistant' => ['read', 'write']]]]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'title' => 'Buy milk', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $reply = $this->turn($ann, 'What are my tasks?');
        // The rules tier ran a real tool on the person's own store. No model was asked.
        $this->assertSame('rules', $reply['answered_by']);
        $this->assertSame('tasks', $reply['tool']);
        $this->assertStringContainsString('Buy milk', $reply['text']);
        $this->assertSame([], $this->asked);
        $this->assertStringNotContainsStringIgnoringCase('not connected', $reply['text']);
        // The turn and its answer are stored on the node.
        $this->assertSame(2, DB::table('assistant_messages')->where('user_id', $ann->id)->count());

        // The drawer itself has no fixed "not connected" sentence any more.
        $drawer = (string) file_get_contents(resource_path('js/Components/Node/AssistantDrawer.vue'));
        $this->assertStringNotContainsString('Not connected yet', $drawer);
    }

    public function test_the_router_picks_the_tier_builds_the_context_pack_calls_the_brain_and_stores_usage(): void
    {
        $ann = $this->person('ann@example.org');
        // Ann allows tasks only. The calendar is not allowed.
        app(NodeChoices::class)->put($ann->id, 'stores', ['stores' => ['tasks' => ['assistant' => ['read', 'write']], 'calendar' => ['assistant' => []]]]);

        // Tier 1: the node's shared model is the only model.
        config(['assistant.endpoint' => 'http://node.example.org/v1', 'assistant.model' => 'node-model']);
        $reply = $this->turn($ann, 'Summarize this page');
        $this->assertSame('Answer from the node model.', $reply['text']);
        $this->assertSame(['model', 'node', 'node-model'], [$reply['mode'], $reply['answered_by'], $reply['answered_model']]);
        $this->assertCount(1, $this->asked);
        $this->assertStringStartsWith('http://node.example.org/v1', $this->asked[0]['url']);

        // The context pack: the tools of the stores Ann allows, never the calendar tools.
        $tools = $this->offeredTools();
        $this->assertContains('tasks', $tools);
        $this->assertNotContains('agenda', $tools);
        $this->assertNotContains('schedule', $tools);
        // The page in front is in the instructions, marked as content.
        $system = json_encode($this->asked[0]['body']['messages'], JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('(/workspace/tasks)', $system);
        $this->assertStringContainsString('Buy milk', $system);

        // The usage of the turn is stored on the conversation.
        $c = DB::table('assistant_conversations')->where('user_id', $ann->id)->first();
        $this->assertSame([321, 45, 1], [(int) $c->tokens_in, (int) $c->tokens_out, (int) $c->turns]);
        $this->assertSame([321, 45], [(int) $c->last_in_tokens, (int) $c->last_out_tokens]);
        $stored = DB::table('assistant_messages')->where('conversation_id', $c->id)->where('role', 'assistant')->value('body');
        $this->assertSame('Answer from the node model.', $stored);

        // Tier 2: Ann connects her own local model and puts it first in her order of models.
        // It goes before the node's model, with the same context rules.
        $this->localModel($ann);
        app(AssistantKeyset::class)->saveOrder($ann->id, ['self_hosted', 'own_key', 'subkey']);
        $reply = $this->turn($ann, 'And this page again?');
        $this->assertSame('Answer from the local model.', $reply['text']);
        $this->assertSame(['local', 'small-local'], [$reply['answered_by'], $reply['answered_model']]);
        $this->assertStringStartsWith('http://local.example.org/v1', $this->asked[1]['url']);
        $this->assertNotContains('agenda', $this->offeredTools());
        // The second turn adds its usage to the same conversation.
        $c = DB::table('assistant_conversations')->where('id', $c->id)->first();
        $this->assertSame([642, 90, 2], [(int) $c->tokens_in, (int) $c->tokens_out, (int) $c->turns]);

        // Ann switches the calendar on. The next context pack holds the calendar tools.
        app(NodeChoices::class)->put($ann->id, 'stores', ['stores' => ['tasks' => ['assistant' => ['read', 'write']], 'calendar' => ['assistant' => ['read', 'write']]]]);
        $this->turn($ann, 'What is on today?');
        $this->assertContains('agenda', $this->offeredTools());
    }
}
