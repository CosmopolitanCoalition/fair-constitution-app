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
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * Lane S5 - the first start as one flow: the start point, the owner made in the middle of the box
 * run going on with the box list, "Your box is ready" ending the setup, the accounts, people,
 * organization and community steps, and the home opened at the end.
 * Lane GF7 - the same walk on the guided-flow engine (/api/flows/first-start, rows of flow_runs).
 * Runs on the sqlite fixture connection, with the tables of the lanes it joins.
 */
class FirstStartFlowTest extends TestCase
{
    use OnTheFlowEngine;

    protected function setUp(): void
    {
        parent::setUp();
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
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->fsDropTables();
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
        $this->fsAnswer('start', ['choice' => 'new'])->assertOk()->assertJsonPath('answers.start.choice', 'new');
        $this->assertNotEmpty($this->firstRun()['kind_at'] ?? null);
        $this->assertSame('personal', $this->settings()->setup_mode);
        $this->fsAt('who')->assertOk();

        // The Who screen makes the owner (OwnerAccount) and signs them in.
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk();
        $owner = User::query()->firstOrFail();
        $this->actingAs($owner);

        // The owner goes on with the box list and keeps the box answers.
        // Lane GF7: it is the same run. The box holds none now; the position went over with it.
        $this->assertNull($this->fsRun('box'));
        $this->assertNotNull($this->fsRun('person:'.$owner->id));
        $this->fsState()->assertOk()->assertJsonPath('variant', 'box')->assertJsonPath('signed_in', true)->assertJsonPath('at', 'who')
            ->assertJsonPath('answers.start.choice', 'new');

        $this->fsData('ready')->assertOk()->assertJsonPath('missing', null);
        $this->fsAnswer('ready', [])->assertOk()->assertJsonPath('answers.ready.setup', 'done');
        $this->assertNotNull($this->settings()->setup_completed_at, 'ready ends the setup through FirstRun::finish');
        $this->fsAnswer('ready', [])->assertOk()->assertJsonPath('answers.ready.setup', 'done'); // safe twice

        $this->fsFinish()->assertOk()->assertJsonPath('next', '/workspace');
        $this->assertNotNull($this->fsRun('person:'.$owner->id)->finished_at, 'the run the box started ends with it');
        $this->assertSame(1, DB::table('flow_runs')->count());
        // Run again from Settings: the owner follows the owner list.
        $this->withoutVite();
        $this->get('/first-start?again=1')->assertOk();
        $this->fsState()->assertJsonPath('variant', 'owner')->assertJsonPath('finished', false)->assertJsonPath('at', 'welcome');
    }

    public function test_restore_changes_no_kind_and_an_unknown_start_is_refused(): void
    {
        $this->fsAnswer('start', ['choice' => 'restore'])->assertOk()->assertJsonPath('answers.start.choice', 'restore');
        $this->assertEmpty($this->firstRun()['kind_at'] ?? null);
        $this->fsAnswer('start', ['choice' => 'elsewhere'])->assertStatus(422);
    }

