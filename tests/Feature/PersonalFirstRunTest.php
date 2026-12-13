<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Node\FirstRun;
use App\Services\Node\FirstRunCheck;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0559 - the personal first run of a new node.
 * A new box asks what it is for. With no community hosted on it, setup ends after the owner
 * account and the name, and no map data is read or written. A box that finished setup is never
 * sent here. Once the owner exists, nobody else can take the box.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class PersonalFirstRunTest extends TestCase
{
    /** True when this test made the migrations table, so it removes it again. */
    private bool $madeMigrationsTable = false;

    protected function setUp(): void
    {
        parent::setUp();
        // No map table exists on this fixture. A step that read or wrote one would fail.
        Schema::dropIfExists('jurisdictions');
        // The second account plane of a full node is not part of this fixture.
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
        // The one settings row of the node, with the columns setup reads and writes.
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        (require base_path('database/migrations/2026_12_17_100000_instance_settings_first_run.php'))->up();

        // The setup entry page first asks whether every database update is applied. Record them all as applied.
        $repository = app('migrator')->getRepository();
        if (! $repository->repositoryExists()) {
            $repository->createRepository();
            $this->madeMigrationsTable = true;
        }
        DB::table('migrations')->delete();
        foreach (array_keys(app('migrator')->getMigrationFiles([database_path('migrations')])) as $name) {
            $repository->log($name, 1);
        }

        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        if ($this->madeMigrationsTable) {
            Schema::dropIfExists('migrations');
        }
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /**
     * Ends the sign-in the owner request made. The session store lives for the whole test, so
     * dropping the guard alone would leave the owner signed in on the next request.
     */
    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function settings(): object
    {
        return DB::table('instance_settings')->first();
    }

    private function hosted(): array
    {
        return json_decode((string) $this->settings()->hosted_node_types, true);
    }

    /** The owner form of the first run. */
    private function ownerForm(string $email = 'owner@example.test'): array
    {
        return ['name' => 'Olive Owner', 'email' => $email, 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase'];
    }

    public function test_a_fresh_box_with_no_settings_goes_to_the_personal_first_run(): void
    {
        $this->assertSame(0, DB::table('instance_settings')->count());

        $this->get('/setup')->assertRedirect('/setup/personal');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/purpose');
        $this->get('/setup/personal/purpose')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/PersonalFirstRun')
            ->where('step', 'purpose')
            ->where('choice.answered', false)
            ->where('has_owner', false));

        // A page ahead of the first question sends the visitor back to it.
        $this->get('/setup/personal/owner')->assertRedirect('/setup/personal/purpose');
        $this->get('/setup/personal/finish')->assertRedirect('/setup/personal/purpose');
        // The owner account cannot be made before the first question is answered.
        $this->postJson('/api/setup/personal/owner', $this->ownerForm())->assertStatus(409);
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_choosing_just_me_completes_setup_with_no_jurisdiction_data(): void
    {
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])
            ->assertOk()->assertJsonPath('next', '/setup/personal/check')->assertJsonPath('choice.community', false);
        $this->assertSame(['individual'], $this->hosted());
        $this->assertSame(FirstRun::MODE, $this->settings()->setup_mode);

        // The box stays on the personal path. The community wizard is never offered.
        $this->get('/setup')->assertRedirect('/setup/personal');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/check');
        $this->get('/setup/personal/check')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'check')
            ->where('check.can_run.0.id', 'personal')
            ->where('check.can_run.0.state', 'yes')
            ->where('check.can_run.1.id', 'community')
            ->where('check.can_run.2.id', 'backup')
            ->has('check.services', 4)
            ->has('check.host.disks'));
        $this->get('/setup/personal/profile')->assertRedirect('/setup/personal/check');
        // The build steps and the operator page of the community wizard are closed on this path.
        $this->get('/setup/step/0')->assertRedirect('/setup');
        $this->get('/setup/operator')->assertRedirect('/setup');

        // The first account is the node owner and operator.
        $this->get('/setup/personal/owner')->assertOk();
        $this->postJson('/api/setup/personal/owner', $this->ownerForm('Owner@Example.Test'))
            ->assertOk()->assertJsonPath('next', '/setup/personal/profile');
        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue((bool) $owner->is_operator);
        $this->assertSame((string) $owner->id, (string) $this->settings()->first_run_owner_id);
        $this->actingAs($owner);

        // The finish step is closed until the box has a name.
        $this->postJson('/api/setup/personal/finish')->assertStatus(422);
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'Home', 'timezone' => 'Not/AZone', 'locale' => 'en'])
            ->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->postJson('/api/setup/personal/profile', ['node_name' => ' Home ', 'timezone' => 'Europe/Warsaw', 'locale' => 'en'])
            ->assertOk()->assertJsonPath('next', '/setup/personal/finish');
        $this->assertSame('Home', $this->settings()->instance_name);
        $this->assertSame('Europe/Warsaw', DB::table('users')->where('id', $owner->id)->value('timezone'));

        $this->get('/setup/personal/finish')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'finish')->where('kits_on', ['individual'])->where('node_name', 'Home'));
        $this->assertNull($this->settings()->setup_completed_at);
        $this->postJson('/api/setup/personal/finish')->assertOk()->assertJsonPath('next', '/');

        $done = $this->settings();
        $this->assertNotNull($done->setup_completed_at);
        $this->assertSame('personal', json_decode((string) $done->setup_completion_notes, true)['first_run']['path']);
        $this->assertSame(['individual'], $this->hosted());
        // Setup ended on a box that has no map table at all.
        $this->assertFalse(Schema::hasTable('jurisdictions'));
    }

    public function test_a_set_up_box_is_not_redirected_to_the_first_run(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Old node', 'setup_mode' => 'solo',
            'setup_completed_at' => now(), 'hosted_node_types' => json_encode(['individual', 'household', 'organization', 'community']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $operator = $this->person('op@example.test', true);

        $this->get('/setup')->assertRedirect('/');
        $this->get('/setup/personal')->assertRedirect('/');
        $this->get('/setup/personal/purpose')->assertRedirect('/');

        // Every write of the first run is closed, for the operator too.
        $this->actingAs($operator);
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertStatus(409);
        $this->postJson('/api/setup/personal/owner', $this->ownerForm())->assertStatus(409);
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'X', 'timezone' => 'UTC', 'locale' => 'en'])->assertStatus(409);
        $this->postJson('/api/setup/personal/finish')->assertStatus(409);

        $row = $this->settings();
        $this->assertSame('solo', $row->setup_mode);
        $this->assertSame('Old node', $row->instance_name);
        $this->assertNull($row->first_run);
        $this->assertCount(4, $this->hosted());
    }

    public function test_a_box_on_the_community_wizard_is_left_on_it(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Building', 'setup_mode' => 'solo',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertNull(FirstRun::entry(\App\Models\InstanceSettings::current()));
        $this->get('/setup/personal')->assertRedirect('/setup');
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertStatus(409);
        $this->assertSame('solo', $this->settings()->setup_mode);
    }

    public function test_a_second_visitor_cannot_take_ownership_after_the_owner_exists(): void
    {
        $this->postJson('/api/setup/personal/purpose', ['uses' => ['household'], 'community' => false])->assertOk();
        $this->assertSame(['individual', 'household'], $this->hosted());
        $this->postJson('/api/setup/personal/owner', $this->ownerForm())->assertOk();
        $ownerId = (string) $this->settings()->first_run_owner_id;
        $this->assertNotSame('', $ownerId);

        // A visitor with no account.
        $this->signOut();
        $this->postJson('/api/setup/personal/owner', $this->ownerForm('second@example.test'))->assertStatus(409);
        $this->assertSame(1, DB::table('users')->count());
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => true])->assertForbidden();
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'Mine now', 'timezone' => 'UTC', 'locale' => 'en'])->assertUnauthorized();
        $this->postJson('/api/setup/personal/finish')->assertUnauthorized();
        $this->get('/setup/personal/owner')->assertRedirect('/login');
        $this->get('/setup/personal/purpose')->assertRedirect('/login');

        // A person with an ordinary account.
        $this->actingAs($this->person('dana@example.test'));
        $this->postJson('/api/setup/personal/owner', $this->ownerForm('third@example.test'))->assertStatus(409);
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => true])->assertForbidden();
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'Mine now', 'timezone' => 'UTC', 'locale' => 'en'])->assertForbidden();
        $this->postJson('/api/setup/personal/finish')->assertForbidden();
        $this->get('/setup/personal/purpose')->assertRedirect('/');

        $row = $this->settings();
        $this->assertSame($ownerId, (string) $row->first_run_owner_id);
        $this->assertSame(['individual', 'household'], $this->hosted());
        $this->assertNull($row->setup_completed_at);
        $this->assertSame(0, DB::table('users')->where('is_operator', true)->where('id', '!=', $ownerId)->count());
        // The owner field is written once. A second write changes nothing.
        $this->assertFalse(app(FirstRun::class)->claimOwner((string) Str::uuid()));
    }

    public function test_hosting_a_community_hands_the_box_to_the_community_wizard(): void
    {
        $this->postJson('/api/setup/personal/purpose', ['uses' => ['organization'], 'community' => true])->assertOk();
        $this->assertSame(['individual', 'organization', 'community'], $this->hosted());
        $this->assertNull($this->settings()->setup_mode);

        // The check page is the last page of the first run on this path.
        $this->get('/setup/personal/check')->assertOk()->assertInertia(fn (Assert $p) => $p->where('steps', ['purpose', 'check'])->where('choice.community', true));
        $this->get('/setup/personal/owner')->assertRedirect('/setup/personal/check');
        $this->postJson('/api/setup/personal/owner', $this->ownerForm())->assertStatus(409);
        $this->get('/setup')->assertRedirect('/setup/mode');

        // The answer can change until the community wizard starts.
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertOk();
        $this->assertSame(['individual'], $this->hosted());
        $this->get('/setup')->assertRedirect('/setup/personal');
    }

    public function test_the_check_reads_the_box_and_guesses_nothing(): void
    {
        $report = app(FirstRunCheck::class)->report();

        $this->assertSame(['database', 'cache', 'queue', 'storage'], array_column($report['services'], 'id'));
        $this->assertSame(['personal', 'community', 'backup'], array_column($report['can_run'], 'id'));
        foreach ($report['can_run'] as $row) {
            $this->assertContains($row['state'], ['yes', 'no', 'unknown']);
            // A yes or a no always rests on two measured numbers. The personal row rests on the services.
            if ($row['id'] !== 'personal' && $row['state'] !== 'unknown') {
                $this->assertNotNull($row['need']);
                $this->assertNotNull($row['have']);
            }
        }
        // The fixture database is not PostgreSQL, so its size is not read and the answer is "unknown".
        $this->assertSame('unknown', $report['can_run'][2]['state']);
    }
}
