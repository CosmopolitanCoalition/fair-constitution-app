<?php

namespace Tests\Feature;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetupRehearsal;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A step handler for the tests. It counts its saves and writes one row on each save.
 */
class FakeSetupStep extends BaseStepPage
{
    public int $saves = 0;

    public bool $allow = true;

    public ?string $probeResult = null;

    public function __construct(private readonly string $stepId = 'T1.1') {}

    public function id(): string
    {
        return $this->stepId;
    }

    public function authorize(Request $request, array $ctx): bool
    {
        return $this->allow;
    }

    public function props(Request $request, array $ctx): array
    {
        return ['name' => null];
    }

    public function sample(array $ctx): array
    {
        return ['name' => 'Sam Rivera'];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['name' => ['required', 'string', 'max:40']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $this->saves++;
        DB::table('setup_test_saves')->insert(['step' => $this->stepId, 'name' => $data['name']]);

        return ['next' => '/setup/walk/T1.2', 'summary' => 'Name saved', 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return $this->probeResult;
    }
}

/** A progress store that fails on every record, for the rescue around it in StepController::save. */
class ThrowingSetupProgress extends SetupProgress
{
    public int $calls = 0;

    public function record(string $stepId, string $scope, ?string $userId, string $state = 'done', ?string $summary = null): void
    {
        $this->calls++;

        throw new \RuntimeException('the progress store is down');
    }
}

/**
 * Setup flow wave V1 (W-0767, W-0768): the one real save address, and the rehearsal that saves
 * nothing. Runs on the sqlite fixture connection with a step list of two test steps.
 */
class SetupStepSaveTest extends TestCase
{
    private FakeSetupStep $once;

    private FakeSetupStep $plain;

    private FakeSetupStep $boxStep;

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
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
        Schema::dropIfExists('setup_test_saves');
        Schema::create('setup_test_saves', function ($t) {
            $t->increments('id');
            $t->string('step');
            $t->string('name');
        });

        config(['cga.setup_steps' => [
            'stages' => ['T1'],
            'variants' => ['owner_full'],
            'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'],
            'steps' => [
                $this->row('T1.1', 'yes', ['page' => ['component' => 'Setup/PersonalFirstRun', 'part' => 'language']]),
                $this->row('T1.2', 'once'),
                $this->row('T1.3', 'yes'),
                $this->row('T1.4', 'yes', ['asked' => ['box'], 'scope' => 'box', 'page' => ['component' => 'Setup/PersonalFirstRun', 'part' => 'kind']]),
                $this->row('T1.5', 'yes', ['asked' => ['box'], 'scope' => 'box', 'terminal' => true]),
                $this->row('T1.6', 'yes', ['asked' => ['nobody'], 'scope' => 'none']),
            ],
        ]]);
        $this->plain = new FakeSetupStep('T1.1');
        $this->once = new FakeSetupStep('T1.2');
        $this->boxStep = new FakeSetupStep('T1.4');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_1', $this->plain);
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_2', $this->once);
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_4', $this->boxStep);
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_5', new FakeSetupStep('T1.5'));
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_6', new FakeSetupStep('T1.6'));

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function row(string $id, string $repeat, array $with = []): array
    {
        return array_merge(['id' => $id, 'stage' => 'T1', 'kind' => 'required', 'asked' => ['box', 'person'], 'box_kinds' => ['full', 'satellite'],
            'light' => true, 'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'], 'repeat' => $repeat, 'page' => null,
            'terminal' => false, 'person' => null, 'choices' => 0, 'scope' => 'both', 'flow' => 'setup',
            'later_devices' => ['phone', 'tablet', 'desktop'], 'hidden_for' => [], 'needs_online' => false], $with);
    }

