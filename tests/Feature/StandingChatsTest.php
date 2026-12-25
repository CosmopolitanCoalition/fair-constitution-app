<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A standing chat keeps a role, a model choice, a token count and a summary of its older messages. */
class StandingChatsTest extends TestCase
{
    private User $u;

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
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_22_100000_one_conversation_turns', '2026_12_28_120000_conversation_upkeep', '2027_01_02_110000_create_assistant_brain_voices', '2027_02_03_100000_create_assistants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        config(['assistant.endpoint' => 'https://model.example.test/v1', 'assistant.model' => 'm-1', 'assistant.api_key' => 'k']);
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'a', 'email' => 'a@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->u = User::query()->findOrFail($id);
        $this->actingAs($this->u);
    }

    private function answer(string $text, int $in = 100, int $out = 20): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $text]]], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]]);
    }

    public function test_a_chat_carries_its_role_and_counts_what_it_uses(): void
    {
        Http::fake(['https://model.example.test/*' => $this->answer('Bonjour.')]);
        $id = $this->postJson('/workspace/api/conversations', [])->assertCreated()->json('data.id');
        $this->patchJson("/workspace/api/conversations/$id", ['role_text' => 'You are my French tutor. Answer in French.', 'brain' => 'main'])->assertOk()->assertJsonPath('data.brain', 'main');
        $this->patchJson("/workspace/api/conversations/$id", ['brain' => 'other'])->assertStatus(422);
        $out = $this->postJson("/workspace/api/conversations/$id/messages", ['message' => 'Hello'])->assertOk();
        $out->assertJsonPath('data.turns', 1)->assertJsonPath('data.tokens_in', 100)->assertJsonPath('data.tokens_out', 20)->assertJsonPath('data.title', 'Hello');
        Http::assertSent(fn (OutRequest $r) => str_contains($r['messages'][0]['content'], 'Your role in this conversation') && str_contains($r['messages'][0]['content'], 'French tutor'));
        $this->postJson("/workspace/api/conversations/$id/messages", ['message' => 'Again'])->assertOk()->assertJsonPath('data.tokens_in', 200)->assertJsonPath('data.turns', 2);
        // The second turn carried the first one.
        Http::assertSent(fn (OutRequest $r) => collect($r['messages'])->pluck('content')->contains('Hello') && collect($r['messages'])->pluck('content')->contains('Again'));
    }

    public function test_older_messages_fold_into_a_summary_and_stay_readable(): void
    {
        $id = $this->postJson('/workspace/api/conversations', [])->json('data.id');
        $this->postJson("/workspace/api/conversations/$id/compact")->assertStatus(422);
        for ($i = 1; $i <= 12; $i++) {
            $at = now()->subMinutes(100 - $i);
            DB::table('assistant_messages')->insert([
                ['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'role' => 'user', 'body' => "question $i", 'created_at' => $at],
                ['id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $this->u->id, 'role' => 'assistant', 'body' => "answer $i", 'created_at' => $at],
            ]);
        }
        Http::fake(['https://model.example.test/*' => Http::sequence()->push(['choices' => [['message' => ['content' => 'They talked about items 1 to 9.']]], 'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 30]])
            ->push(['choices' => [['message' => ['content' => 'Reply 13.']]], 'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 5]])]);
        $this->postJson("/workspace/api/conversations/$id/compact")->assertOk()
            ->assertJsonPath('data.summary', 'They talked about items 1 to 9.')->assertJsonPath('data.compacted_count', 18)->assertJsonPath('data.tokens_in', 300);
        Http::assertSent(fn (OutRequest $r) => str_contains($r['messages'][1]['content'], 'Person: question 1') && str_contains($r['messages'][1]['content'], 'Assistant: answer 9') && ! str_contains($r['messages'][1]['content'], 'question 10'));

        $this->postJson("/workspace/api/conversations/$id/messages", ['message' => 'question 13'])->assertOk()->assertJsonCount(26, 'messages');
        Http::assertSent(function (OutRequest $r) {
            $all = collect($r['messages'])->pluck('content');

            return $all->contains('question 13') && str_contains($all[0], 'They talked about items 1 to 9.') && $all->contains('question 10') && ! $all->contains('question 9');
        });
        // Another person cannot read, change or compact it.
        $other = (string) Str::uuid();
        DB::table('users')->insert(['id' => $other, 'name' => 'b', 'email' => 'b@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::query()->findOrFail($other));
        $this->postJson("/workspace/api/conversations/$id/compact")->assertNotFound();
        $this->patchJson("/workspace/api/conversations/$id", ['role_text' => 'x'])->assertNotFound();
    }
}
