<?php

namespace Tests\Feature;

use App\Http\Controllers\Legislature\SettingsController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Economy\Currency;
use App\Models\Law;
use App\Models\ResidencyClaim;
use App\Services\AuditService;
use App\Services\Economy\AccountService;
use App\Services\Economy\IssuanceService;
use App\Services\Economy\LedgerService;
use App\Services\Economy\StipendService;
use App\Services\EnactmentService;
use App\Services\PublicRecordService;
use App\Services\ResidencyService;
use App\Services\Settings\SettingReach;
use App\Services\SettingsResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane settings-reach (W-0709): a setting amended at a parent reaches the children
 * that have no setting of their own. Runs on the sqlite fixture connection.
 */
class SettingReachTest extends TestCase
{
    private const ROOT = '20000000-0000-4000-8000-000000000001';
    private const MID = '20000000-0000-4000-8000-000000000002';
    private const CHILD = '20000000-0000-4000-8000-000000000003';
    private const OWNER = '20000000-0000-4000-8000-000000000004';
    private const SIBLING = '20000000-0000-4000-8000-000000000005';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['jurisdictions', 'constitutional_settings', 'setting_changes', 'laws', 'ubi_disbursements', 'ubi_receipts', SettingReach::TABLE] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('jurisdictions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        $text = ['voting_method', 'stipend_funding_source', 'stipend_interval'];
        $flags = ['judiciary_is_elected', 'stipend_enabled'];
        Schema::create('constitutional_settings', function (Blueprint $t) use ($text, $flags) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->unique();
            foreach (SettingsController::REGISTER_KEYS as $key) {
                if (in_array($key, $text, true)) {
                    $t->string($key)->nullable();
                } elseif (in_array($key, $flags, true)) {
                    $t->boolean($key)->nullable();
                } elseif ($key === 'initiative_petition_threshold_pct') {
                    $t->decimal($key, 6, 2)->nullable();
                } else {
                    $t->integer($key)->nullable();
                }
            }
            $t->uuid('last_amended_by_act_id')->nullable();
            $t->timestampTz('last_amended_at')->nullable();
            $t->string('last_amendment_route')->nullable();
            $t->uuid('last_amendment_process_id')->nullable();
            $t->timestampsTz();
        });

        Schema::create('setting_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->string('setting_key');
            $t->text('old_value')->nullable();
            $t->text('new_value')->nullable();
            $t->uuid('law_id')->nullable();
            $t->timestampTz('applied_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });

        Schema::create('laws', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('act_number')->nullable();
            $t->uuid('enacting_bill_id')->nullable();
            $t->timestampTz('effective_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        Schema::create('ubi_disbursements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('currency_id');
            $t->timestampTz('ran_at')->nullable();
            $t->integer('recipients');
            $t->decimal('total', 24, 6);
            $t->string('funding_source');
            $t->boolean('short_paid');
            $t->decimal('short_pay_ratio', 9, 6)->nullable();
            $t->timestampTz('created_at')->nullable();
        });

        Schema::create('ubi_receipts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('disbursement_id');
            $t->uuid('account_id');
            $t->decimal('base', 24, 6);
            $t->decimal('bump', 24, 6);
            $t->decimal('amount', 24, 6);
            $t->timestampTz('created_at')->nullable();
        });

        (require base_path('database/migrations/2027_01_04_200000_create_jurisdiction_own_settings.php'))->up();
        SettingReach::forgetActive();

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Bus::fake();
        $this->mock(AuditService::class, fn ($mock) => $mock->shouldReceive('append')->andReturn(new AuditEntry));
        $this->mock(PublicRecordService::class);

        $this->place(self::ROOT, 'Earth', null);
        $this->place(self::MID, 'Middle Land', self::ROOT);
        $this->place(self::CHILD, 'Small Town', self::MID);
        $this->place(self::OWNER, 'Own Town', self::MID);
        $this->place(self::SIBLING, 'Other Town', self::MID);
    }

