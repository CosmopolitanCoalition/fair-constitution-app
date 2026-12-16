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
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** A step handler with a page for the stage tests. Its probe answer is set by the test. */
class FakeStageStep extends BaseStepPage
{
    public ?string $probeResult = null;

    public function __construct(private readonly string $stepId) {}

    public function id(): string
    {
        return $this->stepId;
    }

    public function props(Request $request, array $ctx): array
    {
        return ['name' => 'Sam Rivera'];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return ['next' => null, 'summary' => null, 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return $this->probeResult;
    }
}

/**
 * Setup flow wave V1 (W-0775): 'Run this stage again', GET /setup/stage/{id}. Runs on the sqlite
 * fixture connection with a step list of test steps.
 */
class SetupStageTest extends TestCase
{
    private FakeStageStep $once;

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
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('setup_progress');
        (require base_path('database/migrations/2026_12_16_120000_create_setup_progress.php'))->up();

        $page = fn (string $part) => ['page' => ['component' => 'Setup/PersonalFirstRun', 'part' => $part]];
        config(['cga.setup_steps' => [
            'stages' => ['T0', 'T1'],
            'variants' => ['owner_full'],
            'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'],
            'steps' => [
                $this->row('T0.1', ['stage' => 'T0', 'asked' => ['box'], 'scope' => 'box']),
                $this->row('T1.1', ['asked' => ['person'], 'scope' => 'person'] + $page('language')),
                $this->row('T1.2', ['repeat' => 'once'] + $page('kind')),
                $this->row('T1.3', ['kind' => 'offered', 'repeat' => 'once', 'asked' => ['person'], 'scope' => 'person']),
                $this->row('T1.4', ['kind' => 'offered', 'asked' => ['box'], 'scope' => 'box']),
                $this->row('T1.5', ['kind' => 'offered', 'repeat' => 'long', 'asked' => ['box'], 'scope' => 'box']),
            ],
        ]]);
        $this->once = new FakeStageStep('T1.2');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_1', new FakeStageStep('T1.1'));
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_2', $this->once);

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function row(string $id, array $with = []): array
    {
        return array_merge(['id' => $id, 'stage' => 'T1', 'kind' => 'required', 'asked' => ['box', 'person'], 'box_kinds' => ['full', 'satellite'],
            'light' => true, 'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'], 'repeat' => 'yes', 'page' => null,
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

    public function test_a_stage_redirects_to_its_first_visible_step(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->get('/setup/stage/T1')->assertRedirect('/setup/stage/T1.1');
        $this->actingAs($owner)->get('/setup/stage/T0')->assertRedirect('/setup/stage/T0.1');

        // A later person: the first step of the stage that is asked of them.
        $later = $this->person(false);
        $this->actingAs($later)->get('/setup/stage/T1')->assertRedirect('/setup/stage/T1.1');
        // A stage with no step for the person, and an unknown id.
        $this->actingAs($later)->get('/setup/stage/T0')->assertNotFound();
        $this->actingAs($owner)->get('/setup/stage/NO')->assertNotFound();
        $this->get('/setup/stage/T1')->assertRedirect();
    }

    public function test_a_finished_box_gets_the_page(): void
    {
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'setup_completed_at' => now(), 'setup_mode' => 'personal']);
        $owner = $this->person(true);
        $this->actingAs($owner)->get('/setup/stage/T1.1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)
                ->where('name', 'Sam Rivera')
                ->where('setup.mode', 'again')
                ->where('setup.step', 'T1.1')
                ->where('setup.locked', false)
                ->where('setup.next_url', '/setup/stage/T1.2')
                ->where('setup.back_url', '/setup/stage/all'));
    }

