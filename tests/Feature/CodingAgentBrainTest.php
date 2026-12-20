<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Assistant\CodingAgentTurnJob;
use App\Jobs\Assistant\CodingAgentWriteJob;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Brain\AgentProcess;
use App\Services\Assistant\Brain\CodingAgent;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0564. The coding agent as the assistant brain. It is off until the owner switches it on. Only
 * the node owner uses it. The web request files a run and a queued job starts the program. The run
 * stops at the time limit, starts only in an allowed folder, and is recorded. A write outside the
 * folder becomes an approval card. No real program starts here: the runner is a fake.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class CodingAgentBrainTest extends TestCase
{
    /** Folders made for one test, removed after it. */
    private array $folders = [];

    private object $fake;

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
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_200000_create_user_sessions_table',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_160000_create_coding_agent_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The program runs in this process here. The host bridge has its own test (AgentQuestionBrainTest).
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.program.bridge' => 'off']);
        // One test renders a page. A folder with no built front end has no manifest.
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The fake runner. It records each start and answers from a list, one answer for each start.
        $this->fake = new class implements AgentProcess
        {
            public array $calls = [];

            public array $answers = [];

            public function run(array $argv, string $folder, string $input, int $seconds, int $maxBytes): array
            {
                $this->calls[] = ['argv' => $argv, 'folder' => $folder, 'input' => $input, 'seconds' => $seconds, 'max' => $maxBytes];
                $next = array_shift($this->answers) ?? [];

                return $next + ['exit' => 0, 'output' => 'Done.', 'errors' => '', 'timed_out' => false, 'cut' => false, 'started' => true];
            }
        };
        $this->app->instance(AgentProcess::class, $this->fake);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->folders) as $folder) {
            foreach (glob($folder.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($folder);
        }
        parent::tearDown();
    }

    private function person(string $email, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function folder(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cab-'.Str::random(12);
        mkdir($path);
        $this->folders[] = $path;

        return str_replace('\\', '/', (string) realpath($path));
    }

    /** The owner with the coding agent switched on, working in a folder of its own. Returns the folder. */
    private function switchOn(User $owner, array $more = []): string
    {
        $folder = $this->folder();
        $this->actingAs($owner)->putJson('/node/assistant/agent', $more + ['enabled' => true, 'command' => 'agent-tool --print', 'folders' => [$folder], 'working_folder' => $folder])
            ->assertOk()->assertJsonPath('on', true)->assertJsonPath('problem', null);

        return $folder;
    }

    /** Files one turn for the agent and returns the run id. The job is held, not run. */
    private function ask(User $owner, string $message): string
    {
        Queue::fake();
        $reply = app(AssistantService::class)->reply($owner->id, $message, [], ['brain' => 'agent']);
        $this->assertSame('agent', $reply['mode']);

        return (string) $reply['run'];
    }

    private function work(string $runId): ?array
    {
        return app(AssistantService::class)->agentTurn($runId);
    }

    public function test_it_is_off_by_default(): void
    {
        Queue::fake();
        $owner = $this->person('owner@example.test', true);

        $this->assertFalse(app(CodingAgent::class)->settings($owner->id)['enabled']);
        $this->assertSame('off', app(CodingAgent::class)->refusal($owner->id));
        $this->actingAs($owner)->getJson('/node/assistant/agent/data')->assertOk()
            ->assertJsonPath('can_manage', true)->assertJsonPath('on', false)->assertJsonPath('settings.command', '')->assertJsonCount(0, 'runs');

        // A turn that asks for the agent is answered the usual way. No run is filed and nothing is queued.
        $reply = app(AssistantService::class)->reply($owner->id, 'hello there', [], ['brain' => 'agent']);
        $this->assertNotSame('agent', $reply['mode']);
        $this->assertSame(0, DB::table('coding_agent_runs')->count());
        Queue::assertNothingPushed();
        $this->assertSame([], $this->fake->calls);

        // Switching it on needs a command and a folder.
        $this->putJson('/node/assistant/agent', ['enabled' => true])->assertStatus(422);
        $this->assertSame(0, DB::table('coding_agent_settings')->where('enabled', true)->count());
    }

    public function test_a_person_who_is_not_the_owner_is_refused(): void
    {
        Queue::fake();
        $owner = $this->person('owner@example.test', true);
        $folder = $this->switchOn($owner);
        $sam = $this->person('sam@example.test');

        // The page opens for anyone signed in. It shows nothing of the owner's and saves nothing.
        $this->actingAs($sam)->get('/node/assistant/agent')->assertOk();
        $this->getJson('/node/assistant/agent/data')->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('settings', null)->assertJsonCount(0, 'runs');
        $this->putJson('/node/assistant/agent', ['enabled' => true, 'command' => 'agent-tool', 'folders' => [$folder], 'working_folder' => $folder])->assertForbidden();
        $this->assertSame(0, DB::table('coding_agent_settings')->where('user_id', $sam->id)->count());

        // Even with a settings row of their own, a turn of theirs files no run.
        DB::table('coding_agent_settings')->insert(['user_id' => $sam->id, 'enabled' => true, 'every_turn' => true, 'command' => 'agent-tool', 'folders' => json_encode([$folder]), 'working_folder' => $folder, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('not-owner', app(CodingAgent::class)->refusal($sam->id));
        $reply = app(AssistantService::class)->reply($sam->id, 'hello there', [], ['brain' => 'agent']);
        $this->assertNotSame('agent', $reply['mode']);
        $this->assertSame(0, DB::table('coding_agent_runs')->count());
        Queue::assertNothingPushed();

        // A run row made for them some other way is refused when the queue reaches it. No program starts.
        $runId = (string) Str::uuid();
        DB::table('coding_agent_runs')->insert(['id' => $runId, 'user_id' => $sam->id, 'status' => 'queued', 'request' => 'read the owner files', 'created_at' => now(), 'updated_at' => now()]);
        $this->work($runId);
        $run = DB::table('coding_agent_runs')->find($runId);
        $this->assertSame('refused', $run->status);
        $this->assertSame('not-owner', $run->reason);
        $this->assertSame([], $this->fake->calls);

        // The owner's runs are not readable by another person.
        $ownerRun = $this->ask($owner, 'list the files');
        $this->actingAs($sam)->getJson("/node/assistant/agent/runs/{$ownerRun}")->assertForbidden();
    }

    public function test_the_web_request_files_the_run_and_the_queue_starts_the_program_and_records_it(): void
    {
        $owner = $this->person('owner@example.test', true);
        $folder = $this->switchOn($owner);

        $runId = $this->ask($owner, 'list the files in my folder');
        // The request filed the run and queued the job on the long-running queue. No program started.
        Queue::assertPushedOn('long-running', CodingAgentTurnJob::class, fn ($job) => $job->runId === $runId);
        $this->assertSame([], $this->fake->calls);
        $this->assertSame('queued', DB::table('coding_agent_runs')->where('id', $runId)->value('status'));

        $this->fake->answers = [['output' => "There are two files.\nnotes.txt and plan.txt"]];
        $reply = $this->work($runId);

        $this->assertCount(1, $this->fake->calls);
        $call = $this->fake->calls[0];
        $this->assertSame(['agent-tool', '--print'], $call['argv']);
        $this->assertSame($folder, str_replace('\\', '/', $call['folder']));
        $this->assertStringContainsString('list the files in my folder', $call['input']);
        $this->assertSame(64 * 1024, $call['max']);

        $this->assertSame('agent', $reply['mode']);
        $this->assertStringContainsString('There are two files.', $reply['text']);
        $run = DB::table('coding_agent_runs')->find($runId);
        $this->assertSame('done', $run->status);
        $this->assertSame($owner->id, $run->user_id);
        $this->assertSame('list the files in my folder', $run->request);
        $this->assertStringContainsString('notes.txt and plan.txt', $run->output);
        $this->assertSame(1, (int) $run->rounds);
        $this->assertSame(0, (int) $run->exit_code);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);

        // The same run is not started a second time.
        $this->assertNull($this->work($runId));
        $this->assertCount(1, $this->fake->calls);

        // The owner reads the run on the page and by its id.
        $this->actingAs($owner)->getJson('/node/assistant/agent/data')->assertOk()->assertJsonPath('runs.0.id', $runId)->assertJsonPath('runs.0.status', 'done');
        $this->getJson("/node/assistant/agent/runs/{$runId}")->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_a_run_stops_at_the_time_limit_and_the_answer_is_cut_at_the_output_limit(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner, ['time_limit_seconds' => 15, 'output_limit_kb' => 4]);

        $runId = $this->ask($owner, 'do a long job');
        $this->fake->answers = [['exit' => null, 'output' => 'Still working', 'timed_out' => true]];
        $this->work($runId);

        // The program was given no more than the owner's limit.
        $this->assertLessThanOrEqual(15, $this->fake->calls[0]['seconds']);
        $this->assertGreaterThanOrEqual(1, $this->fake->calls[0]['seconds']);
        $this->assertSame(4 * 1024, $this->fake->calls[0]['max']);
        $run = DB::table('coding_agent_runs')->find($runId);
        $this->assertSame('timed_out', $run->status);
        $this->assertStringContainsString('time limit of 15 seconds', $run->output);
        $this->assertCount(1, $this->fake->calls);

        // An answer longer than the limit is stored cut, and the record says so.
        $second = $this->ask($owner, 'print a lot');
        $this->fake->answers = [['output' => str_repeat('x', 6000), 'cut' => true]];
        $this->work($second);
        $run = DB::table('coding_agent_runs')->find($second);
        $this->assertSame('done', $run->status);
        $this->assertTrue((bool) $run->output_cut);
        $this->assertStringContainsString('cut at the output limit', $run->output);
        $this->assertLessThanOrEqual(4 * 1024 + 200, strlen($run->output));

        // A limit outside the bounds is refused when the owner saves.
        $this->actingAs($owner)->putJson('/node/assistant/agent', ['enabled' => false, 'time_limit_seconds' => 999999])->assertStatus(422);
    }

    public function test_the_program_starts_only_in_a_folder_on_the_allowed_list(): void
    {
        $owner = $this->person('owner@example.test', true);
        $allowed = $this->folder();
        $other = $this->folder();
        $base = ['enabled' => true, 'command' => 'agent-tool'];

        $this->actingAs($owner);
        // A working folder outside the list, a folder that does not exist, and the folder of this app are refused.
        $this->putJson('/node/assistant/agent', $base + ['folders' => [$allowed], 'working_folder' => $other])->assertStatus(422);
        $this->putJson('/node/assistant/agent', $base + ['folders' => [$allowed.'/missing'], 'working_folder' => $allowed.'/missing'])->assertStatus(422);
        $this->putJson('/node/assistant/agent', $base + ['folders' => [base_path()], 'working_folder' => base_path()])->assertStatus(422);
        $this->putJson('/node/assistant/agent', $base + ['folders' => [base_path('storage')], 'working_folder' => base_path('storage')])->assertStatus(422);
        $this->assertSame(0, DB::table('coding_agent_settings')->count());

        $this->putJson('/node/assistant/agent', $base + ['folders' => [$allowed], 'working_folder' => $allowed])->assertOk();
        $agent = app(CodingAgent::class);
        $this->assertTrue($agent->allowed($allowed, [$allowed]));
        $this->assertFalse($agent->allowed($other, [$allowed]));
        $this->assertFalse($agent->allowed($allowed.'/../'.basename($other), [$allowed]));

        // The folder is checked again when the queue starts the run. A folder changed since is refused.
        $runId = $this->ask($owner, 'list the files');
        DB::table('coding_agent_settings')->where('user_id', $owner->id)->update(['working_folder' => $other]);
        $this->work($runId);
        $run = DB::table('coding_agent_runs')->find($runId);
        $this->assertSame('refused', $run->status);
        $this->assertSame('folder-not-allowed', $run->reason);
        $this->assertSame([], $this->fake->calls);
        $this->getJson('/node/assistant/agent/data')->assertJsonPath('problem', 'folder-not-allowed');
    }

    public function test_a_write_outside_the_folder_becomes_an_approval_card_and_is_written_only_after_a_yes(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $outside = $this->folder();
        $target = $outside.'/plan.txt';

        $runId = $this->ask($owner, 'write the plan');
        $this->fake->answers = [['output' => implode("\n", [
            'I prepared the plan.',
            '@@write '.json_encode(['path' => $target, 'content' => 'Step one.']),
            '@@write '.json_encode(['path' => '/home/someone/.ssh/authorized_keys', 'content' => 'key']),
            '@@write '.json_encode(['path' => base_path('.env'), 'content' => 'X=1']),
        ])]];
        $reply = $this->work($runId);

        // One card: the plan. The two paths on the never list made no card. Nothing is written yet.
        $cards = DB::table('assistant_approvals')->where('user_id', $owner->id)->get();
        $this->assertCount(1, $cards);
        $card = $cards->first();
        $this->assertSame('agent_write', $card->kind);
        $this->assertSame('high', $card->risk);
        $this->assertSame('pending', $card->status);
        $this->assertSame(CodingAgent::WRITE_TOOL, $card->tool);
        $this->assertStringContainsString($target, $card->title);
        $this->assertFileDoesNotExist($target);
        $this->assertSame('approval-pending', $reply['denied']);
        $this->assertSame($card->id, $reply['approval']['id']);
        $this->assertStringNotContainsString('@@write', $reply['text']);

        $writes = json_decode(DB::table('coding_agent_runs')->where('id', $runId)->value('writes'), true);
        $this->assertSame(['waiting', 'refused-never', 'refused-never'], array_column($writes, 'status'));

        // A high risk card is not approved by voice.
        $this->assertSame('That one is high risk. Approve it on the screen.', app(Approvals::class)->spoken($owner->id, 'approve'));
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $card->id)->value('status'));

        // The owner approves on the screen. The web request queues the write. The queue writes the file.
        Queue::fake();
        $this->assertTrue(app(Approvals::class)->decide($owner->id, $card->id, true, 'screen'));
        $this->assertNotNull(app(AssistantService::class)->runApproved($owner->id, $card->id));
        Queue::assertPushedOn('long-running', CodingAgentWriteJob::class, fn ($job) => $job->approvalId === $card->id);
        $this->assertFileDoesNotExist($target);

        app(CodingAgent::class)->applyWrite($card->id);
        $this->assertSame('Step one.', file_get_contents($target));
        $this->assertStringContainsString('Written:', (string) DB::table('assistant_approvals')->where('id', $card->id)->value('result'));
        $writes = json_decode(DB::table('coding_agent_runs')->where('id', $runId)->value('writes'), true);
        $this->assertSame('written', $writes[0]['status']);
    }

    public function test_a_rejected_write_is_never_written(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);
        $target = $this->folder().'/plan.txt';

        $runId = $this->ask($owner, 'write the plan');
        $this->fake->answers = [['output' => '@@write '.json_encode(['path' => $target, 'content' => 'Step one.'])]];
        $this->work($runId);
        $id = DB::table('assistant_approvals')->where('user_id', $owner->id)->value('id');

        $this->assertTrue(app(Approvals::class)->decide($owner->id, $id, false, 'screen'));
        $this->assertNull(app(AssistantService::class)->runApproved($owner->id, $id));
        app(CodingAgent::class)->applyWrite($id);
        $this->assertFileDoesNotExist($target);
    }

    public function test_a_tool_the_agent_asks_for_runs_through_the_assistant_and_its_result_goes_back(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner);

        $runId = $this->ask($owner, 'what is on my task list');
        $this->fake->answers = [
            ['output' => '@@tool '.json_encode(['name' => 'tasks', 'args' => ['action' => 'list']])],
            ['output' => 'You have no open tasks.'],
        ];
        $reply = $this->work($runId);

        $this->assertCount(2, $this->fake->calls);
        $this->assertStringContainsString('Result of tool tasks:', $this->fake->calls[1]['input']);
        $this->assertSame('tasks', $reply['tool']);
        $this->assertStringContainsString('You have no open tasks.', $reply['text']);
        $run = DB::table('coding_agent_runs')->find($runId);
        $this->assertSame('done', $run->status);
        $this->assertSame(2, (int) $run->rounds);
        $this->assertSame(['tasks'], json_decode($run->tools_used, true));
    }

    public function test_a_display_opened_with_a_pin_never_reaches_the_agent(): void
    {
        Queue::fake();
        $owner = $this->person('owner@example.test', true);
        $this->switchOn($owner, ['every_turn' => true]);

        // The owner on their own sign-in: the drawer turn is filed for the agent.
        $this->actingAs($owner)->postJson('/node/assistant/chat', ['message' => 'hello there'])->assertOk()->assertJsonPath('mode', 'agent');
        $this->assertSame(1, DB::table('coding_agent_runs')->count());

        // The same person on a display that a PIN opened: the turn is answered the usual way. No run is filed.
        $reply = $this->withSession(['display.opened_by' => 'pin'])->postJson('/node/assistant/chat', ['message' => 'hello there'])->assertOk()->json();
        $this->assertNotSame('agent', $reply['mode']);
        $this->assertSame(1, DB::table('coding_agent_runs')->count());
        Queue::assertPushed(CodingAgentTurnJob::class, 1);
    }

    public function test_the_command_is_split_without_a_shell(): void
    {
        $this->assertSame(['agent-tool', '--print', 'two words'], CodingAgent::argv('agent-tool --print "two words"'));
        $this->assertSame(['agent-tool', ';', 'rm', '-rf', '/'], CodingAgent::argv('agent-tool ; rm -rf /'));
        $this->assertSame([], CodingAgent::argv(''));
        $this->assertSame([], CodingAgent::argv('agent-tool "open quote'));
    }
}