    /** One jurisdiction with a settings row that carries the import defaults. */
    private function place(string $id, string $name, ?string $parent): void
    {
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('constitutional_settings')->insert([
            'id' => (string) Str::uuid(),
            'jurisdiction_id' => $id,
            'civic_stipend_floor' => 50,
            'residency_confirmation_days' => 30,
            'election_interval_months' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Enact a setting change for one jurisdiction through the amendment path. */
    private function amend(string $jurisdictionId, string $key, mixed $value): void
    {
        $law = (new Law)->forceFill(['id' => (string) Str::uuid(), 'act_number' => 'Act 2027-'.random_int(10, 99)]);
        DB::table('laws')->insert(['id' => $law->id, 'act_number' => $law->act_number, 'created_at' => now(), 'updated_at' => now()]);

        app(EnactmentService::class)->applySettingChangeForKey(
            $jurisdictionId,
            null,
            $key,
            $value,
            $law,
            constituentConsented: in_array($key, \App\Services\ConstitutionalValidator::DUAL_DOOR_KEYS, true),
        );
    }

    public function test_a_root_amendment_reaches_a_child_without_its_own_and_an_own_value_is_kept(): void
    {
        $this->assertSame(50, (int) (new SettingsResolver)->resolve(self::CHILD, 'civic_stipend_floor'));

        $this->amend(self::OWNER, 'civic_stipend_floor', 40);
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);

        $resolver = new SettingsResolver;
        $this->assertSame(75, (int) $resolver->resolve(self::CHILD, 'civic_stipend_floor'));
        $this->assertSame(75, (int) $resolver->resolve(self::MID, 'civic_stipend_floor'));
        $this->assertSame(40, (int) $resolver->resolve(self::OWNER, 'civic_stipend_floor'));

        // The child's own row was not rewritten, and it holds no own-setting record.
        $this->assertSame(50, (int) DB::table('constitutional_settings')->where('jurisdiction_id', self::CHILD)->value('civic_stipend_floor'));
        $this->assertSame(0, DB::table(SettingReach::TABLE)->where('jurisdiction_id', self::CHILD)->count());
        $this->assertSame(1, DB::table(SettingReach::TABLE)->where('jurisdiction_id', self::OWNER)->where('setting_key', 'civic_stipend_floor')->count());

        // A middle amendment reaches below it and stops at the place with its own value.
        $this->amend(self::MID, 'civic_stipend_floor', 90);
        $resolver = new SettingsResolver;
        $this->assertSame(90, (int) $resolver->resolve(self::CHILD, 'civic_stipend_floor'));
        $this->assertSame(40, (int) $resolver->resolve(self::OWNER, 'civic_stipend_floor'));
        $this->assertSame(75, (int) $resolver->resolve(self::ROOT, 'civic_stipend_floor'));
    }

    public function test_the_residency_window_of_a_child_follows_the_root(): void
    {
        // The answer of 2026-12-20: a declared home is confirmed at once. The window counts where the box asks for a proof.
        config(['cga.residency_verification' => 'owner']);
        $this->amend(self::ROOT, 'residency_confirmation_days', 14);

        $service = (new \ReflectionClass(ResidencyService::class))->newInstanceWithoutConstructor();
        $claim = (new ResidencyClaim)->forceFill(['jurisdiction_id' => self::CHILD]);
        $this->assertSame(14, $service->thresholdDays($claim));
    }

    public function test_the_stipend_run_of_the_child_pays_the_new_floor(): void
    {
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);

        $credits = null;
        $accounts = $this->createMock(AccountService::class);
        $accounts->method('creditManyFromTreasury')->willReturnCallback(function ($treasury, array $lines) use (&$credits) {
            $credits = $lines;

            return 'group';
        });
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('mint')->willReturn('mint');

        $stipend = new StipendService($this->createMock(LedgerService::class), $issuance, $accounts, new SettingsResolver);
        $currency = (new Currency)->forceFill(['id' => (string) Str::uuid()]);
        $wallet = (string) Str::uuid();

        $result = $stipend->run(self::CHILD, $currency, [['account_id' => $wallet, 'roles' => []]], (string) Str::uuid());

        $this->assertSame(1, $result['recipients']);
        $this->assertSame('75.000000', $result['total']);
        $this->assertSame([['account_id' => $wallet, 'amount' => '75.000000']], $credits);
        $this->assertSame(75.0, (float) DB::table('ubi_receipts')->value('base'));
    }

    public function test_the_cache_clears_for_the_subtree_without_a_write_per_child(): void
    {
        // Prime the shared cache for two children.
        (new SettingReach)->warm(self::CHILD, ['civic_stipend_floor']);
        (new SettingReach)->warm(self::SIBLING, ['civic_stipend_floor']);

        // A fresh instance reads both from the cache with no query.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $cached = new SettingReach;
        $this->assertSame(50, (int) $cached->resolve(self::CHILD, 'civic_stipend_floor'));
        $this->assertSame(50, (int) $cached->resolve(self::SIBLING, 'civic_stipend_floor'));
        $this->assertSame([], DB::getQueryLog());

        // The root amendment writes nothing for either child.
        DB::flushQueryLog();
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);
        foreach (DB::getQueryLog() as $query) {
            if (preg_match('/^\s*(insert|update|delete)/i', $query['query'])) {
                $this->assertNotContains(self::CHILD, $query['bindings']);
                $this->assertNotContains(self::SIBLING, $query['bindings']);
            }
        }
        DB::disableQueryLog();

        // Both cached results no longer match the root's stamp and are read again.
        $fresh = new SettingReach;
        $this->assertSame(75, (int) $fresh->resolve(self::CHILD, 'civic_stipend_floor'));
        $this->assertSame(75, (int) $fresh->resolve(self::SIBLING, 'civic_stipend_floor'));
    }

