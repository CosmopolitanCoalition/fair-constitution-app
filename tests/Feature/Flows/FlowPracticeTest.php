<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\PetitionSignature;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\PracticeCompletions;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Lane GF2 - practice mode of the guided flows.
 *
 *   - rehearsal: a practice act goes through the REAL ConstitutionalEngine::file (the gates, the
 *     handler, the audit append) and shows the real answer, accepted or refused, and leaves nothing:
 *     every table holds the same rows, the audit chain head is unchanged, no job is queued or run,
 *     no broadcast, mail, notification, HTTP call or process leaves, the cache is as it was, an
 *     after-commit callback never runs. The same act in a real run does write all of it, so the
 *     zero is a real zero;
 *   - a form whose code has an effect a rehearsal cannot hold is refused by the linter for a
 *     practice flow, marked on the page, and answered "practice is not available" without filing;
 *   - the scenario of the proof flow: a sample world and a simulated other, built and gone on each
 *     practice request, the person's practice act replayed for the read of the next screen;
 *   - check questions are graded on the server (the page never gets the answers); a finished
 *     practice run records the completion; a completion grants nothing (the seam to training);
 *   - the scan of the application: its depth is pinned and no form with a handler is refused today.
 *
 * Runs on the sqlite fixture connection. The engine runs for real; its outside parts (the validator,
 * the roles, the training gate) are stubbed, and the audit append writes a sqlite twin of audit_log.
 */
class FlowPracticeTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    private string $dir;

    private string $fixtureApp;

    /** What the test handler did, in the order it did it. */
    public static array $did = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['flow_runs', 'flow_completions', 'personal_tasks', 'users', 'audit_log', 'instance_settings', 'practice_widgets', 'practice_clocks'] as $table) {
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
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->text('payload');
            $t->string('prev_hash', 64);
            $t->string('hash', 64);
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('practice_widgets', function ($t) {
            $t->id();
            $t->string('kind');
        });
        Schema::create('practice_clocks', function ($t) {
            $t->id();
            $t->string('clock');
            $t->timestampTz('fires_at');
        });
        // The run tables and the lesson tables of the practice path, from the one builder (Concerns/PracticeTables).
        $this->makePracticeTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'module' => 'system', 'event' => 'genesis', 'payload' => '{}',
            'prev_hash' => str_repeat('0', 64), 'hash' => hash('sha256', 'genesis'), 'created_at' => now()]);

        // The flow files: the shipped ones and their scenarios, and one practice flow that files a form.
        $this->dir = storage_path('framework/testing/flows-'.Str::random(8));
        File::ensureDirectoryExists($this->dir.'/scenarios');
        File::copy(resource_path('flows/add-task.json'), $this->dir.'/add-task.json');
        File::copyDirectory(resource_path('flows/scenarios'), $this->dir.'/scenarios');
        File::put($this->dir.'/sign-practice.json', json_encode([
            'id' => 'sign-practice', 'version' => 1, 'title' => 'add_task_title', 'catalogue' => 'c_flow', 'screens' => 'flows',
            'holders' => ['person'], 'audience' => ['R-03'], 'space' => 'community', 'facts' => ['mode'], 'modes' => ['real', 'practice'],
            'steps' => [
                ['id' => 'which', 'kind' => 'input', 'title' => 'add_task_what_h', 'say' => 'add_task_what_say',
                    'fields' => [['name' => 'petition_id', 'type' => 'text', 'label' => 'add_task_what_field', 'required' => true]]],
                ['id' => 'sign', 'kind' => 'act', 'title' => 'add_task_file_h', 'say' => 'add_task_file_say',
                    'act' => ['form' => 'F-IND-010', 'payload' => ['petition_id' => 'answers.which.petition_id']]],
                ['id' => 'after', 'kind' => 'info', 'title' => 'add_task_heard_h', 'say' => 'add_task_heard_say'],
            ],
        ]));
        $this->app->instance(FlowRegistry::class, new FlowRegistry($this->dir));
        $this->app->instance(Scenarios::class, new Scenarios($this->dir.'/scenarios'));

        // The scan reads a fixture app: the F-IND-010 handler file holds only what each test writes.
        $this->fixtureApp = storage_path('framework/testing/app-'.Str::random(8));
        $this->handlerSource('return [];');
        $this->app->instance(RehearsalScan::class, new RehearsalScan($this->fixtureApp));

        $this->mock(AssistantAccess::class, fn (MockInterface $m) => $m->shouldReceive('households')->andReturn([]));
        $this->mock(LockedAnswers::class, fn (MockInterface $m) => $m->shouldReceive('filter')->andReturnNull());

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        self::$did = [];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->fixtureApp);
        $this->dropPracticeTables();
        parent::tearDown();
    }

    private function handlerSource(string $body): void
    {
        File::ensureDirectoryExists($this->fixtureApp.'/Domain/Forms/Handlers');
        File::put($this->fixtureApp.'/Domain/Forms/Handlers/PetitionSignature.php',
            "<?php\nnamespace App\\Domain\\Forms\\Handlers;\nclass PetitionSignature\n{\n    public function handle()\n    {\n        {$body}\n    }\n}\n");
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, int> the row count of every table */
    private function rows(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
            $out[$t->name] = DB::table($t->name)->count();
        }

        return $out;
    }

    private function chainHead(): array
    {
        $h = DB::table('audit_log')->orderByDesc('seq')->first();

        return [(int) $h->seq, (string) $h->hash];
    }

    /** The real engine, with its outside parts stubbed and a sqlite twin of the audit append. */
    private function realEngine(?\Throwable $validatorThrows = null): void
    {
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null,
                ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $prev = (string) DB::table('audit_log')->orderByDesc('seq')->value('hash');
                $canonical = AuditService::canonicalJson($payload);
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'ref' => $ref, 'actor_user_id' => $actorId,
                    'payload' => $canonical, 'prev_hash' => $prev, 'hash' => AuditService::chainHash($prev, $canonical),
                    'rejected' => $rejected, 'blocked_reason' => $blockedReason, 'created_at' => now()]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->mock(ConstitutionalValidator::class, function (MockInterface $m) use ($validatorThrows) {
            $exp = $m->shouldReceive('check');
            $validatorThrows ? $exp->andThrow($validatorThrows) : $exp->andReturnNull();
        });
        $this->mock(TrainingGateService::class, fn (MockInterface $m) => $m->shouldReceive('assertMayAct')->andReturnNull());
        $this->app->instance(ResolvesRoles::class, new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return ['R-01', 'R-03'];
            }
        });
        // The F-IND-010 handler: every kind of effect a filing can have.
        $this->app->instance(PetitionSignature::class, new class implements FormHandler
        {
            public function module(): string
            {
                return 'practice';
            }

            public function event(): string
            {
                return 'practice.signed';
            }

            public function requiredRoles(): array
            {
                return [];
            }

            public function systemOnly(): bool
            {
                return false;
            }

            public function handle(?User $actor, array $payload): array
            {
                DB::table('practice_widgets')->insert(['kind' => 'signature']);
                DB::table('practice_clocks')->insert(['clock' => 'CLK-PRACTICE', 'fires_at' => now()->addDay()]);
                DB::afterCommit(fn () => DB::table('practice_widgets')->insert(['kind' => 'after-commit']));
                dispatch(new PracticeWriterJob('queued'));
                Bus::dispatchSync(new PracticeWriterJob('sync'));
                Queue::push(new PracticeWriterJob('pushed'));
                event(new PracticeBroadcast);
                Mail::to('someone@example.test')->send(new PracticeMail);
                Notification::send($actor, new PracticeNotice);
                Http::get('https://practice.example.test/hook');
                Process::run('echo practice');
                Cache::put('gf2-written', 'yes', 60);
                Cache::increment('gf2-count');
                Cache::forget('gf2-keep');
                FlowPracticeTest::$did[] = 'handled';

                return ['petition_id' => $payload['petition_id'] ?? null];
            }
        });
    }

    private function walkToSign(string $q): void
    {
        $this->putJson('/api/flows/sign-practice/answer'.$q, ['step' => 'which', 'answer' => ['petition_id' => 'p-1']])->assertOk();
        $this->postJson('/api/flows/sign-practice/next'.$q, ['from' => 'which'])->assertOk()->assertJsonPath('at', 'sign');
    }

    public function test_a_practice_act_runs_the_real_engine_and_leaves_nothing_then_a_real_act_writes_everything(): void
    {
        $ann = $this->person('ann@example.test');
        $this->realEngine();
        $this->actingAs($ann);
        // The outside world: the fakes a leak would reach.
        $outsideQueue = Queue::fake();
        $outsideBus = Bus::fake();
        $outsideNotes = Notification::fake();
        Http::fake();
        Process::fake();
        config(['mail.default' => 'array']);
        Cache::put('gf2-count', 5, 600);
        Cache::put('gf2-keep', 'kept', 600);

        $this->walkToSign('?mode=practice');
        $before = $this->rows();
        $head = $this->chainHead();

        $this->postJson('/api/flows/sign-practice/acts/sign?mode=practice')->assertOk()
            ->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true)->assertJsonPath('act.form', 'F-IND-010')
            ->assertJsonPath('act.name', 'Petition Signature')->assertJsonMissingPath('act.audit')
            ->assertJsonPath('act.held.jobs', 3)->assertJsonPath('act.held.broadcasts', 1)->assertJsonPath('act.held.mail', 1)
            ->assertJsonPath('act.held.notifications', 1)->assertJsonPath('act.held.http', 1)->assertJsonPath('act.held.processes', 1);
        $this->assertSame(['handled'], self::$did, 'the real handler ran');

        // Nothing stays: every table, the chain head, and every outside channel.
        $after = $this->rows();
        $this->assertSame($before, $after, 'every table holds the same rows (flow_runs keeps the practice record in its own row)');
        $this->assertSame($head, $this->chainHead(), 'the audit chain head is unchanged');
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Notification::assertNothingSent();
        Http::assertNothingSent();
        Process::assertNothingRan();
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages(), 'no mail left');
        $this->assertNull(Cache::get('gf2-written'));
        $this->assertSame(5, (int) Cache::get('gf2-count'));
        $this->assertSame('kept', Cache::get('gf2-keep'));
        $this->assertFalse(Rehearsal::open());
        $this->assertSame($outsideQueue, Queue::getFacadeRoot(), 'the queue is given back');
        $this->assertSame($outsideBus, Bus::getFacadeRoot(), 'the job dispatcher is given back');
        $this->assertSame($outsideNotes, Notification::getFacadeRoot(), 'the notifier is given back');

        // The practice answer stays in the practice run only; the real run has none.
        $this->getJson('/api/flows/sign-practice?mode=practice')->assertJsonPath('acts.sign.status', 'accepted');
        $this->getJson('/api/flows/sign-practice')->assertJsonPath('acts', [])->assertJsonPath('answers', []);

        // The same act in a real run writes all of it: the zero above is a real zero.
        $this->walkToSign('');
        $this->postJson('/api/flows/sign-practice/acts/sign')->assertOk()->assertJsonPath('act.status', 'accepted')
            ->assertJsonMissingPath('act.practice');
        $real = $this->rows();
        $this->assertSame($before['practice_widgets'] + 2, $real['practice_widgets'], 'the row and the after-commit row');
        $this->assertSame($before['practice_clocks'] + 1, $real['practice_clocks']);
        $this->assertSame($before['audit_log'] + 1, $real['audit_log']);
        $this->assertNotSame($head, $this->chainHead());
        $this->assertSame('yes', Cache::get('gf2-written'));
        Bus::assertDispatched(PracticeWriterJob::class);
        Notification::assertSentTimes(PracticeNotice::class, 1);
        Http::assertSentCount(1);
    }

    public function test_a_refused_practice_act_shows_the_reason_and_leaves_no_rejection_entry(): void
    {
        $ann = $this->person('ann@example.test');
        $this->realEngine(new ConstitutionalViolation('A petition needs its place.', 'Art. II §6'));
        $this->actingAs($ann);
        Queue::fake();
        $this->walkToSign('?mode=practice');
        $before = $this->rows();
        $head = $this->chainHead();

        $this->postJson('/api/flows/sign-practice/acts/sign?mode=practice')->assertOk()
            ->assertJsonPath('act.status', 'refused')->assertJsonPath('act.practice', true)
            ->assertJsonPath('act.reason', 'A petition needs its place.')->assertJsonPath('act.citation', 'Art. II §6')
            ->assertJsonPath('act.who', ['R-03']);
        $this->assertSame($before, $this->rows());
        $this->assertSame($head, $this->chainHead(), 'the rejection entry the engine wrote was rolled back');
        $this->assertSame([], self::$did, 'a refused filing never reached the handler');

        // A real refusal does keep its rejection entry: the engine's own rule.
        $this->walkToSign('');
        $this->postJson('/api/flows/sign-practice/acts/sign')->assertOk()->assertJsonPath('act.status', 'refused');
        $this->assertSame($before['audit_log'] + 1, DB::table('audit_log')->count());
        $this->assertTrue((bool) DB::table('audit_log')->orderByDesc('seq')->value('rejected'));
    }

    public function test_a_form_a_rehearsal_cannot_hold_is_refused_by_the_linter_marked_on_the_page_and_never_filed(): void
    {
        $this->handlerSource("file_put_contents('/tmp/x', 'y');\n        return [];");
        $this->app->instance(RehearsalScan::class, new RehearsalScan($this->fixtureApp));
        $def = app(FlowRegistry::class)->get('sign-practice');

        $faults = implode("\n", app(FlowValidator::class)->validate($def));
        $this->assertMatchesRegularExpression('/form F-IND-010 cannot be rehearsed \(files at .*PetitionSignature\.php:7\); drop practice from modes/', $faults);
        $real = $def;
        $real['modes'] = ['real'];
        $this->assertDoesNotMatchRegularExpression('/cannot be rehearsed/', implode("\n", app(FlowValidator::class)->validate($real)), 'a real-only flow may use it');

        $ann = $this->person('ann@example.test');
        $this->mock(ConstitutionalEngine::class, fn (MockInterface $m) => $m->shouldNotReceive('file'));
        $this->actingAs($ann);
        $this->get('/flows/sign-practice?mode=practice')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Flows/Run', false)->where('definition.steps.1.practice_unavailable', true)->where('practice_built', true));
        $this->walkToSign('?mode=practice');
        $this->postJson('/api/flows/sign-practice/acts/sign?mode=practice')->assertOk()
            ->assertJsonPath('act.status', 'practice_unavailable')
            ->assertJsonPath('act.reason', 'Practice is not available for this step. Nothing was filed.');
        $this->postJson('/api/flows/sign-practice/next?mode=practice', ['from' => 'sign'])->assertOk()->assertJsonPath('at', 'after');
    }

    public function test_the_scenario_world_and_the_simulated_other_carry_across_screens_and_never_stay(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann);
        $q = '?mode=practice';
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'title', 'answer' => ['title' => 'Practice the vote']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'title']);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'day', 'answer' => ['value' => 'no']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'day'])->assertJsonPath('at', 'file');
        $before = $this->rows();

        $this->postJson('/api/flows/add-task/acts/file'.$q)->assertOk()
            ->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true)
            ->assertJsonPath('act.words', 'Added the task: Practice the vote.')
            ->assertJsonPath('act.others.0.by', 'Sample helper')->assertJsonPath('act.others.0.status', 'accepted')
            ->assertJsonPath('act.others.0.words', "Added the task: Sample task on the helper's own list.");
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'file'])->assertJsonPath('at', 'heard');

        // The next screen reads the practice world: the scenario's sample task and the person's act, replayed.
        $words = $this->getJson('/api/flows/add-task/steps/heard'.$q)->assertOk()->assertJsonPath('practice', true)->json('words');
        $this->assertStringStartsWith('You have 2 open tasks.', $words);
        $this->assertStringContainsString('Sample task A', $words);
        $this->assertStringContainsString('Practice the vote', $words);
        // The helper's task went to the helper's own list, as the other's line says: the person's list never shows it.
        $this->assertStringNotContainsString('helper', $words);
        $this->assertSame($before, $this->rows(), 'no task, no sample person, nothing stays');
        $this->assertSame(1, DB::table('users')->count());
        // The real list is empty: a real read sees nothing of the practice.
        $this->getJson('/api/flows/add-task/steps/heard')->assertStatus(409);
    }

    public function test_check_questions_are_graded_on_the_server_and_a_finished_practice_records_a_completion_that_grants_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $this->mock(ConstitutionalEngine::class, fn (MockInterface $m) => $m->shouldNotReceive('file'));
        $this->actingAs($ann);
        $q = '?mode=practice';

        // The page never gets the right answers.
        $this->get('/flows/add-task'.$q)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('definition.steps.6.kind', 'check')->missing('definition.steps.6.questions.0.answer')
            ->missing('definition.steps.6.questions.1.answer')->where('completion', null));

        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'title', 'answer' => ['title' => 'Practice']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'title']);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'day', 'answer' => ['value' => 'no']]);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'day']);
        $this->postJson('/api/flows/add-task/acts/file'.$q)->assertJsonPath('act.status', 'accepted');
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'file'])->assertJsonPath('at', 'heard');
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'heard'])->assertJsonPath('at', 'check')->assertJsonPath('finished', false);

        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'check'])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['where' => 'own']]])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['where' => 'own', 'practice' => 'maybe']]])->assertStatus(422);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['where' => 'everyone', 'practice' => 'nothing']]])->assertOk()
            ->assertJsonPath('answers.check.right', 1)->assertJsonPath('answers.check.of', 2)->assertJsonPath('answers.check.passed', false);
        $this->putJson('/api/flows/add-task/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['where' => 'own', 'practice' => 'nothing']]])->assertOk()
            ->assertJsonPath('answers.check.right', 2)->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/add-task/next'.$q, ['from' => 'check'])->assertJsonPath('finished', true);
        $this->postJson('/api/flows/add-task/finish'.$q)->assertOk()->assertJsonPath('completion.passed', true)
            ->assertJsonPath('completion.right', 2)->assertJsonPath('completion.of', 2)->assertJsonPath('completion.version', 1)
            ->assertJsonPath('completion.flow', 'add-task');

        $row = DB::table('flow_completions')->where('user_id', $ann->id)->sole();
        $this->assertTrue((bool) $row->passed);
        $this->assertNotNull($row->passed_at);

        // THE SEAM (ruling 2026-12-19): a passed practice completes the lessons that name its flow.
        // No lesson names add-task, so nothing is filed (the engine mock above refuses any filing).
        $this->assertSame([], app(PracticeCompletions::class)->grants($ann, 'add-task'));
        $this->assertSame(1, DB::table('audit_log')->count(), 'only the genesis row');

        // A real run of the same flow has no check and records no completion.
        $this->actingAs($ann)->getJson('/api/flows/add-task')->assertJsonPath('path', ['title', 'day', 'file', 'not-saved']);
        $this->assertSame(1, DB::table('flow_completions')->count());
    }

    /**
     * Lane T1: the grand tour plays a flow on a tour run: a practice run with the subject "tour",
     * apart from the person's own practice run. The page gets the script (a proof walk; no right
     * answer of a check, work row W-1030). Each branch of the flow is a run of its own (W-1029). The walk leaves nothing, records no completion, and the tour
     * resumes where the viewer stopped.
     */
    public function test_the_tour_plays_a_flow_on_its_own_run_leaves_nothing_and_records_no_completion(): void
    {
        File::ensureDirectoryExists($this->dir.'/tour');
        File::put($this->dir.'/tour/tour.json', json_encode(['chapters' => [
            ['id' => 'household', 'title' => 'ch_household', 'flows' => ['add-task', 'sign-practice']],
        ], 'cannot' => ['sign-practice' => 'why_no_practice']]));
        $tour = app(\App\Services\Flows\Tour\FlowTour::class);
        $this->assertSame([], $tour->faults());
        $this->assertSame(['add-task'], $tour->order());

        // A guest sees the door and signs in to play.
        $this->get('/tour/flows')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Tour/Flows')->where('signed_in', false)
            ->where('count', 1)->where('first', 'add-task')->where('resume', null)
            ->where('stops', 2)->where('chapters.0.flows.0.walks.1.walk', 'tomorrow')->where('chapters.0.flows.0.walks.1.label', 'walk_add_task__tomorrow')
            ->where('chapters.0.flows.0.plays', true)->where('chapters.0.flows.1.plays', false)->where('chapters.0.flows.1.why', 'why_no_practice'));
        $this->get('/tour/flows/add-task')->assertRedirect('/login');

        $ann = $this->person('ann@example.test');
        $this->mock(ConstitutionalEngine::class, fn (MockInterface $m) => $m->shouldNotReceive('file'));
        $this->actingAs($ann);
        $audit = DB::table('audit_log')->orderByDesc('seq')->first(['seq', 'hash']);

        // A flow the tour cannot play opens the door.
        $this->get('/tour/flows/sign-practice')->assertRedirect('/tour/flows');
        $this->get('/tour/flows/no-such-flow')->assertNotFound();

        $script = null;
        $this->get('/tour/flows/add-task')->assertOk()->assertInertia(function (Assert $p) use (&$script) {
            $p->component('Flows/Run')->where('run.mode', 'practice')->where('run.subject', 'tour')->where('run.at', 'title')
                ->where('tour.flow', 'add-task')->where('tour.index', 0)->where('tour.of', 1)->where('tour.prev', null)->where('tour.next', null)
                ->where('tour.chapter', 'household')->missing('definition.steps.6.questions.0.answer')
                // Work row W-1029: the first branch plays; the stop after it is the second branch of the same flow.
                ->where('tour.walk', 'no-day')->where('tour.walk_index', 0)->where('tour.walk_of', 2)
                ->where('tour.walks.0.label', 'walk_add_task__no_day')->where('tour.next_stop', ['flow' => 'add-task', 'walk' => 'tomorrow'])
                // Work row W-1030: the script names the check step and holds no right answer.
                ->where('tour.script.checks', ['check']);
            $script = $p->toArray()['props']['tour']['script'];
            // No right answer of a check question is anywhere in the page data of a tour.
            $props = json_encode($p->toArray()['props']);
            $this->assertStringNotContainsString('"answer":"own"', $props);
            $this->assertStringNotContainsString('{"where":"own","practice":"nothing"}', $props);

            return $p;
        });
        $this->assertSame(1, DB::table('flow_runs')->where('subject_ref', 'tour')->where('mode', 'practice')->count());
        $before = $this->rows(); // with the tour run itself: the one row a tour keeps
        $this->assertSame('add-task', $tour->resume(\App\Services\Flows\FlowHolder::person($ann)));

        // The page plays the script through the flow API on the tour run.
        $q = '?mode=practice&subject=tour';
        $state = $this->getJson('/api/flows/add-task'.$q)->assertOk()->json();
        for ($n = 0; ! $state['finished'] && $n < 20; $n++) {
            $at = $state['at'];
            $step = collect(app(FlowRegistry::class)->get('add-task')['steps'])->firstWhere('id', $at);
            if ($step['kind'] === 'act') {
                $this->postJson('/api/flows/add-task/acts/'.$at.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
            } elseif ($step['kind'] === 'check') {
                // Work row W-1030: in "watch" the node answers the check of a tour run. No option goes either way.
                $this->assertContains($at, $script['checks']);
                $kept = $this->putJson('/api/flows/add-task/answer'.$q, ['step' => $at, 'answer' => ['watch' => true]])->assertOk()
                    ->assertJsonPath('answers.'.$at.'.passed', true)->assertJsonPath('answers.'.$at.'.watched', true)->json('answers.'.$at);
                $this->assertSame([], (array) $kept['values'], 'the kept answer of a watched check holds no option');
            } elseif (isset($script['answers'][$at])) {
                $this->putJson('/api/flows/add-task/answer'.$q, ['step' => $at, 'answer' => $script['answers'][$at]])->assertOk();
            }
            $state = $this->postJson('/api/flows/add-task/next'.$q, ['from' => $at])->assertOk()->json();
        }
        $this->assertTrue($state['finished']);
        $this->postJson('/api/flows/add-task/finish'.$q)->assertOk()->assertJsonPath('completion', null)->assertJsonPath('training', []);

        // Nothing stayed: the rows, the audit chain head, no completion. The person's own practice run was not touched.
        $this->assertSame($before, $this->rows());
        $this->assertEquals($audit, DB::table('audit_log')->orderByDesc('seq')->first(['seq', 'hash']));
        $this->assertSame(0, DB::table('flow_completions')->count(), 'A tour run records no completion.');
        $this->assertSame(0, DB::table('flow_runs')->where('subject_ref', '')->count());

        // Work row W-1029: the first branch is seen; the tour resumes at the second branch of the same flow.
        $holder = \App\Services\Flows\FlowHolder::person($ann);
        $this->assertSame(['flow' => 'add-task', 'walk' => 'tomorrow', 'n' => 1, 'of' => 2], $tour->resumeStop($holder));
        $this->get('/tour/flows')->assertOk()->assertInertia(fn (Assert $p) => $p->where('signed_in', true)->where('started', true)
            ->where('resume', 'add-task')->where('resume_walk', 'tomorrow')->where('chapters.0.flows.0.seen', false)->where('chapters.0.flows.0.walks_seen', ['no-day']));
        $this->get('/tour/flows/add-task?walk=no-such-walk')->assertRedirect('/tour/flows/add-task');
        $this->get('/tour/flows/add-task?walk=tomorrow')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.subject', 'tour:tomorrow')->where('run.at', 'title')
            ->where('tour.walk', 'tomorrow')->where('tour.walk_index', 1)->where('tour.next_stop', null)
            ->where('tour.script.answers.day', ['value' => 'yes'])->where('tour.script.answers.which-day', ['value' => 'tomorrow']));
        // The second branch is played to its end on its own run: the tour then has nothing to resume, and the door marks the flow seen.
        $q2 = '?mode=practice&subject=tour:tomorrow';
        $state = $this->getJson('/api/flows/add-task'.$q2)->assertOk()->json();
        $script2 = (array) $tour->script(app(FlowRegistry::class)->get('add-task'), 'tomorrow');
        for ($n = 0; ! $state['finished'] && $n < 20; $n++) {
            $at = $state['at'];
            $step = collect(app(FlowRegistry::class)->get('add-task')['steps'])->firstWhere('id', $at);
            if ($step['kind'] === 'act') {
                $this->postJson('/api/flows/add-task/acts/'.$at.$q2)->assertOk()->assertJsonPath('act.status', 'accepted');
            } elseif ($step['kind'] === 'check') {
                $this->putJson('/api/flows/add-task/answer'.$q2, ['step' => $at, 'answer' => ['watch' => true]])->assertOk();
            } elseif (isset(((array) $script2['answers'])[$at])) {
                $this->putJson('/api/flows/add-task/answer'.$q2, ['step' => $at, 'answer' => ((array) $script2['answers'])[$at]])->assertOk();
            }
            $state = $this->postJson('/api/flows/add-task/next'.$q2, ['from' => $at])->assertOk()->json();
        }
        $this->assertTrue($state['finished']);
        $this->assertNull($tour->resume($holder));
        $this->assertSame(0, DB::table('flow_completions')->count(), 'A tour run records no completion.');
        $this->get('/tour/flows')->assertOk()->assertInertia(fn (Assert $p) => $p->where('resume', null)->where('chapters.0.flows.0.seen', true));
        $this->get('/tour/flows/add-task')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.at', 'title')->where('run.finished', false)->where('run.pass', 2));

        // Work row W-1030: the node answers a check only on a tour run. On the person's own practice run it refuses.
        $this->putJson('/api/flows/add-task/answer?mode=practice', ['step' => 'check', 'answer' => ['watch' => true]])->assertStatus(422);
        $this->assertSame(0, DB::table('flow_completions')->count());
    }

    public function test_the_shipped_scenario_and_flows_are_sound_and_scenario_names_are_samples(): void
    {
        $this->app->instance(RehearsalScan::class, new RehearsalScan);
        $def = app(FlowRegistry::class)->get('add-task');
        $this->assertSame([], app(FlowValidator::class)->validate($def, 'add-task.json'));
        $scenarios = app(Scenarios::class);
        $s = $scenarios->get('sample-task-list');
        $this->assertIsArray($s);
        $bad = function (callable $mutate) use ($s, $def, $scenarios) {
            $x = $s;
            $mutate($x);

            return implode("\n", $scenarios->validate($x, $def, app(RehearsalScan::class)));
        };
        $this->assertSame('', $bad(fn () => null));
        $this->assertMatchesRegularExpression('/plainly sample name/', $bad(function (&$x) { $x['cast'][0]['name'] = 'Maria Lopez'; }));
        $this->assertMatchesRegularExpression('/plainly sample name/', $bad(function (&$x) { $x['world'][0]['with']['title'] = 'Buy milk at Main Street'; }));
        $this->assertMatchesRegularExpression('/make must be one of task/', $bad(function (&$x) { $x['world'][0]['make'] = 'bank_account'; }));
        $this->assertMatchesRegularExpression('/after names no act step/', $bad(function (&$x) { $x['moves'][0]['after'] = 'heard'; }));
        $this->assertMatchesRegularExpression('/by names no cast member/', $bad(function (&$x) { $x['moves'][0]['by'] = 'clerk'; }));
        $this->assertMatchesRegularExpression('/not a writing service/', $bad(function (&$x) { $x['moves'][0]['act'] = ['service' => 'tasks.read']; }));

        $flow = $def;
        $flow['practice'] = 'no-such-scenario';
        $this->assertMatchesRegularExpression('/scenario no-such-scenario is not in/', implode("\n", app(FlowValidator::class)->validate($flow)));
        $flow = $def;
        $flow['modes'] = ['real'];
        $this->assertMatchesRegularExpression('/modes does not list practice/', implode("\n", app(FlowValidator::class)->validate($flow)));
        $flow = $def;
        $flow['steps'][6]['questions'][0]['answer'] = 'maybe';
        $flow['steps'][3]['cite'] = ['founding:IX', 'law:no_such_kind', 'Art. II'];
        $faults = implode("\n", app(FlowValidator::class)->validate($flow));
        $this->assertMatchesRegularExpression('/answer must be one of its option values/', $faults);
        $this->assertMatchesRegularExpression('/founding:IX names no article/', $faults);
        $this->assertMatchesRegularExpression('/law:no_such_kind names no kind of law/', $faults);
        $this->assertMatchesRegularExpression('/cite Art\. II is not law:<id>/', $faults);
    }

    public function test_the_scan_of_the_application_finds_each_kind_and_refuses_no_form_today(): void
    {
        $this->assertSame(6, RehearsalScan::DEPTH, 'a change of depth is deliberate: read the class comment');
        foreach ([
            'files' => "Storage::disk('local')->put('a', 'b');",
            'network' => "curl_init('https://example.test');",
            'process' => "shell_exec('ls');",
            'other store' => "Redis::set('a', 'b');",
            'direct broadcast' => "Broadcast::connection('pusher');",
        ] as $kind => $line) {
            $this->handlerSource($line."\n        return [];");
            $hits = (new RehearsalScan($this->fixtureApp))->form('F-IND-010');
            $this->assertCount(1, $hits, $kind);
            $this->assertStringStartsWith($kind.' at ', $hits[0]);
        }
        // A comment, a string and a method of that name are not calls.
        $this->handlerSource("// file_put_contents('x');\n        \$a = 'shell_exec(1)';\n        return \$this->rename('x');");
        $this->assertSame([], (new RehearsalScan($this->fixtureApp))->form('F-IND-010'));

        $scan = new RehearsalScan;
        $refused = [];
        foreach (array_keys(\App\Domain\Forms\FormRegistry::HANDLERS) as $form) {
            if ($scan->form($form) !== []) {
                $refused[$form] = $scan->form($form);
            }
        }
        $this->assertSame([], $refused, 'forms a rehearsal cannot hold today');
        $this->assertSame([], app(FlowActs::class)->practiceBlock(['service' => 'tasks.add']));
    }

    public function test_a_class_named_only_in_static_calls_is_read_method_by_method(): void
    {
        $helper = function (string $clean, string $other = "unlink('/tmp/x');") {
            File::ensureDirectoryExists($this->fixtureApp.'/Services');
            File::put($this->fixtureApp.'/Services/Helper.php',
                "<?php\nnamespace App\\Services;\nclass Helper\n{\n    public static function clean(string \$v): string\n    {\n        {$clean}\n    }\n\n    public function remove(): void\n    {\n        {$other}\n    }\n\n    public static function wipe(): void\n    {\n        rmdir('/tmp/y');\n    }\n}\n");
        };
        // The folder of the fixture app has a random name: the lines are compared as `app/...`.
        $scan = fn () => preg_replace('#^(\w+ at )app-\w+/#', '$1app/', (new RehearsalScan($this->fixtureApp))->form('F-IND-010'));

        // The handler runs one static method that changes nothing: the file call of another method is not reached.
        $helper('return trim($v);');
        $this->handlerSource("return [\\App\\Services\\Helper::clean('a')];");
        $this->assertSame([], $scan());

        // A call inside the method that is run is found, with its own line.
        $helper("touch('/tmp/z');\n        return \$v;");
        $this->assertSame(['files at app/Services/Helper.php:7'], $scan());

        // A second static method that is run is read too.
        $helper('return trim($v);');
        $this->handlerSource("\\App\\Services\\Helper::wipe();\n        return [\\App\\Services\\Helper::clean('a')];");
        $this->assertSame(['files at app/Services/Helper.php:17'], $scan());

        // The method calls other code of its class: the whole class is read.
        $helper('return self::other($v);');
        $this->handlerSource("return [\\App\\Services\\Helper::clean('a')];");
        $this->assertSame(['files at app/Services/Helper.php:12', 'files at app/Services/Helper.php:17'], $scan());

        // Any mention that is not a static call reads the whole class: an object, a class name, a method that is not static.
        $helper('return trim($v);');
        foreach ([
            "\$h = new \\App\\Services\\Helper;\n        return [\\App\\Services\\Helper::clean('a')];",
            "return [app(\\App\\Services\\Helper::class), \\App\\Services\\Helper::clean('a')];",
            "return [\\App\\Services\\Helper::remove()];",
            "return [\\App\\Services\\Helper::absent()];",
        ] as $body) {
            $this->handlerSource($body);
            $this->assertSame(['files at app/Services/Helper.php:12', 'files at app/Services/Helper.php:17'], $scan(), $body);
        }

        // The classes the method names are followed from the method.
        $helper('return \\App\\Services\\Deeper::run($v);');
        File::put($this->fixtureApp.'/Services/Deeper.php', "<?php\nnamespace App\\Services;\nclass Deeper\n{\n    public static function run(string \$v): string\n    {\n        return (string) shell_exec(\$v);\n    }\n}\n");
        $this->handlerSource("return [\\App\\Services\\Helper::clean('a')];");
        $this->assertSame(['process at app/Services/Deeper.php:7'], $scan());
    }

    public function test_a_rehearsal_inside_a_rehearsal_is_refused_and_the_open_flag_clears_after_a_fault(): void
    {
        $r = new Rehearsal;
        try {
            $r->run(function () use ($r) {
                $this->assertTrue(Rehearsal::open());
                $r->run(fn () => null);
            });
            $this->fail('a nested rehearsal must be refused');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('already open', $e->getMessage());
        }
        $this->assertFalse(Rehearsal::open());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_connection_the_act_opens_during_the_rehearsal_is_rolled_back_too(): void
    {
        $file = storage_path('framework/testing/practice-side-'.Str::random(8).'.sqlite');
        touch($file);
        config(['database.connections.practice_side' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false]]);
        try {
            Schema::connection('practice_side')->create('beats', fn ($t) => $t->id());
            DB::purge('practice_side');
            $this->assertArrayNotHasKey('practice_side', DB::getConnections(), 'closed before the rehearsal');

            (new Rehearsal)->run(function () {
                // A separate session that commits at once, like the districting beat connection.
                DB::connection('practice_side')->table('beats')->insert(['id' => 1]);
                DB::connection('practice_side')->transaction(fn () => DB::connection('practice_side')->table('beats')->insert(['id' => 2]));
                $this->assertSame(2, DB::connection('practice_side')->table('beats')->count());
            });
            $this->assertSame(0, DB::connection('practice_side')->table('beats')->count(), 'nothing stays on the other connection');
            $this->assertSame(0, DB::connection('practice_side')->transactionLevel());
        } finally {
            DB::purge('practice_side');
            @unlink($file);
        }
    }
}

class PracticeWriterJob implements ShouldQueue
{
    public function __construct(public string $how) {}

    public function handle(): void
    {
        DB::table('practice_widgets')->insert(['kind' => 'job-'.$this->how]);
    }
}

class PracticeBroadcast implements ShouldBroadcast
{
    public function broadcastOn(): array
    {
        return [new Channel('practice')];
    }
}

class PracticeMail extends Mailable
{
    public function build(): static
    {
        return $this->subject('Practice')->html('<p>Practice</p>');
    }
}

class PracticeNotice extends BaseNotification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
