<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Node\NodeChoices;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;
use App\Support\ApiKeys;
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
 * W-0601 - a routine step may call a tool of the assistant.
 * A reading step runs at once. A changing step waits for the owner's approval, unless the owner
 * approved that exact step in advance and the tool allows it. A tool the owner lost is skipped.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RoutineToolsTest extends TestCase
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
            '2026_12_23_150000_routine_steps_call_tools'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The community record the community read tool uses: a place, a residency and the laws of the place.
        foreach (['laws', 'residency_confirmations', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('act_number');
            $t->string('title');
            $t->string('status')->default('in_force');
            $t->timestampTz('enacted_at');
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // public/build is not built in a checkout; the settings page renders without the Vite manifest.
        $this->withoutVite();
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

    /** Makes a routine through the page's own route. Returns its id. */
    private function routine(User $u, string $name, array $steps, array $more = []): string
    {
        $this->actingAs($u)->postJson('/workspace/routines', ['name' => $name, 'steps' => $steps] + $more)->assertOk();

        return (string) DB::table('routines')->where('user_id', $u->id)->where('name', $name)->value('id');
    }

    /** The step records of the newest run of a routine, as "place outcome" pairs in order. */
    private function outcomes(string $routineId): array
    {
        $run = DB::table('routine_runs')->where('routine_id', $routineId)->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return DB::table('routine_step_runs')->where('routine_run_id', $run)->orderBy('position')->get(['position', 'outcome'])
            ->map(fn ($s) => $s->position.' '.$s->outcome)->all();
    }

    private function addTaskStep(string $title, bool $preApproved = false): array
    {
        return ['kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'add', 'title' => $title], 'pre_approved' => $preApproved];
    }

    public function test_a_personal_read_tool_and_a_community_read_tool_run_by_button_and_by_time(): void
    {
        Carbon::setTestNow('2027-03-01 07:00:00');
        $a = $this->person('a@example.test');
        $cal = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $a->id, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'calendar_id' => $cal, 'title' => 'Lunch',
            'starts_at' => '2027-03-01 12:00:00', 'ends_at' => '2027-03-01 13:00:00', 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        $town = (string) Str::uuid();
        $other = (string) Str::uuid();
        DB::table('jurisdictions')->insert([['id' => $town, 'name' => 'Riverton'], ['id' => $other, 'name' => 'Farville']]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'jurisdiction_id' => $town, 'is_active' => true]);
        DB::table('laws')->insert([
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $town, 'act_number' => 'A-1', 'title' => 'Clean Water Act', 'status' => 'in_force', 'enacted_at' => '2027-02-01 00:00:00'],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => $other, 'act_number' => 'F-1', 'title' => 'Far Away Act', 'status' => 'in_force', 'enacted_at' => '2027-02-02 00:00:00'],
        ]);

        // The page lists the tools the person may use, by toolkit, with their values.
        $this->actingAs($a)->get('/workspace/routines')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Routines')
            ->where('tools', function ($groups) {
                $byId = collect($groups)->keyBy('id');
                $agenda = collect($byId->get('calendar')['tools'] ?? [])->firstWhere('id', 'agenda');
                $laws = collect($byId->get('community')['tools'] ?? [])->firstWhere('id', 'rtn_new_laws');

                return $agenda !== null && $agenda['changes'] === 'never' && $agenda['args'][0]['name'] === 'days'
                    && $laws !== null && $laws['changes'] === 'never' && $byId->get('community')['name'] === 'Community';
            }));

        $id = $this->routine($a, 'Morning', [
            ['kind' => 'tool', 'tool' => 'agenda', 'args' => ['days' => 1]],
            ['kind' => 'tool', 'tool' => 'rtn_new_laws'],
        ], ['run_at' => '07:30']);

        // By button. Both steps read, so both run and no approval card is made.
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Lunch', $said);
        $this->assertStringContainsString('Clean Water Act', $said);
        $this->assertStringContainsString('Riverton', $said);
        $this->assertStringNotContainsString('Far Away Act', $said);
        $this->assertSame(['0 ran', '1 ran'], $this->outcomes($id));
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        // By time. The clock starts it once, and both steps run again.
        Carbon::setTestNow('2027-03-01 07:31:00');
        $this->assertSame(1, app(Routines::class)->runDue());
        $this->assertSame(0, app(Routines::class)->runDue());
        $run = DB::table('routine_runs')->where('routine_id', $id)->where('via', 'schedule')->first();
        $this->assertSame('done', $run->status);
        $this->assertStringContainsString('Lunch', $run->said);
        $this->assertStringContainsString('Clean Water Act', $run->said);
        $this->assertSame(2, DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('outcome', 'ran')->count());
        $this->assertSame(0, DB::table('assistant_approvals')->count());

        // The list shows the record of each step of the newest run.
        $this->actingAs($a)->getJson('/workspace/routines/list')->assertOk()
            ->assertJsonPath('routines.0.last_run.status', 'done')->assertJsonPath('routines.0.last_run.steps.1.tool', 'rtn_new_laws')
            ->assertJsonPath('routines.0.steps.0.tool_name', 'Agenda');
    }

    public function test_a_changing_step_waits_for_approval_and_goes_on_when_the_owner_approves(): void
    {
        $a = $this->person('a@example.test');
        $b = $this->person('b@example.test');
        $id = $this->routine($a, 'Shopping', [['kind' => 'say', 'text' => 'Start'], $this->addTaskStep('Buy milk'), ['kind' => 'say', 'text' => 'End']]);

        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Start.', $said);
        $this->assertStringContainsString('waits for your approval', $said);
        $this->assertStringNotContainsString('End.', $said);
        // Nothing changed yet. The run waits at the second step.
        $this->assertSame(0, DB::table('personal_tasks')->where('user_id', $a->id)->count());
        $run = DB::table('routine_runs')->where('routine_id', $id)->first();
        $this->assertSame('waiting', $run->status);
        $this->assertSame(['0 ran', '1 waiting'], $this->outcomes($id));

        // The approval card carries the routine, the step and every value.
        $card = DB::table('assistant_approvals')->where('user_id', $a->id)->first();
        $this->assertSame(['pending', 'routine', 'tasks', (string) $run->waiting_approval_id], [$card->status, $card->kind, $card->tool, (string) $card->id]);
        foreach (['Routine: Shopping', 'Step 2: Tasks and reminders', 'action: add', 'title: Buy milk'] as $line) {
            $this->assertStringContainsString($line, (string) $card->detail);
        }
        $this->actingAs($a)->getJson('/workspace/routines/list')->assertOk()->assertJsonPath('routines.0.last_run.approval.id', (string) $card->id);

        // The clock does not move a run whose request is still open.
        $this->assertSame(0, app(Routines::class)->resumeWaiting());
        // Another person cannot decide it.
        $this->actingAs($b)->postJson("/workspace/routines/runs/{$run->id}/decide", ['approve' => true])->assertOk()->assertJsonPath('decided', false);
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $card->id)->value('status'));
        $this->assertSame(0, DB::table('personal_tasks')->count());

        // The owner approves. The step runs once and the routine goes on to the end.
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$run->id}/decide", ['approve' => true])->assertOk()
            ->assertJsonPath('decided', true)->assertJsonPath('routines.0.last_run.status', 'done');
        $this->assertSame(['Buy milk'], DB::table('personal_tasks')->where('user_id', $a->id)->pluck('title')->all());
        $this->assertSame(['0 ran', '1 approved', '2 ran'], $this->outcomes($id));
        $this->assertStringContainsString('End.', (string) DB::table('routine_runs')->where('id', $run->id)->value('said'));
        // A second look changes nothing.
        $this->assertSame(0, app(Routines::class)->resumeWaiting());
        $this->assertSame(1, DB::table('personal_tasks')->count());
    }

    public function test_a_refused_request_and_a_request_that_ran_out_stop_the_routine(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Shopping', [$this->addTaskStep('Buy milk'), ['kind' => 'say', 'text' => 'End']]);

        // The owner says no.
        $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk();
        $first = DB::table('routine_runs')->where('routine_id', $id)->first();
        $this->actingAs($a)->postJson("/workspace/routines/runs/{$first->id}/decide", ['approve' => false])->assertOk()->assertJsonPath('decided', true);
        $this->assertSame('rejected', DB::table('routine_runs')->where('id', $first->id)->value('status'));
        $this->assertSame(['0 rejected'], $this->outcomes($id));

        // Nobody answers. The clock closes the run after the request ran out.
        Carbon::setTestNow('2027-03-01 09:00:00');
        $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk();
        $second = DB::table('routine_runs')->where('routine_id', $id)->where('status', 'waiting')->first();
        $this->assertNotNull($second);
        Carbon::setTestNow('2027-03-01 12:00:00');
        $this->assertSame(1, app(Routines::class)->resumeWaiting());
        $this->assertSame('expired', DB::table('routine_runs')->where('id', $second->id)->value('status'));
        $this->assertSame(['expired'], DB::table('routine_step_runs')->where('routine_run_id', $second->id)->pluck('outcome')->all());

        // The task was never added, and the step after it never ran.
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame(0, DB::table('routine_step_runs')->where('position', 1)->count());
    }

    public function test_a_run_left_in_the_middle_of_going_on_is_closed_and_its_step_never_runs(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Shopping', [$this->addTaskStep('Buy milk'), ['kind' => 'say', 'text' => 'End']]);
        $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk();
        $run = DB::table('routine_runs')->where('routine_id', $id)->first();
        // A process claimed the run and ended before it finished.
        DB::table('routine_runs')->where('id', $run->id)->update(['status' => 'resuming']);

        // While the mark of a working process is there, the clock leaves the run alone.
        Cache::put('routines:resuming:'.$run->id, true, 300);
        $this->assertSame(0, app(Routines::class)->resumeWaiting());
        $this->assertSame('resuming', DB::table('routine_runs')->where('id', $run->id)->value('status'));

        // With no mark, the clock closes it.
        Cache::forget('routines:resuming:'.$run->id);
        app(Routines::class)->resumeWaiting();
        $this->assertSame('stopped', DB::table('routine_runs')->where('id', $run->id)->value('status'));
        $step = DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('position', 0)->first();
        $this->assertSame(['failed', 'interrupted'], [$step->outcome, $step->reason]);
        $this->assertSame(0, DB::table('personal_tasks')->count());
    }

    public function test_a_step_the_owner_approved_in_advance_runs_without_a_card(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Shopping', [
            $this->addTaskStep('Buy milk', true),
            // A step that only reads needs no approval, so the mark is not kept on it.
            ['kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'list'], 'pre_approved' => true],
        ]);
        $steps = json_decode((string) DB::table('routines')->where('id', $id)->value('steps'), true);
        $this->assertSame([true, false], [$steps[0]['pre_approved'], $steps[1]['pre_approved']]);

        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('Added the task: Buy milk.', $said);
        $this->assertSame(['Buy milk'], DB::table('personal_tasks')->where('user_id', $a->id)->pluck('title')->all());
        $this->assertSame(['0 ran_preapproved', '1 ran'], $this->outcomes($id));
        $this->assertSame(0, DB::table('assistant_approvals')->count());
        $this->assertSame('done', DB::table('routine_runs')->where('routine_id', $id)->value('status'));
    }

    public function test_a_tool_the_owner_lost_is_skipped_with_a_reason(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Morning', [['kind' => 'tool', 'tool' => 'agenda', 'args' => ['days' => 1]], ['kind' => 'say', 'text' => 'After']]);

        // The owner switches the tool off after the routine was built.
        $this->assertNull(app(ToolCatalog::class)->setPerson((string) $a->id, 'tool', 'agenda', false));
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('The step Agenda was skipped. You switched that tool off.', $said);
        $this->assertStringContainsString('After.', $said);
        $run = DB::table('routine_runs')->where('routine_id', $id)->first();
        $this->assertSame('done', $run->status);
        $skipped = DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('position', 0)->first();
        $this->assertSame(['skipped', 'switched-off', 'agenda'], [$skipped->outcome, $skipped->reason, $skipped->tool]);
        $this->assertSame(['0 skipped', '1 ran'], $this->outcomes($id));

        // The page no longer offers the tool, and a new routine cannot name it.
        $this->assertNotContains('agenda', collect(app(RoutineTools::class)->available((string) $a->id))->flatMap(fn ($g) => array_column($g['tools'], 'id'))->all());
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Evening', 'steps' => [['kind' => 'tool', 'tool' => 'agenda']]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Evening', 'steps' => [['kind' => 'tool', 'tool' => 'no_such_tool']]])->assertStatus(422);
        $this->assertSame(1, DB::table('routines')->count());
    }

    public function test_a_tool_that_asks_first_or_files_can_never_be_approved_in_advance(): void
    {
        $a = $this->person('a@example.test');
        // The person lets the assistant book on their calendar, so the booking tool is theirs to use.
        app(NodeChoices::class)->put((string) $a->id, 'stores', ['stores' => ['calendar' => ['assistant' => ['read', 'write']]]]);
        $book = ['kind' => 'tool', 'tool' => 'schedule', 'args' => ['title' => 'Lunch', 'starts_at' => '2027-03-02 12:00'], 'pre_approved' => true];

        // The save refuses the mark on a tool that always asks.
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Booking', 'steps' => [$book]])->assertStatus(422);
        $this->assertSame(0, DB::table('routines')->count());
        // The same step without the mark is saved. It will ask each time.
        $this->routine($a, 'Booking asks', [['pre_approved' => false] + $book]);

        // The catalog decides. A tool that files a form, or any tool that is not listed, is never safe.
        $this->assertFalse(ToolCatalog::preApprovable(['id' => 'file_form', 'class' => 'A']));
        $this->assertFalse(ToolCatalog::preApprovable(['id' => 'file_form', 'class' => 'W']));
        $this->assertFalse(ToolCatalog::preApprovable(['id' => 'tasks', 'class' => 'A']));
        $this->assertFalse(ToolCatalog::preApprovable(ToolCatalog::find('schedule')));
        $this->assertFalse(ToolCatalog::preApprovable(ToolCatalog::find('draft_mail')));
        $this->assertFalse(ToolCatalog::preApprovable(ToolCatalog::find('texts')));
        $this->assertFalse(ToolCatalog::preApprovable(ToolCatalog::find('phone')));
        $this->assertFalse(ToolCatalog::preApprovable(ToolCatalog::find('admin')));
        // Every listed tool is a catalog tool that never asks first.
        foreach (ToolCatalog::PREAPPROVE_SAFE as $safe) {
            $tool = ToolCatalog::find($safe);
            $this->assertNotNull($tool, $safe);
            $this->assertSame('W', $tool['class'], $safe);
            $this->assertFalse($tool['needs_approval'], $safe);
        }

        // A stored step that carries the mark anyway still waits at run time.
        $id = (string) Str::uuid();
        DB::table('routines')->insert(['id' => $id, 'user_id' => $a->id, 'name' => 'Booking', 'steps' => json_encode([$book]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('waits for your approval', $said);
        $this->assertSame(0, DB::table('personal_events')->count());
        $this->assertSame(['0 waiting'], $this->outcomes($id));
        $this->assertSame(1, DB::table('assistant_approvals')->where('user_id', $a->id)->where('status', 'pending')->where('tool', 'schedule')->count());
    }

    public function test_a_run_has_a_bounded_time_and_an_incomplete_step_is_not_saved(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Lines', [['kind' => 'say', 'text' => 'One'], ['kind' => 'say', 'text' => 'Two'], ['kind' => 'tool', 'tool' => 'rtn_new_laws']]);

        // With no time left after the first step, the steps that are left do not run.
        config(['routines.routine_seconds' => 0]);
        $said = (string) $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk()->json('said');
        $this->assertStringContainsString('One.', $said);
        $this->assertStringNotContainsString('Two.', $said);
        $this->assertStringContainsString('ran out of time', $said);
        $this->assertSame(['0 ran', '1 timeout', '2 timeout'], $this->outcomes($id));
        $this->assertSame('timeout', DB::table('routine_runs')->where('routine_id', $id)->value('status'));

        // A step with a missing value, or with a value that is not a listed choice, is refused.
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Bad', 'steps' => [['kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'add']]]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Bad', 'steps' => [['kind' => 'tool', 'tool' => 'tasks', 'args' => ['action' => 'erase']]]])->assertStatus(422);
        $this->actingAs($a)->postJson('/workspace/routines', ['name' => 'Bad', 'steps' => [['kind' => 'tool', 'tool' => 'contacts']]])->assertStatus(422);
        $this->assertSame(1, DB::table('routines')->count());
    }

    /**
     * Work row W-0601: the card of a waiting step is decided away from the routines page: on the
     * approval card of any screen, or by voice. The run goes on when that request ends. The clock is
     * not needed, the tool runs once, and a no stops the run at once.
     */
    public function test_a_card_decided_on_another_screen_or_by_voice_moves_the_run_on_at_once(): void
    {
        $a = $this->person('a@example.test');
        $id = $this->routine($a, 'Shopping', [$this->addTaskStep('Buy milk'), ['kind' => 'say', 'text' => 'End']]);
        $start = function () use ($a, $id): object {
            $this->actingAs($a)->postJson("/workspace/routines/$id/run")->assertOk();

            return DB::table('routine_runs')->where('routine_id', $id)->where('status', 'waiting')->first();
        };

        // A yes on the approval card of a screen. The card answers with what the tool said.
        $run = $start();
        $ran = $this->actingAs($a)->postJson('/workspace/overlay/decide', ['id' => (string) $run->waiting_approval_id, 'approve' => true])->assertOk()->json('ran');
        $this->assertStringContainsString('Buy milk', (string) $ran);
        $done = DB::table('routine_runs')->where('id', $run->id)->first();
        $this->assertSame('done', $done->status, 'The run went on with no pass of the clock.');
        $this->assertStringContainsString('End.', (string) $done->said);
        $this->assertSame(['0 approved', '1 ran'], $this->outcomes($id));
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $a->id)->count(), 'The approved tool ran once.');
        $this->assertSame(0, app(Routines::class)->resumeWaiting(), 'Nothing is left for the clock.');

        // A no on the card stops the run at once, and nothing is added.
        $run = $start();
        $this->actingAs($a)->postJson('/workspace/overlay/decide', ['id' => (string) $run->waiting_approval_id, 'approve' => false])->assertOk();
        $this->assertSame('rejected', DB::table('routine_runs')->where('id', $run->id)->value('status'));
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $a->id)->count());

        // A spoken yes through the room voice call of the person.
        $run = $start();
        $key = ['Authorization' => 'Bearer '.ApiKeys::issue($a->id, 't', ['assistant:voice'])['key'], 'Accept' => 'application/json'];
        $said = (string) $this->postJson('/api/v1/assistant/voice', ['message' => 'Approve.'], $key)->assertOk()->json('text');
        $this->assertStringStartsWith('Approved.', $said);
        $this->assertSame('done', DB::table('routine_runs')->where('id', $run->id)->value('status'), 'The run went on when the voice call ended.');
        $this->assertSame(2, DB::table('personal_tasks')->where('user_id', $a->id)->count(), 'The step of this run ran once.');
        $this->assertSame(0, app(Routines::class)->resumeWaiting());

        // A card that is not of a routine starts no run.
        $this->assertSame(0, DB::table('routine_runs')->where('status', 'waiting')->count());
    }
}