    public function test_the_walk_is_bounded_and_stops_on_a_cycle(): void
    {
        // A chain of 40 places below the child.
        $parent = self::CHILD;
        $deepest = null;
        for ($i = 1; $i <= 40; $i++) {
            $id = sprintf('30000000-0000-4000-8000-%012d', $i);
            DB::table('jurisdictions')->insert(['id' => $id, 'name' => "Level $i", 'parent_id' => $parent]);
            $parent = $deepest = $id;
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $reach = new SettingReach;
        $chain = $reach->chain($deepest);
        $reads = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], '"jurisdictions"'));
        DB::disableQueryLog();

        $this->assertCount(SettingReach::MAX_STEPS + 1, $chain);
        $this->assertLessThanOrEqual(SettingReach::MAX_STEPS + 1, count($reads));
        $this->assertNull($reach->resolve($deepest, 'civic_stipend_floor'));

        // Two places that name each other as parent.
        $a = '40000000-0000-4000-8000-000000000001';
        $b = '40000000-0000-4000-8000-000000000002';
        DB::table('jurisdictions')->insert([
            ['id' => $a, 'name' => 'Loop A', 'parent_id' => $b],
            ['id' => $b, 'name' => 'Loop B', 'parent_id' => $a],
        ]);
        $this->assertSame([$a, $b], (new SettingReach)->chain($a));
    }

    public function test_the_settings_page_shows_own_or_the_ancestor_per_setting(): void
    {
        $this->amend(self::OWNER, 'civic_stipend_floor', 40);
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);

        $register = function (string $jurisdictionId): array {
            $controller = new SettingsController($this->createMock(\App\Domain\Engine\ConstitutionalEngine::class));
            $method = new \ReflectionMethod($controller, 'register');

            return collect($method->invoke($controller, $jurisdictionId))->keyBy('key')->all();
        };

        $child = $register(self::CHILD);
        $this->assertSame(75, (int) $child['civic_stipend_floor']['value']);
        $this->assertSame(['kind' => 'inherited', 'jurisdiction_name' => 'Earth'], $child['civic_stipend_floor']['source']);
        $this->assertSame(['kind' => 'default', 'jurisdiction_name' => null], $child['stipend_bump_cap']['source']);

        $owner = $register(self::OWNER);
        $this->assertSame(40, (int) $owner['civic_stipend_floor']['value']);
        $this->assertSame(['kind' => 'own', 'jurisdiction_name' => 'Own Town'], $owner['civic_stipend_floor']['source']);

        $root = $register(self::ROOT);
        $this->assertSame('own', $root['civic_stipend_floor']['source']['kind']);

        $page = file_get_contents(resource_path('js/Pages/Legislature/Settings.vue'));
        // The page in the one frame (commit 2cfe0c50) names the source of each row through provenance().
        $this->assertStringContainsString('provenance(row.setting)', $page);
        $this->assertStringContainsString("setting.source?.kind === 'inherited'", $page);
        $this->assertStringContainsString("setting.source?.kind === 'own'", $page);
        $this->assertStringContainsString('c_civic_leg.st_from', $page);
    }

    public function test_the_backfill_records_past_amendments_from_the_ledger(): void
    {
        // A past amendment of the middle place: its row and its ledger line, no record.
        DB::table('constitutional_settings')->where('jurisdiction_id', self::MID)->update(['civic_stipend_floor' => 60]);
        DB::table('setting_changes')->insert([
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => self::MID, 'setting_key' => 'civic_stipend_floor', 'old_value' => '50', 'new_value' => '55', 'applied_at' => '2026-10-01 00:00:00', 'created_at' => '2026-10-01 00:00:00'],
            ['id' => (string) Str::uuid(), 'jurisdiction_id' => self::MID, 'setting_key' => 'civic_stipend_floor', 'old_value' => '55', 'new_value' => '60', 'applied_at' => '2026-11-01 00:00:00', 'created_at' => '2026-11-01 00:00:00'],
        ]);

        // Without a record the child skips the middle row and reads the root.
        $this->assertSame(50, (int) (new SettingReach)->resolve(self::CHILD, 'civic_stipend_floor'));

        $this->artisan('settings:reach-backfill', ['--chunk' => 1, '--restart' => true])->assertExitCode(0);

        $record = DB::table(SettingReach::TABLE)->where('jurisdiction_id', self::MID)->first();
        $this->assertNotNull($record);
        $this->assertSame('backfill', $record->source);
        $this->assertSame(60, (int) (new SettingReach)->resolve(self::CHILD, 'civic_stipend_floor'));

        // A second run changes nothing.
        $this->artisan('settings:reach-backfill', ['--restart' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table(SettingReach::TABLE)->where('jurisdiction_id', self::MID)->count());
    }

    public function test_a_key_outside_the_amendable_settings_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new SettingReach)->resolve(self::CHILD, 'districting_autoseed_template');
    }

    /** W-0709: the stipend run of a child that amended its own floor pays that floor, not the root's new one. */
    public function test_the_stipend_run_of_a_child_with_its_own_floor_keeps_it(): void
    {
        $this->amend(self::OWNER, 'civic_stipend_floor', 40);
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);

        $paid = [];
        foreach ([self::OWNER, self::SIBLING] as $place) {
            $accounts = $this->createMock(AccountService::class);
            $accounts->method('creditManyFromTreasury')->willReturn('group');
            $issuance = $this->createMock(IssuanceService::class);
            $issuance->method('mint')->willReturn('mint');
            $stipend = new StipendService($this->createMock(LedgerService::class), $issuance, $accounts, new SettingsResolver);
            $currency = (new Currency)->forceFill(['id' => (string) Str::uuid()]);
            $paid[$place] = $stipend->run($place, $currency, [['account_id' => (string) Str::uuid(), 'roles' => []]], (string) Str::uuid())['total'];
        }

        $this->assertSame('40.000000', $paid[self::OWNER], 'The child that amended its own value keeps it.');
        $this->assertSame('75.000000', $paid[self::SIBLING], 'The child that never amended it pays the root\'s new floor.');
    }

    /**
     * W-0709 repair: a worker that started before the database update of this feature answers "no
     * table" once. It must ask again, and then a root amendment reaches the child with no restart.
     */
    public function test_a_process_that_saw_no_table_reads_the_table_after_the_update(): void
    {
        Schema::drop(SettingReach::TABLE);
        SettingReach::forgetActive();
        $this->assertFalse(SettingReach::active());
        $this->assertSame(50, (int) (new SettingsResolver)->resolve(self::CHILD, 'civic_stipend_floor'), 'Before the update the own row is read.');

        // The database update lands while the process runs. Nothing resets the answer.
        (require base_path('database/migrations/2027_01_04_200000_create_jurisdiction_own_settings.php'))->up();
        $this->assertTrue(SettingReach::active(), 'The no was not kept.');
        $this->amend(self::ROOT, 'civic_stipend_floor', 75);
        $this->assertSame(75, (int) (new SettingsResolver)->resolve(self::CHILD, 'civic_stipend_floor'));

        // A yes is kept: the catalog is not asked again.
        $binding = 'settings.reach.active.'.DB::getDefaultConnection();
        $this->assertTrue($this->app->bound($binding));
        $this->assertTrue($this->app->make($binding));
    }
}
