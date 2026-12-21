<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Routines\FlowExpression;
use App\Services\Routines\RoutineFlow;
use App\Services\Routines\Routines;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0755 - the workflow editor. A routine is a trigger and a graph of steps. A run is stored step
 * by step, goes on after a restart, is bounded in steps and in time, and every tool call goes
 * through the same permission and approval checks as a call by the person.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class WorkflowEditorTest extends TestCase
{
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_15_160000_create_routines', '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches',
            '2026_12_23_150000_routine_steps_call_tools', '2027_01_03_100000_routine_flows'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'timezone' => 'UTC', 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Saves a routine through the editor's route. Returns its id. */
    private function build(User $u, string $name, array $steps, array $more = []): string
    {
        return (string) $this->actingAs($u)->postJson('/workspace/routines/flow', ['name' => $name, 'steps' => $steps] + $more)->assertOk()->json('id');
    }

    /** The step records of the person's newest run of a routine, as "step id outcome" pairs in order. */
    private function results(User $u, string $id): array
    {
        $steps = $this->actingAs($u)->getJson("/workspace/routines/flow/$id")->assertOk()->json('routine.last_run.steps');

        return array_map(fn ($s) => $s['step_id'].' '.$s['outcome'], $steps);
    }

    private function newestRun(string $routineId): object
    {
        return DB::table('routine_runs')->where('routine_id', $routineId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** A set step, a test step and two branches. */
    private function branchSteps(int $count): array
    {
        return [
            ['id' => 'count', 'kind' => 'set', 'name' => 'count', 'value' => $count, 'label' => 'Count'],
            ['id' => 'check', 'kind' => 'condition', 'test' => 'values.count > 2', 'then' => 'many', 'else' => 'few'],
            ['id' => 'many', 'kind' => 'say', 'text' => 'Many', 'next' => 'end'],
            ['id' => 'few', 'kind' => 'say', 'text' => 'Few'],
        ];
    }

    public function test_a_routine_with_a_trigger_and_a_branch_runs_and_each_step_result_is_read(): void
    {
        Carbon::setTestNow('2027-03-01 07:00:00');
        $a = $this->person('a@example.test');
        $id = $this->build($a, 'Counter', $this->branchSteps(3), ['run_at' => '07:30']);

        // The stored shape keeps the ids, the kinds, the links and the label.
        $stored = json_decode((string) DB::table('routines')->where('id', $id)->value('steps'), true);
        $this->assertSame(['count', 'check', 'many', 'few'], array_column($stored, 'id'));
        $this->assertSame(['then' => 'many', 'else' => 'few'], ['then' => $stored[1]['then'], 'else' => $stored[1]['else']]);
        $this->assertSame('end', $stored[2]['next']);

        // By button. The test is true, so the "many" branch runs and the "few" step does not.
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Many.', $said);
        $this->assertStringNotContainsString('Few.', $said);
        $this->assertSame(['count ran', 'check ran', 'many ran'], $this->results($a, $id));
        $steps = collect($this->actingAs($a)->getJson("/workspace/routines/flow/$id")->json('routine.last_run.steps'))->keyBy('step_id');
        $this->assertSame(3, $steps['count']['output']['value']);
        $this->assertTrue($steps['check']['output']['result']);
        $this->assertSame('values.count > 2', $steps['check']['input']['test']);
        $this->assertSame('done', $this->newestRun($id)->status);

        // By time. The clock starts it once at its time of day.
        Carbon::setTestNow('2027-03-01 07:31:00');
        $this->assertSame(1, app(Routines::class)->runDue());
        $this->assertSame(0, app(Routines::class)->runDue());
        $this->assertSame('schedule', $this->newestRun($id)->via);

        // Another person can neither read nor run it.
        $b = $this->person('b@example.test');
        $this->actingAs($b)->getJson("/workspace/routines/flow/$id")->assertNotFound();
        $this->actingAs($b)->postJson("/workspace/routines/flow/$id/run")->assertNotFound();
        $this->actingAs($b)->putJson("/workspace/routines/flow/$id", ['name' => 'Taken', 'steps' => $this->branchSteps(1)])->assertStatus(422);
    }

    public function test_the_false_branch_is_taken_when_the_value_says_so(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->build($a, 'Counter', $this->branchSteps(3));
        $this->actingAs($a)->putJson("/workspace/routines/flow/$id", ['name' => 'Counter', 'steps' => $this->branchSteps(1)])->assertOk();

        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Few.', $said);
        $this->assertStringNotContainsString('Many.', $said);
        $this->assertSame(['count ran', 'check ran', 'few ran'], $this->results($a, $id));
        $check = collect($this->actingAs($a)->getJson("/workspace/routines/flow/$id")->json('routine.last_run.steps'))->firstWhere('step_id', 'check');
        $this->assertFalse($check['output']['result']);
    }

    public function test_a_wait_goes_on_after_a_simulated_restart(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $a = $this->person('a@example.test');
        $id = $this->build($a, 'Later', [['kind' => 'say', 'text' => 'Before'], ['kind' => 'wait', 'minutes' => 30], ['kind' => 'say', 'text' => 'After']]);

        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Before.', $said);
        $this->assertStringNotContainsString('After.', $said);
        $run = $this->newestRun($id);
        $this->assertSame(['waiting', 'time', 1], [$run->status, $run->waiting_kind, (int) $run->flow_cursor]);
        $this->assertSame(['s1 ran', 's2 waiting'], $this->results($a, $id));

        // The node restarts: the services and every cache are made again. Only the database is left.
        app()->forgetInstance(Routines::class);
        app()->forgetInstance('routines.flow.ready');
        Cache::flush();

        // Before its time the run still waits.
        Carbon::setTestNow('2027-03-01 08:20:00');
        $this->assertSame(0, app(Routines::class)->resumeWaiting());
        $this->assertSame('waiting', $this->newestRun($id)->status);

        // After its time the clock goes on at the step it stopped on.
        Carbon::setTestNow('2027-03-01 08:31:00');
        app(Routines::class)->runDue();
        $run = $this->newestRun($id);
        $this->assertSame('done', $run->status);
        $this->assertStringContainsString('After.', (string) $run->said);
        $this->assertSame(['s1 ran', 's2 ran', 's3 ran'], $this->results($a, $id));
        $this->assertSame(3, (int) $run->steps_taken);
    }

    public function test_a_tool_that_needs_approval_waits_and_runs_after_the_yes_with_a_mapped_value(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->build($a, 'Shopping', [
            ['id' => 'item', 'kind' => 'set', 'name' => 'item', 'value' => 'Buy bread'],
            ['id' => 'add', 'kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'add'], 'map' => ['title' => 'values.item']],
            ['id' => 'end_line', 'kind' => 'say', 'text' => 'Added'],
        ]);

        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('waits for your approval', $said);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $run = $this->newestRun($id);
        $this->assertSame('waiting', $run->status);
        // The approval card shows the value read from the earlier step.
        $card = DB::table('assistant_approvals')->where('id', $run->waiting_approval_id)->first();
        $this->assertSame('tasks', $card->tool);
        $this->assertStringContainsString('title: Buy bread', (string) $card->detail);

        // A step that reads values of earlier steps can never be approved in advance.
        $this->actingAs($a)->postJson('/workspace/routines/flow', ['name' => 'Ahead', 'steps' => [
            ['kind' => 'set', 'name' => 'item', 'value' => 'x'],
            ['kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'add'], 'map' => ['title' => 'values.item'], 'pre_approved' => true],
        ]])->assertStatus(422);

        // The owner says yes. The step runs once and the run goes on to the end.
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$run->id}/decide", ['approve' => true])->assertOk()->assertJsonPath('decided', true);
        $this->assertSame(['Buy bread'], DB::table('personal_tasks')->where('user_id', $a->id)->pluck('title')->all());
        $this->assertSame('done', $this->newestRun($id)->status);
        $this->assertSame(['item ran', 'add approved', 'end_line ran'], $this->results($a, $id));
    }

    public function test_a_routine_cannot_call_a_tool_its_owner_may_not_use(): void
    {
        $a = $this->person('a@example.test');
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $a->id, 'tool', 'agenda', false));

        // The save refuses it.
        $this->actingAs($a)->postJson('/workspace/routines/flow', ['name' => 'Morning', 'steps' => [['kind' => 'tool', 'tool' => 'agenda', 'args' => ['days' => 1]]]])->assertStatus(422);
        $this->assertSame(0, DB::table('routines')->count());

        // A stored step that names it anyway is skipped at the run, with the reason.
        $id = (string) Str::uuid();
        DB::table('routines')->insert(['id' => $id, 'user_id' => $a->id, 'name' => 'Morning', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            'steps' => json_encode([['id' => 'cal', 'kind' => 'tool', 'tool' => 'agenda', 'args' => ['days' => 1]], ['id' => 'tail', 'kind' => 'say', 'text' => 'After']])]);
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('was skipped', $said);
        $this->assertSame(['cal skipped', 'tail ran'], $this->results($a, $id));
        $this->assertSame('switched-off', DB::table('routine_step_runs')->where('step_id', 'cal')->value('reason'));
    }

    public function test_an_expression_with_a_call_or_code_is_refused(): void
    {
        $a = $this->person('a@example.test');
        foreach (['steps.s1.text.upper()', 'system("ls")', '{{ steps.s1.text }}', '$x > 1', 'steps.s1.text -> length', 'values.n == 1 and values.m == 2 or values.k', 'eval', ''] as $bad) {
            $this->assertNotNull(FlowExpression::check($bad), $bad);
            $this->actingAs($a)->postJson('/workspace/routines/flow', ['name' => 'Bad', 'steps' => [
                ['id' => 'c', 'kind' => 'condition', 'test' => $bad, 'then' => 'end', 'else' => 'end'],
            ]])->assertStatus(422);
        }
        // A path to read from must be a path too.
        $this->actingAs($a)->postJson('/workspace/routines/flow', ['name' => 'Bad', 'steps' => [['kind' => 'set', 'name' => 'x', 'from' => 'steps.s1.text()']]])->assertStatus(422);
        $this->assertSame(0, DB::table('routines')->count());

        // The allowed form: paths, plain values and comparisons.
        foreach (['steps.s1.count >= 2', 'values.name == "Ann"', "trigger.data.kind != 'x' and values.on", 'steps.s1.text contains "milk"'] as $good) {
            $this->assertNull(FlowExpression::check($good), $good);
        }
        $values = ['steps' => ['s1' => ['text' => 'Buy milk', 'count' => 3]], 'values' => ['on' => true], 'trigger' => []];
        $this->assertTrue(FlowExpression::test('steps.s1.text contains "MILK" and steps.s1.count > 2', $values));
        $this->assertFalse(FlowExpression::test('steps.s1.count < 2 or values.missing', $values));
    }

    public function test_an_import_of_a_malformed_file_is_refused_and_an_export_comes_back_in(): void
    {
        $a = $this->person('a@example.test');
        $bad = [
            'not json at all',
            json_encode(['format' => 'other', 'version' => 2, 'name' => 'X', 'steps' => [['kind' => 'say', 'text' => 'Hi']]]),
            json_encode(['format' => 'cga-routine', 'version' => 2, 'name' => 'X', 'steps' => [['kind' => 'say', 'text' => 'Hi']], 'run_this' => 'rm -rf /']),
            json_encode(['format' => 'cga-routine', 'version' => 2, 'name' => 'X', 'steps' => [['kind' => 'shell', 'text' => 'ls']]]),
            json_encode(['format' => 'cga-routine', 'version' => 2, 'name' => 'X', 'steps' => [['kind' => 'say', 'text' => 'Hi', 'code' => 'x']]]),
            json_encode(['format' => 'cga-routine', 'version' => 2, 'name' => 'X', 'steps' => [['kind' => 'say', 'text' => 'Hi', 'next' => 'nowhere']]]),
            json_encode(['format' => 'cga-routine', 'version' => 2, 'name' => 'X', 'steps' => 'all of them']),
        ];
        foreach ($bad as $text) {
            $this->actingAs($a)->postJson('/workspace/routines/flow/import', ['text' => $text])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('routines')->count());

        $id = $this->build($a, 'Counter', $this->branchSteps(3), ['run_at' => '07:30']);
        $file = $this->actingAs($a)->get("/workspace/routines/flow/$id/export")->assertOk()->json();
        $this->assertSame(['cga-routine', 2, 'Counter'], [$file['format'], $file['version'], $file['name']]);
        $this->assertArrayNotHasKey('hook_hash', $file);
        $file['name'] = 'Counter copy';
        $new = (string) $this->actingAs($a)->postJson('/workspace/routines/flow/import', ['text' => json_encode($file)])->assertOk()->json('id');
        $row = DB::table('routines')->where('id', $new)->first();
        // An imported routine starts switched off.
        $this->assertFalse((bool) $row->enabled);
        $this->assertSame(json_decode((string) DB::table('routines')->where('id', $id)->value('steps'), true), json_decode((string) $row->steps, true));
    }

    public function test_the_step_and_time_bounds_stop_a_loop(): void
    {
        // Each run gets its own second, so the newest run is read without a tie.
        Carbon::setTestNow('2027-03-01 09:00:00');
        $a = $this->person('a@example.test');
        $loop = [
            ['id' => 'one', 'kind' => 'set', 'name' => 'n', 'value' => 1],
            ['id' => 'again', 'kind' => 'condition', 'test' => 'values.n == 1', 'then' => 'one', 'else' => 'end'],
        ];
        $id = $this->build($a, 'Loop', $loop);

        config(['routines.max_steps_per_run' => 10]);
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('more steps than this box allows', $said);
        $run = $this->newestRun($id);
        $this->assertSame('limit', $run->status);
        $this->assertSame(10, DB::table('routine_step_runs')->where('routine_run_id', $run->id)->whereIn('outcome', ['ran'])->count());
        $this->assertSame(1, DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('outcome', 'limit')->count());

        Carbon::setTestNow('2027-03-01 09:01:00');
        config(['routines.max_steps_per_run' => 100, 'routines.routine_seconds' => 0]);
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('ran out of time', $said);
        $run = $this->newestRun($id);
        $this->assertSame('timeout', $run->status);
        $this->assertSame(1, DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('outcome', 'ran')->count());
    }

    public function test_a_dry_run_calls_no_changing_tool_and_a_choice_and_a_hook_feed_a_branch(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->build($a, 'Groceries', [
            ['id' => 'pick', 'kind' => 'ask', 'question' => 'Which shop?', 'choices' => ['Market', 'Corner']],
            ['id' => 'which', 'kind' => 'condition', 'test' => 'steps.pick.answer == "Market"', 'then' => 'add', 'else' => 'skip'],
            ['id' => 'add', 'kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'add', 'title' => 'Go to the market'], 'next' => 'end'],
            ['id' => 'skip', 'kind' => 'notice', 'text' => 'No market today'],
        ]);

        // The dry run shows what each step would do. It adds no task, files no card and stores no run.
        $test = $this->actingAs($a)->postJson("/workspace/routines/flow/$id/dry", ['answers' => ['pick' => 'Market']])->assertOk()->json('test');
        $this->assertSame(['pick dry', 'which ran', 'add dry'], array_map(fn ($s) => $s['step_id'].' '.$s['outcome'], $test['steps']));
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame(0, DB::table('routine_runs')->count());

        // A real run asks the question and waits. The answer takes the other branch.
        $this->actingAs($a)->postJson("/workspace/routines/flow/$id/run")->assertOk();
        $run = $this->newestRun($id);
        $this->assertSame(['waiting', 'question'], [$run->status, $run->waiting_kind]);
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$run->id}/answer", ['choice' => 'Elsewhere'])->assertOk()->assertJsonPath('answered', false);
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$run->id}/answer", ['choice' => 'Corner'])->assertOk()->assertJsonPath('answered', true);
        $this->assertSame('done', $this->newestRun($id)->status);
        $this->assertSame(['pick ran', 'which ran', 'skip ran'], $this->results($a, $id));
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // A hook address: the secret is shown once and only its hash is kept.
        $hooked = $this->build($a, 'Doorbell', [
            ['id' => 'test', 'kind' => 'condition', 'test' => 'trigger.data.rings > 2', 'then' => 'loud', 'else' => 'end'],
            ['id' => 'loud', 'kind' => 'say', 'text' => 'Many rings'],
        ]);
        $url = (string) $this->actingAs($a)->postJson("/workspace/routines/flow/$hooked/hook")->assertOk()->json('hook.url');
        $secret = substr($url, strrpos($url, '/') + 1);
        $this->assertSame(48, strlen($secret));
        $this->assertSame(hash('sha256', $secret), DB::table('routines')->where('id', $hooked)->value('hook_hash'));
        $this->postJson('/hooks/routines/'.str_repeat('a', 48), ['rings' => 3])->assertNotFound();
        $this->postJson("/hooks/routines/$secret", ['rings' => ['a', 'b']])->assertStatus(422);
        $this->postJson("/hooks/routines/$secret", ['rings' => 3])->assertStatus(202)->assertJsonMissing(['said' => 'Many rings.']);
        $this->assertStringContainsString('Many rings.', (string) $this->newestRun($hooked)->said);
        $this->assertSame('hook', $this->newestRun($hooked)->via);
    }

    /**
     * The sentence of the work row, end to end through the editor's own routes: a routine with a
     * trigger, two steps and one branch is saved, is run, and the page reads one result for each
     * step that ran. The chart of the page draws a box for each stored step and the word of its
     * result (tests/js/routineEditor.test.mjs).
     */
    public function test_a_routine_with_a_trigger_two_steps_and_one_branch_is_saved_run_and_each_result_is_ready_for_the_chart(): void
    {
        Carbon::setTestNow('2027-03-01 07:00:00');
        $a = $this->person('a@example.test');
        $steps = [
            ['id' => 'keep', 'kind' => 'set', 'name' => 'guests', 'value' => 4, 'label' => 'Guests'],
            ['id' => 'big', 'kind' => 'condition', 'test' => 'values.guests > 3', 'then' => 'tell', 'else' => 'end'],
            ['id' => 'tell', 'kind' => 'say', 'text' => 'Set the large table'],
        ];
        // The trigger: a time of day on two days, and a spoken phrase.
        $id = $this->build($a, 'Dinner table', $steps, ['run_at' => '17:30', 'days' => [1, 5], 'phrase' => 'dinner table']);

        // Saved: the editor reads back the trigger and the three boxes with the two ways out of the branch.
        $read = $this->actingAs($a)->getJson("/workspace/routines/flow/$id")->assertOk()->json('routine');
        $this->assertSame(['17:30', [1, 5], 'dinner table'], [$read['run_at'], $read['days'], $read['phrase']]);
        $this->assertSame(['keep set', 'big condition', 'tell say'], array_map(fn ($s) => $s['id'].' '.$s['kind'], $read['steps']));
        $this->assertSame(['tell', 'end'], [$read['steps'][1]['then'], $read['steps'][1]['else']]);
        $this->assertNull($read['last_run']);
        // It is in the list of the editor page.
        $this->get('/workspace/routines/editor')->assertInertia(fn (Assert $page) => $page->component('Personal/RoutineEditor')->where('routines.0.id', $id));

        // Run. Each step that ran has one result row, in order, with what it took in and what it gave.
        $this->postJson("/workspace/routines/flow/$id/run")->assertOk();
        $run = $this->getJson("/workspace/routines/flow/$id")->assertOk()->json('routine.last_run');
        $this->assertSame('done', $run['status']);
        $this->assertSame(['keep ran', 'big ran', 'tell ran'], array_map(fn ($s) => $s['step_id'].' '.$s['outcome'], $run['steps']));
        $rows = collect($run['steps'])->keyBy('step_id');
        $this->assertSame(4, $rows['keep']['output']['value']);
        $this->assertTrue($rows['big']['output']['result']);
        $this->assertSame('Set the large table.', $rows['tell']['said']);

        // A change of the kept value is saved, and the next run takes the other way: the last box has no result.
        $steps[0]['value'] = 2;
        $this->putJson("/workspace/routines/flow/$id", ['name' => 'Dinner table', 'steps' => $steps, 'run_at' => '17:30', 'days' => [1, 5], 'phrase' => 'dinner table'])->assertOk();
        $this->postJson("/workspace/routines/flow/$id/run")->assertOk();
        $run = $this->getJson("/workspace/routines/flow/$id")->json('routine.last_run');
        $this->assertSame(['keep ran', 'big ran'], array_map(fn ($s) => $s['step_id'].' '.$s['outcome'], $run['steps']));
        $this->assertFalse(collect($run['steps'])->keyBy('step_id')['big']['output']['result']);

        // Every result word the page may be handed has its sentence in the English catalogue.
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        foreach (DB::table('routine_step_runs')->distinct()->pluck('outcome') as $outcome) {
            $this->assertArrayHasKey('wfe_out_'.$outcome, $words);
        }
    }

    public function test_the_editor_page_opens(): void
    {
        $a = $this->person('a@example.test');
        $this->build($a, 'Counter', $this->branchSteps(3));
        $this->actingAs($a)->get('/workspace/routines/editor')->assertOk();
        $this->assertTrue(RoutineFlow::ready());
    }
}
