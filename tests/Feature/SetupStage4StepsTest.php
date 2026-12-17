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
use App\Models\MediaPull;
use App\Models\User;
use App\Services\Node\BaselineFetch;
use App\Services\Node\MapSources;
use App\Services\Media\MediaPullPlanner;
use App\Services\Setup\Steps\S3_4;
use App\Services\Setup\Steps\S4_1;
use App\Services\Setup\Steps\S4_2;
use App\Services\Setup\Steps\S4_3;
use App\Services\Setup\Steps\S4_4;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0779 - the step handlers of S3.4 and S4.1 to S4.4: where the community tools run, the
 * community data, the map background, the Downloads card and the teaching films.
 *
 * Each handler answers 'running' while its work runs and 'done' when its stored fact exists, so
 * the stage card can offer Resume. A light install or a satellite is refused the community data
 * steps with a sentence that names the box that keeps the data.
 *
 * Runs on the sqlite fixture connection with the real step list. The film copy planner is mocked.
 */
class SetupStage4StepsTest extends TestCase
{
    private string $earth;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Route::has('setup.data.downloads')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/data.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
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
            $t->uuid('cosmic_address_id')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampTz('community_setup_completed_at')->nullable();
            $t->text('pending_constitutional_defaults')->nullable();
            $t->timestampTz('map_accepted_at')->nullable();
            $t->string('node_kind')->nullable();
            $t->text('node_kind_kits')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        Schema::dropIfExists('cosmic_addresses');
        Schema::create('cosmic_addresses', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('parent_id')->nullable();
            $t->string('slug')->nullable();
            $t->string('type')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->earth = (string) Str::uuid();
        DB::table('cosmic_addresses')->insert(['id' => $this->earth, 'slug' => 'earth', 'type' => 'world', 'created_at' => now(), 'updated_at' => now()]);
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('adm_level')->default(1);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('constitutional_settings');
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->timestampsTz();
        });
        foreach (['map_source_requests', 'setup_progress', 'atlas_settings', 'atlas_people_optins', 'atlas_people_cells'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_25_120000_create_map_source_requests', '2027_01_09_150000_add_acceptance_to_map_source_requests',
            '2026_12_16_120000_create_setup_progress', '2027_01_04_210000_create_atlas_boot_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['cga.map_sources.roots' => [sys_get_temp_dir().'/s4-none-'.Str::random(6)]]);
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    /** A full personal box after S1.4, with its owner signed in. */
    private function owner(array $firstRun = [], array $values = []): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => Hash::make('a-long-test-phrase'),
            'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('instance_settings')->insert(array_merge([
            'id' => (string) Str::uuid(), 'instance_name' => 'Home', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'setup_mode' => 'personal', 'setup_completed_at' => now(), 'first_run_owner_id' => $id,
            'first_run' => json_encode(array_merge(['kind_at' => now()->toIso8601String()], $firstRun)),
            'created_at' => now(), 'updated_at' => now(),
        ], $values));
        $user = User::query()->findOrFail($id);
        $this->actingAs($user);

        return $user;
    }

    private function record(): array
    {
        return (array) json_decode((string) DB::table('instance_settings')->value('first_run'), true);
    }

    private function jsonRequest(): Request
    {
        $request = Request::create('/api/setup/step/S4.1', 'POST');
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    public function test_each_step_has_its_handler_and_its_part_of_the_stage_four_page(): void
    {
        $parts = ['S3.4' => [S3_4::class, 'where'], 'S4.1' => [S4_1::class, 'data'], 'S4.2' => [S4_2::class, 'background'],
            'S4.3' => [S4_3::class, 'downloads'], 'S4.4' => [S4_4::class, 'films']];
        foreach ($parts as $id => [$class, $part]) {
            $handler = SetupSteps::handler($id);
            $this->assertInstanceOf($class, $handler, $id);
            $this->assertSame($id, $handler->id());
            $this->assertSame('Setup/Steps/CommunityData', $handler->component());
            $this->assertSame($part, $handler->part());
            // The rehearsal props read no database: the shape is the same as the real props.
            $sample = $handler->sample(['box_kind' => 'full', 'light' => false]);
            $this->assertSame($part, $sample['part']);
        }
    }

    public function test_where_the_community_tools_run_is_stored_and_probed(): void
    {
        $this->owner();
        $handler = SetupSteps::handler('S3.4');
        $this->assertSame('not_started', $handler->probe(null));

        $this->postJson('/api/setup/step/S3.4', ['community_tools' => 'later'])->assertOk()->assertJsonPath('next', '/setup/walk/S4.2');
        $this->assertSame('later', $this->record()['community_tools']);
        $this->assertSame('not_started', $handler->probe(null), 'not now keeps the community part open on the card');

        $this->postJson('/api/setup/step/S3.4', ['community_tools' => 'host'])->assertOk()->assertJsonPath('next', null);
        $this->assertSame('host', $this->record()['community_tools']);
        $this->assertSame('done', $handler->probe(null));

        $this->postJson('/api/setup/step/S3.4', ['community_tools' => 'elsewhere'])->assertStatus(422);
        $this->get('/setup/walk/S3.4')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/CommunityData')
            ->where('part', 'where')->where('choice', 'host'));
    }

    public function test_not_now_on_the_community_data_records_nothing_else(): void
    {
        $this->owner(['community_tools' => 'host']);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'later'])->assertOk();
        $this->assertSame('later', $this->record()['community_data']['choice']);
        $this->assertNull(DB::table('instance_settings')->value('cosmic_address_id'), 'not now records no wizard step');
        $this->assertSame('not_started', SetupSteps::handler('S4.1')->probe(null));
    }

    public function test_a_download_choice_records_steps_zero_and_one_and_starts_the_fetch(): void
    {
        $owner = $this->owner(['community_tools' => 'host']);
        $oak = (string) Str::uuid();
        $run = (string) Str::uuid();
        $sources = \Mockery::mock(MapSources::class)->makePartial();
        $sources->shouldReceive('linked')->andReturn([
            ['server_id' => (string) Str::uuid(), 'name' => 'Elm', 'state' => 'holds', 'baseline_files' => false, 'serve_from' => []],
            ['server_id' => $oak, 'name' => 'Oak', 'state' => 'holds', 'baseline_files' => true, 'serve_from' => []],
        ]);
        $this->app->instance(MapSources::class, $sources);
        $fetch = \Mockery::mock(BaselineFetch::class)->shouldIgnoreMissing();
        $fetch->shouldReceive('running')->andReturn(null);
        // The fetch starts once, by the owner, from the linked box that holds the files.
        $fetch->shouldReceive('start')->once()->withArgs(fn ($by, $serverId) => $by instanceof User && $by->is($owner) && $serverId === $oak)
            ->andReturn(['ok' => true, 'reason' => null, 'fetch' => ['id' => $run, 'state' => 'listed']]);
        $this->app->instance(BaselineFetch::class, $fetch);

        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])->assertOk();
        $record = $this->record()['community_data'];
        $this->assertSame('download', $record['choice']);
        $this->assertSame('world', $record['scope']);
        $this->assertSame($run, $record['fetch_id']);
        $this->assertSame($this->earth, DB::table('instance_settings')->value('cosmic_address_id'));
        $this->assertSame(2, (int) DB::table('instance_settings')->value('setup_step_completed'));

        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download', 'scope' => 'countries', 'countries' => ['no']])->assertStatus(422);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'build'])->assertOk()->assertJsonPath('next', '/setup/step/2');
    }

    public function test_a_download_that_runs_is_not_started_twice(): void
    {
        $this->owner(['community_tools' => 'host']);
        $run = (string) Str::uuid();
        $fetch = \Mockery::mock(BaselineFetch::class)->shouldIgnoreMissing();
        $fetch->shouldReceive('running')->andReturn(['id' => $run, 'state' => 'fetching']);
        $fetch->shouldReceive('start')->never();
        $this->app->instance(BaselineFetch::class, $fetch);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])->assertOk();
        $this->assertSame($run, $this->record()['community_data']['fetch_id']);
    }

    public function test_a_download_that_cannot_start_is_refused_in_words_and_records_nothing(): void
    {
        $this->owner(['community_tools' => 'host']);
        $never = \Mockery::mock(BaselineFetch::class)->shouldIgnoreMissing();
        $never->shouldReceive('running')->andReturn(null);
        $never->shouldReceive('start')->never();
        $this->app->instance(BaselineFetch::class, $never);

        // Some countries only: the files hold the whole world, so no fetch starts, and no wizard step is recorded.
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download', 'scope' => 'countries', 'countries' => ['NOR', 'SWE']])
            ->assertStatus(422)->assertJsonPath('error', 'This box cannot download single countries yet. Choose the whole world, or choose another way.');
        $this->assertArrayNotHasKey('community_data', $this->record());
        $this->assertNull(DB::table('instance_settings')->value('cosmic_address_id'));

        // A copy from a linked box runs: the download does not start beside it.
        $copy = (string) Str::uuid();
        DB::table('map_source_requests')->insert(['id' => $copy, 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => 'copying',
            'rows_copied' => 10, 'steps' => 1, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])
            ->assertStatus(422)->assertJsonPath('error', 'A copy is already running. Wait for it to finish, or stop it first.');
        $this->assertNull(DB::table('instance_settings')->value('cosmic_address_id'));
        DB::table('map_source_requests')->where('id', $copy)->update(['state' => 'stopped']);

        // Each refusal of the fetch service is said in words, and nothing is recorded.
        $sentences = [
            'not_linked' => 'No linked box holds the community data files. Link this box to a box that holds them, then choose this again. You can also restore a file, or build the data on this box.',
            'silent' => 'The linked box did not answer. Try again later.',
            'no_space' => 'This box does not have enough free disk space for the community data files.',
            'already_here' => 'This box already has community data.',
            'list_failed' => 'The list of files from the linked box failed its check. Nothing was downloaded.',
        ];
        foreach ($sentences as $reason => $sentence) {
            $fetch = \Mockery::mock(BaselineFetch::class)->shouldIgnoreMissing();
            $fetch->shouldReceive('running')->andReturn(null);
            $fetch->shouldReceive('start')->once()->andReturn(['ok' => false, 'reason' => $reason, 'fetch' => null]);
            $this->app->instance(BaselineFetch::class, $fetch);
            $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])->assertStatus(422)->assertJsonPath('error', $sentence);
            $this->assertArrayNotHasKey('community_data', $this->record(), $reason);
            // No wizard step either: the owner's read of a wizard step still goes to this question.
            $this->assertNull(DB::table('instance_settings')->value('cosmic_address_id'), $reason);
            // (SetupController::step reads these two values; PrebuiltCommunityDataTest follows the page read.)
            $this->assertSame(0, (int) DB::table('instance_settings')->value('setup_step_completed'), $reason);
            $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}_{}]/u', $sentence);
        }
    }

    public function test_a_choice_is_refused_before_anything_starts_when_the_address_row_for_earth_is_absent(): void
    {
        $this->owner(['community_tools' => 'host']);
        DB::table('cosmic_addresses')->delete();
        $never = \Mockery::mock(BaselineFetch::class)->shouldIgnoreMissing();
        $never->shouldReceive('running')->andReturn(null);
        $never->shouldReceive('start')->never();
        $this->app->instance(BaselineFetch::class, $never);
        $this->assertFalse(S4_1::foundationCanBeRecorded());
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])->assertStatus(409);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'build'])->assertStatus(409);
        $this->assertArrayNotHasKey('community_data', $this->record());
        // 'Not now' needs no address.
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'later'])->assertOk();
    }

    public function test_a_copy_from_a_box_that_is_not_linked_is_refused_in_words(): void
    {
        $this->owner(['community_tools' => 'host']);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'copy'])->assertStatus(422);
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'copy', 'server_id' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonPath('error', 'That box is not linked to this box.');
        $this->assertSame(0, DB::table('map_source_requests')->count());
        // A copy that cannot start records nothing: no answer and no wizard step.
        $this->assertArrayNotHasKey('community_data', $this->record());
        $this->assertNull(DB::table('instance_settings')->value('cosmic_address_id'));
        $this->assertSame(0, (int) DB::table('instance_settings')->value('setup_step_completed'));
    }

    public function test_the_community_data_probe_is_running_while_a_copy_runs_and_done_when_accepted(): void
    {
        $this->owner(['community_tools' => 'host']);
        $handler = SetupSteps::handler('S4.1');
        $id = (string) Str::uuid();
        DB::table('map_source_requests')->insert(['id' => $id, 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => 'copying',
            'rows_copied' => 10, 'steps' => 1, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('running', $handler->probe(null));
        $this->assertSame('running', SetupSteps::handler('S4.3')->probe(null));

        // The Downloads card reads the copy from the one address it polls.
        $this->getJson('/api/setup/data/downloads')->assertOk()->assertJsonPath('requests.0.state', 'copying')
            ->assertJsonPath('requests.0.node_name', 'Oak')->assertJsonPath('films', null)
            ->assertJsonPath('can_control_films', true);

        DB::table('map_source_requests')->where('id', $id)->update(['state' => 'done', 'finished_at' => now()]);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Norway', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('not_started', $handler->probe(null), 'rows without the acceptance are not done');
        DB::table('instance_settings')->update(['map_accepted_at' => now()]);

        // Wave V7: the copy from a linked box brought the places only. The step is not done, and
        // the page says in words what is absent and where to build it.
        $this->assertSame('not_started', $handler->probe(null), 'a copy with no district maps and no offices reads done');
        // Steps 0 and 1 are not recorded (the copy did not start from this step): no wizard step
        // opens yet, so the page gets no link. Its button saves the choice 'build'.
        $this->assertSame(['from' => 'Oak', 'absent' => ['district_maps', 'offices'], 'build_url' => null, 'build_step' => null], S4_1::copyGap());
        $this->get('/setup/walk/S4.1')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/CommunityData', false)
            ->where('gap.from', 'Oak')->where('gap.build_url', null));

        // The state a finished copy leaves: Steps 0 and 1 recorded, the map accepted, the map
        // data step open (MapAcceptanceService sets the counter to 2). The districts step does
        // not open yet, so the link names the map data step, and that link opens.
        DB::table('instance_settings')->update(['cosmic_address_id' => $this->earth, 'setup_step_completed' => 2]);
        // (PrebuiltCommunityDataTest::test_the_link_of_the_copy_gap_opens_a_wizard_step follows the link.)
        $settings = fn () => \App\Models\InstanceSettings::query()->first();
        $this->assertFalse(\App\Support\SetupLadder::reachable(3, $settings()));
        $this->assertTrue(\App\Support\SetupLadder::reachable(2, $settings()));
        $gap = S4_1::copyGap();
        $this->assertSame('/setup/step/2', $gap['build_url']);
        $this->assertSame(2, $gap['build_step']);
        $this->assertSame('not_started', $handler->probe(null));

        // The owner chose Continue on the map data step: the districts step is open, and the link names it.
        DB::table('instance_settings')->update(['setup_step_completed' => 3]);
        $gap = S4_1::copyGap();
        $this->assertSame('/setup/step/3', $gap['build_url']);
        $this->assertSame(3, $gap['build_step']);
        $this->assertTrue(\App\Support\SetupLadder::reachable(3, $settings()));
        $this->get('/setup/walk/S4.1')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/CommunityData', false)
            ->where('gap.build_url', '/setup/step/3')->where('gap.build_step', 3));

        // The owner built the districts on this box: the data is whole, and the step is done.
        Schema::dropIfExists('legislature_district_maps');
        Schema::create('legislature_district_maps', function ($t) {
            $t->uuid('id')->primary();
        });
        DB::table('legislature_district_maps')->insert(['id' => (string) Str::uuid()]);
        $this->assertNull(S4_1::copyGap());
        $this->assertSame('done', $handler->probe(null));
        Schema::drop('legislature_district_maps');
    }

    public function test_a_map_that_did_not_come_from_a_copy_has_no_gap(): void
    {
        // A restored file or a build on this box: no finished copy request, so nothing is known to be absent.
        $this->owner(['community_tools' => 'host'], ['map_accepted_at' => now()]);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Norway', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(S4_1::copyGap());
        $this->assertSame('done', SetupSteps::handler('S4.1')->probe(null));
        // A stopped or failed copy is not a finished copy.
        DB::table('map_source_requests')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => 'failed',
            'rows_copied' => 10, 'steps' => 1, 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(S4_1::copyGap());
    }

    public function test_the_gap_words_are_plain(): void
    {
        $text = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_setupdata.json')), true);
        foreach (['gap_title', 'gap_came', 'gap_came_no_name', 'gap_absent', 'gap_next', 'gap_build', 'gap_open_map_step', 'gap_via_map_step'] as $key) {
            $this->assertArrayHasKey($key, $text);
            $this->assertDoesNotMatchRegularExpression('/[\x{2014}\x{2013}_|]/u', $text[$key], $key);
        }
        $page = (string) file_get_contents(resource_path('js/Pages/Setup/Steps/CommunityData.vue'));
        $this->assertStringContainsString('v-if="gap"', $page);
        // The link is the address the server names. The page holds no fixed districts address.
        $this->assertStringContainsString(':href="gap.build_url"', $page);
        $this->assertStringNotContainsString('/setup/step/3', $page);
    }

    public function test_a_light_install_or_a_satellite_is_refused_the_community_data_in_words(): void
    {
        $this->owner(['main_box_url' => 'https://home.example.org']);
        config(['light_install.profile' => 'light']);
        $request = $this->jsonRequest();
        $request->setUserResolver(fn () => auth()->user());
        foreach (['S3.4', 'S4.1', 'S4.4'] as $id) {
            try {
                SetupSteps::handler($id)->authorize($request, []);
                $this->fail("$id was not refused on a light install");
            } catch (HttpResponseException $e) {
                $this->assertSame(403, $e->getResponse()->getStatusCode());
                $this->assertStringContainsString('home.example.org keeps it', (string) $e->getResponse()->getContent());
            }
        }
        // The map background and the Downloads card stay open on a light box.
        $this->assertTrue(SetupSteps::handler('S4.2')->authorize($request, []));
        $this->assertTrue(SetupSteps::handler('S4.3')->authorize($request, []));
        // The step list hides the data step there too.
        $this->postJson('/api/setup/step/S4.1', ['choice' => 'download'])->assertStatus(403);

        config(['light_install.profile' => 'full']);
        DB::table('instance_settings')->update(['node_kind' => 'satellite']);
        $this->app->forgetInstance('satellite.node_kind_column');
        try {
            SetupSteps::handler('S4.1')->authorize($request, []);
            $this->fail('S4.1 was not refused on a satellite');
        } catch (HttpResponseException $e) {
            $this->assertSame(403, $e->getResponse()->getStatusCode());
        }

        // A full box that reads its community tools from a linked box is refused the data step too.
        DB::table('instance_settings')->update(['node_kind' => 'full', 'first_run' => json_encode(['community_tools' => 'linked'])]);
        $this->expectException(HttpResponseException::class);
        SetupSteps::handler('S4.1')->authorize($request, []);
    }

    public function test_the_map_background_is_saved_where_the_atlas_reads_it(): void
    {
        $this->owner();
        $handler = SetupSteps::handler('S4.2');
        $this->assertSame('not_started', $handler->probe(null));

        $this->postJson('/api/setup/step/S4.2', ['choice' => 'service'])->assertStatus(422);
        $this->postJson('/api/setup/step/S4.2', ['choice' => 'service', 'web_url' => 'http://tiles.example.org/{z}/{x}/{y}.png', 'attribution' => 'Tiles'])
            ->assertStatus(422);
        $this->postJson('/api/setup/step/S4.2', ['choice' => 'service', 'web_url' => 'https://tiles.example.org/{z}/{x}/{y}.png', 'attribution' => 'Tiles by Example'])
            ->assertOk();
        $this->assertSame('web', DB::table('atlas_settings')->value('basemap_mode'));
        $this->assertSame('done', $handler->probe(null));

        $this->postJson('/api/setup/step/S4.2', ['choice' => 'none'])->assertOk();
        $this->assertSame('local', DB::table('atlas_settings')->value('basemap_mode'));
        $this->assertSame('none', $this->record()['map_background']['choice']);
    }

    public function test_the_downloads_step_is_done_once_seen_and_nothing_runs(): void
    {
        $this->owner();
        $handler = SetupSteps::handler('S4.3');
        $this->assertSame('not_started', $handler->probe(null));
        $this->get('/setup/walk/S4.3')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/CommunityData')
            ->where('part', 'downloads')->has('downloads.requests'));
        $this->postJson('/api/setup/step/S4.3')->assertOk();
        $this->assertSame('done', $handler->probe(null));
    }

    public function test_the_film_copy_starts_once(): void
    {
        $this->owner();
        $pull = new MediaPull;
        $pull->forceFill(['id' => (string) Str::uuid(), 'status' => 'running']);
        $planner = \Mockery::mock(MediaPullPlanner::class);
        $planner->shouldReceive('activePull')->andReturn(null, $pull);
        $planner->shouldReceive('create')->once()->andReturn($pull);
        $planner->shouldReceive('dispatchPending')->once()->andReturn(1);
        $this->app->instance(MediaPullPlanner::class, $planner);

        $this->postJson('/api/setup/step/S4.4', ['choice' => 'copy'])->assertOk();
        // A second save while the copy runs starts nothing new.
        $this->postJson('/api/setup/step/S4.4', ['choice' => 'copy'])->assertOk();
        $this->assertSame('copy', $this->record()['films']['choice']);

        $this->postJson('/api/setup/step/S4.4', ['choice' => 'stream'])->assertOk();
        $this->assertSame('done', SetupSteps::handler('S4.4')->probe(null));
    }

    public function test_copy_resumes_a_halted_film_copy_and_starts_no_new_one(): void
    {
        $this->owner();
        $pull = new MediaPull;
        $pull->forceFill(['id' => (string) Str::uuid(), 'status' => 'halted']);
        $planner = \Mockery::mock(MediaPullPlanner::class);
        $planner->shouldReceive('activePull')->andReturn($pull);
        $planner->shouldReceive('resume')->once()->with($pull)->andReturn(1);
        $planner->shouldReceive('create')->never();
        $planner->shouldReceive('dispatchPending')->never();
        $this->app->instance(MediaPullPlanner::class, $planner);

        $this->postJson('/api/setup/step/S4.4', ['choice' => 'copy'])->assertOk();
        $this->assertSame('copy', $this->record()['films']['choice']);
    }
}
