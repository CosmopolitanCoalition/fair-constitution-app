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
use App\Services\Economy\WalletState;
use App\Services\Setup\Steps\S8_4a;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Setup flow S8.4a, person step P10 (W-0787): money and the market.
 *
 * The page is Personal/Payments, part 'money', with four cards. The wallet card has three states
 * (ready, waiting with the days left, no community money). The days left come from the stored
 * claim and the place's setting, not from a fixed number. Opening the wallet refuses a person who
 * may not hold one, with a plain sentence. The Finish card of an organization reads its money
 * tiles. Runs on the sqlite fixture connection with minimal economy and residency tables.
 */
class SetupMoneyStepTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        // The wait rule: a box that verifies residents (the default confirms a declared home at once).
        config(['cga.residency_verification' => 'owner']);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        if (! Route::has('api.setup.wallet')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/personal.php'));
            app('router')->getRoutes()->refreshNameLookups();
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
            $t->timestampTz('identity_verified_at')->nullable(); // the accepted identity proof (ruling 2026-12-19, night)
            $t->string('identity_verified_via')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_31_120000_create_payment_connections',
            '2026_12_16_120000_create_setup_progress', '2027_01_09_140100_create_organization_money_tiles'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->economyTables();
        Cache::flush();
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);

        $this->root = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->root, 'parent_id' => null, 'name' => 'Test Earth', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('currencies')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->root, 'name' => 'Test credits', 'code' => 'TST', 'symbol' => 'T',
            'created_at' => now(), 'updated_at' => now()]);
        // The place's confirmation window. The test reads it back; no fixed number is used.
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->root, 'residency_confirmation_days' => 21]);
    }

    private function economyTables(): void
    {
        foreach (['jurisdictions', 'currencies', 'economic_accounts', 'economic_account_bindings', 'residency_claims', 'residency_confirmations',
            'constitutional_settings', 'organizations', 'org_memberships'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('name');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name', 64);
            $t->string('code', 8);
            $t->string('symbol', 8);
            $t->smallInteger('precision')->default(2);
            $t->string('unit_kind', 24)->default('abstract');
            $t->text('worth_basis')->nullable();
            $t->text('subdivisions')->nullable();
            $t->uuid('created_by_act_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('economic_accounts', function ($t) {
            $t->uuid('id')->primary();
            $t->string('kind', 24);
            $t->uuid('currency_id');
            $t->decimal('balance', 24, 6)->default(0);
            $t->string('status', 12)->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('economic_account_bindings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('account_id');
            $t->string('owner_type', 24);
            $t->uuid('owner_id');
            $t->timestampsTz();
        });
        Schema::create('residency_claims', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->string('status', 24)->default('declared');
            $t->timestampTz('declared_at');
            $t->timestampTz('ping_consent_at');
            $t->smallInteger('qualifying_days')->default(0);
            $t->smallInteger('threshold_days_at_verification')->nullable();
            $t->timestampTz('threshold_met_at')->nullable();
            $t->timestampTz('verified_at')->nullable();
            $t->timestampTz('superseded_at')->nullable();
            $t->timestampTz('lapsed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->smallInteger('days_confirmed');
            $t->timestamp('confirmed_at');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->integer('residency_confirmation_days')->nullable();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status', 16)->default('registered');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status', 16)->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function claim(User $u, int $days): void
    {
        DB::table('residency_claims')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $this->root, 'status' => 'ping_monitoring',
            'declared_at' => now()->subDays(10), 'ping_consent_at' => now()->subDays(10), 'qualifying_days' => $days, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function confirm(User $u): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $this->root,
            'days_confirmed' => 21, 'confirmed_at' => now(), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_page_has_four_cards_and_the_wallet_waits_with_the_days_left(): void
    {
        $ann = $this->person('ann@example.test');
        $this->person('bob@example.test');

        // No home declared yet: waiting, with no days to count.
        $state = app(WalletState::class)->read($ann);
        $this->assertSame(WalletState::WAITING, $state['state']);
        $this->assertFalse($state['declared']);
        $this->assertNull($state['days_left']);

        // A claim with 5 check-in days in a place whose window is 21 days: 16 days left.
        $this->claim($ann, 5);
        $state = app(WalletState::class)->read($ann);
        $this->assertSame(WalletState::WAITING, $state['state']);
        $this->assertTrue($state['declared']);
        $this->assertSame(21, $state['window_days']);
        $this->assertSame(16, $state['days_left']);
        $this->assertSame('TST', $state['currency']);
        $this->actingAs($ann)->getJson('/api/setup/wallet')->assertOk()->assertJson(['state' => 'waiting', 'days_left' => 16]);

        // The window follows the setting of the place.
        DB::table('constitutional_settings')->update(['residency_confirmation_days' => 30]);
        $this->assertSame(25, app(WalletState::class)->read($ann)['days_left']);
        // A verified person (ruling 2026-12-19, night): nothing is left to wait for. The value of the box does nothing.
        config(['cga.residency' . '_instant' => true]);
        $this->assertSame(25, app(WalletState::class)->read($ann)['days_left']);
        DB::table('users')->where('id', $ann->id)->update(['identity_verified_at' => now(), 'identity_verified_via' => 'attestation']);
        $this->assertSame(0, app(WalletState::class)->read($ann->fresh())['days_left']);
        DB::table('users')->where('id', $ann->id)->update(['identity_verified_at' => null, 'identity_verified_via' => null]);
        $ann = $ann->fresh();

        $this->actingAs($ann)->get('/setup/walk/S8.4a')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Personal/Payments')
            ->where('setup.step', 'S8.4a')
            ->where('view.holder.type', 'user')
            ->where('money.wallet.state', 'waiting')
            ->where('money.wallet.days_left', 25)
            ->has('money.market', 4)
            ->where('money.agreements_href', '/economy/resident-agreements')
            ->where('money.card_payments_href', '/connections/payments')
            ->where('money.pay_lines', []));
    }

    public function test_opening_the_wallet_refuses_a_person_who_is_not_eligible(): void
    {
        $ann = $this->person('ann@example.test');
        $this->person('bob@example.test');
        $this->claim($ann, 5);

        $this->actingAs($ann)->postJson('/api/setup/step/S8.4a', ['open_wallet' => true])->assertStatus(422)
            ->assertJsonPath('error', 'Your community wallet opens when your home is confirmed. 16 days of check-ins are left.');
        $this->assertSame(0, DB::table('economic_accounts')->count());

        // No community money on this box: a plain sentence too.
        $currencies = DB::table('currencies')->get();
        DB::table('currencies')->delete();
        $this->assertSame(WalletState::NO_MONEY, app(WalletState::class)->read($ann)['state']);
        $this->actingAs($ann)->postJson('/api/setup/step/S8.4a', ['open_wallet' => true])->assertStatus(422)
            ->assertJsonPath('error', 'This box has no community money yet.');
        foreach ($currencies as $row) {
            DB::table('currencies')->insert((array) $row);
        }

        // A confirmed home: the wallet opens, once.
        $this->confirm($ann);
        $this->assertSame(WalletState::READY, app(WalletState::class)->read($ann)['state']);
        $this->assertNull((new S8_4a)->probe($ann));
        $this->actingAs($ann)->postJson('/api/setup/step/S8.4a', ['open_wallet' => true])->assertOk()->assertJsonPath('next', '/setup/walk/S8.4a');
        $this->actingAs($ann)->postJson('/api/setup/step/S8.4a', ['open_wallet' => true])->assertOk();
        $this->assertSame(1, DB::table('economic_accounts')->count());
        $this->assertSame(0.0, (float) DB::table('economic_accounts')->value('balance'), 'opening a wallet issues no money');
        $this->assertTrue(app(WalletState::class)->read($ann)['open']);
        $this->assertSame('done', (new S8_4a)->probe($ann));
    }

    public function test_continue_without_a_wallet_records_the_step(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/api/setup/step/S8.4a', [])->assertOk();
        $this->assertSame('done', DB::table('setup_progress')->where('step_id', 'S8.4a')->where('subject', (string) $ann->id)->value('state'));
        $this->assertSame(0, DB::table('economic_accounts')->count());
    }

    public function test_a_child_is_not_asked_the_money_step(): void
    {
        $head = $this->person('head@example.test');
        $kid = $this->person('kid@example.test');
        $household = (string) Str::uuid();
        DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$kid, 'child']] as [$who, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $who->id,
                'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($kid)->postJson('/api/setup/step/S8.4a', [])->assertForbidden();
        $this->actingAs($head)->postJson('/api/setup/step/S8.4a', [])->assertOk();
    }

    public function test_the_finish_card_of_an_organization_reads_its_money_tiles(): void
    {
        $agent = $this->person('agent@example.test');
        $other = $this->person('other@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Bakery', 'agent_user_id' => $agent->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $card = $this->actingAs($agent)->getJson("/api/setup/org/$org/money")->assertOk()->json();
        $this->assertSame(['dues', 'jobs', 'sell', 'shares', 'outside'], array_column($card['tiles'], 'id'));
        $this->assertFalse($card['chosen_any']);
        $this->assertSame('not_open', $card['wallet']);

        $this->actingAs($agent)->postJson("/api/setup/org/$org/money", ['tiles' => ['sell', 'jobs']])->assertOk()
            ->assertJsonPath('chosen_any', true);
        $card = $this->actingAs($agent)->getJson("/api/setup/org/$org/money")->assertOk()->json();
        $chosen = array_column(array_filter($card['tiles'], fn ($t) => $t['chosen']), 'href', 'id');
        $this->assertSame(['jobs' => '/economy/work', 'sell' => '/economy/market'], $chosen);

        // 'None yet' alone clears the others.
        $this->actingAs($agent)->postJson("/api/setup/org/$org/money", ['tiles' => ['none', 'dues']])->assertOk()->assertJsonPath('none_yet', true);
        $this->actingAs($agent)->postJson("/api/setup/org/$org/money", ['tiles' => ['gold']])->assertStatus(422);

        // A person who does not manage the organization reads nothing and changes nothing.
        $this->actingAs($other)->getJson("/api/setup/org/$org/money")->assertForbidden();
        $this->actingAs($other)->postJson("/api/setup/org/$org/money", ['tiles' => ['dues']])->assertForbidden();
    }
}
