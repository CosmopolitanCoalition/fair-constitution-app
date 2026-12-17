<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Brain\AgentProcess;
use App\Services\Assistant\Brain\AgentQuestionBrain;
use App\Services\Assistant\Brain\BrainRoster;
use App\Services\Assistant\Brain\BridgeAgentProcess;
use App\Services\Assistant\Brain\HostAgentProcess;
use App\Services\Assistant\Brain\HostBridge;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane wb-agent. The owner's agent program (Claude Code, with the owner's own sign-in on the host)
 * answers the owner's ordinary questions, with no model key. On a box where the app runs in a container
 * the program runs on the host through the box service. Pins: the bridge is chosen by a fact; the call to
 * the box names a mode and never a command or a folder; "answer my questions" is off by default; only
 * the owner reaches it; a tool phrase still runs its tool; a spoken turn asks for a short answer; the
 * roster names the program as the main model when no key of the owner's own is set; a coding turn on the
 * host goes through the box and a write outside its folder is refused. No real program starts: the box
 * service is faked at box.test. Runs on the sqlite fixture connection with a minimal users table.
 */
class AgentQuestionBrainTest extends TestCase
{
    private const BOX = 'http://box.test:8765';

    /** @var list<array<string, mixed>> the bodies the fake box service was sent */
    private array $sent = [];

    /** @var list<array<string, mixed>> the answers the fake box gives, one for each call */
    private array $answers = [];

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
            if (! str_starts_with($r->url(), self::BOX.'/agent')) {
                return Http::response(['error' => 'not faked'], 500);
            }
            $this->sent[] = $r->data() + ['_token' => $r->header('X-Device-Token')[0] ?? null];
            $next = array_shift($this->answers) ?? [];
            $status = (int) ($next['_status'] ?? 200);
            unset($next['_status']);

