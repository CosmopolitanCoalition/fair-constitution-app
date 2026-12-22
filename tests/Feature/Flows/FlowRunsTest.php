<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\EngineResult;
use App\Domain\Engine\TrainingRequired;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Assistant\Voice\Synthesizer;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Lane GF1 - runs of guided flows over HTTP, the way the page walks them.
 *
 *   - the run lifecycle: start, save, Next, Back across a branch, a reload resumes, finish, restart;
 *   - runs are per person AND per flow AND per mode: two flows of one person, two people, and a
 *     practice and a real run never mix;
 *   - the act step files once and only once: a second press or a reload answers the kept record;
 *     the proof flow "Add a task and hear it back" writes one real task and reads the list back;
 *   - a form act files through the engine with every gate (the engine is faked here; its accept
 *     and its refusals, with the reason, the rule, the roles and the lesson, come back in words);
 *   - a practice run never files: its act is rehearsed and nothing stays (FlowPracticeTest has the proof);
 *   - permissions: a guest is refused, a person reads and changes only their own runs;
 *   - /flows/first-start opens the first start at its own address; the speak address of a flow answers WAV.
 *
 * Runs on the sqlite fixture connection with users, flow_runs (its migration) and personal_tasks.
 */
class FlowRunsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['flow_runs', 'personal_tasks', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('personal_tasks', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('project_id')->nullable();
            $t->string('title');
            $t->string('status')->default('open');
            $t->integer('priority')->default(3);
            $t->timestampTz('due_at')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        FlowRuns::forget();

        // The flow files: the shipped ones, and one test flow that files a form.
        $this->dir = storage_path('framework/testing/flows-'.Str::random(8));
        File::ensureDirectoryExists($this->dir);
        File::copy(resource_path('flows/add-task.json'), $this->dir.'/add-task.json');
        File::copy(resource_path('flows/first-start.json'), $this->dir.'/first-start.json');
        File::copyDirectory(resource_path('flows/scenarios'), $this->dir.'/scenarios');
        File::put($this->dir.'/sign-test.json', json_encode([
            'id' => 'sign-test', 'version' => 1, 'title' => 'add_task_title', 'catalogue' => 'c_flow', 'screens' => 'flows',
            'holders' => ['person'], 'audience' => ['R-03'], 'space' => 'community', 'facts' => ['mode'], 'modes' => ['real', 'practice'],
            'steps' => [
                ['id' => 'which', 'kind' => 'input', 'title' => 'add_task_what_h', 'say' => 'add_task_what_say',
                    'fields' => [['name' => 'petition_id', 'type' => 'text', 'label' => 'add_task_what_field', 'required' => true]]],
                ['id' => 'sign', 'kind' => 'act', 'title' => 'add_task_file_h', 'say' => 'add_task_file_say',
                    'act' => ['form' => 'F-IND-010', 'payload' => ['petition_id' => 'answers.which.petition_id'], 'fixed' => ['source' => 'flow']]],
                ['id' => 'after', 'kind' => 'info', 'title' => 'add_task_heard_h', 'say' => 'add_task_heard_say'],
            ],
        ]));
        $this->app->instance(FlowRegistry::class, new FlowRegistry($this->dir));

        // The task service reads shared lists and locked rows through two services this fixture does not hold.
        $this->mock(AssistantAccess::class, fn (MockInterface $m) => $m->shouldReceive('households')->andReturn([]));
        $this->mock(LockedAnswers::class, fn (MockInterface $m) => $m->shouldReceive('filter')->andReturnNull());

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Schema::dropIfExists('flow_runs');
        FlowRuns::forget();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function tasks(?string $uid = null): \Illuminate\Support\Collection
    {
        return DB::table('personal_tasks')->when($uid, fn ($q) => $q->where('user_id', $uid))->get();
    }

    public function test_the_run_lifecycle_with_back_across_a_branch_resume_finish_and_restart(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);

        $this->getJson('/api/flows/add-task')->assertOk()->assertJsonPath('at', 'title')->assertJsonPath('mode', 'real')
            ->assertJsonPath('finished', false)->assertJsonPath('path', ['title', 'day', 'file', 'not-saved']);
        $this->postJson('/api/flows/add-task/next', ['from' => 'title'])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => str_repeat('x', 241)]])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => '  Buy milk ']])->assertOk()
            ->assertJsonPath('answers.title.title', 'Buy milk');
        $this->postJson('/api/flows/add-task/next', ['from' => 'title'])->assertOk()->assertJsonPath('at', 'day');
        $this->putJson('/api/flows/add-task/answer', ['step' => 'day', 'answer' => ['value' => 'maybe']])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'day', 'answer' => ['value' => 'yes']])->assertOk();
        $this->postJson('/api/flows/add-task/next', ['from' => 'day'])->assertOk()->assertJsonPath('at', 'which-day');
        $this->putJson('/api/flows/add-task/answer', ['step' => 'which-day', 'answer' => ['value' => 'tomorrow']])->assertOk();
        $this->postJson('/api/flows/add-task/next', ['from' => 'which-day'])->assertOk()->assertJsonPath('at', 'file');

        // Back across the branch: yes leads back to which-day; after no, Back from file leads to day.
        $this->postJson('/api/flows/add-task/back', ['from' => 'file'])->assertOk()->assertJsonPath('at', 'which-day');
        $this->postJson('/api/flows/add-task/back', ['from' => 'which-day'])->assertOk()->assertJsonPath('at', 'day');
        $this->putJson('/api/flows/add-task/answer', ['step' => 'day', 'answer' => ['value' => 'no']])->assertOk();
        $this->putJson('/api/flows/add-task/answer', ['step' => 'which-day', 'answer' => ['value' => 'today']])->assertStatus(409);
        $this->postJson('/api/flows/add-task/next', ['from' => 'day'])->assertOk()->assertJsonPath('at', 'file');
        $this->postJson('/api/flows/add-task/back', ['from' => 'file'])->assertOk()->assertJsonPath('at', 'day');
        $this->postJson('/api/flows/add-task/next', ['from' => 'day'])->assertOk();

        // A reload resumes on the same step, with the answers.
        $this->getJson('/api/flows/add-task')->assertOk()->assertJsonPath('at', 'file')->assertJsonPath('answers.day.value', 'no');
        $this->get('/flows/add-task')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Flows/Run', false)->where('definition.id', 'add-task')->where('run.at', 'file')->where('signed_in', true)->where('practice_built', true));

        $this->postJson('/api/flows/add-task/next', ['from' => 'file'])->assertStatus(422);
        $this->postJson('/api/flows/add-task/acts/file')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->postJson('/api/flows/add-task/next', ['from' => 'file'])->assertOk()->assertJsonPath('at', 'heard');
        $this->postJson('/api/flows/add-task/next', ['from' => 'heard'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/add-task/finish')->assertOk()->assertJsonPath('next', '/workspace/tasks');

        // The answer of the branch left behind never reached the task: no due day.
        $task = $this->tasks($ann->id)->sole();
        $this->assertSame('Buy milk', $task->title);
        $this->assertNull($task->due_at);

        // Restart: from the first step, answers kept, a new pass in which the act may file again.
        $this->postJson('/api/flows/add-task/restart')->assertOk()->assertJsonPath('at', 'title')->assertJsonPath('pass', 2)
            ->assertJsonPath('finished', false)->assertJsonPath('answers.title.title', 'Buy milk')->assertJsonPath('acts', []);
        $this->get('/flows/add-task?again=1')->assertOk();
    }

    public function test_the_task_act_files_once_and_the_list_is_read_back(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => 'Call the plumber']]);
        $this->postJson('/api/flows/add-task/next', ['from' => 'title']);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'day', 'answer' => ['value' => 'yes']]);
        $this->postJson('/api/flows/add-task/next', ['from' => 'day']);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'which-day', 'answer' => ['value' => 'tomorrow']]);
        $this->postJson('/api/flows/add-task/next', ['from' => 'which-day'])->assertJsonPath('at', 'file');

        $this->postJson('/api/flows/add-task/acts/file')->assertOk()->assertJsonPath('again', false)
            ->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.words', 'Added the task: Call the plumber, due tomorrow.')
            ->assertJsonPath('answers.file.status', 'accepted');
        // A double press and a reload never file twice.
        $this->postJson('/api/flows/add-task/acts/file')->assertOk()->assertJsonPath('again', true)->assertJsonPath('act.status', 'accepted');
        $this->getJson('/api/flows/add-task')->assertJsonPath('acts.file.status', 'accepted');
        $this->postJson('/api/flows/add-task/acts/file')->assertJsonPath('again', true);
        $this->assertCount(1, $this->tasks($ann->id));
        $this->assertNotNull($this->tasks($ann->id)->sole()->due_at);

        $this->postJson('/api/flows/add-task/next', ['from' => 'file'])->assertJsonPath('at', 'heard');
        $this->getJson('/api/flows/add-task/steps/heard')->assertOk()->assertJsonPath('status', 'read')
            ->assertJsonPath('words', 'You have 1 open task. Call the plumber.');
        // An act step is not a read step, and the act of a read step is refused.
        $this->getJson('/api/flows/add-task/steps/title')->assertStatus(404);
        $this->postJson('/api/flows/add-task/acts/heard')->assertStatus(422);
    }

    public function test_two_flows_two_people_and_two_modes_never_mix(): void
    {
        $ann = $this->person('ann@example.test');
        $bob = $this->person('bob@example.test');
        $this->mock(ConstitutionalEngine::class, fn (MockInterface $m) => $m->shouldNotReceive('file'));

        $this->actingAs($ann)->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => 'Ann task']]);
        $this->actingAs($ann)->postJson('/api/flows/add-task/next', ['from' => 'title'])->assertJsonPath('at', 'day');
        $this->actingAs($ann)->putJson('/api/flows/sign-test/answer', ['step' => 'which', 'answer' => ['petition_id' => 'p-1']])->assertOk();

        $this->actingAs($ann)->getJson('/api/flows/add-task')->assertJsonPath('at', 'day')->assertJsonPath('answers.title.title', 'Ann task');
        $this->actingAs($ann)->getJson('/api/flows/sign-test')->assertJsonPath('at', 'which')->assertJsonPath('answers.which.petition_id', 'p-1')
            ->assertJsonMissingPath('answers.title');
        $this->actingAs($bob)->getJson('/api/flows/add-task')->assertJsonPath('at', 'title')->assertJsonPath('answers', []);
        $this->actingAs($ann)->getJson('/api/flows/add-task?mode=practice')->assertJsonPath('at', 'title')->assertJsonPath('mode', 'practice')
            ->assertJsonPath('answers', []);
        $this->assertSame(4, DB::table('flow_runs')->count());
        $this->assertSame(3, DB::table('flow_runs')->where('user_id', $ann->id)->count());
    }

    public function test_a_practice_run_never_files(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);

        $q = '?mode=practice';
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'title', 'answer' => ['title' => 'Practice task']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'title']);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'day', 'answer' => ['value' => 'no']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'day'])->assertJsonPath('at', 'file');
        $this->postJson('/api/flows/add-task/acts/file'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')
            ->assertJsonPath('act.practice', true)->assertJsonPath('act.words', 'Added the task: Practice task.');
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'file'])->assertJsonPath('at', 'heard');
        $this->assertCount(0, $this->tasks(), 'the rehearsed task never stays');
        $this->assertSame(1, DB::table('users')->count(), 'the sample helper of the scenario never stays');
        // A flow that does not list practice has no practice runs.
        $this->getJson('/api/flows/add-task?mode=rehearsal')->assertStatus(422);
    }

    public function test_a_form_act_files_through_the_engine_once_and_a_refusal_comes_back_in_words(): void
    {
        $ann = $this->person('ann@example.test');
        $calls = [];
        $this->mock(ConstitutionalEngine::class, function (MockInterface $m) use (&$calls) {
            $m->shouldReceive('file')->andReturnUsing(function (string $form, ?User $actor, array $payload) use (&$calls) {
                $calls[] = [$form, $actor?->id, $payload];
                if (count($calls) === 1) {
                    throw new ConstitutionalViolation('Filing F-IND-010 requires role R-03; actor holds [R-01].', 'CGA Roles & Forms Chart');
                }
                if (count($calls) === 2) {
                    throw new TrainingRequired('Learn first.', 'resident', null, '/learn/resident');
                }

                return new EngineResult($form, new AuditEntry, ['ok' => true]);
            });
        });
        $this->actingAs($ann);
        $this->putJson('/api/flows/sign-test/answer', ['step' => 'which', 'answer' => ['petition_id' => 'p-1', 'extra' => 'dropped']]);
        $this->postJson('/api/flows/sign-test/next', ['from' => 'which'])->assertJsonPath('at', 'sign');

        $this->postJson('/api/flows/sign-test/acts/sign')->assertOk()
            ->assertJsonPath('act.status', 'refused')->assertJsonPath('act.form', 'F-IND-010')->assertJsonPath('act.name', 'Petition Signature')
            // Lane Q2: the person reads the form's name; the engine words go to the log (FlowRefusal::forAPerson).
            ->assertJsonPath('act.reason', 'Filing the petition signature form requires role R-03; actor holds [R-01].')
            ->assertJsonPath('act.citation', 'CGA Roles & Forms Chart')->assertJsonPath('act.who', ['R-03']);
        $this->postJson('/api/flows/sign-test/acts/sign')->assertOk()->assertJsonPath('act.status', 'refused')
            ->assertJsonPath('act.training.lesson_href', '/learn/resident');
        $this->postJson('/api/flows/sign-test/acts/sign')->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('again', false);
        $this->postJson('/api/flows/sign-test/acts/sign')->assertOk()->assertJsonPath('again', true);
        $this->getJson('/api/flows/sign-test')->assertJsonPath('acts.sign.status', 'accepted');

        $this->assertCount(3, $calls, 'two refusals may be tried again; the accepted act is never filed twice');
        $this->assertSame(['F-IND-010', $ann->id, ['petition_id' => 'p-1', 'source' => 'flow']], $calls[2]);
    }

    public function test_permissions_a_person_reads_and_changes_only_their_own_runs(): void
    {
        $ann = $this->person('ann@example.test');
        $bob = $this->person('bob@example.test');

        $this->getJson('/api/flows/add-task')->assertStatus(403);
        $this->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => 'x']])->assertStatus(403);
        $this->get('/flows/add-task')->assertRedirect('/login');
        $this->getJson('/api/flows/no-such-flow')->assertStatus(404);
        // Lane GF7: the first start is a flow of this API. A guest runs it only while the box has no account.
        $this->getJson('/api/flows/first-start')->assertStatus(403);
        $this->putJson('/api/flows/first-start/answer', ['step' => 'welcome', 'answer' => ['seen' => true]])->assertStatus(403);

        $annRun = $this->actingAs($ann)->getJson('/api/flows/add-task')->json('id');
        $this->actingAs($ann)->getJson('/api/flow-runs/'.$annRun)->assertOk()->assertJsonPath('flow', 'add-task');
        $this->actingAs($bob)->getJson('/api/flow-runs/'.$annRun)->assertStatus(404);
        $this->actingAs($bob)->getJson('/api/flow-runs/not-a-uuid')->assertStatus(404);

        // Bob's changes land on Bob's run only.
        $this->actingAs($bob)->putJson('/api/flows/add-task/answer', ['step' => 'title', 'answer' => ['title' => 'Bob task']])->assertOk();
        $this->actingAs($ann)->getJson('/api/flows/add-task')->assertJsonPath('answers', []);
        $this->actingAs($bob)->putJson('/api/flows/add-task/answer', ['step' => 'no-such-step', 'answer' => []])->assertStatus(404);
        $this->actingAs($bob)->putJson('/api/flows/add-task/position', ['at' => 'heard'])->assertStatus(409);
        $this->actingAs($bob)->putJson('/api/flows/add-task/answer', ['step' => 'file', 'answer' => ['status' => 'accepted']])->assertStatus(422);
        $this->actingAs($bob)->postJson('/api/flows/add-task/acts/title')->assertStatus(422);
    }

    public function test_the_first_start_alias_and_the_speak_address(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->get('/flows/first-start')->assertRedirect('/first-start');

        $this->app->instance(Synthesizer::class, new class implements Synthesizer
        {
            public function synthesize(string $text): array
            {
                return ['pcm' => str_repeat("\0", 64), 'rate' => 22050, 'width' => 2, 'channels' => 1];
            }
        });
        $r = $this->actingAs($ann)->post('/api/flows/add-task/speak', ['text' => 'What is the task?'], ['Accept' => 'audio/wav']);
        $r->assertOk();
        $this->assertSame('audio/wav', $r->headers->get('Content-Type'));
        $this->actingAs($ann)->postJson('/api/flows/add-task/speak', ['text' => str_repeat('a', \App\Services\Flows\FlowSpeech::MAX_TEXT)])->assertOk();
        $this->actingAs($ann)->postJson('/api/flows/add-task/speak', ['text' => str_repeat('a', \App\Services\Flows\FlowSpeech::MAX_TEXT + 1)])->assertStatus(422);
    }
}
