<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\NodeKits;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0533 - the kit switches on the node page take real effect.
 * A kit that is off has no menu paths and refuses its pages with a plain "switched off" page.
 * Switching it on restores both. Only the node operator switches a kit.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class NodeKitSwitchTest extends TestCase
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
        // The one settings row of the node, with only the columns the node profile reads and writes.
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes the settings row. A null list means the node has no saved profile. */
    private function profile(?array $hosted, bool $setupDone = true, array $scopes = []): void
    {
        DB::table('instance_settings')->delete();
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(),
            'instance_name' => 'Test node',
            'hosted_node_types' => $hosted === null ? null : json_encode($hosted),
            'node_scopes' => json_encode((object) $scopes),
            'setup_completed_at' => $setupDone ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function hosted(): array
    {
        return json_decode((string) DB::table('instance_settings')->value('hosted_node_types'), true);
    }

    public function test_a_node_with_no_saved_profile_refuses_nothing(): void
    {
        $this->profile(null);
        $kits = app(NodeKits::class);

        $this->assertTrue($kits->on('household'));
        $this->assertTrue($kits->on('community'));
        $this->assertSame([], $kits->shared()['off_paths']);
        $this->actingAs($this->person('dana@example.test'))->get('/household')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Household'));
    }

    public function test_a_kit_that_is_off_hides_its_menu_paths_and_refuses_its_pages(): void
    {
        $this->profile(['individual', 'household', 'organization', 'community']);
        $operator = $this->person('op@example.test', true);

        $this->actingAs($operator)->get('/household')->assertOk();
        $before = DB::table('households')->count();
        $this->postJson('/node/kits', ['kit' => 'household', 'on' => false])->assertOk()
            ->assertJsonPath('kits.0.id', 'individual')->assertJsonPath('kits.0.on', true)
            ->assertJsonPath('kits.1.id', 'household')->assertJsonPath('kits.1.on', false)
            ->assertJsonPath('kits.2.on', true)->assertJsonPath('kits.3.on', true)
            ->assertJsonPath('node_kits.off_paths', ['/household']);
        $this->assertSame(['individual', 'organization', 'community'], $this->hosted());

        // The menu receives the paths to hide.
        $shared = app(NodeKits::class)->shared();
        $this->assertSame(['individual', 'organization', 'community'], $shared['on']);
        $this->assertSame(['/household'], $shared['off_paths']);

        // A page visit gets the plain "switched off" page. A data call gets a JSON answer.
        $this->get('/household')->assertStatus(403)
            ->assertInertia(fn (Assert $p) => $p->component('Node/KitOff')->where('kit', 'household'));
        $this->getJson('/household/list')->assertStatus(403)->assertJsonPath('kit', 'household');
        $this->postJson('/household', ['name' => 'Second home'])->assertStatus(403);
        $this->assertSame($before, DB::table('households')->count());

        // The node page shows the new state. Pages of other kits still open.
        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Home')
            ->where('kits.1.id', 'household')->where('kits.1.on', false)->where('kits.0.locked', true)->where('can_switch', true));
        $this->get('/node/data')->assertOk();
    }

    public function test_switching_a_kit_on_restores_its_pages_and_its_menu_paths(): void
    {
        $this->profile(['individual', 'organization'], true, ['organization' => ['scope' => 'Clubs in town']]);
        $operator = $this->person('op@example.test', true);

        $this->actingAs($operator)->get('/household')->assertStatus(403);
        $this->postJson('/node/kits', ['kit' => 'household', 'on' => true])->assertOk()->assertJsonPath('kits.1.on', true);

        $this->assertSame(['individual', 'household', 'organization'], $this->hosted());
        $this->assertNotContains('/household', app(NodeKits::class)->shared()['off_paths']);
        $this->get('/household')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Household'));
        $this->getJson('/household/list')->assertOk();
        // The scope text the operator wrote for another kit is kept.
        $scopes = json_decode((string) DB::table('instance_settings')->value('node_scopes'), true);
        $this->assertSame('Clubs in town', $scopes['organization']['scope']);
    }

    public function test_only_the_node_operator_switches_a_kit(): void
    {
        $this->profile(['individual', 'household', 'organization']);

        $this->postJson('/node/kits', ['kit' => 'household', 'on' => false])->assertUnauthorized();
        $this->actingAs($this->person('dana@example.test'))->postJson('/node/kits', ['kit' => 'household', 'on' => false])->assertForbidden();
        $this->assertSame(['individual', 'household', 'organization'], $this->hosted());
        // The person still reads the state, and the page says the person cannot switch.
        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->where('kits.1.on', true)->where('can_switch', false));
        $this->get('/household')->assertOk();
    }

    public function test_the_individual_kit_stays_on_and_an_unknown_kit_is_refused(): void
    {
        $this->profile(['individual', 'household']);
        $this->actingAs($this->person('op@example.test', true));

        $this->postJson('/node/kits', ['kit' => 'individual', 'on' => false])->assertStatus(422);
        $this->postJson('/node/kits', ['kit' => 'empire', 'on' => true])->assertStatus(422);
        $this->postJson('/node/kits', ['kit' => 'household'])->assertStatus(422)->assertJsonValidationErrors(['on']);
        $this->assertSame(['individual', 'household'], $this->hosted());
        $this->assertTrue(app(NodeKits::class)->on('individual'));
    }

    public function test_a_public_page_of_a_kit_that_is_off_is_refused_for_a_guest_too(): void
    {
        $this->profile(['individual', 'household']);

        $this->get('/organizations')->assertStatus(403)
            ->assertInertia(fn (Assert $p) => $p->component('Node/KitOff')->where('kit', 'organization'));
        // A page that needs a sign-in sends a guest to sign in first, then refuses the person.
        $this->get('/organizations/co-determination')->assertRedirect('/login');
        $this->actingAs($this->person('dana@example.test'))->get('/organizations/co-determination')->assertStatus(403)
            ->assertInertia(fn (Assert $p) => $p->component('Node/KitOff'));
    }

    public function test_a_path_belongs_to_the_right_kit_and_the_setup_pages_stay_open_until_setup_is_done(): void
    {
        $this->assertSame('household', NodeKits::kitForPath('/household/abc/files'));
        $this->assertSame('organization', NodeKits::kitForPath('organizations'));
        // The Community kit is about hosting. The community pages are open on every node.
        $this->assertNull(NodeKits::kitForPath('/legislature/bills'));
        $this->assertNull(NodeKits::kitForPath('/legislatures'));
        $this->assertNull(NodeKits::kitForPath('/civic/square'));
        $this->assertNull(NodeKits::kitForPath('/workspace/calendar'));
        $this->assertNull(NodeKits::kitForPath('/civic/record'));
        $this->assertNull(NodeKits::kitForPath('/node'));

        // The setup wizard draws districts before setup is complete.
        $this->profile(['individual', 'organization'], false);
        $kits = app(NodeKits::class);
        $this->assertNull($kits->blocks('/legislatures/abc'));
        $this->assertNull($kits->blocks('/elections'));

        $this->profile(['individual', 'organization'], true);
        $this->assertNull(app(NodeKits::class)->blocks('/legislatures/abc'));
        $this->assertSame('household', app(NodeKits::class)->blocks('/household'));
    }

    public function test_the_stores_and_tools_of_a_kit_follow_the_kit(): void
    {
        $this->assertSame('household', NodeKits::kitForStore('household_calendar'));
        $this->assertSame('individual', NodeKits::kitForStore('calendar'));
        $this->assertSame('individual', NodeKits::kitForTool('agenda'));

        $this->profile(['individual', 'organization']);
        $kits = app(NodeKits::class);
        $this->assertFalse($kits->storeOn('household_calendar'));
        $this->assertTrue($kits->storeOn('organization_records'));
        $this->assertTrue($kits->toolOn('agenda'));

        // The datastore page leaves out the stores of the kit that is off.
        $this->actingAs($this->person('dana@example.test'))->get('/node/data')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Node/Data')
                ->where('stores', fn ($stores) => collect($stores)->pluck('id')->contains('calendar')
                    && ! collect($stores)->pluck('id')->contains('household_calendar')
                    && ! collect($stores)->pluck('id')->contains('community_record')));
    }

    public function test_a_kit_with_a_container_reports_its_keys_and_names_the_step(): void
    {
        config(['matrix.appservice.as_token' => null, 'matrix.appservice.hs_token' => null, 'matrix.livekit.api_key' => 'k', 'matrix.livekit.api_secret' => 's']);
        $services = collect(app(NodeKits::class)->services('community'))->keyBy('id');

        $this->assertFalse($services['matrix']['ready']);
        $this->assertStringContainsString('matrix:setup', $services['matrix']['step']);
        $this->assertTrue($services['livekit']['ready']);
        $this->assertStringContainsString('docker compose', $services['livekit']['step']);
        $this->assertSame([], app(NodeKits::class)->services('household'));
    }

    public function test_the_update_turns_the_household_kit_on_once_in_a_saved_profile(): void
    {
        $this->profile(['individual', 'organization', 'community']);
        (require base_path('database/migrations/2026_12_15_120000_household_kit_on_for_existing_boxes.php'))->up();
        $this->assertSame(['individual', 'household', 'organization', 'community'], $this->hosted());

        // A node with no saved profile is left alone.
        $this->profile(null);
        (require base_path('database/migrations/2026_12_15_120000_household_kit_on_for_existing_boxes.php'))->up();
        $this->assertNull(DB::table('instance_settings')->value('hosted_node_types'));
    }

    public function test_the_update_turns_community_on_unless_an_operator_saved_the_profile(): void
    {
        $file = base_path('database/migrations/2026_12_15_120000_household_kit_on_for_existing_boxes.php');

        // The list the earlier fill wrote on a box that had not finished setup. No operator save is on record.
        $this->profile(['individual', 'organization'], false);
        (require $file)->up();
        $this->assertSame(['individual', 'household', 'organization', 'community'], $this->hosted());

        // An operator saved the profile without Community. That choice is kept.
        Schema::dropIfExists('audit_log');
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->string('module');
            $t->string('event');
        });
        DB::table('audit_log')->insert(['module' => 'operator', 'event' => 'node_profile.changed']);
        $this->profile(['individual', 'organization']);
        (require $file)->up();
        $this->assertSame(['individual', 'household', 'organization'], $this->hosted());
        Schema::dropIfExists('audit_log');
    }

    public function test_the_first_switch_on_a_node_with_no_saved_profile_changes_only_that_kit(): void
    {
        $this->profile(null);
        $this->actingAs($this->person('op@example.test', true));

        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->where('kits.1.on', true)->where('kits.3.on', true));
        $this->postJson('/node/kits', ['kit' => 'community', 'on' => false])->assertOk()
            ->assertJsonPath('kits.1.on', true)->assertJsonPath('kits.2.on', true)->assertJsonPath('kits.3.on', false);
        $this->assertSame(['individual', 'household', 'organization'], $this->hosted());
        $this->get('/household')->assertOk();
    }
}
