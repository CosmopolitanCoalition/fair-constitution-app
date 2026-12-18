<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Conversations;
use App\Services\Assistant\OneConversation;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane wb-turn-model. Each stored answer names what answered it: a short brain key (rules, local, own,
 * subkey, node, program, agent) and, where the brain knew it, the model name. Pins: a typed turn and a
 * spoken turn carry the key in their answer and keep it in the turn's facts; the node's model gives
 * its model name; the owner's agent program gives "program"; a turn no brain answered is the rules;
 * a saved chat of the Talk page keeps it too; the stored facts hold the key and the model name only,
 * never a key value, a prompt or the answer. No real model or program is used: the model is faked at
 * model.test and the box service at box.test. Runs on the sqlite fixture connection with a minimal users table.
 */
class TurnAnsweredByTest extends TestCase
{
    private const BOX = 'http://box.test:8765';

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
        Schema::dropIfExists('coding_agent_runs');
        Schema::dropIfExists('coding_agent_settings');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_200000_create_user_sessions_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_130000_create_assistant_keyset', '2026_12_16_160000_create_coding_agent_tables',
            '2026_12_17_140000_coding_agent_answers_questions', '2026_12_22_100000_one_conversation_turns', '2027_01_02_110000_create_assistant_brain_voices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null,
            'assistant.program.bridge' => 'on', 'assistant.program.question_seconds' => 45, 'assistant.program.question_kb' => 16,
            'services.device.url' => self::BOX, 'services.device.token' => 'box-token-for-tests-only']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::fake(function (OutRequest $r) {
            if (str_starts_with($r->url(), self::BOX.'/agent')) {
                return Http::response(['started' => true, 'exit' => 0, 'output' => 'Paris is the capital of France.', 'errors' => '', 'timed_out' => false, 'cut' => false]);
            }
            if (str_starts_with($r->url(), 'http://model.test/')) {
                return Http::response(['choices' => [['message' => ['content' => 'Paris is the capital of France.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);
            }

            return Http::response(['error' => 'not faked'], 500);
        });
    }

    private function person(string $email, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, mixed> the stored facts of the newest answer of this person */
    private function storedFacts(User $u): array
    {
        $meta = DB::table('assistant_messages')->where('user_id', $u->id)->where('role', 'assistant')->orderByDesc('created_at')->orderByDesc('seq')->value('meta');

        return json_decode((string) $meta, true) ?: [];
    }

    public function test_a_typed_turn_with_no_model_is_answered_by_the_rules(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'What is the capital of France?', 'channel' => 'typed', 'device' => ['id' => 'b-desk1', 'kind' => 'desktop']])
            ->assertOk()->assertJsonPath('answered_by', 'rules')->assertJsonPath('answered_model', null);
        $this->assertSame(['answered_by' => 'rules'], $this->storedFacts($ann));
        $turns = app(OneConversation::class)->thread($ann->id)['turns'];
        $this->assertSame('rules', end($turns)['answered_by']);
        // The words the person said carry no such mark.
        $this->assertArrayNotHasKey('answered_by', $turns[0]);
    }

    public function test_the_node_model_names_itself_and_its_model(): void
    {
        config(['assistant.endpoint' => 'http://model.test/v1', 'assistant.model' => 'test-model-7b', 'assistant.api_key' => 'secret-model-key-for-tests']);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => 'What is the capital of France?'])
            ->assertOk()->assertJsonPath('mode', 'model')->assertJsonPath('answered_by', 'node')->assertJsonPath('answered_model', 'test-model-7b');
        $facts = $this->storedFacts($ann);
        $this->assertSame(['answered_by' => 'node', 'answered_model' => 'test-model-7b'], $facts);
        // The facts never hold a key, the question or the answer.
        $meta = (string) DB::table('assistant_messages')->where('user_id', $ann->id)->where('role', 'assistant')->value('meta');
        $this->assertStringNotContainsString('secret-model-key', $meta);
        $this->assertStringNotContainsString('Paris', $meta);
        $this->assertStringNotContainsString('capital', $meta);
    }

    public function test_the_owner_program_is_named_on_a_typed_and_a_spoken_turn(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->putJson('/node/assistant/agent', ['enabled' => true, 'answer_questions' => true])->assertOk()->assertJsonPath('on', true);

        $this->actingAs($owner)->postJson('/node/assistant/chat', ['message' => 'What is the capital of France?'])
            ->assertOk()->assertJsonPath('mode', 'program')->assertJsonPath('answered_by', 'program');
        $this->assertSame(['answered_by' => 'program'], $this->storedFacts($owner));

        $k = ApiKeys::issue($owner->id, 'room', ['assistant:voice']);
        $this->postJson('/api/v1/assistant/voice', ['message' => 'What is the capital of Spain?', 'session' => 'sess-p'], ['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('mode', 'program')->assertJsonPath('answered_by', 'program');
        $spoken = DB::table('assistant_messages')->where('user_id', $owner->id)->where('role', 'assistant')->where('channel', 'spoken')->value('meta');
        $this->assertSame(['answered_by' => 'program'], json_decode((string) $spoken, true));
    }

    public function test_a_spoken_turn_with_no_model_names_the_rules(): void
    {
        $ann = $this->person('ann@example.test');
        $k = ApiKeys::issue($ann->id, 'room', ['assistant:voice']);
        $h = ['Authorization' => 'Bearer '.$k['key'], 'Accept' => 'application/json'];
        $this->postJson('/api/v1/assistant/voice', ['message' => 'What is the capital of France?', 'session' => 'sess-r'], $h)
            ->assertOk()->assertJsonPath('answered_by', 'rules');
        $this->assertSame(['answered_by' => 'rules'], $this->storedFacts($ann));
    }

    public function test_a_saved_chat_of_the_talk_page_keeps_what_answered(): void
    {
        config(['assistant.endpoint' => 'http://model.test/v1', 'assistant.model' => 'test-model-7b', 'assistant.api_key' => 'secret-model-key-for-tests']);
        $ann = $this->person('ann@example.test');
        $id = \App\Http\Controllers\Personal\Api\ConversationsApiController::create($ann->id, 'New conversation', 'chat');
        $reply = app(Conversations::class)->turn(DB::table('assistant_conversations')->find($id), $ann->id, 'What is the capital of France?');
        $this->assertSame('node', $reply['answered_by']);
        $meta = DB::table('assistant_messages')->where('conversation_id', $id)->where('role', 'assistant')->value('meta');
        $this->assertSame(['answered_by' => 'node', 'answered_model' => 'test-model-7b'], json_decode((string) $meta, true));
        $this->assertNull(DB::table('assistant_messages')->where('conversation_id', $id)->where('role', 'user')->value('meta'));
    }

    public function test_only_a_known_key_and_a_plain_model_name_are_kept(): void
    {
        $this->assertSame([], OneConversation::answeredFacts(['answered_by' => 'Paris is the capital']));
        $this->assertSame([], OneConversation::answeredFacts(['text' => 'Paris.']));
        $this->assertSame(['answered_by' => 'own', 'answered_model' => 'gpt-4o-mini'], OneConversation::answeredFacts(['answered_by' => 'own', 'answered_model' => 'gpt-4o-mini']));
        $this->assertSame(['answered_by' => 'own', 'answered_model' => null], OneConversation::answeredFacts(['answered_by' => 'own', 'answered_model' => "line one\nline two"]));
        foreach (AssistantService::ANSWERED_BY as $key) {
            $this->assertMatchesRegularExpression('/^[a-z_]{1,20}$/', $key, 'the voice loop and the room proof take only such a key');
        }
    }
}
