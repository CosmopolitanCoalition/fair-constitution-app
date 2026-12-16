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
use App\Services\Node\FirstRun;
use App\Services\Node\NodeKits;
use App\Services\Node\NodeProfileService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0768, W-0772, W-0773 - the first-run spine, stage S1 of the setup flow.
 *
 * A box with no account walks /setup to /workspace: language (S1.1), kind (S1.2), account and box
 * (S1.3), finish (S1.4). Every answer goes through the one save address POST /api/setup/step/{id}.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class FirstRunSpineTest extends TestCase
{
    /** True when this test made the migrations table, so it removes it again. */
    private bool $madeMigrationsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        Schema::dropIfExists('jurisdictions');
        Schema::dropIfExists('operator_accounts');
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
            $t->string('locale')->default('en');
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Unnamed Instance');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_12_17_100000_instance_settings_first_run', '2027_01_08_130000_satellite_node'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        // The setup entry page first asks whether every database update is applied. Record them all as applied.
        $repository = app('migrator')->getRepository();
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
            $this->madeMigrationsTable = true;
        }
        DB::table('migrations')->delete();
        foreach (array_keys(app('migrator')->getMigrationFiles([database_path('migrations')])) as $name) {
            $repository->log($name, 1);
        }

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->madeMigrationsTable) {
            Schema::dropIfExists('migrations');
        }
        parent::tearDown();
    }

    private function settings(): object
    {
        return DB::table('instance_settings')->first();
    }

    private function run_(): array
    {
        return (array) json_decode((string) $this->settings()->first_run, true);
    }

    private function hosted(): array
    {
        return (array) json_decode((string) $this->settings()->hosted_node_types, true);
    }

    /** A language that is not English, from the supported list. */
    private function otherLanguage(): string
    {
        $supported = SetLocale::supported();

        return in_array('pl', $supported, true) ? 'pl' : (string) collect($supported)->first(fn ($c) => $c !== 'en');
    }

    private function accountForm(string $email = 'owner@example.test'): array
    {
        return [
            'name' => 'Olive Owner', 'email' => $email, 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase',
            'timezone' => 'Europe/Warsaw', 'node_name' => ' Smith home ', 'link_name' => '',
        ];
    }

    /** Ends the sign-in a request made. The session store lives for the whole test. */
    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    public function test_a_box_with_no_account_walks_from_setup_to_the_workspace(): void
    {
        $this->assertSame(0, DB::table('users')->count());
        $language = $this->otherLanguage();
        $this->assertNotSame('', $language);

        // /setup opens the language page first.
        $this->get('/setup')->assertRedirect('/setup/personal');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/language');
        $this->get('/setup/personal/language')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/PersonalFirstRun')
            ->where('step', 'language')
            ->where('steps', FirstRun::STEPS)
            ->has('locales', count(SetLocale::supported()))
            ->where('setup.step', 'S1.1')
            ->where('setup.part', 'language')
            ->where('setup.mode', 'real')
            ->where('setup.save_url', '/api/setup/step/S1.1')
            ->where('setup.next_url', '/setup/personal/kind')
            ->where('setup.back_url', null));
        // A page ahead of the current one sends the visitor back.
        $this->get('/setup/personal/account')->assertRedirect('/setup/personal/language');
        $this->get('/setup/personal/finish')->assertRedirect('/setup/personal/language');

        // S1.1 the language.
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'xx-NOPE'])->assertStatus(422);
        $this->postJson('/api/setup/step/S1.1', ['locale' => $language])
            ->assertOk()->assertJsonPath('next', '/setup/personal/kind')->assertJsonPath('reload', true);
        $this->assertSame($language, $this->run_()['language']);
        $this->get('/setup/personal')->assertRedirect('/setup/personal/kind');
        $this->get('/setup/personal/account')->assertRedirect('/setup/personal/kind');

        // S1.2 the kind of box, with one line of the check.
        $this->get('/setup/personal/kind')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'kind')
            ->where('node_kind', 'full')
            ->where('locked', false)
            ->where('check.can_run.0.id', 'personal')
            ->has('suggest_satellite')
            ->has('light')
            ->where('setup.step', 'S1.2')
            ->where('setup.back_url', '/setup/personal/language')
            ->where('setup.next_url', '/setup/personal/account'));
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])
            ->assertOk()->assertJsonPath('next', '/setup/personal/account');
        $this->assertSame(NodeProfileService::KITS, $this->hosted());
        $this->assertSame(FirstRun::MODE, $this->settings()->setup_mode);
        $run = $this->run_();
        $this->assertNotEmpty($run['kind_at']);
        $this->assertArrayNotHasKey('community_tools', $run);
        // Every kit is on, so the kit gate refuses none of these pages.
        $kits = app(NodeKits::class);
        $kits->forget();
        foreach (['/household', '/organizations', '/civic'] as $path) {
            $this->assertNull($kits->blocks($path), "$path is refused by the kit gate.");
        }

        // The kind is set once. A second post is refused and changes nothing.
        $before = (array) $this->settings();
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'satellite', 'main_box_url' => 'https://home.example.org'])->assertStatus(409);
        $this->assertEquals($before, (array) $this->settings());

        // S1.3 the account and the box. Two posts make one account.
        $this->get('/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'account')->where('has_owner', false)->where('setup.step', 'S1.3'));
        $this->postJson('/api/setup/step/S1.3', ['name' => 'Olive Owner', 'email' => 'not-an-address', 'node_name' => 'Home'])
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'password', 'timezone']);
        $this->assertSame(0, DB::table('users')->count());
        $this->postJson('/api/setup/step/S1.3', $this->accountForm())
            ->assertOk()->assertJsonPath('next', '/setup/personal/finish')->assertJsonPath('reload', true);
        // The owner is signed in now. The same form again only saves the box half.
        $this->actingAs(User::query()->where('email', 'owner@example.test')->firstOrFail());
        $this->postJson('/api/setup/step/S1.3', $this->accountForm())->assertOk()->assertJsonPath('reload', false);
        $this->assertSame(1, DB::table('users')->count());

        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue((bool) $owner->is_operator);
        $this->assertSame($language, $owner->locale);
        $this->assertSame('Europe/Warsaw', $owner->timezone);
        $row = $this->settings();
        $this->assertSame((string) $owner->id, (string) $row->first_run_owner_id);
        $this->assertSame('Smith home', $row->instance_name);
        $this->assertNotEmpty($this->run_()['profile_at']);

        // A visitor with no account cannot answer the account step once an account exists.
        $this->signOut();
        $this->postJson('/api/setup/step/S1.3', $this->accountForm('second@example.test'))->assertForbidden();
        $this->postJson('/api/setup/step/S1.4')->assertForbidden();
        $this->assertSame(1, DB::table('users')->count());
        $this->actingAs($owner);

        // The account half shows read only once the owner exists.
        $this->get('/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('has_owner', true)->where('owner.email', 'owner@example.test')->where('node_name', 'Smith home'));

        // S1.4 finish.
        $this->get('/setup/personal')->assertRedirect('/setup/personal/finish');
        $this->get('/setup/personal/finish')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'finish')->where('setup.step', 'S1.4')->where('setup.next_url', '/workspace'));
        $this->assertNull($this->settings()->setup_completed_at);
        $this->postJson('/api/setup/step/S1.4')
            ->assertOk()->assertJsonPath('next', '/workspace')->assertJsonPath('reload', true);
        $this->assertNotNull($this->settings()->setup_completed_at);
        $this->assertSame(NodeProfileService::KITS, $this->hosted());
        // Set once: a second finish is refused.
        $this->postJson('/api/setup/step/S1.4')->assertStatus(409);
        $this->get('/setup')->assertRedirect('/');
    }

    public function test_choose_called_twice_leaves_the_kits_and_the_mode_unchanged(): void
    {
        $firstRun = app(FirstRun::class);
        $firstRun->choose('full');
        $first = $this->settings();
        $this->assertSame(NodeProfileService::KITS, $this->hosted());
        $this->assertSame(FirstRun::MODE, $first->setup_mode);

        $this->travel(5)->minutes();
        $firstRun->choose('full');
        $second = $this->settings();
        $this->assertSame(NodeProfileService::KITS, $this->hosted());
        $this->assertSame(FirstRun::MODE, $second->setup_mode);
        $this->assertSame($first->first_run, $second->first_run);
        $this->assertSame($first->hosted_node_types, $second->hosted_node_types);
        $this->assertSame($first->updated_at, $second->updated_at);
    }

    public function test_a_satellite_stores_the_linked_community_tools_and_the_main_box_address(): void
    {
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk();

        // A satellite needs the address of its main box.
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'satellite'])->assertStatus(422)->assertJsonValidationErrors(['main_box_url']);
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'satellite', 'main_box_url' => 'not an address'])->assertStatus(422);
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'satellite', 'main_box_url' => 'https://home.example.org/'])->assertOk();

        $row = $this->settings();
        $run = $this->run_();
        $this->assertSame('satellite', $row->node_kind);
        $this->assertSame(FirstRun::COMMUNITY_LINKED, $run['community_tools']);
        $this->assertSame('https://home.example.org', $run['main_box_url']);
        $this->assertSame(FirstRun::MODE, $row->setup_mode);
        // A satellite keeps the kits of a satellite.
        $this->assertNotContains('community', $this->hosted());

        // The kind page now shows the kind read only.
        $this->get('/setup/personal/kind')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('node_kind', 'satellite')->where('locked', true)->where('main_box_url', 'https://home.example.org'));
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertStatus(409);
        $this->assertSame('satellite', $this->settings()->node_kind);
    }

    public function test_the_retired_addresses_answer_410_and_write_nothing(): void
    {
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertStatus(410);
        $this->postJson('/api/setup/personal/owner', $this->accountForm())->assertStatus(410);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertNull(DB::table('instance_settings')->value('setup_mode'));
    }
}
