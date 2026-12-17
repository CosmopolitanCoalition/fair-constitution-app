<?php

namespace Tests\Feature;

use App\Http\Controllers\SetupController;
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
use App\Models\FoundationSyncCursor;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Federation\FoundationDrainService;
use App\Services\MapDataExportService;
use App\Services\Node\MapSourceCopy;
use App\Services\Setup\MapAcceptanceOptions;
use App\Services\Setup\MapAcceptanceResult;
use App\Services\Setup\MapAcceptanceService;
use App\Support\SetupLadder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0779 - the prebuilt community data without people, and the wizard on a personal box.
 *
 *   - the 'without people' set holds no table of people, ballots, accounts or audit rows;
 *   - a finished copy from a linked node ends with the map acceptance, and a refused acceptance
 *     leaves the request failed with a reason;
 *   - on a personal box Steps 0 and 1 pass with no question, the ladder never offers Step 5, and
 *     Steps 2 to 4 are refused on a light install;
 *   - the operator page does not claim the account again after S1.3 made the owner;
 *   - in population mode Step 3 does not wait for districts.
 *
 * Runs on the sqlite fixture connection. The map acceptance itself needs PostgreSQL and the full
 * map tables: it is mocked here, the same as the foundation transfer. A real load of the 24 tables
 * and an acceptance on PostgreSQL are not run here.
 */
class PrebuiltCommunityDataTest extends TestCase
{
    private bool $madeMigrationsTable = false;