            return Http::response($status === 200 ? $next + ['started' => true, 'exit' => 0, 'output' => 'Paris is the capital of France.', 'errors' => '', 'timed_out' => false, 'cut' => false] : $next, $status);
        });
    }

    private function person(string $email, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The owner switches the agent on. On the host the command and the folders are set at the box, so none are given. */
    private function switchOn(User $owner, bool $questions = true): void
    {
        $this->actingAs($owner)->putJson('/node/assistant/agent', ['enabled' => true, 'answer_questions' => $questions])
            ->assertOk()->assertJsonPath('on', true)->assertJsonPath('on_host', true)->assertJsonPath('problem', null)->assertJsonPath('question_problem', null)
            ->assertJsonPath('settings.answer_questions', $questions);
    }

    public function test_the_bridge_is_chosen_by_a_fact_and_needs_the_box_service(): void
    {
        $this->assertTrue(app(HostBridge::class)->available());
        $this->assertInstanceOf(BridgeAgentProcess::class, app(AgentProcess::class));
        config(['services.device.token' => null]);
        $this->assertFalse(app(HostBridge::class)->available());
        $this->assertInstanceOf(HostAgentProcess::class, app(AgentProcess::class));
        config(['services.device.token' => 'box-token-for-tests-only', 'assistant.program.bridge' => 'off']);
        $this->assertFalse(app(HostBridge::class)->available());
        // "auto" follows the container fact.
        config(['assistant.program.bridge' => 'auto']);
        $this->assertSame(HostBridge::inContainer(), app(HostBridge::class)->available());
    }

    public function test_it_is_off_by_default(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner, false);
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?');
        $this->assertNotSame('program', $reply['mode']);
        $this->assertSame([], $this->sent);
        $this->assertArrayNotHasKey(BrainRoster::PROGRAM, app(BrainRoster::class)->keyed($owner->id));
    }

    public function test_answering_questions_needs_the_agent_switched_on(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->putJson('/node/assistant/agent', ['enabled' => false, 'answer_questions' => true])->assertStatus(422);
    }

    public function test_the_owner_question_is_answered_by_the_program_on_the_host(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?');
        $this->assertSame('program', $reply['mode']);
        $this->assertSame('Paris is the capital of France.', $reply['text']);
        $this->assertCount(1, $this->sent);
        $body = $this->sent[0];
        $this->assertSame('ask', $body['mode']);
        $this->assertSame('box-token-for-tests-only', $body['_token']);
        $this->assertStringContainsString('What is the capital of France?', $body['input']);
        $this->assertStringContainsString('You are the personal assistant of the signed-in person.', $body['input']);
        $this->assertLessThanOrEqual(45, $body['seconds']);
        $this->assertLessThanOrEqual(16 * 1024, $body['max_bytes']);
        // The call never carries a command, an argument or a folder. The box uses the owner's own setting.
        $keys = array_keys($body);
        sort($keys);
        $this->assertSame(['_token', 'input', 'max_bytes', 'mode', 'seconds'], $keys);
        // A typed turn does not ask for a spoken answer.
        $this->assertStringNotContainsString(trim(AgentQuestionBrain::SPOKEN), $body['input']);
    }

    public function test_a_spoken_turn_asks_for_a_short_answer(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        app(AssistantService::class)->reply($owner->id, 'Tell me about the moon', [], ['channel' => 'spoken']);
        $this->assertStringContainsString(trim(AgentQuestionBrain::SPOKEN), $this->sent[0]['input']);
    }

    public function test_a_tool_phrase_still_runs_its_tool_and_the_rules_choice_is_kept(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $reply = app(AssistantService::class)->reply($owner->id, 'Add a task buy milk');
        $this->assertNotSame('program', $reply['mode']);
        $this->assertNotNull($reply['tool'] ?? $reply['denied'] ?? null);
        // A conversation set to the rules is answered by the rules.
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?', [], ['brain' => BrainRoster::RULES]);
        $this->assertNotSame('program', $reply['mode']);
        $this->assertSame([], $this->sent);
    }

    public function test_only_the_owner_reaches_the_program(): void
    {
        $owner = $this->person('owner@example.test', true);
        $member = $this->person('member@example.test');
        $this->switchOn($owner);
        $reply = app(AssistantService::class)->reply($member->id, 'What is the capital of France?');
        $this->assertNotSame('program', $reply['mode']);
        // A guest on a shared display never reaches it.
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?', [], ['guest_household' => (string) Str::uuid()]);
        $this->assertNotSame('program', $reply['mode']);
        $this->assertSame([], $this->sent);
        $this->actingAs($member)->putJson('/node/assistant/agent', ['enabled' => true, 'answer_questions' => true])->assertForbidden();
    }

    public function test_the_roster_names_the_program_as_the_main_model_with_no_key(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $roster = app(BrainRoster::class);
        $keys = array_column($roster->brains($owner->id), 'key');
        $this->assertSame([BrainRoster::PROGRAM, BrainRoster::RULES], $keys);
        $this->assertSame('the main model', $roster->keyed($owner->id)[BrainRoster::PROGRAM]['name']);
        $this->assertSame(BrainRoster::PROGRAM, $roster->find($owner->id, 'the main model'));
        $this->assertSame(BrainRoster::PROGRAM, $roster->find($owner->id, 'claude'));
        $this->assertSame(BrainRoster::PROGRAM, $roster->current($owner->id));
        // "Use claude" by voice sets the main model; the turn then reaches the program.
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?', [], ['brain' => 'main']);
        $this->assertSame('program', $reply['mode']);
    }

    public function test_a_busy_or_unset_box_gives_a_plain_sentence(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $this->answers = [['_status' => 429, 'reason' => 'busy', 'error' => 'busy'], ['_status' => 409, 'reason' => 'no-agent', 'error' => 'none']];
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?');
        $this->assertSame('error', $reply['mode']);
        $this->assertSame('program-box-busy', $reply['denied']);
        $this->assertStringContainsString('answering another request', $reply['text']);
        $reply = app(AssistantService::class)->reply($owner->id, 'What is the capital of France?');
        $this->assertSame('program-box-no-agent', $reply['denied']);
        $this->assertStringContainsString('The owner sets it at the box.', $reply['text']);
    }

    public function test_a_coding_turn_on_the_host_goes_through_the_box_and_a_write_outside_is_refused(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner, false);
        Queue::fake();
        $filed = app(AssistantService::class)->reply($owner->id, 'Fix the readme', [], ['brain' => 'agent']);
        $this->assertSame('agent', $filed['mode']);
        $this->answers = [['output' => "@@write {\"path\": \"/etc/hosts\", \"content\": \"x\"}\nThe readme is fixed."]];
        $reply = app(AssistantService::class)->agentTurn((string) $filed['run']);
        $this->assertSame('code', $this->sent[0]['mode']);
        $this->assertStringContainsString('the one the owner set on this box', $this->sent[0]['input']);
        $this->assertStringContainsString('The readme is fixed.', $reply['text']);
        $this->assertStringContainsString('was refused', $reply['text']);
        $run = DB::table('coding_agent_runs')->where('id', $filed['run'])->first();
        $this->assertSame('done', $run->status);
        $this->assertSame('refused-host', json_decode((string) $run->writes, true)[0]['status']);
        $this->assertSame(0, DB::table('assistant_approvals')->count());
    }

    public function test_the_plain_answer_arguments_are_fixed(): void
    {
        $argv = AgentQuestionBrain::askArgv('/home/owner/.local/bin/claude --dangerously-skip-permissions');
        $this->assertSame('/home/owner/.local/bin/claude', $argv[0]);
        $this->assertNotContains('--dangerously-skip-permissions', $argv);
        $this->assertSame(AgentQuestionBrain::ASK_FLAGS, array_slice($argv, 1));
        $this->assertSame('', $argv[array_search('--tools', $argv, true) + 1]);
        // A program with no plain answer mode gets no argument list.
        $this->assertSame([], AgentQuestionBrain::askArgv('other-agent --print'));
    }
}
