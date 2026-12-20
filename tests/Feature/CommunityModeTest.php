<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\CivicPopulation;
use App\Support\CommunityMode;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0494 - the Community kit runs as the simulation or as a real community.
 * In real mode a simulated person is absent from the converted lists and counts. In simulation
 * mode civic pages get the banner flag. Switching back restores the view and deletes nothing.
 * Only the node operator switches the mode.
 * Runs on the sqlite fixture connection with minimal hand-made tables.
 */
class CommunityModeTest extends TestCase
{
    private string $place;

    protected function tearDown(): void
    {
        \App\Support\InstanceClass::flush();
        \App\Support\GameMode::flush();
        \App\Support\CommunityMode::flush();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Work row W-1023: the simulation and the display demo run on a demo class box only.
        \App\Support\InstanceClass::override(\App\Support\InstanceClass::SCALE_DEMO);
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
        // The three civic tables the converted reads use, with only the columns those reads touch.
        Schema::dropIfExists('residency_confirmations');
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
        });
        Schema::dropIfExists('legislature_members');
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('candidacies');
        Schema::create('candidacies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id');
            $t->uuid('user_id');
            $t->string('status')->default('finalist');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->place = (string) Str::uuid();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes the settings row. A null list means the node has no saved profile. */
    private function profile(?array $hosted, array $scopes = []): void
    {
        DB::table('instance_settings')->delete();
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(),
            'instance_name' => 'Test node',
            'hosted_node_types' => $hosted === null ? null : json_encode($hosted),
            'node_scopes' => json_encode((object) $scopes),
            'setup_completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        CommunityMode::flush();
    }

    /** Makes a person a resident, a seated member and a finalist, so every converted read has a row for them. */
    private function enrol(User $person, string $legislature, string $race): void
    {
        $stamp = ['created_at' => now(), 'updated_at' => now()];
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $person->id, 'jurisdiction_id' => $this->place, 'is_active' => true] + $stamp);
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $person->id, 'status' => 'seated'] + $stamp);
        DB::table('candidacies')->insert(['id' => (string) Str::uuid(), 'race_id' => $race, 'user_id' => $person->id, 'status' => 'finalist'] + $stamp);
    }

    /** The names on the ballot, read the way the ballot page reads them: candidacies joined to users. */
    private function ballotNames(string $race): array
    {
        return CommunityMode::joinedUsers(DB::table('candidacies as c')->join('users as u', 'u.id', '=', 'c.user_id'), 'u')
            ->where('c.race_id', $race)->orderBy('u.name')->pluck('u.name')->all();
    }

    private function seatedCount(string $legislature): int
    {
        return CommunityMode::people(DB::table('legislature_members'))->where('legislature_id', $legislature)->count();
    }

    /** Work row W-1023 (the demo data boundary): a live box shows no simulation, whatever was saved. */
    public function test_a_live_box_shows_no_simulated_person_and_refuses_the_simulation(): void
    {
        \App\Support\InstanceClass::override(\App\Support\InstanceClass::PRODUCTION);
        \App\Support\GameMode::override(\App\Support\GameMode::PRODUCTION);
        $this->assertFalse(\App\Support\DemoBox::is());
        // The saved choice says simulation, and simulated people exist in the tables.
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Our town', 'mode' => 'simulation']]);
        $operator = $this->person('op@example.test', true);
        $real = $this->person('rosa@example.test');
        $sim = $this->person('sim-a@sim.invalid');
        $legislature = (string) Str::uuid();
        $race = (string) Str::uuid();
        foreach ([$real, $sim] as $p) {
            $this->enrol($p, $legislature, $race);
        }

        $this->assertSame('real', CommunityMode::current());
        $this->assertSame('real', CommunityMode::defaultMode());
        $this->assertFalse(CommunityMode::simulated());
        $this->assertFalse(CommunityMode::shared('/elections/abc')['banner']);
        // The counts and the lists of a civic page hold real people only.
        $this->assertSame(1, CivicPopulation::of($this->place));
        $this->assertSame(1, CivicPopulation::forDisplay($this->place));
        $this->assertSame(1, $this->seatedCount($legislature));
        $this->assertSame(['Rosa'], $this->ballotNames($race));

        // The operator cannot switch a live box to the simulation. A real community stays a choice.
        $this->actingAs($operator)->postJson('/node/community-mode', ['mode' => 'simulation'])->assertStatus(422)
            ->assertJsonPath('message', 'This box is a live box. The simulation runs only on a demo box.');
        $this->postJson('/node/community-mode', ['mode' => 'real'])->assertOk()->assertJsonPath('community.mode', 'real');
        $this->assertSame(2, DB::table('legislature_members')->count(), 'no row was removed');

        // The same box as a declared playground shows the simulation again.
        \App\Support\GameMode::override(\App\Support\GameMode::SANDBOX);
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Our town', 'mode' => 'simulation']]);
        $this->assertSame('simulation', CommunityMode::current());
        $this->assertSame(2, $this->seatedCount($legislature));
    }

    public function test_real_mode_leaves_simulated_people_out_and_switching_back_restores_them(): void
    {
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Our town', 'mode' => 'simulation']]);
        $operator = $this->person('op@example.test', true);
        $real = $this->person('rosa@example.test');
        $simA = $this->person('sim-a@sim.invalid');
        $simB = $this->person('sim-b@sim.invalid');
        $legislature = (string) Str::uuid();
        $race = (string) Str::uuid();
        foreach ([$real, $simA, $simB] as $p) {
            $this->enrol($p, $legislature, $race);
        }

        // Simulation: everyone counts, and a civic page gets the banner flag.
        $this->assertSame('simulation', CommunityMode::current());
        $this->assertTrue(CommunityMode::shared('/elections/abc')['banner']);
        $this->assertTrue(CommunityMode::shared('legislatures')['banner']);
        $this->assertFalse(CommunityMode::shared('/node')['banner']);
        $this->assertSame(3, CivicPopulation::of($this->place));
        $this->assertSame(3, CivicPopulation::forArea([$this->place]));
        $this->assertSame(3, CivicPopulation::forDisplay($this->place));
        $this->assertSame(3, $this->seatedCount($legislature));
        $this->assertSame(['Rosa', 'Sim-a', 'Sim-b'], $this->ballotNames($race));

        // The operator switches to a real community.
        $this->actingAs($operator)->postJson('/node/community-mode', ['mode' => 'real'])->assertOk()
            ->assertJsonPath('community.mode', 'real')->assertJsonPath('community.simulated', false);
        $this->assertSame('real', CommunityMode::current());
        $this->assertTrue(CommunityMode::realOnly());
        $this->assertFalse(CommunityMode::shared('/elections/abc')['banner']);
        $this->assertSame(1, CivicPopulation::of($this->place));
        $this->assertSame(1, CivicPopulation::forArea([$this->place]));
        $this->assertSame(1, CivicPopulation::forDisplay($this->place));
        $this->assertSame(1, $this->seatedCount($legislature));
        $this->assertSame(['Rosa'], $this->ballotNames($race));

        // The node page shows the mode. The scope text of the kit is kept.
        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Home')
            ->where('community.on', true)->where('community.mode', 'real'));
        $scopes = json_decode((string) DB::table('instance_settings')->value('node_scopes'), true);
        $this->assertSame('Our town', $scopes['community']['scope']);
        $this->assertSame('real', $scopes['community']['mode']);

        // The switch deleted nothing.
        $this->assertSame(3, DB::table('residency_confirmations')->count());
        $this->assertSame(3, DB::table('legislature_members')->count());
        $this->assertSame(3, DB::table('candidacies')->count());
        $this->assertSame(4, DB::table('users')->count());

        // Switching back restores the simulated view.
        $this->postJson('/node/community-mode', ['mode' => 'simulation'])->assertOk()->assertJsonPath('community.simulated', true);
        $this->assertTrue(CommunityMode::shared('/elections/abc')['banner']);
        $this->assertSame(3, CivicPopulation::of($this->place));
        $this->assertSame(3, $this->seatedCount($legislature));
        $this->assertSame(['Rosa', 'Sim-a', 'Sim-b'], $this->ballotNames($race));
    }

    public function test_only_the_node_operator_switches_the_mode(): void
    {
        $this->profile(['individual', 'community'], ['community' => ['scope' => '', 'mode' => 'simulation']]);
        $dana = $this->person('dana@example.test');

        $this->postJson('/node/community-mode', ['mode' => 'real'])->assertUnauthorized();
        $this->actingAs($dana)->postJson('/node/community-mode', ['mode' => 'real'])->assertForbidden();
        CommunityMode::flush();
        $this->assertSame('simulation', CommunityMode::current());

        // Everyone reads the mode on the node page.
        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('community.mode', 'simulation')->where('can_switch', false));

        $this->actingAs($this->person('op@example.test', true))->postJson('/node/community-mode', ['mode' => 'other'])->assertStatus(422);
        $this->assertSame('simulation', CommunityMode::current());
    }

    public function test_the_mode_belongs_to_the_community_kit(): void
    {
        // Kit off: no mode, no banner, no filter, and the switch is refused.
        $this->profile(['individual', 'household']);
        $operator = $this->person('op@example.test', true);
        $this->assertNull(CommunityMode::current());
        $this->assertFalse(CommunityMode::realOnly());
        $this->assertFalse(CommunityMode::shared('/elections')['banner']);
        $this->actingAs($operator)->postJson('/node/community-mode', ['mode' => 'real'])->assertStatus(422);
        $this->assertSame(['individual', 'household'], json_decode((string) DB::table('instance_settings')->value('hosted_node_types'), true));

        // No saved profile: every kit is on. A fresh box holds no simulated people, so it is a real community.
        $this->profile(null);
        $this->assertSame('real', CommunityMode::current());
        $this->assertTrue(CommunityMode::realOnly());
        $this->postJson('/node/community-mode', ['mode' => 'simulation'])->assertOk();
        $this->assertSame('simulation', CommunityMode::current());
        $this->assertSame(['individual', 'household', 'organization', 'community'], json_decode((string) DB::table('instance_settings')->value('hosted_node_types'), true));
    }

    public function test_a_fresh_box_is_real_and_the_simulation_stays_a_choice(): void
    {
        // W-0779: a fresh box with only its owner runs a real community.
        $this->profile(null);
        $operator = $this->person('op@example.test', true);
        $this->assertSame('real', CommunityMode::defaultMode());
        $this->assertSame('real', CommunityMode::current());
        $this->assertFalse(CommunityMode::shared('/elections/abc')['banner']);

        // A saved choice of the simulation is kept.
        $this->actingAs($operator)->postJson('/node/community-mode', ['mode' => 'simulation'])->assertOk()
            ->assertJsonPath('community.simulated', true);
        CommunityMode::flush();
        $this->assertSame('simulation', CommunityMode::current());

        // A community with no saved mode that holds simulated people (the demo) runs the simulation.
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Demo']]);
        $this->person('sim-a@sim.invalid');
        CommunityMode::flush();
        $this->assertSame('simulation', CommunityMode::defaultMode());
        $this->assertSame('simulation', CommunityMode::current());

        // A saved choice of a real community is kept on that box too.
        $this->postJson('/node/community-mode', ['mode' => 'real'])->assertOk();
        CommunityMode::flush();
        $this->assertSame('real', CommunityMode::current());
    }

    public function test_a_removed_simulated_person_does_not_keep_the_simulation(): void
    {
        // Wave V7: a simulated person whose account was removed does not count.
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Town']]);
        $gone = $this->person('sim-gone@demo.invalid');
        $this->person('real@example.test');
        $this->assertSame('simulation', CommunityMode::defaultMode());
        DB::table('users')->where('id', $gone->id)->update(['deleted_at' => now()]);
        $this->assertSame('real', CommunityMode::defaultMode());
        CommunityMode::flush();
        $this->assertSame('real', CommunityMode::current());
    }

    public function test_the_kit_list_is_read_with_no_lookup_of_the_default_mode(): void
    {
        // Wave V7: the kit check runs on most requests. It reads the settings row and nothing of users.
        $this->profile(['individual', 'community'], ['community' => ['scope' => 'Town']]);
        $this->person('sim-a@demo.invalid');
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $kits = new \App\Services\Node\NodeKits(new \App\Services\Node\NodeProfileService);
        $this->assertTrue($kits->on('community'));
        $this->assertFalse($kits->on('household'));
        $this->assertSame(['individual', 'community'], (new \App\Services\Node\NodeProfileService)->hosted(['community', 'empire', 'community']));
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertStringNotContainsString('users', $sql, 'the kit check read the users table');
        }
    }
}