    private string $earth;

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
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->uuid('cosmic_address_id')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('time_scale_seconds_per_year')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampTz('community_setup_completed_at')->nullable();
            $t->text('setup_completion_notes')->nullable();
            $t->text('pending_constitutional_defaults')->nullable();
            $t->timestampTz('map_accepted_at')->nullable();
            $t->string('institution_scale_mode')->nullable();
            $t->boolean('simulate_at_scale')->default(false);
            $t->string('game_mode')->nullable();
            $t->uuid('server_id')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_districts_confirmed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        Schema::dropIfExists('cosmic_addresses');
        Schema::create('cosmic_addresses', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('label')->nullable();
            $t->string('slug')->nullable();
            $t->string('type')->nullable();
            $t->string('subtype')->nullable();
            $t->boolean('enabled')->default(true);
            $t->string('source')->nullable();
            $t->integer('sort_order')->default(0);
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->earth = (string) Str::uuid();
        DB::table('cosmic_addresses')->insert(['id' => $this->earth, 'label' => 'Earth', 'slug' => 'earth', 'type' => 'world', 'created_at' => now(), 'updated_at' => now()]);
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(1);
            $t->uuid('parent_id')->nullable();
            $t->bigInteger('population')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('constitutional_settings');
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestampsTz();
        });
        Schema::dropIfExists('autoscale_runs');
        Schema::create('autoscale_runs', function ($t) {
            $t->uuid('id')->primary();
            $t->string('status')->default('mapping');
            $t->timestampsTz();
        });
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['map_source_requests', 'setup_progress'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_25_120000_create_map_source_requests', '2027_01_09_150000_add_acceptance_to_map_source_requests', '2026_12_16_120000_create_setup_progress'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }

        // The setup pages first ask whether every database update is applied. Record them all.
        $repository = app('migrator')->getRepository();
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
            $this->madeMigrationsTable = true;
        }
        DB::table('migrations')->delete();
        foreach (array_keys(app('migrator')->getMigrationFiles([database_path('migrations')])) as $name) {
            $repository->log($name, 1);
        }

        config(['cga.map_sources.roots' => [sys_get_temp_dir().'/pcd-none-'.Str::random(6)]]);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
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

    private function person(string $email, bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Owner', 'email' => $email, 'password' => Hash::make('a-long-test-phrase'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A personal box after S1.4: the owner exists and the personal part is done. */
    private function personalBox(array $values = []): User
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('instance_settings')->insert(array_merge([
            'id' => (string) Str::uuid(), 'instance_name' => 'Home', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'setup_step_completed' => 0, 'setup_mode' => 'personal', 'setup_completed_at' => now(),
            'first_run' => json_encode(['kind_at' => now()->toIso8601String(), 'profile_at' => now()->toIso8601String()]),
            'first_run_owner_id' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ], $values));

        return $owner;
    }

    // ── The 'without people' set ─────────────────────────────────────────────────────────

    public function test_the_without_people_set_holds_no_people_ballots_accounts_or_audit_rows(): void
    {
        $tables = MapDataExportService::withoutPeopleTables();
        $this->assertCount(24, $tables, 'the set is the 24 tables of the baseline spec');

        // The tables the design names: added, and dropped.
        foreach (['jurisdictions', 'district_subdivisions', 'legislature_type_b_groupings', 'legislature_type_b_panels',
            'legislature_type_b_panel_jurisdictions', 'election_boards', 'election_board_members', 'social_spaces'] as $kept) {
            $this->assertContains($kept, $tables);
        }
        foreach (['legislature_members', 'residency_confirmations', 'endorsements', 'users', 'location_pings', 'operator_accounts',
            'audit_log', 'ballots', 'votes', 'candidacies', 'sessions', 'households', 'household_members'] as $dropped) {
            $this->assertNotContains($dropped, $tables);
        }
        foreach ($tables as $table) {
            $this->assertDoesNotMatchRegularExpression(
                '/^users$|ballot|vote|audit|(^|_)accounts?$|account_|residency|candidac|endorse|location_ping|session|household|_members$/',
                $table === 'election_board_members' ? 'election_board_seats' : $table,
                "$table holds people, ballots, accounts or audit rows",
            );
        }

        // A kept table with a column that names a person keeps only the rows with no person.
        foreach (MapDataExportService::withoutPeopleSpec() as $table => $row) {
            foreach (['user_id', 'owner_user_id', 'appointment_id', 'speaker_id'] as $column) {
                if (str_contains($row['columns'], '"'.$column.'"')) {
                    $this->assertMatchesRegularExpression(
                        '/"?'.$column.'"? IS NULL|NULL AS "'.$column.'"/',
                        $row['select'],
                        "$table exports $column only when empty",
                    );
                }
            }
        }
    }

    // ── The copy from a linked node ends with the acceptance ────────────────────────────

    private function finishedCopy(MapAcceptanceService $acceptance, ?callable $whileCopying = null): array
    {
        $server = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $server, 'name' => 'Oak',
            'status' => 'trust_established', 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::uuid();
        DB::table('map_source_requests')->insert(['id' => $id, 'server_id' => $server, 'node_name' => 'Oak', 'state' => 'copying',
            'rows_copied' => 0, 'steps' => 0, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $drain = \Mockery::mock(FoundationDrainService::class);
        $drain->shouldReceive('drainTable')->andReturnUsing(function () use ($whileCopying, $id) {
            if ($whileCopying !== null) {
                $whileCopying($id);
            }
            $cursor = new FoundationSyncCursor;
            $cursor->forceFill(['status' => FoundationSyncCursor::STATUS_COMPLETE, 'rows_applied' => 3, 'total_rows' => 3]);

            return $cursor;
        });
        $this->app->instance(FoundationDrainService::class, $drain);
        $this->app->instance(MapAcceptanceService::class, $acceptance);
        $more = app(MapSourceCopy::class)->step($id);

        return [$more, DB::table('map_source_requests')->where('id', $id)->first()];
    }

    public function test_a_finished_copy_is_accepted_and_the_result_is_recorded(): void
    {
        $seen = null;
        $acceptance = \Mockery::mock(MapAcceptanceService::class);
        $acceptance->shouldReceive('accept')->once()->andReturnUsing(function (MapAcceptanceOptions $opts) use (&$seen) {
            $seen = $opts;

            return new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED, ['mode' => 'manual']);
        });
        [$more, $row] = $this->finishedCopy($acceptance);

        $this->assertFalse($more);
        $this->assertSame('done', $row->state);
        $this->assertNull($row->reason);
        $this->assertSame('accepted', $row->acceptance);
        $this->assertNotNull($row->accepted_at);
        // The copy accepts the way a restore does: manual mode, no world-build gate, flags acknowledged.
        $this->assertSame('manual', $seen->mode);
        $this->assertFalse($seen->gateOnVerifier);
        $this->assertTrue($seen->acknowledgeOpenFlags);
    }

    public function test_a_refused_acceptance_leaves_the_copy_failed_with_a_reason(): void
    {
        $acceptance = \Mockery::mock(MapAcceptanceService::class);
        $acceptance->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult(MapAcceptanceResult::MISSING_INSTANCE));
        [, $row] = $this->finishedCopy($acceptance);

        $this->assertSame('failed', $row->state);
        $this->assertSame(MapSourceCopy::NOT_ACCEPTED, $row->reason);
        $this->assertSame('missing_instance', $row->acceptance);
        $this->assertNull($row->accepted_at);
        // A failed copy can go on from the same node: the acceptance runs again then.
        $this->assertSame((string) $row->server_id, MapSourceCopy::unfinishedFrom());
    }

    public function test_a_copy_beside_a_map_that_is_accepted_already_ends_done(): void
    {
        // 'A build runs' and 'a halted build goes on' are answered only when the map is accepted already.
        foreach ([MapAcceptanceResult::ALREADY_LIVE, MapAcceptanceResult::RESUMED] as $outcome) {
            DB::table('map_source_requests')->delete();
            $acceptance = \Mockery::mock(MapAcceptanceService::class);
            $acceptance->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult($outcome));
            [, $row] = $this->finishedCopy($acceptance);

            $this->assertSame('done', $row->state, $outcome);
            $this->assertNull($row->reason, $outcome);
            $this->assertSame($outcome, $row->acceptance);
            $this->assertNotNull($row->accepted_at, $outcome);
        }
    }

    public function test_an_acceptance_that_throws_leaves_the_copy_failed(): void
    {
        $acceptance = \Mockery::mock(MapAcceptanceService::class);
        $acceptance->shouldReceive('accept')->once()->andThrow(new \RuntimeException('no postgis here'));
        [, $row] = $this->finishedCopy($acceptance);

        $this->assertSame('failed', $row->state);
        $this->assertSame(MapSourceCopy::NOT_ACCEPTED, $row->reason);
        $this->assertSame('error', $row->acceptance);
    }

    public function test_a_copy_stopped_during_its_last_step_is_not_accepted_and_can_go_on(): void
    {
        $stop = fn (string $id) => DB::table('map_source_requests')->where('id', $id)->where('state', 'copying')
            ->update(['state' => 'stopped', 'reason' => 'stopped_by_operator', 'finished_at' => now()]);
        $acceptance = \Mockery::mock(MapAcceptanceService::class);
        $acceptance->shouldReceive('accept')->never();
        // The operator stops the request while the step copies its last pages.
        [$more, $row] = $this->finishedCopy($acceptance, $stop);

        $this->assertFalse($more);
        $this->assertSame('stopped', $row->state);
        $this->assertNull($row->accepted_at);
        $this->assertNull($row->acceptance);
        $this->assertSame(1, (int) $row->steps, 'the progress of the step is written');
        $this->assertGreaterThan(0, (int) $row->rows_copied);
        // The map is not accepted, so the copy can go on from the same node.
        $this->assertSame((string) $row->server_id, app(\App\Services\Node\MapSources::class)->resumeFrom());

        // The new request goes on: every table is complete, and the map is accepted now.
        $again = (string) Str::uuid();
        DB::table('map_source_requests')->insert(['id' => $again, 'server_id' => $row->server_id, 'node_name' => 'Oak', 'state' => 'requested',
            'rows_copied' => 0, 'steps' => 0, 'created_at' => now()->addSecond(), 'updated_at' => now()]);
        $accepts = \Mockery::mock(MapAcceptanceService::class);
        $accepts->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED));
        $this->app->instance(MapAcceptanceService::class, $accepts);
        $drain = \Mockery::mock(FoundationDrainService::class);
        $drain->shouldReceive('drainTable')->andReturnUsing(fn () => (new FoundationSyncCursor)->forceFill(['status' => FoundationSyncCursor::STATUS_COMPLETE, 'rows_applied' => 3, 'total_rows' => 3]));
        $this->app->instance(FoundationDrainService::class, $drain);
        $this->app->forgetInstance(MapSourceCopy::class);
        $this->assertFalse(app(MapSourceCopy::class)->step($again));
        $done = DB::table('map_source_requests')->where('id', $again)->first();
        $this->assertSame('done', $done->state);
        $this->assertSame('accepted', $done->acceptance);
    }

    public function test_a_stop_that_arrives_while_the_map_is_accepted_leaves_no_stopped_request_beside_an_accepted_map(): void
    {
        $acceptance = \Mockery::mock(MapAcceptanceService::class);
        // The stop arrives after the last check, while the acceptance runs. The map is accepted.
        $acceptance->shouldReceive('accept')->once()->andReturnUsing(function () {
            DB::table('map_source_requests')->where('state', 'copying')
                ->update(['state' => 'stopped', 'reason' => 'stopped_by_operator', 'finished_at' => now()]);

            return new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED);
        });
        [$more, $row] = $this->finishedCopy($acceptance);

        $this->assertFalse($more);
        $this->assertSame('done', $row->state, 'the request stays stopped although the map is accepted');
        $this->assertNull($row->reason);
        $this->assertSame('accepted', $row->acceptance);
        $this->assertNotNull($row->accepted_at);
        $this->assertNull(MapSourceCopy::unfinishedFrom());
    }

    // ── The wizard on a personal box ─────────────────────────────────────────────────────

    public function test_steps_zero_and_one_pass_with_no_question_on_a_personal_box(): void
    {
        $owner = $this->personalBox();
        $this->actingAs($owner);

        // The owner's answer on S4.1 records the two steps (S4_1::save calls this).
        $this->assertTrue(app(SetupController::class)->recordSilentFoundation()['ok']);
        $this->get('/setup/step/0')->assertRedirect('/setup/step/2');
        $settings = InstanceSettings::query()->firstOrFail();
        $this->assertSame($this->earth, $settings->cosmic_address_id);
        $this->assertSame('physical_earth', $settings->map_mode);
        $this->assertSame('Home', $settings->instance_name, 'the S1.3 name is kept');
        $this->assertSame(2, (int) $settings->setup_step_completed);
        // No planet row yet: the default founding rules wait in the stash, as 'Keep the defaults'.
        $this->assertSame(5, $settings->pending_constitutional_defaults['legislature_min_seats']);
        $this->assertSame(2, $settings->pending_constitutional_defaults['supermajority_numerator']);
        $this->assertSame(3, $settings->pending_constitutional_defaults['supermajority_denominator']);

        // Step 1 is also silent, and Step 2 opens on the personal box.
        $this->get('/setup/step/1')->assertRedirect('/setup/step/2');
        $this->get('/setup/step/2')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Step2_MapData'));

        // Safe to call twice: nothing changes.
        $again = app(SetupController::class)->recordSilentFoundation();
        $this->assertTrue($again['ok']);
        $this->assertSame([], $again['recorded']);
    }

    public function test_the_link_of_the_copy_gap_opens_a_wizard_step(): void
    {
        $owner = $this->personalBox();
        $this->actingAs($owner);
        // What a copy from this step leaves: Steps 0 and 1 recorded (S4_1::save), a finished
        // request, and the map accepted. The acceptance leaves the map data step open: counter 2.
        $this->assertTrue(app(SetupController::class)->recordSilentFoundation()['ok']);
        DB::table('map_source_requests')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak',
            'state' => 'done', 'rows_copied' => 3, 'steps' => 1, 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('instance_settings')->update(['map_accepted_at' => now()]);
        $this->assertSame(2, (int) InstanceSettings::query()->firstOrFail()->setup_step_completed);

        // The districts step does not open yet. A link to it sends the owner away from the districts.
        $this->get('/setup/step/3')->assertRedirect('/setup');

        // The gap names the step that opens, and its link opens that page.
        $gap = \App\Services\Setup\Steps\S4_1::copyGap();
        $this->assertNotNull($gap);
        $this->assertSame(2, $gap['build_step']);
        $this->assertSame('/setup/step/2', $gap['build_url']);
        $this->get($gap['build_url'])->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Step2_MapData'));

        // After Continue on the map data step the counter is 3, and the link names the districts step.
        DB::table('instance_settings')->update(['setup_step_completed' => 3]);
        $gap = \App\Services\Setup\Steps\S4_1::copyGap();
        $this->assertSame('/setup/step/3', $gap['build_url']);
        $this->assertTrue(SetupLadder::reachable(3, InstanceSettings::query()->firstOrFail()));

        // Steps 0 and 1 not recorded (a copy that started on the map data page of Settings):
        // every wizard step sends the owner back to the question, so the gap names no link.
        DB::table('instance_settings')->update(['cosmic_address_id' => null, 'setup_step_completed' => 2]);
        $gap = \App\Services\Setup\Steps\S4_1::copyGap();
        $this->assertNull($gap['build_url']);
        $this->assertNull($gap['build_step']);
        $this->get('/setup/step/2')->assertRedirect('/setup/walk/S4.1');
    }

    public function test_a_page_read_by_the_owner_writes_nothing_and_not_now_stays_not_now(): void
    {
        $owner = $this->personalBox();
        $this->actingAs($owner);
        $row = fn (): array => (array) DB::table('instance_settings')->first();
        $before = $row();

        // No answer yet: every wizard page sends the owner to the question, and writes nothing.
        foreach ([0, 1, 2, 3] as $n) {
            $this->get('/setup/step/'.$n)->assertRedirect('/setup/walk/S4.1');
        }
        $this->assertSame($before, $row());
        $this->assertNull(InstanceSettings::query()->firstOrFail()->cosmic_address_id);

        // 'Not now' on S3.4 and on S4.1: the page read still writes nothing.
        app(\App\Services\Node\FirstRun::class)->remember(['community_tools' => 'later', 'community_data' => ['choice' => 'later']]);
        $answered = $row();
        $this->get('/setup/step/0')->assertRedirect('/setup/walk/S4.1');
        $this->get('/setup/step/2')->assertRedirect('/setup/walk/S4.1');
        $this->assertSame($answered, $row());
        $settings = InstanceSettings::query()->firstOrFail();
        $this->assertNull($settings->cosmic_address_id);
        $this->assertSame(0, (int) $settings->setup_step_completed);
        $this->assertNull($settings->pending_constitutional_defaults);

        // A box that reads its community tools from a linked box goes to that question.
        app(\App\Services\Node\FirstRun::class)->remember(['community_tools' => \App\Services\Node\FirstRun::COMMUNITY_LINKED]);
        $this->get('/setup/step/2')->assertRedirect('/setup/walk/S3.4');
    }

    public function test_a_planet_row_with_its_settings_is_never_rewritten(): void
    {
        $this->personalBox();
        $planet = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $planet, 'name' => 'Earth', 'adm_level' => 0, 'population' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $planet, 'created_at' => now(), 'updated_at' => now()]);

        $out = app(SetupController::class)->recordSilentFoundation();
        $this->assertTrue($out['ok']);
        $this->assertSame([0], $out['recorded']);
        $this->assertSame(1, DB::table('constitutional_settings')->count());
        $this->assertNull(InstanceSettings::query()->firstOrFail()->pending_constitutional_defaults);
    }

    public function test_no_earth_row_means_no_silent_record(): void
    {
        $this->personalBox();
        DB::table('cosmic_addresses')->delete();
        $out = app(SetupController::class)->recordSilentFoundation();
        $this->assertFalse($out['ok']);
        $this->assertSame('no_earth', $out['reason']);
        $this->assertNull(InstanceSettings::query()->firstOrFail()->cosmic_address_id);
    }

    public function test_a_visit_by_anyone_but_the_owner_writes_nothing(): void
    {
        $this->personalBox();
        $this->actingAs($this->person('guest@example.test', false));
        // The page is a read for anyone; only the owner's visit records the steps.
        $this->get('/setup/step/0')->assertOk();
        $this->assertNull(InstanceSettings::query()->firstOrFail()->cosmic_address_id);
    }

    public function test_steps_two_to_four_are_refused_on_a_light_install(): void
    {
        $owner = $this->personalBox(['setup_step_completed' => 2, 'cosmic_address_id' => $this->earth]);
        config(['light_install.profile' => 'light']);
        $this->actingAs($owner);
        foreach ([2, 3, 4] as $n) {
            $this->get('/setup/step/'.$n)->assertRedirect('/node/community-dormant');
        }
    }

    public function test_the_ladder_accepts_both_stamps_and_never_offers_step_five_on_a_personal_box(): void
    {
        $settings = new InstanceSettings;
        $settings->forceFill(['setup_mode' => 'personal', 'institution_scale_mode' => 'eager', 'simulate_at_scale' => true,
            'game_mode' => 'sandbox', 'setup_completed_at' => now()]);
        $this->assertTrue(SetupLadder::buildsHere($settings));
        $this->assertFalse(SetupLadder::applies(5, $settings));
        // The personal stamp is not the community stamp.
        $this->assertFalse(SetupLadder::communityDone($settings));
        $settings->community_setup_completed_at = now();
        $this->assertTrue(SetupLadder::communityDone($settings));

        $solo = new InstanceSettings;
        $solo->forceFill(['setup_mode' => 'solo', 'institution_scale_mode' => 'eager', 'simulate_at_scale' => true, 'game_mode' => 'sandbox']);
        $this->assertTrue(SetupLadder::buildsHere($solo));
        $this->assertTrue(SetupLadder::applies(5, $solo));
        $solo->setup_completed_at = now();
        $this->assertTrue(SetupLadder::communityDone($solo), 'a box that finished the wizard before the stamp is done');

        $join = new InstanceSettings;
        $join->forceFill(['setup_mode' => 'join']);
        $this->assertFalse(SetupLadder::buildsHere($join));
    }

    public function test_step_three_does_not_wait_for_districts_in_population_mode(): void
    {
        $owner = $this->personalBox(['setup_step_completed' => 3, 'cosmic_address_id' => $this->earth, 'institution_scale_mode' => 'population']);
        $this->actingAs($owner)->postJson('/api/setup/wizard/step3/complete')->assertOk()->assertJsonPath('ok', true);
        $this->assertGreaterThanOrEqual(4, (int) DB::table('instance_settings')->value('setup_step_completed'));

        // Eager mode with no districts still waits.
        DB::table('instance_settings')->update(['institution_scale_mode' => 'eager', 'setup_step_completed' => 3]);
        $this->postJson('/api/setup/wizard/step3/complete')->assertStatus(409);
    }

    // ── The operator page after S1.3 ────────────────────────────────────────────────────

    public function test_the_operator_page_does_not_claim_the_account_again(): void
    {
        $owner = $this->personalBox();
        $this->actingAs($owner)->get('/setup/operator')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/OperatorSetup')
            ->where('has_founder', true)
            ->where('owner_from_first_run', true)
            // The personal part set setup_completed_at, so founding is closed. The page hides the
            // role buttons on this prop, because the roles endpoint refuses here.
            ->where('founding', false));
        $this->postJson('/api/setup/operator/roles/establish', [])->assertStatus(409);
        // The founder endpoint refuses a second account.
        $this->postJson('/api/setup/bootstrap/create-founder', [
            'name' => 'Second', 'email' => 'second@example.test', 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase',
        ])->assertStatus(409);
        $this->assertSame(1, DB::table('users')->count());

        // Before S1.3 made the owner, the personal box goes back to its first run.
        DB::table('users')->delete();
        DB::table('instance_settings')->update(['first_run_owner_id' => null, 'setup_completed_at' => null]);
        $this->get('/setup/operator')->assertRedirect('/setup');

        // A personal box whose community part is done has no operator setup page.
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id, 'setup_completed_at' => now(), 'community_setup_completed_at' => now()]);
        $this->get('/setup/operator')->assertRedirect('/');
    }
}
