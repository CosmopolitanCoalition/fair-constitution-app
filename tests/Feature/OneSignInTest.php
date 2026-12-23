<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\OperatorAccount;
use App\Models\User;
use App\Services\AuditService;
use App\Services\FirstStart\OwnerAccount;
use App\Services\Identity\NodeOperators;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * W-0666 (operator order of 2026-12-23): ONE sign-in.
 *
 * A person signs in once at /login. The operator pages read that person's node-operator
 * permission. The first owner is the person who set the node up. An owner gives the permission to
 * another account, or takes it, with one recorded act. /operator/login asks for nothing.
 *
 * Runs on the sqlite fixture connection with hand-made tables. The audit chain is written with
 * PostgreSQL statements, so its entries are caught here instead of written.
 */
class OneSignInTest extends TestCase
{
    private const LINK = '2027_01_30_134600_operator_account_person_link';

    /** @var list<array> The audit entries the code asked for: [module, event, payload, ref, actor]. */
    private array $recorded = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['operator_accounts', 'users', 'instance_settings', 'web_push_subscriptions'] as $table) {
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
            $t->timestampTz('terms_accepted_at')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->default('Test node');
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'public_key' => 'public-half',
            'private_key_encrypted' => 'wrapped', 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // The table as every node made before this change holds it. The link field comes from the new migration.
        Schema::create('operator_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('username');
            $t->string('password');
            $t->uuid('mesh_operator_id')->nullable();
            $t->string('status', 16)->default('active');
            $t->timestampTz('last_login_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_12_200000_create_user_sessions_table', '2027_01_05_100000_create_sign_in_tries'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The sign-out clears the notification rows of the session.
        Schema::create('web_push_subscriptions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('session_hash')->nullable();
        });
        NodeOperators::forget();
        (require base_path('database/migrations/'.self::LINK.'.php'))->up();

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $this->recorded = [];
        $this->mock(AuditService::class, function (MockInterface $m) {
            $m->shouldReceive('append')->andReturnUsing(function (...$args) {
                $this->recorded[] = $args;

                return new AuditEntry;
            });
        });
    }

    protected function tearDown(): void
    {
        NodeOperators::forget();
        parent::tearDown();
    }

    // ── One sign-in ─────────────────────────────────────────────────────────

    public function test_the_owner_reaches_every_operator_route_with_the_one_sign_in_at_login(): void
    {
        $owner = $this->person('owner@example.test', true);
        $routes = $this->operatorRoutes();
        $this->assertGreaterThanOrEqual(20, count($routes), 'The operator plane holds many routes; the sweep must see them.');
        $this->standIn($routes);

        // The one sign-in: the email and the password of the account, at /login.
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'pw-correct'])->assertRedirect();
        $this->assertAuthenticatedAs($owner, 'web');

        foreach ($routes as [$method, $uri]) {
            $out = $this->call($method, '/'.$uri);
            $this->assertSame(200, $out->getStatusCode(), "$method /$uri refused the owner after the one sign-in.");
            $this->assertSame('reached', $out->getContent());
        }
        $account = Auth::guard('operator')->user();
        $this->assertInstanceOf(OperatorAccount::class, $account);
        $this->assertSame((string) $owner->id, (string) $account->user_id);
    }

    public function test_a_member_without_the_permission_gets_403_on_every_operator_route(): void
    {
        $this->person('owner@example.test', true);
        $member = $this->person('member@example.test');
        $routes = $this->operatorRoutes();
        $this->standIn($routes);

        $this->post('/login', ['email' => 'member@example.test', 'password' => 'pw-correct'])->assertRedirect();
        $this->assertAuthenticatedAs($member, 'web');

        foreach ($routes as [$method, $uri]) {
            $this->assertSame(403, $this->call($method, '/'.$uri)->getStatusCode(), "$method /$uri let a member without the permission in.");
            $this->assertSame(403, $this->json($method, '/'.$uri)->getStatusCode(), "$method /$uri (JSON) let a member without the permission in.");
        }
        $this->assertSame(0, DB::table('operator_accounts')->count(), 'A member gets no operator account.');
        $this->assertStringContainsString('operator permission on this box', (string) $this->json('POST', '/api/simworld/halt')->json('message'));
    }

    public function test_a_guest_goes_to_login_from_every_operator_route(): void
    {
        $this->person('owner@example.test', true);
        $routes = $this->operatorRoutes();
        $this->standIn($routes);

        foreach ($routes as [$method, $uri]) {
            $this->call($method, '/'.$uri)->assertRedirect('/login');
            $this->assertSame(401, $this->json($method, '/'.$uri)->getStatusCode(), "$method /$uri (JSON) answered a guest.");
        }
    }

    public function test_the_operator_page_shells_read_the_one_sign_in(): void
    {
        // Each operator page builds its data only when the operator guard answers. No page keeps a check of its own.
        $pages = ['Operator/MeshConsoleController', 'Operator/DnsConsoleController', 'Operator/ModerationConsoleController',
            'Operator/NodeProfileController', 'Operator/OperatorConsoleController', 'Federation/FederationConsoleController', 'Demo/SimConsoleController'];
        foreach ($pages as $file) {
            $src = (string) file_get_contents(app_path("Http/Controllers/$file.php"));
            $this->assertStringContainsString("Auth::guard('operator')", $src, "$file no longer reads the operator guard.");
            $this->assertStringNotContainsString('OperatorIdentityService', $src);
        }
        $this->assertSame('node-operator', config('auth.guards.operator.driver'));
        $this->assertInstanceOf(\App\Auth\NodeOperatorGuard::class, Auth::guard('operator'));

        // No code tries an operator password, and no route takes one.
        $this->assertFalse(method_exists(\App\Services\Identity\OperatorIdentityService::class, 'authenticate'));
        $taken = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => $r->uri() === 'operator/login' || $r->uri() === 'operator/logout')
            ->flatMap(fn ($r) => array_diff($r->methods(), ['HEAD']))->values()->all();
        $this->assertSame(['GET'], $taken, '/operator/login only redirects; it takes no name and no password.');
    }

    public function test_the_old_address_leads_to_login_for_a_guest_and_to_the_operator_pages_after(): void
    {
        $owner = $this->person('owner@example.test', true);
        $member = $this->person('member@example.test');

        $this->get('/operator/login')->assertRedirect('/login');
        // The sign-in then lands on the operator pages.
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'pw-correct'])->assertRedirect('/operator');
        $this->get('/operator/login')->assertRedirect('/operator');

        $this->signOut();
        $this->actingAs($member, 'web')->get('/operator/login')->assertRedirect('/operator');
        $this->post('/operator/login', ['username' => 'owner@example.test', 'password' => 'pw-correct'])->assertStatus(405);
        $this->assertNotNull($owner);
    }

    public function test_signing_out_at_logout_ends_the_operator_access(): void
    {
        $this->person('owner@example.test', true);
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];

        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'pw-correct'])->assertRedirect();
        $this->assertSame(200, $this->call($method, '/'.$uri)->getStatusCode());
        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->call($method, '/'.$uri)->assertRedirect('/login');
    }

    // ── The guards stay as strong ───────────────────────────────────────────

    public function test_a_second_factor_still_stands_between_the_password_and_the_operator_routes(): void
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('user_two_factor')->insert(['user_id' => $owner->id, 'secret_encrypted' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];

        // The right password alone opens no session: the code page is next.
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'pw-correct'])->assertRedirect('/login/verify');
        $this->assertGuest('web');
        $this->call($method, '/'.$uri)->assertRedirect('/login');
        $this->assertSame(401, $this->json($method, '/'.$uri)->getStatusCode());
    }

    public function test_wrong_passwords_at_the_one_sign_in_are_counted_and_open_nothing(): void
    {
        $this->person('owner@example.test', true);
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];

        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest('web');
        $this->assertGreaterThanOrEqual(1, DB::table('sign_in_tries')->where('kind', 'password')->count(), 'The wrong try is counted like every sign-in.');
        $this->call($method, '/'.$uri)->assertRedirect('/login');
    }

    public function test_a_suspended_or_closed_operator_account_and_a_closed_person_are_refused(): void
    {
        $owner = $this->person('owner@example.test', true);
        $operators = app(NodeOperators::class);
        $account = $operators->accountOf($owner);
        $this->assertNotNull($account);

        DB::table('operator_accounts')->where('id', $account->id)->update(['status' => OperatorAccount::STATUS_SUSPENDED]);
        $this->assertNull($operators->accountOf($owner), 'A suspended operator account refuses.');
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];
        $this->assertSame(403, $this->actingAs($owner, 'web')->json($method, '/'.$uri)->getStatusCode());

        DB::table('operator_accounts')->where('id', $account->id)->update(['status' => 'active', 'deleted_at' => now()]);
        $this->assertNull($operators->accountOf($owner), 'A removed operator account is not replaced by a new one.');
        $this->assertSame(1, DB::table('operator_accounts')->count());

        DB::table('operator_accounts')->where('id', $account->id)->update(['deleted_at' => null]);
        $this->assertNotNull($operators->accountOf($owner));
        DB::table('users')->where('id', $owner->id)->update(['status' => 'closed']);
        $this->assertNull($operators->accountOf($owner->fresh()), 'A closed account holds no permission.');
    }

    public function test_a_display_opened_by_a_short_pin_or_in_guest_mode_is_never_an_operator_session(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];

        $this->assertSame(200, $this->actingAs($owner, 'web')->call($method, '/'.$uri)->getStatusCode());
        $this->assertSame(403, $this->actingAs($owner, 'web')->withSession(['display.opened_by' => 'pin'])->json($method, '/'.$uri)->getStatusCode());

        // Guest mode and the lock: asked at the guard itself, behind every other gate.
        foreach (['guest', 'locked'] as $mode) {
            $this->app['auth']->forgetGuards();
            $request = Request::create('/operator', 'GET');
            $request->setLaravelSession($this->app['session.store']);
            $request->session()->flush();
            $this->app->instance('request', $request);
            $this->actingAs($owner, 'web');
            $this->assertNotNull(Auth::guard('operator')->user(), 'the same request with no display mode is an operator session');
            $request->attributes->replace([]);
            $request->session()->put('display.mode', $mode);
            $this->assertNull(Auth::guard('operator')->user(), "$mode mode is never an operator session");
        }
    }

    /** /dev/login-as asks for no password. Before the one sign-in it never opened the operator plane; it still does not. */
    public function test_a_development_switch_with_no_password_opens_no_operator_route_until_a_real_sign_in(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];
        Route::middleware('web')->post('/test-login-as', \App\Http\Controllers\Dev\LoginAsController::class);

        $this->postJson('/test-login-as', ['user_id' => (string) $owner->id])->assertOk();
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertSame(403, $this->json($method, '/'.$uri)->getStatusCode());

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->postJson('/test-login-as', ['user_id' => (string) $owner->id])->assertOk();
        $this->app['auth']->guard('web')->logout();
        $this->post('/login', ['email' => 'owner@example.test', 'password' => 'pw-correct'])->assertRedirect();
        $this->assertSame(200, $this->call($method, '/'.$uri)->getStatusCode(), 'The real sign-in opens it.');
    }

    // ── Nodes made before this change ───────────────────────────────────────

    public function test_an_existing_operator_account_keeps_its_person_by_the_user_name_and_no_row_is_backfilled(): void
    {
        $owner = $this->person('Owner@Example.test', true);
        $server = (string) DB::table('instance_settings')->value('server_id');
        $old = (string) Str::uuid();
        // The founder's operator account as every node made it: the user name is the founder's email.
        DB::table('operator_accounts')->insert(['id' => $old, 'server_id' => $server, 'username' => 'Owner@Example.test', 'password' => 'old-hash',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $other = (string) Str::uuid();
        DB::table('operator_accounts')->insert(['id' => $other, 'server_id' => $server, 'username' => 'console-only', 'password' => 'old-hash',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        // The migration changed no row.
        $this->assertSame(0, DB::table('operator_accounts')->whereNotNull('user_id')->count());
        $migration = (string) file_get_contents(base_path('database/migrations/'.self::LINK.'.php'));
        foreach (['DB::', '->update(', 'chunk', 'each('] as $rowWork) {
            $this->assertStringNotContainsString($rowWork, $migration, 'The migration does no work per existing row.');
        }

        $account = app(NodeOperators::class)->accountOf($owner);
        $this->assertSame($old, (string) $account->id, 'The person keeps the operator account made at setup.');
        $this->assertSame((string) $owner->id, (string) DB::table('operator_accounts')->where('id', $old)->value('user_id'));
        $this->assertNull(DB::table('operator_accounts')->where('id', $other)->value('user_id'), 'Only the row of the person who came is written.');
        $this->assertSame(2, DB::table('operator_accounts')->count(), 'No second account is made.');
        $this->assertSame('old-hash', DB::table('operator_accounts')->where('id', $old)->value('password'));
        $this->assertSame([['operator_identity', 'account.linked']], array_map(fn ($r) => [$r[0], $r[1]], $this->recorded));

        // A second read finds the same row by the person and records nothing more.
        $this->assertSame($old, (string) app(NodeOperators::class)->accountOf($owner)->id);
        $this->assertCount(1, $this->recorded);
    }

    public function test_before_the_update_ran_the_account_is_read_by_the_user_name_and_nothing_is_written(): void
    {
        (require base_path('database/migrations/'.self::LINK.'.php'))->down();
        NodeOperators::forget();
        $owner = $this->person('owner@example.test', true);
        $pair = $this->person('pair@example.test', true);
        $old = (string) Str::uuid();
        DB::table('operator_accounts')->insert(['id' => $old, 'server_id' => DB::table('instance_settings')->value('server_id'), 'username' => 'owner@example.test',
            'password' => 'old-hash', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame($old, (string) app(NodeOperators::class)->accountOf($owner)->id);
        $this->assertNull(app(NodeOperators::class)->accountOf($pair), 'No account is made before the field exists.');
        $this->assertSame(1, DB::table('operator_accounts')->count());
        $this->assertSame([], $this->recorded);

        // The update arrives in the same process: the answer is asked again, not kept.
        (require base_path('database/migrations/'.self::LINK.'.php'))->up();
        $this->assertNotNull(app(NodeOperators::class)->accountOf($pair));
    }

    /** Seen on a real box (Vinculum, 2026-12-23): the owner's email changed after setup, so no user name matches. */
    public function test_the_person_who_set_the_node_up_keeps_the_setup_account_after_an_email_change(): void
    {
        $owner = $this->person('new-address@example.test', true);
        $second = $this->person('second@example.test', true);
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        $server = (string) DB::table('instance_settings')->value('server_id');
        $setup = (string) Str::uuid();
        DB::table('operator_accounts')->insert(['id' => $setup, 'server_id' => $server, 'username' => 'old-address@example.test', 'password' => 'old-hash',
            'status' => 'active', 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);

        // Another person with the permission never takes the setup account: that person gets a new one.
        $this->assertNotSame($setup, (string) app(NodeOperators::class)->accountOf($second)->id);
        $this->assertNull(DB::table('operator_accounts')->where('id', $setup)->value('user_id'));

        // Before the update ran: read, nothing written.
        (require base_path('database/migrations/'.self::LINK.'.php'))->down();
        NodeOperators::forget();
        $this->recorded = [];
        $this->assertSame($setup, (string) app(NodeOperators::class)->accountOf($owner)->id);
        $this->assertSame([], $this->recorded);
        (require base_path('database/migrations/'.self::LINK.'.php'))->up();

        // After it: the one row gets its person, with one record that says how it was found.
        $this->assertSame($setup, (string) app(NodeOperators::class)->accountOf($owner)->id);
        $this->assertSame((string) $owner->id, (string) DB::table('operator_accounts')->where('id', $setup)->value('user_id'));
        $this->assertSame(['account.linked', 'set_the_node_up'], [$this->recorded[0][1], $this->recorded[0][2]['found_by']]);
        $this->assertCount(1, $this->recorded);
    }

    public function test_the_setup_account_is_not_taken_when_its_user_name_is_the_email_of_an_account(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->person('holder@example.test');
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        $setup = (string) Str::uuid();
        DB::table('operator_accounts')->insert(['id' => $setup, 'server_id' => DB::table('instance_settings')->value('server_id'), 'username' => 'Holder@example.test',
            'password' => 'old-hash', 'status' => 'active', 'created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);

        $this->assertNotSame($setup, (string) app(NodeOperators::class)->accountOf($owner)->id);
        $this->assertNull(DB::table('operator_accounts')->where('id', $setup)->value('user_id'));
    }

    public function test_an_owner_with_no_operator_account_gets_one_that_holds_no_password_of_the_person(): void
    {
        $owner = $this->person('passkey-owner@example.test', true);

        $account = app(NodeOperators::class)->accountOf($owner);
        $this->assertSame('passkey-owner@example.test', $account->username);
        $this->assertSame((string) $owner->id, (string) $account->user_id);
        $hash = (string) DB::table('operator_accounts')->where('id', $account->id)->value('password');
        $this->assertFalse(Hash::check('pw-correct', $hash), 'The operator account is no copy of the sign-in password.');
        $this->assertArrayNotHasKey('password', $account->toArray());
        $this->assertSame([['operator_identity', 'account.registered']], array_map(fn ($r) => [$r[0], $r[1]], $this->recorded));
    }

    public function test_the_user_name_of_another_persons_account_is_never_taken_over(): void
    {
        $a = $this->person('a@example.test', true);
        $account = app(NodeOperators::class)->accountOf($a);
        // B later holds the email that A's account still carries as its user name.
        DB::table('users')->where('id', $a->id)->update(['email' => 'a-new@example.test']);
        $b = $this->person('a@example.test', true);

        $this->assertNull(app(NodeOperators::class)->accountOf($b));
        $this->assertSame((string) $account->id, (string) app(NodeOperators::class)->accountOf($a->fresh())->id, 'A keeps the account after an email change.');
    }

    // ── Give and take ───────────────────────────────────────────────────────

    public function test_an_owner_gives_and_takes_the_permission_with_one_recorded_act_each(): void
    {
        $owner = $this->person('owner@example.test', true);
        $member = $this->person('member@example.test');
        $this->standIn($routes = $this->operatorRoutes());
        [$method, $uri] = $routes[0];

        $this->assertSame(403, $this->actingAs($member, 'web')->json($method, '/'.$uri)->getStatusCode());

        $this->actingAs($owner, 'web')->postJson("/node/people/{$member->id}/operator")->assertOk()->assertJsonPath('operator', true);
        $this->assertTrue((bool) DB::table('users')->where('id', $member->id)->value('is_operator'));
        $given = array_values(array_filter($this->recorded, fn ($r) => $r[1] === 'permission.given'));
        $this->assertCount(1, $given, 'One recorded act.');
        $this->assertSame(['operator_identity', ['user_id' => (string) $member->id, 'by' => (string) $owner->id], (string) $owner->id], [$given[0][0], $given[0][2], $given[0][4]]);
        // Giving it again records nothing more.
        $this->actingAs($owner, 'web')->postJson("/node/people/{$member->id}/operator")->assertOk();
        $this->assertCount(1, array_filter($this->recorded, fn ($r) => $r[1] === 'permission.given'));

        $this->signOut();
        $this->assertSame(200, $this->actingAs($member->fresh(), 'web')->call($method, '/'.$uri)->getStatusCode(), 'The person now reaches the operator routes with the same sign-in.');

        $this->signOut();
        $this->actingAs($owner, 'web')->deleteJson("/node/people/{$member->id}/operator")->assertOk()->assertJsonPath('operator', false);
        $this->assertFalse((bool) DB::table('users')->where('id', $member->id)->value('is_operator'));
        $taken = array_values(array_filter($this->recorded, fn ($r) => $r[1] === 'permission.taken'));
        $this->assertCount(1, $taken);
        $this->assertSame(['user_id' => (string) $member->id, 'by' => (string) $owner->id], $taken[0][2]);

        $this->signOut();
        $this->assertSame(403, $this->actingAs($member->fresh(), 'web')->json($method, '/'.$uri)->getStatusCode(), 'The removal holds at once.');
        $this->assertSame(1, DB::table('operator_accounts')->where('user_id', $member->id)->count(), 'The record of the operator work stays.');
    }

    public function test_the_give_and_take_acts_refuse_everyone_who_may_not(): void
    {
        $owner = $this->person('owner@example.test', true);
        $second = $this->person('second@example.test', true);
        $member = $this->person('member@example.test');
        $other = $this->person('other@example.test');
        $sim = $this->person('sim-0001@demo.invalid');
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        $closed = $this->person('closed@example.test');
        DB::table('users')->where('id', $closed->id)->update(['status' => 'closed']);

        // A guest and a member.
        $this->postJson("/node/people/{$other->id}/operator")->assertStatus(401);
        $this->post("/node/people/{$other->id}/operator")->assertRedirect('/login');
        $this->actingAs($member, 'web')->postJson("/node/people/{$other->id}/operator")->assertForbidden();
        $this->actingAs($member, 'web')->deleteJson("/node/people/{$second->id}/operator")->assertForbidden();
        // An owner at a display that a short PIN opened.
        $this->signOut();
        $this->actingAs($owner, 'web')->withSession(['display.opened_by' => 'pin'])->postJson("/node/people/{$other->id}/operator")->assertForbidden();
        $this->flushSession();

        // An owner: not for a simulated person, a closed account or an unknown one; not their own; not the first owner's.
        $this->signOut();
        $this->actingAs($second, 'web')->postJson("/node/people/{$sim->id}/operator")->assertStatus(422);
        $this->actingAs($second, 'web')->postJson("/node/people/{$closed->id}/operator")->assertStatus(422);
        $this->actingAs($second, 'web')->postJson('/node/people/'.Str::uuid().'/operator')->assertStatus(422);
        $this->actingAs($second, 'web')->deleteJson("/node/people/{$second->id}/operator")->assertStatus(422)->assertJsonPath('message', NodeOperators::OWN);
        $this->actingAs($second, 'web')->deleteJson("/node/people/{$owner->id}/operator")->assertStatus(422)->assertJsonPath('message', NodeOperators::FIRST_OWNER);

        $this->assertSame([$owner->id, $second->id], DB::table('users')->where('is_operator', true)->orderBy('email')->pluck('id')->all());
        $this->assertSame([], array_filter($this->recorded, fn ($r) => str_starts_with($r[1], 'permission.')), 'A refused act records no permission change.');
    }

    // ── First start ─────────────────────────────────────────────────────────

    public function test_first_start_makes_the_person_who_sets_the_node_up_the_owner_for_every_way_of_signing_in(): void
    {
        foreach (['pair', 'passkey', 'password'] as $way) {
            DB::table('operator_accounts')->delete();
            DB::table('users')->delete();
            DB::table('instance_settings')->update(['first_run_owner_id' => null, 'setup_completed_at' => null]);
            $this->signOut();

            $request = Request::create('/first-start/who', 'POST');
            $request->setLaravelSession($this->app['session.store']);
            $owner = app(OwnerAccount::class)->make($request, ['name' => 'Lena', 'sign_in' => $way,
                'email' => $way === 'password' ? 'lena@example.test' : '', 'password' => $way === 'password' ? 'a-long-password' : '']);

            $this->assertTrue((bool) $owner->fresh()->is_operator, "$way: the person who sets the node up holds the permission.");
            $this->assertSame((string) $owner->id, (string) DB::table('instance_settings')->value('first_run_owner_id'), "$way: the owner field names that person.");
            $account = DB::table('operator_accounts')->first();
            $this->assertNotNull($account, "$way: the owner has the operator account from the start.");
            $this->assertSame((string) $owner->id, (string) $account->user_id);
            $this->assertFalse(Hash::check('a-long-password', (string) $account->password), "$way: no copy of the password.");
            // The one session of the first start reaches the operator routes: no second sign-in.
            $this->assertAuthenticatedAs($owner, 'web');
            $this->app['auth']->forgetGuards();
            $this->assertSame((string) $account->id, (string) $this->actingAs($owner->fresh(), 'web')->app['auth']->guard('operator')->id());
        }
    }

    // ── Fixture helpers ─────────────────────────────────────────────────────

    /**
     * Every route behind the operator guard, as [method, uri with its parameters filled].
     *
     * @return list<array{0: string, 1: string}>
     */
    private function operatorRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $middleware = array_diff(array_filter($route->middleware(), 'is_string'), array_filter($route->excludedMiddleware(), 'is_string'));
            if (! in_array('auth:operator', $middleware, true)) {
                continue;
            }
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $out[] = [$method, preg_replace('/\{[^}]+\}/', (string) Str::uuid(), $route->uri())];
        }

        return $out;
    }

    /**
     * Each operator route keeps its own middleware and gets a stand-in handler: the real handlers
     * read PostgreSQL tables this fixture does not hold. The gates in front of them are the real ones.
     */
    private function standIn(array $routes): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $middleware = array_diff(array_filter($route->middleware(), 'is_string'), array_filter($route->excludedMiddleware(), 'is_string'));
            if (in_array('auth:operator', $middleware, true)) {
                $route->uses(fn () => response('reached'));
                $route->wheres = [];
            }
        }
        $this->withoutMiddleware([\Illuminate\Routing\Middleware\ThrottleRequests::class, \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw-correct'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
