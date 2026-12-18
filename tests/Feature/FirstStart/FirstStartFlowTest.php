<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\Steps\OrgStartStep;
use App\Services\Node\NodeKits;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane S5 - the first start as one flow: the start point, the owner made in the middle of the box
 * run going on with the box list, "Your box is ready" ending the setup, the accounts, people,
 * organization and community steps, and the home opened at the end.
 * Runs on the sqlite fixture connection, with the tables of the lanes it joins.
 */
class FirstStartFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('first_start_runs');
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
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();
        (require base_path('database/migrations/2027_01_12_100000_create_first_start_runs_table.php'))->up();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        FirstStart::forget();

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('first_start_runs');
        FirstStart::forget();
        parent::tearDown();
    }

    private function settings(): object
    {
        return DB::table('instance_settings')->first();
    }

    private function firstRun(): array
    {
        return (array) json_decode((string) $this->settings()->first_run, true);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    public function test_the_box_run_goes_on_as_the_owner_and_ready_ends_the_setup(): void
    {
        // Before any account: the start point makes this a full box through setup step S1.2.
        $this->putJson('/api/first-start/steps/start', ['choice' => 'new'])->assertOk()->assertJsonPath('answer.choice', 'new');
        $this->assertNotEmpty($this->firstRun()['kind_at'] ?? null);
        $this->assertSame('personal', $this->settings()->setup_mode);
        $this->putJson('/api/first-start/position', ['at' => 'who'])->assertOk();

        // The Who screen makes the owner (OwnerAccount) and signs them in.
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk();
        $owner = User::query()->firstOrFail();
        $this->actingAs($owner);

        // The owner goes on with the box list and keeps the box answers.
        $this->getJson('/api/first-start')->assertOk()->assertJsonPath('mode', 'owner')->assertJsonPath('flow', 'box')
            ->assertJsonPath('answers.start.choice', 'new');

        $this->getJson('/api/first-start/steps/ready')->assertOk()->assertJsonPath('missing', null);
        $this->putJson('/api/first-start/steps/ready', [])->assertOk()->assertJsonPath('answer.setup', 'done');
        $this->assertNotNull($this->settings()->setup_completed_at, 'ready ends the setup through FirstRun::finish');
        $this->putJson('/api/first-start/steps/ready', [])->assertOk()->assertJsonPath('answer.setup', 'done'); // safe twice

        $this->postJson('/api/first-start/finish')->assertOk()->assertJsonPath('next', '/workspace');
        $this->assertNotNull(DB::table('first_start_runs')->where('holder', 'box')->value('finished_at'), 'the box run ends with it');
        $this->getJson('/api/first-start')->assertJsonPath('flow', 'owner');
    }

    public function test_restore_changes_no_kind_and_an_unknown_start_is_refused(): void
    {
        $this->putJson('/api/first-start/steps/start', ['choice' => 'restore'])->assertOk()->assertJsonPath('answer.choice', 'restore');
        $this->assertEmpty($this->firstRun()['kind_at'] ?? null);
        $this->putJson('/api/first-start/steps/start', ['choice' => 'elsewhere'])->assertStatus(422);
    }

    public function test_ready_names_the_missing_part_and_finishes_nothing(): void
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        $this->actingAs($owner)->putJson('/api/first-start/steps/ready', [])->assertOk()
            ->assertJsonPath('answer.setup', 'missing')->assertJsonPath('answer.missing', 'kind');
        $this->assertNull($this->settings()->setup_completed_at);
    }

    public function test_accounts_lists_the_guided_setups_with_a_way_back(): void
    {
        $this->getJson('/api/first-start/steps/accounts')->assertOk()->assertJsonPath('signed_in', false);

        $owner = $this->person('owner@example.test', true);
        $data = $this->actingAs($owner)->getJson('/api/first-start/steps/accounts')->assertOk()->assertJsonPath('signed_in', true)->json();
        $this->assertNotEmpty($data['services']);
        foreach ($data['services'] as $s) {
            $this->assertMatchesRegularExpression('#^/connections/services/[a-z0-9_]+/setup\?from=first-start$#', $s['href']);
            $this->assertFalse($s['connected']);
        }
        $this->assertSame('/assistant-keys?from=first-start', $data['model_keys']);
        $this->assertSame('/connections/payments?from=first-start', $data['payments']);
        $this->putJson('/api/first-start/steps/accounts', ['opened' => 'model_keys'])->assertOk()->assertJsonPath('answer.opened', 'model_keys');
    }

    public function test_the_organization_shapes_map_to_real_structures_and_bad_input_is_refused(): void
    {
        foreach (OrgStartStep::SHAPES as [$type, $structure]) {
            $this->assertContains($structure, \App\Models\Organization::STRUCTURES);
            $this->assertContains($type, [\App\Models\Organization::TYPE_BUSINESS, \App\Models\Organization::TYPE_NONPROFIT]);
        }
        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->putJson('/api/first-start/steps/orgstart', ['name' => 'X', 'shape' => 'empire'])->assertStatus(422);
        $this->actingAs($owner)->putJson('/api/first-start/steps/orgstart', ['shape' => 'coop'])->assertStatus(422);
    }

    public function test_the_community_part_switches_for_the_owner_only(): void
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        app(NodeKits::class)->set('community', true, (string) $owner->id);

        $this->actingAs($owner)->getJson('/api/first-start/steps/community')->assertOk()
            ->assertJsonPath('community_on', true)->assertJsonPath('may_switch', true)->assertJsonPath('places', []);
        $this->actingAs($owner)->putJson('/api/first-start/steps/community', ['community_on' => false])->assertOk()->assertJsonPath('answer.community_on', false);
        app(NodeKits::class)->forget();
        $this->assertFalse(app(NodeKits::class)->on('community'));

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/api/first-start/steps/community', ['community_on' => true])->assertForbidden();
    }

    public function test_the_end_opens_the_space_that_fits_the_answers(): void
    {
        $this->assertSame('/workspace', FirstStart::homeFor(['uses' => ['uses' => ['household']]]), 'no space pages on this box: the present home');

        Route::get('/spaces/household', fn () => 'home')->name('spaces.household');
        Route::get('/spaces/organizations', fn () => 'orgs')->name('spaces.organizations');
        Route::getRoutes()->refreshNameLookups();
        $this->assertSame('/spaces/household', FirstStart::homeFor(['uses' => ['uses' => ['assistant', 'household', 'org']]]));
        $this->assertSame('/spaces/organizations', FirstStart::homeFor(['uses' => ['uses' => ['business']]]));
        $this->assertSame('/workspace', FirstStart::homeFor(['uses' => ['uses' => ['assistant']]]));
    }
}
