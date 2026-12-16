<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Setup\SetupFlow;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0611 - setup as one flow: review the geography, lock it, generate the district maps, see the maps.
 * The lock is recorded with who and when. After the lock the flow offers no geography control.
 * An operator lifts the lock with a recorded act. A non-operator reads the page and does not act.
 * Runs on the sqlite fixture connection with minimal hand-made tables. No geodata or districting
 * run starts here.
 */
class SetupFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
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
        // The one settings row of the node, with only the columns this flow reads.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->timestampTz('map_accepted_at')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        // The places table, with only the columns the root read and the level counts touch.
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug');
            $t->unsignedSmallInteger('adm_level');
            $t->bigInteger('population')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('autoscale_runs');
        (require base_path('database/migrations/2026_12_25_130000_create_geography_lock_events.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function seedPlaces(): void
    {
        $root = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            ['id' => $root, 'name' => 'Earth', 'slug' => 'earth', 'adm_level' => 0, 'population' => 100, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'name' => 'Land A', 'slug' => 'land-a', 'adm_level' => 1, 'population' => 60, 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'name' => 'Land B', 'slug' => 'land-b', 'adm_level' => 1, 'population' => 40, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /** A minimal run table with one run in the given state. */
    private function seedRun(string $status): void
    {
        if (! Schema::hasTable('autoscale_runs')) {
            Schema::create('autoscale_runs', function ($t) {
                $t->uuid('id')->primary();
                $t->string('status', 16);
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }
        DB::table('autoscale_runs')->delete();
        DB::table('autoscale_runs')->insert(['id' => (string) Str::uuid(), 'status' => $status, 'finished_at' => $status === 'done' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string,string> step id => status */
    private static function steps(array $flow): array
    {
        return array_column($flow['steps'], 'status', 'id');
    }

    /** @return list<string> */
    private static function controls(array $flow): array
    {
        return array_column($flow['controls'], 'id');
    }

    public function test_the_flow_runs_in_order_and_the_lock_is_recorded_with_who_and_when(): void
    {
        $this->seedPlaces();
        $op = $this->user('op@example.test', true);

        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame(['review' => 'current', 'lock' => 'current', 'generate' => 'waiting', 'maps' => 'waiting'], self::steps($flow));
        $this->assertSame('Earth', $flow['geography']['root']['name']);
        $this->assertSame(['edit_map_data', 'repair_places', 'lock'], self::controls($flow));
        $this->assertFalse($flow['lock']['locked']);

        // Generation waits for the lock.
        $this->actingAs($op)->postJson('/api/setup/flow/generate', [])->assertStatus(409);

        $this->actingAs($op)->postJson('/api/setup/flow/lock', ['note' => 'Places checked'])->assertOk()->assertJsonPath('already_locked', false);
        $row = DB::table('geography_lock_events')->first();
        $this->assertSame('lock', $row->action);
        $this->assertSame((string) $op->id, (string) $row->actor_user_id);
        $this->assertSame('Op', $row->actor_name);
        $this->assertSame('Places checked', $row->note);
        $this->assertNotNull($row->created_at);
        $this->assertSame('Earth', json_decode($row->snapshot, true)['root']);

        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame(['review' => 'done', 'lock' => 'done', 'generate' => 'current', 'maps' => 'waiting'], self::steps($flow));
        $this->assertTrue($flow['lock']['locked']);
        $this->assertSame('Op', $flow['lock']['locked_by']);
        $this->assertNotNull($flow['lock']['locked_at']);

        // A second lock records nothing new.
        $this->actingAs($op)->postJson('/api/setup/flow/lock', [])->assertOk()->assertJsonPath('already_locked', true);
        $this->assertSame(1, DB::table('geography_lock_events')->count());
    }

    public function test_after_the_lock_the_flow_offers_no_control_that_changes_the_geography(): void
    {
        $this->seedPlaces();
        $op = $this->user('op@example.test', true);
        $this->actingAs($op)->postJson('/api/setup/flow/lock', [])->assertOk();

        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame(['generate', 'lift'], self::controls($flow));
        $this->assertSame([], array_values(array_intersect(self::controls($flow), SetupFlow::GEOGRAPHY_CONTROLS)));
        $json = json_encode($flow, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('/setup/step/2', $json, 'No link to the map data step while locked.');
        $this->assertStringNotContainsString('/jurisdictions/earth', $json, 'No link to the place repair page while locked.');

        // A live run: the start is not offered again; the lift stays.
        $this->seedRun('mapping');
        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame(['lift'], self::controls($flow));
        $this->assertSame('current', self::steps($flow)['generate']);

        // Generation ends: the flow links to the maps.
        $this->seedRun('done');
        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame(['review' => 'done', 'lock' => 'done', 'generate' => 'done', 'maps' => 'done'], self::steps($flow));
        $this->assertSame(['lift'], self::controls($flow));
        $hrefs = array_column($flow['maps'], 'href');
        $this->assertContains('/legislatures/earth', $hrefs);
        $this->assertContains('/setup/step/3', $hrefs);
    }

    public function test_an_operator_lifts_the_lock_with_a_recorded_act_even_while_generation_runs(): void
    {
        $this->seedPlaces();
        $op = $this->user('op@example.test', true);
        $other = $this->user('second@example.test', true);
        $this->actingAs($op)->postJson('/api/setup/flow/lock', [])->assertOk();
        $this->seedRun('mapping');

        $this->actingAs($other)->postJson('/api/setup/flow/lift', ['note' => 'One border is wrong'])->assertOk()->assertJsonPath('already_open', false);
        $rows = DB::table('geography_lock_events')->orderBy('seq')->get();
        $this->assertSame(['lock', 'lift'], $rows->pluck('action')->all());
        $this->assertSame((string) $other->id, (string) $rows[1]->actor_user_id);
        $this->assertSame('One border is wrong', $rows[1]->note);
        $this->assertNotNull($rows[1]->created_at);

        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertFalse($flow['lock']['locked']);
        $this->assertSame(['edit_map_data', 'repair_places', 'lock'], self::controls($flow));
        $this->assertSame(['lift', 'lock'], array_column($flow['lock']['history'], 'action'));

        // A lift while open records nothing new. A new lock after the lift is recorded.
        $this->actingAs($op)->postJson('/api/setup/flow/lift', [])->assertOk()->assertJsonPath('already_open', true);
        $this->assertSame(2, DB::table('geography_lock_events')->count());
        $this->actingAs($op)->postJson('/api/setup/flow/lock', [])->assertOk()->assertJsonPath('already_locked', false);
        $this->assertSame([1, 2, 3], DB::table('geography_lock_events')->orderBy('seq')->pluck('seq')->map(fn ($s) => (int) $s)->all());
    }

    public function test_a_non_operator_reads_the_page_and_does_not_act(): void
    {
        $this->seedPlaces();
        $citizen = $this->user('resident@example.test');

        $this->actingAs($citizen)->get('/setup/flow')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/SetupFlow')
            ->where('flow.can_act', false)
            ->where('flow.controls', [])
            ->where('flow.geography.root.name', 'Earth'));
        foreach (['lock', 'lift', 'generate'] as $act) {
            $this->actingAs($citizen)->postJson("/api/setup/flow/$act", [])->assertForbidden();
        }
        $this->assertSame(0, DB::table('geography_lock_events')->count());

        // A guest reads the state too, and is sent to sign in for an act.
        app('auth')->forgetGuards();
        $this->getJson('/api/setup/flow')->assertOk()->assertJsonPath('can_act', false);
        $this->postJson('/api/setup/flow/lock', [])->assertUnauthorized();
    }

    public function test_the_lock_is_refused_when_there_is_no_geography(): void
    {
        $op = $this->user('op@example.test', true);
        $flow = $this->actingAs($op)->getJson('/api/setup/flow')->assertOk()->json();
        $this->assertSame('waiting', self::steps($flow)['lock']);
        $this->assertNotContains('lock', self::controls($flow));
        $this->actingAs($op)->postJson('/api/setup/flow/lock', [])->assertStatus(409);
        $this->assertSame(0, DB::table('geography_lock_events')->count());
    }

    /**
     * Lane people (W-0778): the step reducer reads a partial context the same way as the JS twin
     * (tests/js/setupFlow.test.mjs). A missing box_kind is a full box; a missing shown list is none.
     */
    public function test_the_step_reducer_reads_a_partial_context_with_the_defaults(): void
    {
        $partial = ['role' => 'head'];
        $this->assertSame(\App\Support\SetupSteps::visible(\App\Support\SetupContext::forVariant('invited')), \App\Support\SetupSteps::visible($partial));
        $this->assertNull(\App\Support\SetupSteps::hiddenReason('S1.1', $partial));
        $this->assertSame('box_kind', \App\Support\SetupSteps::hiddenReason('S2.5', ['role' => 'owner']));
        $this->assertSame('role', \App\Support\SetupSteps::hiddenReason('S2.7', ['role' => 'child']));
        $this->assertNull(\App\Support\SetupSteps::hiddenReason('S2.7', ['role' => 'child', 'shown' => ['S2.7']]));
        $this->assertSame('S1.3', \App\Support\SetupSteps::next('S1.1', $partial));
    }
}