    public function test_ready_names_the_missing_part_and_finishes_nothing(): void
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        $this->fsBoxListRunOf((string) $owner->id); // "Your box is ready" is a step of the box list
        $this->actingAs($owner)->fsAnswer('ready', [])->assertOk()
            ->assertJsonPath('answers.ready.setup', 'missing')->assertJsonPath('answers.ready.missing', 'kind');
        $this->assertNull($this->settings()->setup_completed_at);
    }

    public function test_accounts_lists_the_guided_setups_with_a_way_back(): void
    {
        $this->fsData('accounts')->assertOk()->assertJsonPath('signed_in', false);

        $owner = $this->person('owner@example.test', true);
        $data = $this->actingAs($owner)->fsData('accounts')->assertOk()->assertJsonPath('signed_in', true)->json();
        // Work row W-1108: the step offers every connection of the one list, in groups, each with its guide and the way back.
        $items = array_merge([], ...array_column($data['list']['groups'], 'items'));
        $mine = array_column(array_filter(\App\Services\Integrations\ConnectionList::all(), fn ($c) => in_array('user', $c['owners'], true)), 'id');
        $this->assertEqualsCanonicalizing($mine, array_column($items, 'id'));
        foreach ($items as $s) {
            $this->assertMatchesRegularExpression('#^/connections/(services/[a-z0-9_]+/setup|setup/mail_[a-z]+|payments/[a-z]+/setup)\?from=first-start$#', $s['href']);
            $this->assertSame('open', $s['state']);
        }
        $this->assertSame('/connections/offer?from=first-start', $data['offer']);
        $this->assertSame('/assistant-keys?from=first-start', $data['model_keys']);
        $this->assertSame('/connections/payments?from=first-start', $data['payments']);
        $this->fsAnswer('accounts', ['opened' => 'model_keys'])->assertOk()->assertJsonPath('answers.accounts.opened', 'model_keys');
    }

    public function test_the_organization_shapes_map_to_real_structures_and_bad_input_is_refused(): void
    {
        foreach (OrgStartStep::SHAPES as [$type, $structure]) {
            $this->assertContains($structure, \App\Models\Organization::STRUCTURES);
            $this->assertContains($type, [\App\Models\Organization::TYPE_BUSINESS, \App\Models\Organization::TYPE_NONPROFIT]);
        }
        $owner = $this->person('owner@example.test', true);
        // The step shows when "What you want" asked for it.
        $this->actingAs($owner)->fsAnswer('orgstart', ['name' => 'X', 'shape' => 'coop'])->assertStatus(409);
        $this->actingAs($owner)->fsAnswer('uses', ['uses' => ['business'], 'steps' => ['organization']])->assertOk();
        $this->actingAs($owner)->fsAnswer('orgstart', ['name' => 'X', 'shape' => 'empire'])->assertStatus(422);
        $this->actingAs($owner)->fsAnswer('orgstart', ['shape' => 'coop'])->assertStatus(422);
    }

    public function test_the_community_part_switches_for_the_owner_only(): void
    {
        $owner = $this->person('owner@example.test', true);
        DB::table('instance_settings')->update(['first_run_owner_id' => $owner->id]);
        app(NodeKits::class)->set('community', true, (string) $owner->id);

        $this->actingAs($owner)->fsAnswer('uses', ['uses' => ['community'], 'steps' => ['community']])->assertOk();
        $this->actingAs($owner)->fsData('community')->assertOk()
            ->assertJsonPath('community_on', true)->assertJsonPath('may_switch', true)->assertJsonPath('places', []);
        $this->actingAs($owner)->fsAnswer('community', ['community_on' => false])->assertOk()->assertJsonPath('answers.community.community_on', false);
        app(NodeKits::class)->forget();
        $this->assertFalse(app(NodeKits::class)->on('community'));

        $ann = $this->person('ann@example.test');
        // Another person: the step is not on their list, and its class refuses them too.
        $this->actingAs($ann)->fsAnswer('community', ['community_on' => true])->assertStatus(409);
        DB::table('flow_runs')->where('holder', 'person:'.$ann->id)->update(['variant' => 'box',
            'answers' => json_encode(['uses' => ['uses' => ['community'], 'steps' => ['community']]])]);
        $this->actingAs($ann)->fsAnswer('community', ['community_on' => true])->assertForbidden();
        app(NodeKits::class)->forget();
        $this->assertFalse(app(NodeKits::class)->on('community'));
    }

    public function test_the_end_opens_the_space_that_fits_the_answers(): void
    {
        // The space homes of the frame (Frame\SpacesController); the personal space is the present home.
        $this->assertTrue(Route::has('spaces.household'));
        $this->assertSame('/spaces/household', FirstStart::homeFor(['uses' => ['uses' => ['assistant', 'household', 'org']]]));
        $this->assertSame('/spaces/organizations', FirstStart::homeFor(['uses' => ['uses' => ['business']]]));
        $this->assertSame('/spaces/community', FirstStart::homeFor(['uses' => ['uses' => ['trade']]]));
        $this->assertSame('/workspace', FirstStart::homeFor(['uses' => ['uses' => ['assistant']]]));
        $this->assertSame('/workspace', FirstStart::homeFor([]));
    }
}
