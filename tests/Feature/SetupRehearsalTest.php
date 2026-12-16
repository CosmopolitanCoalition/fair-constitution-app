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
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\SetupContext;
use App\Support\SetupRun;
use App\Support\SetupSteps;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A step handler for the rehearsal tests. props() and save() fail the test when called: the
 * rehearsal reads sample() and rules() only.
 */
class RehearsalFakeStep extends BaseStepPage
{
    public int $saves = 0;

    public int $propsCalls = 0;

    public function __construct(private readonly string $stepId) {}

    public function id(): string
    {
        return $this->stepId;
    }

    public function props(Request $request, array $ctx): array
    {
        $this->propsCalls++;

        return ['name' => null];
    }

    public function sample(array $ctx): array
    {
        return ['name' => 'Sam Rivera', 'variant_seen' => $ctx['variant']];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['name' => ['required', 'string', 'max:40']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $this->saves++;

        return ['next' => null, 'summary' => null, 'reload' => false];
    }
}

/**
 * Setup flow wave V1 (W-0767, W-0769): the rehearsal page and its check address. They write
 * nothing, they are for the owner signed in fully only, and they show the real page of a step
 * with sample props or the card of a step with no page. Runs on the sqlite fixture connection
 * with the real step list.
 */
class SetupRehearsalTest extends TestCase
{
    /** @var list<string> */
    private array $writes = [];

    private bool $collect = false;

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
        DB::listen(function (QueryExecuted $q): void {
            if ($this->collect && preg_match('/^\s*(insert|update|delete)\b/i', $q->sql)) {
                $this->writes[] = $q->sql;
            }
        });

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function person(bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sam Rivera', 'email' => $id.'@example.org', 'password' => 'x',
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_every_step_in_two_variants_and_every_check_write_nothing(): void
    {
        $owner = $this->person(true);
        $ids = array_keys(SetupSteps::all());
        $this->assertGreaterThan(70, count($ids));
        $others = array_values(array_diff(SetupContext::VARIANTS, ['owner_full']));

        $this->collect = true;
        foreach ($ids as $i => $id) {
            foreach (['owner_full', $others[$i % count($others)]] as $variant) {
                $this->actingAs($owner)->get('/setup/rehearsal/'.$id.'?variant='.$variant.'&device=phone')
                    ->assertOk()
                    ->assertInertia(fn (Assert $page) => $page->component('Setup/Rehearsal', false)
                        ->where('rehearsal.step', $id)
                        ->where('rehearsal.variant', $variant)
                        ->where('rehearsal.exit_url', '/settings'));
            }
            $status = $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/'.$id, ['name' => 'Sam'])->status();
            $this->assertContains($status, [200, 404, 422], $id);
        }
        $this->actingAs($owner)->get('/setup/rehearsal?view=all')->assertOk();
        $this->collect = false;

        $this->assertSame([], $this->writes, 'The rehearsal wrote: '.implode('; ', $this->writes));
        $this->assertSame([], SetupRun::writes());
    }

    public function test_only_the_owner_signed_in_fully_opens_the_rehearsal(): void
    {
        $this->get('/setup/rehearsal')->assertRedirect();
        $later = $this->person(false);
        $this->actingAs($later)->get('/setup/rehearsal')->assertForbidden();
        $this->actingAs($later)->get('/setup/rehearsal/S1.1')->assertForbidden();
        $this->actingAs($later)->postJson('/api/setup/rehearsal/check/S1.1', ['name' => 'Sam'])->assertForbidden();

        $owner = $this->person(true);
        $this->actingAs($owner)->withSession(['display.opened_by' => 'pin'])->get('/setup/rehearsal')->assertForbidden();
        $this->actingAs($owner)->withSession(['display.opened_by' => 'pin'])->postJson('/api/setup/rehearsal/check/S1.1', ['name' => 'Sam'])->assertForbidden();
        $this->actingAs($owner)->withSession(['display.opened_by' => null, 'display.mode' => 'guest'])->get('/setup/rehearsal')->assertForbidden();

        $this->actingAs($owner)->withSession(['display.opened_by' => null, 'display.mode' => null])->get('/setup/rehearsal')->assertOk();
        $this->actingAs($owner)->get('/setup/rehearsal/NO.1')->assertNotFound();
    }

    public function test_a_step_with_a_handler_shows_its_real_page_with_sample_props(): void
    {
        $fake = new RehearsalFakeStep('S1.2');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'S1_2', $fake);
        $owner = $this->person(true);

        $this->actingAs($owner)->get('/setup/rehearsal/S1.2?variant=satellite&device=phone')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Rehearsal', false)
                ->where('rehearsal.step', 'S1.2')
                ->where('rehearsal.variant', 'satellite')
                ->where('rehearsal.device', 'phone')
                ->where('target.component', 'Setup/PersonalFirstRun')
                ->where('target.props.name', 'Sam Rivera')
                ->where('target.props.variant_seen', 'satellite')
                ->where('target.props.setup.mode', 'rehearsal')
                ->where('target.props.setup.step', 'S1.2')
                ->where('target.props.setup.next_url', fn ($url) => str_starts_with((string) $url, '/setup/rehearsal/') && str_contains((string) $url, 'variant=satellite') && str_contains((string) $url, 'device=phone'))
                ->where('target.props.setup.check_url', fn ($url) => str_starts_with((string) $url, '/api/setup/rehearsal/check/S1.2?'))
                ->missing('card')
                ->where('rehearsal.steps', fn ($steps) => collect($steps)->contains('S1.2') && ! collect($steps)->contains('S3.4'))
                ->where('rehearsal.rows', fn ($rows) => collect($rows)->pluck('id')->all() === collect($rows)->pluck('id')->unique()->values()->all()
                    && collect($rows)->firstWhere('id', 'S1.2')['built'] === true
                    && collect($rows)->firstWhere('id', 'S3.4')['visible'] === false
                    && collect($rows)->firstWhere('id', 'S3.4')['reason'] === 'box_kind'));
        $this->assertSame(0, $fake->propsCalls);
        $this->assertSame(0, $fake->saves);
    }