    public function test_a_step_set_once_that_is_done_shows_a_link_to_the_page_that_owns_it(): void
    {
        $owner = $this->person(true);
        app(SetupProgress::class)->record('T1.2', 'box', null, 'done', 'A home box');
        app(SetupProgress::class)->record('T1.2', 'person', (string) $owner->id, 'done', 'A home box');
        $this->once->probeResult = 'done';
        $this->actingAs($owner)->get('/setup/stage/T1.2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->where('step.id', 'T1.2')
                ->where('step.state', 'done')
                ->where('step.repeat', 'once')
                ->where('step.locked', true)
                ->where('step.summary', 'A home box')
                ->where('step.owner_url', '/setup/walk/T1.2'));

        // The page that owns it shows the value locked: a save would answer 409.
        $this->actingAs($owner)->get('/setup/walk/T1.2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)
                ->where('setup.mode', 'real')
                ->where('setup.locked', true));

        // Not done yet: the page of the handler opens in the mode 'again', open to change.
        $this->once->probeResult = 'not_started';
        $this->actingAs($owner)->get('/setup/stage/T1.2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)
                ->where('setup.mode', 'again')
                ->where('setup.repeat', 'once')
                ->where('setup.locked', false));
        $this->actingAs($owner)->get('/setup/walk/T1.2?run=again')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('setup.locked', false));
    }

    public function test_a_step_whose_handler_runs_now_shows_resume(): void
    {
        // A fake handler with a page answers 'running': the card offers Resume to the real page of
        // the step and never opens the page in the mode 'again', so no second copy starts.
        $owner = $this->person(true);
        $running = new FakeStageStep('T1.1');
        $running->probeResult = 'running';
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_1', $running);
        $this->actingAs($owner)->get('/setup/stage/T1.1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->where('step.id', 'T1.1')
                ->where('step.state', 'running')
                ->where('step.task_url', '/setup/walk/T1.1')
                ->where('step.locked', false)
                ->missing('setup'));

        $running->probeResult = 'done';
        $this->actingAs($owner)->get('/setup/stage/T1.1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/PersonalFirstRun', false)->where('setup.mode', 'again'));
    }

    public function test_a_step_with_no_handler_renders_the_stage_card(): void
    {
        $owner = $this->person(true);
        app(SetupProgress::class)->record('T1.3', 'person', (string) $owner->id, 'done', 'English');
        $this->actingAs($owner)->get('/setup/stage/T1.3')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->where('step.id', 'T1.3')
                ->where('step.stage', 'T1')
                ->where('step.state', 'done')
                ->where('step.repeat', 'once')
                ->where('step.summary', 'English')
                ->where('step.locked', true)
                ->where('step.markable', true)
                ->where('mark_url', '/api/setup/steps/T1.3/state')
                ->where('next_url', '/setup/stage/T1.4')
                ->where('back_url', '/setup/stage/T1.2'));

        // A long task with no page of its own: no link that could start a second copy.
        app(SetupProgress::class)->record('T1.5', 'box', null, 'running');
        $this->actingAs($owner)->get('/setup/stage/T1.5')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->where('step.state', 'running')
                ->where('step.repeat', 'long')
                ->where('step.task_url', null)
                ->where('next_url', '/setup/stage/all')
                ->where('overview_url', '/setup/stage/all'));
    }

    public function test_the_overview_lists_every_stage_and_every_step(): void
    {
        // Design S9.12: after the card closes, Setup on Settings reopens any step; skipped steps stay listed.
        $owner = $this->person(true);
        app(SetupProgress::class)->mark('T1.4', 'box', null, 'skipped');
        app(SetupProgress::class)->record('T1.3', 'person', (string) $owner->id, 'done');
        $this->actingAs($owner)->get('/setup/stage/all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->where('overview.built', true)
                ->where('overview.stages.0.id', 'T0')
                ->where('overview.stages.1.id', 'T1')
                ->where('overview.stages.1.href', '/setup/stage/T1')
                ->where('overview.stages.1.steps.2.id', 'T1.3')
                ->where('overview.stages.1.steps.2.state', 'done')
                ->where('overview.stages.1.steps.3.id', 'T1.4')
                ->where('overview.stages.1.steps.3.state', 'skipped'));

        // A later person sees own rows only: no box stage.
        $later = $this->person(false);
        $this->actingAs($later)->get('/setup/stage/all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/StageCard', false)
                ->has('overview.stages', 1)
                ->where('overview.stages.0.id', 'T1'));
        // A guest is sent to sign in.
        $this->app['auth']->forgetGuards();
        $this->get('/setup/stage/all')->assertRedirect();
    }

    public function test_a_later_person_gets_403_on_a_box_step(): void
    {
        $this->person(true);
        $later = $this->person(false);
        $this->actingAs($later)->get('/setup/stage/T1.4')->assertForbidden();
        $this->actingAs($later)->get('/setup/stage/T0.1')->assertForbidden();
        $this->actingAs($later)->get('/setup/stage/T1.3')->assertOk();
        $this->actingAs($later)->get('/setup/stage/NO.1')->assertNotFound();
    }
}