    private function person(bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sam Rivera', 'email' => $id.'@example.org', 'password' => 'x',
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_a_step_with_no_handler_answers_404(): void
    {
        $this->postJson('/api/setup/step/T1.3', ['name' => 'Sam'])->assertNotFound();
        $this->postJson('/api/setup/step/NO.1', ['name' => 'Sam'])->assertNotFound();
        $this->assertSame(0, DB::table('setup_test_saves')->count());
    }

    public function test_a_refused_person_gets_403(): void
    {
        $this->plain->allow = false;
        $this->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])->assertForbidden();
        $this->assertSame(0, $this->plain->saves);
    }

    public function test_wrong_answers_get_the_rule_messages(): void
    {
        $this->postJson('/api/setup/step/T1.1', ['name' => str_repeat('x', 41)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
        $this->postJson('/api/setup/step/T1.1', [])->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->assertSame(0, $this->plain->saves);
    }

    public function test_a_step_set_once_that_is_done_answers_409(): void
    {
        $this->once->probeResult = 'done';
        $this->postJson('/api/setup/step/T1.2', ['name' => 'Sam'])
            ->assertStatus(409)
            ->assertJson(['error' => 'This is set once. It cannot change here.']);
        $this->assertSame(0, $this->once->saves);

        $this->once->probeResult = 'not_started';
        $this->postJson('/api/setup/step/T1.2', ['name' => 'Sam'])->assertOk();
        $this->assertSame(1, $this->once->saves);
    }

    public function test_a_good_answer_is_saved_once(): void
    {
        $this->actingAs($this->person(true))
            ->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])
            ->assertOk()
            ->assertExactJson(['ok' => true, 'next' => '/setup/walk/T1.2', 'reload' => false]);
        $this->assertSame(1, $this->plain->saves);
        $this->assertSame(1, DB::table('setup_test_saves')->count());
    }

    public function test_a_later_person_cannot_save_a_box_step(): void
    {
        $this->person(true); // the box owner exists, so the next person is a later person
        $later = $this->person(false);

        $this->actingAs($later)->postJson('/api/setup/step/T1.4', ['name' => 'Sam'])
            ->assertForbidden()
            ->assertJson(['error' => 'This step is not asked of you on this box.']);
        $this->assertSame(0, $this->boxStep->saves);

        // The person half of a split step stays open to a later person.
        $this->actingAs($later)->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])->assertOk();
        $this->assertSame(1, $this->plain->saves);
        $this->assertSame(1, DB::table('setup_test_saves')->count());
    }

    public function test_a_terminal_row_and_a_row_asked_of_nobody_are_never_saved(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson('/api/setup/step/T1.5', ['name' => 'Sam'])->assertForbidden();
        $this->actingAs($owner)->postJson('/api/setup/step/T1.6', ['name' => 'Sam'])->assertForbidden();
        $this->actingAs($owner)->postJson('/api/setup/step/T1.4', ['name' => 'Sam'])->assertOk();
        $this->assertSame(1, DB::table('setup_test_saves')->count());
        $this->assertSame(['T1.4'], DB::table('setup_test_saves')->pluck('step')->all());
    }

    public function test_the_real_page_of_a_step(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->get('/setup/walk/T1.1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)
                ->where('name', null)
                ->where('setup.mode', 'real')
                ->where('setup.step', 'T1.1')
                ->where('setup.next_url', '/setup/stage/T1.2')
                ->where('setup.save_url', '/api/setup/step/T1.1'));
        $this->actingAs($owner)->get('/setup/walk/T1.1?run=again')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)
                ->where('setup.mode', 'again')
                ->where('setup.next_url', '/setup/stage/T1.2'));
        // A step with no page and a step with no handler open their card. A step not in the list is not found.
        $this->actingAs($owner)->get('/setup/walk/T1.2')->assertRedirect('/setup/stage/T1.2');
        $this->actingAs($owner)->get('/setup/walk/T1.3')->assertRedirect('/setup/stage/T1.3');
        $this->actingAs($owner)->get('/setup/walk/NO.1')->assertNotFound();

        // A later person cannot open a box step. Nobody signed in goes to sign in.
        $this->actingAs($this->person(false))->get('/setup/walk/T1.4')->assertForbidden();
        $this->assertSame([], SetupRun::writes());
    }

    public function test_a_refused_visitor_with_no_account_goes_to_the_setup_entry(): void
    {
        // No account exists yet: the visitor is the owner to be. A refusal sends them to /setup,
        // never to /login (there is no account to sign in with).
        $this->plain->allow = false;
        $this->get('/setup/walk/T1.1')->assertRedirect('/setup');
        $this->plain->allow = true;
        $this->get('/setup/walk/T1.1')->assertOk();

        // Accounts exist: a visitor who is not signed in is not asked the step and goes to sign in.
        $this->person(true);
        $this->get('/setup/walk/T1.1')->assertRedirect('/login');
        $this->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])->assertForbidden();
        $this->assertSame(0, $this->plain->saves);
    }

    public function test_a_request_through_the_rehearsal_that_writes_throws(): void
    {
        Route::post('/__setup-test/rehearsal-write', function () {
            DB::table('setup_test_saves')->insert(['step' => 'T1.1', 'name' => 'Sam']);

            return response()->json(['ok' => true]);
        })->middleware(SetupRehearsal::class);
        Route::post('/__setup-test/rehearsal-read', function (Request $request) {
            return response()->json(['count' => DB::table('setup_test_saves')->count(), 'mode' => SetupRun::mode($request)]);
        })->middleware(SetupRehearsal::class);

        $this->postJson('/__setup-test/rehearsal-read')->assertOk()->assertExactJson(['count' => 0, 'mode' => 'rehearsal']);
        $this->assertSame([], SetupRun::writes());

        $this->withoutExceptionHandling();
        try {
            $this->postJson('/__setup-test/rehearsal-write');
            $this->fail('A write in the rehearsal did not throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('setup rehearsal wrote', $e->getMessage());
        }
        $this->assertCount(1, SetupRun::writes());
        $this->assertFalse(SetupRun::active());
    }

    public function test_the_rehearsal_check_validates_and_never_saves(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/T1.1', ['name' => 'Sam'])
            ->assertOk()->assertExactJson(['ok' => true, 'rehearsal' => true]);
        $this->assertSame([], SetupRun::writes());
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/T1.1', [])
            ->assertStatus(422)->assertJsonValidationErrors(['name']);
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/T1.3', ['name' => 'Sam'])->assertNotFound();
        $this->assertSame(0, $this->plain->saves);
        $this->assertSame(0, DB::table('setup_test_saves')->count());

        $this->actingAs($this->person(false))->postJson('/api/setup/rehearsal/check/T1.1', ['name' => 'Sam'])->assertForbidden();
    }

    public function test_the_rehearsal_page_is_for_the_owner_and_writes_nothing(): void
    {
        $this->get('/setup/rehearsal')->assertRedirect();
        $this->actingAs($this->person(false))->get('/setup/rehearsal')->assertForbidden();

        $this->actingAs($this->person(true))->get('/setup/rehearsal/T1.2?variant=owner_full&device=phone')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Rehearsal', false)
                ->where('rehearsal.step', 'T1.2')
                ->where('rehearsal.steps', ['T1.1', 'T1.2', 'T1.3', 'T1.4', 'T1.5', 'T1.6']));
        $this->assertSame([], SetupRun::writes());
        $this->actingAs($this->person(true))->get('/setup/rehearsal/NO.1')->assertNotFound();
    }

    public function test_the_progress_lane_addresses_answer(): void
    {
        // Built by the progress lane (W-0774, W-0775); SetupProgressTest and SetupStageTest pin
        // them. With this test step list, S1 and S1.1 are not in the list.
        $owner = $this->person(true);
        $this->actingAs($owner)->get('/setup/stage/S1')->assertNotFound();
        $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk()->assertJson(['built' => true]);
        $this->actingAs($owner)->postJson('/api/setup/steps/S1.1/state', ['state' => 'skipped'])->assertNotFound();
    }

    public function test_a_failing_progress_store_never_fails_the_save(): void
    {
        $throwing = new ThrowingSetupProgress;
        $this->app->instance(SetupProgress::class, $throwing);
        $this->actingAs($this->person(true))
            ->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])
            ->assertOk()
            ->assertExactJson(['ok' => true, 'next' => '/setup/walk/T1.2', 'reload' => false]);
        $this->assertSame(1, $this->plain->saves);
        $this->assertSame(1, DB::table('setup_test_saves')->count());
        $this->assertGreaterThanOrEqual(1, $throwing->calls, 'the store was asked and threw');
    }

    public function test_the_step_id_comes_from_the_class_name(): void
    {
        foreach (['S1_3' => 'S1.3', 'S7_4a' => 'S7.4a', 'S10_12' => 'S10.12'] as $class => $id) {
            $full = 'Tests\\Feature\\StepIds\\'.$class;
            if (! class_exists($full)) {
                eval('namespace Tests\\Feature\\StepIds; class '.$class.' extends \\App\\Services\\Setup\\Steps\\BaseStepPage {'
                    .' public function props(\\Illuminate\\Http\\Request $r, array $c): array { return []; }'
                    .' public function save(\\Illuminate\\Http\\Request $r, array $d, array $c): array { return []; } }');
            }
            $this->assertSame($id, (new $full)->id(), $class);
        }
        // The real handlers name themselves the same way.
        $this->assertSame('S1.3', app(\App\Services\Setup\Steps\S1_3::class)->id());
    }

    public function test_a_route_file_dropped_in_routes_setup_v2_is_loaded(): void
    {
        // Setup flow wave V2: every lane keeps its routes in routes/setup_v2/<lane>.php, and the
        // loader in routes/web.php requires each file. A file dropped there is a route after boot.
        $file = base_path('routes/setup_v2/zz_loader_probe_test.php');
        $this->assertDirectoryExists(dirname($file));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('setup_v2.loader_probe'));
        file_put_contents($file, "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n"
            ."Route::get('/__setup-v2/loader-probe', fn () => 'loaded')->name('setup_v2.loader_probe');\n");
        try {
            $this->refreshApplication();
            $route = app('router')->getRoutes()->getByName('setup_v2.loader_probe');
            $this->assertNotNull($route, 'the dropped route file was not loaded');
            $this->assertSame('__setup-v2/loader-probe', $route->uri());
            // Loaded inside routes/web.php: it carries the web middleware group.
            $this->assertContains('web', $route->gatherMiddleware());
        } finally {
            @unlink($file);
        }
        $this->refreshApplication();
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('setup_v2.loader_probe'));
    }
}