    public function test_a_step_with_no_handler_shows_the_card(): void
    {
        $owner = $this->person(true);
        // W-0779 built S3.4: the test reads the first step that still has no handler.
        $id = $this->stepWithNoHandler();
        $key = str_replace('.', '_', $id);
        $this->actingAs($owner)->get('/setup/rehearsal/'.$id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Rehearsal', false)
                ->missing('target')
                ->where('card.id', $id)
                ->where('card.title_key', 'c_setupflow.'.$key.'_title')
                ->where('card.text_key', 'c_setupflow.'.$key.'_sees')
                ->where('card.mark', 'not_built')
                ->where('card.terminal', false));

        $this->actingAs($owner)->get('/setup/rehearsal/S0.0')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('card.mark', 'terminal')
                ->where('card.terminal', true)
                ->where('card.choice_keys', ['c_setupflow.S0_0_c1', 'c_setupflow.S0_0_c2'])
                ->where('card.lines', fn ($lines) => count($lines) > 0 && str_starts_with((string) array_key_first(collect($lines)->all()), 'S0_0_')));

        // With no step the first step of the variant opens; the sheet holds every visible step.
        $this->actingAs($owner)->get('/setup/rehearsal?view=all&variant=owner_full')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rehearsal.view', 'all')
                ->where('rehearsal.step', SetupSteps::first(array_merge(SetupContext::forVariant('owner_full'), ['rehearsal' => true])) ?? 'S0.0')
                ->where('sheet', fn ($sheet) => count($sheet) === count(array_filter(
                    array_keys(SetupSteps::all()),
                    fn ($id) => SetupSteps::hiddenReason($id, array_merge(SetupContext::forVariant('owner_full'), ['rehearsal' => true])) === null,
                ))));
    }

    public function test_the_check_answers_the_rule_messages_and_never_saves(): void
    {
        $fake = new RehearsalFakeStep('S1.3');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'S1_3', $fake);
        $owner = $this->person(true);

        $this->collect = true;
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/S1.3?variant=invited', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/S1.3', ['name' => str_repeat('x', 41)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/S1.3', ['name' => 'Sam'])
            ->assertOk()
            ->assertExactJson(['ok' => true, 'rehearsal' => true]);
        $this->actingAs($owner)->postJson('/api/setup/rehearsal/check/'.$this->stepWithNoHandler(), ['name' => 'Sam'])->assertNotFound();
        $this->collect = false;

        $this->assertSame(0, $fake->saves);
        $this->assertSame(0, $fake->propsCalls);
        $this->assertSame([], $this->writes);
    }

    /** The first step in the order of the list that is not a terminal step and has no handler. */
    private function stepWithNoHandler(): string
    {
        foreach (SetupSteps::all() as $id => $row) {
            if (SetupSteps::handler($id) === null && ($row['terminal'] ?? false) !== true) {
                return $id;
            }
        }
        $this->markTestSkipped('Every step has a handler.');
    }
}
