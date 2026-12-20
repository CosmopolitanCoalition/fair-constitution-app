<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\DemoDisplayMode;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0828 - the switch of the display-only community demo.
 * Only the node operator turns it on or off. "On" is refused while a real government stands:
 * a seated member, a certified election or a seated election board member. The demo stops by
 * itself when a government appears later. A flip writes no audit row.
 * Runs on the sqlite fixture connection with minimal hand-made tables.
 */
class DemoDisplaySwitchTest extends TestCase
{
    protected function tearDown(): void
    {
        \App\Support\InstanceClass::flush();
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
        // The migration under test adds the switch column.
        (require base_path('database/migrations/2026_12_18_010000_community_demo_on.php'))->up();

        // The three tables of the government check, with only the columns the check reads.
        Schema::dropIfExists('legislature_members');
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id')->nullable();
            $t->string('status')->default('elected');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('elections');
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('scheduled');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('election_board_members');
        Schema::create('election_board_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_board_id');
            $t->uuid('user_id')->nullable();
            $t->string('status', 12)->default('nominated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The audit chain. A flip must leave it empty.
        Schema::dropIfExists('audit_log');
        Schema::create('audit_log', function ($t) {
            $t->uuid('id')->primary();
            $t->string('form_id')->nullable();
            $t->text('payload')->nullable();
            $t->timestampsTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Test node',
            'hosted_node_types' => json_encode(['individual', 'community']),
            'node_scopes' => json_encode(['community' => ['scope' => 'Town', 'mode' => 'real']]),
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        DemoDisplayMode::flush();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function stamp(): array
    {
        return ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()];
    }

    private function stored(): bool
    {
        return (bool) DB::table('instance_settings')->value('community_demo_on');
    }

    public function test_the_operator_turns_the_demo_on_and_off_when_no_government_stands(): void
    {
        $operator = $this->person('op@example.test', true);
        $this->assertFalse(DemoDisplayMode::on());
        $this->assertFalse(DemoDisplayMode::active());
        $this->assertFalse(DemoDisplayMode::standingGovernment());

        $this->actingAs($operator)->postJson('/node/community-demo', ['on' => true])->assertOk()
            ->assertJsonPath('demoDisplay.on', true)->assertJsonPath('demoDisplay.active', true);
        $this->assertTrue($this->stored());
        DemoDisplayMode::flush();
        $this->assertTrue(DemoDisplayMode::active());

        // The node page shows the state to the operator.
        $this->get('/node')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Node/Home')
            ->where('demo_display.on', true)->where('demo_display.active', true)->where('demo_display.government', false));

        $this->postJson('/node/community-demo', ['on' => false])->assertOk()->assertJsonPath('demoDisplay.on', false);
        $this->assertFalse($this->stored());
        DemoDisplayMode::flush();
        $this->assertFalse(DemoDisplayMode::active());

        $this->postJson('/node/community-demo', [])->assertStatus(422);
    }

    /** Work row W-1023 (the demo data boundary): a live box shows no made-up government. */
    public function test_a_live_box_refuses_the_display_demo_and_shows_none(): void
    {
        $operator = $this->person('op@example.test', true);
        // The switch was turned on while the box was a demo class box.
        $this->actingAs($operator)->postJson('/node/community-demo', ['on' => true])->assertOk()->assertJsonPath('demoDisplay.active', true);

        // The box is a live box now.
        \App\Support\InstanceClass::override(\App\Support\InstanceClass::PRODUCTION);
        DemoDisplayMode::flush();
        $this->assertTrue($this->stored(), 'the stored switch is as it was');
        $this->assertFalse(DemoDisplayMode::active(), 'a live box shows no made-up office or person');
        $this->assertFalse(DemoDisplayMode::shared('/elections/abc')['banner']);

        // Off is never refused. On is refused with a plain sentence.
        $this->postJson('/node/community-demo', ['on' => false])->assertOk()->assertJsonPath('demoDisplay.on', false);
        $this->postJson('/node/community-demo', ['on' => true])->assertStatus(422)
            ->assertJsonPath('message', 'This box is a live box. The display demo runs only on a demo box.');
        $this->assertFalse($this->stored());
    }

    public function test_only_the_operator_flips_the_switch(): void
    {
        $this->postJson('/node/community-demo', ['on' => true])->assertUnauthorized();
        $this->actingAs($this->person('dana@example.test'))->postJson('/node/community-demo', ['on' => true])->assertForbidden();
        $this->assertFalse($this->stored());
    }

    public function test_on_is_refused_with_a_seated_member(): void
    {
        DB::table('legislature_members')->insert(['legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'seated'] + $this->stamp());
        $this->assertRefused();
    }

    public function test_on_is_refused_with_an_elected_member(): void
    {
        DB::table('legislature_members')->insert(['legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'elected'] + $this->stamp());
        $this->assertRefused();
    }

    public function test_on_is_refused_with_a_certified_election(): void
    {
        DB::table('elections')->insert(['jurisdiction_id' => (string) Str::uuid(), 'status' => 'certified'] + $this->stamp());
        $this->assertRefused();
    }

    public function test_on_is_refused_with_a_seated_board_member(): void
    {
        DB::table('election_board_members')->insert(['election_board_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'seated'] + $this->stamp());
        $this->assertRefused();
    }

    public function test_rows_that_are_not_a_government_do_not_refuse(): void
    {
        $stamp = fn () => $this->stamp();
        DB::table('legislature_members')->insert(['legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'vacated'] + $stamp());
        DB::table('legislature_members')->insert(['legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'seated', 'deleted_at' => now()] + $stamp());
        DB::table('elections')->insert(['jurisdiction_id' => (string) Str::uuid(), 'status' => 'ranked_open'] + $stamp());
        // The system seat of a bootstrap board has no person.
        DB::table('election_board_members')->insert(['election_board_id' => (string) Str::uuid(), 'user_id' => null, 'status' => 'seated'] + $stamp());
        DB::table('election_board_members')->insert(['election_board_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'nominated'] + $stamp());

        $this->assertFalse(DemoDisplayMode::standingGovernment());
        $this->actingAs($this->person('op@example.test', true))->postJson('/node/community-demo', ['on' => true])->assertOk();
    }

    public function test_the_demo_stops_when_a_government_appears_later(): void
    {
        $this->actingAs($this->person('op@example.test', true))->postJson('/node/community-demo', ['on' => true])->assertOk();
        DemoDisplayMode::flush();
        $this->assertTrue(DemoDisplayMode::active());
        $this->assertTrue(DemoDisplayMode::shared('/jurisdictions/abc')['banner']);

        DB::table('elections')->insert(['jurisdiction_id' => (string) Str::uuid(), 'status' => 'final'] + $this->stamp());
        DemoDisplayMode::flush();
        $this->assertTrue(DemoDisplayMode::on());
        $this->assertFalse(DemoDisplayMode::active());
        $this->assertSame(['on' => true, 'active' => false, 'banner' => false], DemoDisplayMode::shared('/jurisdictions/abc'));

        // Off is never refused, even while a government stands.
        $this->postJson('/node/community-demo', ['on' => false])->assertOk()->assertJsonPath('demoDisplay.on', false);
        $this->assertFalse($this->stored());
    }

    public function test_the_shared_prop_shows_the_banner_on_community_pages_only(): void
    {
        $this->assertSame(['on' => false, 'active' => false, 'banner' => false], DemoDisplayMode::shared('/jurisdictions/abc'));
        DemoDisplayMode::set(true, null);
        $this->assertSame(['on' => true, 'active' => true, 'banner' => true], DemoDisplayMode::shared('/jurisdictions/abc'));
        $this->assertTrue(DemoDisplayMode::shared('civic')['banner']);
        $this->assertFalse(DemoDisplayMode::shared('/node')['banner']);
        $this->assertFalse(DemoDisplayMode::shared('/calendar')['banner']);
    }

    public function test_a_flip_writes_no_audit_row(): void
    {
        $operator = $this->person('op@example.test', true);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            $sql = strtolower($query->sql);
            if (preg_match('/^\s*(insert|update|delete)/', $sql) === 1) {
                $writes[] = $sql;
            }
        });

        $this->actingAs($operator)->postJson('/node/community-demo', ['on' => true])->assertOk();
        $this->postJson('/node/community-demo', ['on' => false])->assertOk();
        DB::table('legislature_members')->insert(['legislature_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'status' => 'seated'] + $this->stamp());
        $this->postJson('/node/community-demo', ['on' => true])->assertStatus(422);

        $this->assertSame(0, DB::table('audit_log')->count());
        foreach ($writes as $sql) {
            $this->assertStringNotContainsString('audit', $sql, 'a flip wrote to an audit table');
        }
    }

    private function assertRefused(): void
    {
        DemoDisplayMode::flush();
        $this->assertTrue(DemoDisplayMode::standingGovernment());
        $this->actingAs($this->person('op@example.test', true))->postJson('/node/community-demo', ['on' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This box has a real government. The display demo cannot be turned on.')
            ->assertJsonPath('demoDisplay.on', false);
        $this->assertFalse($this->stored());
        $this->assertSame(['ok' => false, 'on' => false, 'error' => 'This box has a real government. The display demo cannot be turned on.'], DemoDisplayMode::set(true, null));
    }
}
