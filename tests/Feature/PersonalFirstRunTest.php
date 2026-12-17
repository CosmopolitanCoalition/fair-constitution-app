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
 * W-0559, W-0773 - the personal first run of a new node: language, kind, account and box, finish.
 * Setup ends after the account page and the finish page, and no map data is read or written.
 * A box that finished setup is never sent here. Once the owner exists, nobody else can take the box.
 * The answers go through the one save address POST /api/setup/step/{id} (S1.1 to S1.4).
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

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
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

    /** The account page of the first run: the account half and the box half. */
    private function accountForm(string $email = 'owner@example.test'): array
    {
        return ['name' => 'Olive Owner', 'email' => $email, 'password' => 'a-long-test-phrase', 'password_confirmation' => 'a-long-test-phrase',
            'timezone' => 'Europe/Warsaw', 'node_name' => ' Home '];
    }

    /** Walks language and kind, then makes the owner. Gives the owner. */
    private function walkToOwner(string $email = 'owner@example.test'): User
    {
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk();
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertOk();
        $this->postJson('/api/setup/step/S1.3', $this->accountForm($email))->assertOk();
        $owner = User::query()->where('email', strtolower($email))->firstOrFail();
        $this->actingAs($owner);

        return $owner;
    }

    public function test_a_fresh_box_with_no_settings_goes_to_the_language_page(): void
    {
        $this->assertSame(0, DB::table('instance_settings')->count());

        $this->get('/setup')->assertRedirect('/setup/personal');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/language');
        $this->get('/setup/personal/language')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Setup/PersonalFirstRun')
            ->where('step', 'language')
            ->where('steps', ['language', 'kind', 'account', 'finish'])
            ->where('setup.part', 'language'));

        // A page ahead of the first one sends the visitor back to it. The old pages are gone.
        $this->get('/setup/personal/account')->assertRedirect('/setup/personal/language');
        $this->get('/setup/personal/finish')->assertRedirect('/setup/personal/language');
        $this->get('/setup/personal/purpose')->assertRedirect('/setup/personal/language');
        // The owner account cannot be made before the kind of box is chosen.
        $this->postJson('/api/setup/step/S1.3', $this->accountForm())->assertStatus(409);
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_the_personal_path_completes_setup_with_no_jurisdiction_data(): void
    {
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk()->assertJsonPath('next', '/setup/personal/kind');
        $this->get('/setup/personal/kind')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'kind')
            ->where('check.can_run.0.id', 'personal')
            ->where('check.can_run.0.state', 'yes')
            ->where('check.can_run.1.id', 'community')
            ->where('check.can_run.2.id', 'backup')
            ->has('check.services', 4)
            ->has('check.host.disks')
            // This fixture has no kind column, so the satellite card is not offered.
            ->where('satellite_offered', false));
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'satellite', 'main_box_url' => 'https://home.example.org'])->assertStatus(422);
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertOk()->assertJsonPath('next', '/setup/personal/account');
        // Every node starts with every part.
        $this->assertSame(['individual', 'household', 'organization', 'community'], $this->hosted());
        $this->assertSame(FirstRun::MODE, $this->settings()->setup_mode);

        // The box stays on the personal path. The community wizard is never offered.
        $this->get('/setup')->assertRedirect('/setup/personal');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/account');
        $this->get('/setup/personal/finish')->assertRedirect('/setup/personal/account');
        $this->get('/setup/step/0')->assertRedirect('/setup');
        $this->get('/setup/operator')->assertRedirect('/setup');

        // The first account is the node owner and operator.
        $this->get('/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p->where('has_owner', false));
        $this->postJson('/api/setup/step/S1.3', array_merge($this->accountForm('Owner@Example.Test'), ['timezone' => 'Not/AZone']))
            ->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->assertSame(0, DB::table('users')->count());
        $this->postJson('/api/setup/step/S1.3', $this->accountForm('Owner@Example.Test'))
            ->assertOk()->assertJsonPath('next', '/setup/personal/finish');
        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue((bool) $owner->is_operator);
        $this->assertSame((string) $owner->id, (string) $this->settings()->first_run_owner_id);
        $this->assertSame('Home', $this->settings()->instance_name);
        $this->assertSame('Europe/Warsaw', DB::table('users')->where('id', $owner->id)->value('timezone'));
        $this->actingAs($owner);

        $this->get('/setup/personal/finish')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('step', 'finish')->where('kits_on', ['individual', 'household', 'organization', 'community'])->where('node_name', 'Home'));
        $this->assertNull($this->settings()->setup_completed_at);
        // W-0776: a box that can keep the S1.5 answers sends the owner on to S1.5, getting to know you.
        (require base_path('database/migrations/2026_12_16_140000_create_node_assistant_tables.php'))->up();
        $this->postJson('/api/setup/step/S1.4')->assertOk()->assertJsonPath('next', '/setup/walk/S1.5');

        $done = $this->settings();
        $this->assertNotNull($done->setup_completed_at);
        $this->assertSame('personal', json_decode((string) $done->setup_completion_notes, true)['first_run']['path']);
        // Setup ended on a box that has no map table at all.
        $this->assertFalse(Schema::hasTable('jurisdictions'));
    }

    public function test_a_set_up_box_is_not_redirected_to_the_first_run(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Old node', 'setup_mode' => 'solo',
            'setup_completed_at' => now(), 'hosted_node_types' => json_encode(['individual', 'household', 'organization']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $operator = $this->person('op@example.test', true);

        $this->get('/setup')->assertRedirect('/');
        $this->get('/setup/personal')->assertRedirect('/');
        $this->get('/setup/personal/language')->assertRedirect('/');

        // The set-once steps and the retired addresses are closed, for the operator too.
        $this->actingAs($operator);
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertStatus(409);
        $this->postJson('/api/setup/step/S1.4')->assertStatus(409);
        $this->postJson('/api/setup/personal/purpose', ['uses' => [], 'community' => false])->assertStatus(410);
        $this->postJson('/api/setup/personal/owner', $this->accountForm())->assertStatus(410);
        $this->postJson('/api/setup/personal/profile', ['node_name' => 'X', 'timezone' => 'UTC', 'locale' => 'en'])->assertStatus(410);
        $this->postJson('/api/setup/personal/finish')->assertStatus(410);

        $row = $this->settings();
        $this->assertSame('solo', $row->setup_mode);
        $this->assertSame('Old node', $row->instance_name);
        $this->assertNull($row->first_run);
        $this->assertSame(['individual', 'household', 'organization'], $this->hosted());
    }

    public function test_running_the_account_page_again_saves_only_what_changed(): void
    {
        // The link columns exist on this box, so a save that turned links on would show.
        Schema::table('instance_settings', function ($t) {
            $t->string('tree_name')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->string('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
        });
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Old node', 'setup_mode' => 'solo',
            'setup_completed_at' => now(), 'hosted_node_types' => json_encode(['individual', 'household', 'organization']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->person('op@example.test', true));

        // The same values: nothing is written.
        $this->postJson('/api/setup/step/S1.3', ['node_name' => 'Old node'])->assertOk();
        $row = $this->settings();
        $this->assertSame('Old node', $row->instance_name);
        $this->assertNull($row->first_run);
        $this->assertNull($row->first_run_owner_id);
        $this->assertFalse((bool) $row->federation_enabled);
        $this->assertNull($row->server_id);

        // A new box name: only the name changes.
        $this->postJson('/api/setup/step/S1.3', ['node_name' => ' New name '])->assertOk();
        $row = $this->settings();
        $this->assertSame('New name', $row->instance_name);
        $this->assertNull($row->first_run);
        $this->assertNull($row->first_run_owner_id);
        $this->assertFalse((bool) $row->federation_enabled);
        $this->assertNull($row->server_id);
        $this->assertNull($row->tree_name);
        $this->assertSame('solo', $row->setup_mode);
    }

    public function test_a_box_on_the_community_wizard_is_left_on_it(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Building', 'setup_mode' => 'solo',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertNull(FirstRun::entry(\App\Models\InstanceSettings::current()));
        $this->get('/setup/personal')->assertRedirect('/setup');
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertForbidden();
        $this->assertSame('solo', $this->settings()->setup_mode);

        // The operator cannot answer the first run on this box either.
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator);
        $this->get('/setup/personal')->assertRedirect('/setup');
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertStatus(409);
        $this->postJson('/api/setup/step/S1.3', ['node_name' => 'Taken'])->assertStatus(409);
        $this->postJson('/api/setup/step/S1.4')->assertStatus(409);

        $row = $this->settings();
        $this->assertSame('solo', $row->setup_mode);
        $this->assertSame('Building', $row->instance_name);
        $this->assertNull($row->first_run);
        $this->assertNull($row->first_run_owner_id);
        $this->assertNull($row->setup_completed_at);
        $this->assertNull($row->hosted_node_types);
    }

    public function test_an_operator_account_made_before_the_first_run_walks_it_and_owns_the_box(): void
    {
        // The account was made outside the account page, for example by the community founder route.
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator);

        $this->get('/setup/personal')->assertRedirect('/setup/personal/language');
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk()->assertJsonPath('next', '/setup/personal/kind');
        $this->get('/setup/personal')->assertRedirect('/setup/personal/kind');
        $this->get('/setup/personal/kind')->assertOk()->assertInertia(fn (Assert $p) => $p->where('step', 'kind'));

        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertOk();
        $this->assertSame((string) $operator->id, (string) $this->settings()->first_run_owner_id);
        $this->get('/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p->where('has_owner', true));
        $this->postJson('/api/setup/step/S1.3', ['node_name' => 'Home'])->assertOk()->assertJsonPath('next', '/setup/personal/finish');
        $this->postJson('/api/setup/step/S1.4')->assertOk();

        $row = $this->settings();
        $this->assertNotNull($row->setup_completed_at);
        $this->assertSame('Home', $row->instance_name);
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_the_rehearsal_check_of_the_account_page_checks_the_account_half(): void
    {
        DB::table('instance_settings')->insert([
            'id' => (string) Str::uuid(), 'instance_name' => 'Old node', 'setup_mode' => FirstRun::MODE,
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $operator = $this->person('op@example.test', true);
        $this->actingAs($operator);

        $bad = ['name' => 'Sam', 'email' => 'not-an-email', 'password' => 'a-long-test-phrase', 'password_confirmation' => 'another-phrase',
            'timezone' => 'Europe/Warsaw', 'node_name' => 'Home'];
        $this->postJson('/api/setup/rehearsal/check/S1.3', $bad)
            ->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);

        // The email of an account of this box passes: the real first owner meets an empty table.
        $good = array_merge($bad, ['email' => 'op@example.test', 'password_confirmation' => 'a-long-test-phrase']);
        $this->postJson('/api/setup/rehearsal/check/S1.3', $good)->assertOk()->assertJsonPath('rehearsal', true);
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_a_second_visitor_cannot_take_ownership_after_the_owner_exists(): void
    {
        $this->walkToOwner();
        $ownerId = (string) $this->settings()->first_run_owner_id;
        $this->assertNotSame('', $ownerId);

        // A visitor with no account.
        $this->signOut();
        $this->postJson('/api/setup/step/S1.3', $this->accountForm('second@example.test'))->assertForbidden();
        $this->assertSame(1, DB::table('users')->count());
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertForbidden();
        $this->postJson('/api/setup/step/S1.4')->assertForbidden();
        $this->get('/setup/personal/account')->assertRedirect('/login');
        $this->get('/setup/personal/language')->assertRedirect('/login');

        // A person with an ordinary account.
        $this->actingAs($this->person('dana@example.test'));
        $this->postJson('/api/setup/step/S1.3', array_merge($this->accountForm('third@example.test'), ['node_name' => 'Mine now']))->assertForbidden();
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertForbidden();
        $this->postJson('/api/setup/step/S1.4')->assertForbidden();
        $this->get('/setup/personal/language')->assertRedirect('/');

        $row = $this->settings();
        $this->assertSame($ownerId, (string) $row->first_run_owner_id);
        $this->assertSame('Home', $row->instance_name);
        $this->assertNull($row->setup_completed_at);
        $this->assertSame(0, DB::table('users')->where('is_operator', true)->where('id', '!=', $ownerId)->count());
        // The owner field is written once. A second write changes nothing.
        $this->assertFalse(app(FirstRun::class)->claimOwner((string) Str::uuid()));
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

    public function test_the_passkey_link_of_the_first_run_opens_during_setup_for_a_signed_in_person(): void
    {
        // The account page offers 'Add a passkey now', which opens /connections/security.
        // The setup lock lets a signed-in person through to that page; a guest is not let through.
        $allowed = new \ReflectionMethod(RedirectIfSetupIncomplete::class, 'allowed');
        $person = new User;
        foreach (['/connections/security', '/connections/security/passkeys'] as $path) {
            $signedIn = \Illuminate\Http\Request::create($path, 'GET');
            $signedIn->setUserResolver(fn () => $person);
            $this->assertTrue($allowed->invoke(new RedirectIfSetupIncomplete, $signedIn), $path.' stays closed for a signed-in person');
            $guest = \Illuminate\Http\Request::create($path, 'GET');
            $guest->setUserResolver(fn () => null);
            $this->assertFalse($allowed->invoke(new RedirectIfSetupIncomplete, $guest), $path.' opens for a guest during setup');
        }
        $other = \Illuminate\Http\Request::create('/connections/accounts', 'GET');
        $other->setUserResolver(fn () => $person);
        $this->assertFalse($allowed->invoke(new RedirectIfSetupIncomplete, $other));
        $this->assertStringContainsString('href="/connections/security"', (string) file_get_contents(resource_path('js/Pages/Setup/PersonalFirstRun.vue')));
    }

    public function test_an_unnamed_box_offers_a_name_made_from_its_address(): void
    {
        // Wave V2 (W-0773): the box half of the account page is never empty on an unnamed box.
        $this->postJson('/api/setup/step/S1.1', ['locale' => 'en'])->assertOk();
        $this->postJson('/api/setup/step/S1.2', ['node_kind' => 'full'])->assertOk();
        $this->get('http://home.example.test/setup/personal/account')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('has_owner', false)->where('owner', null)
            ->where('node_name', \App\Services\Node\FirstRunLinks::defaultName('home.example.test'))
            ->where('node_name', 'home'));
    }

    public function test_the_passkey_line_shows_only_when_a_person_is_signed_in(): void
    {
        // Wave V2 (W-0773): no account exists before the owner form, so no passkey line shows there.
        $page = (string) file_get_contents(resource_path('js/Pages/Setup/PersonalFirstRun.vue'));
        $at = strpos($page, 'frs_passkey_add');
        $this->assertNotFalse($at);
        $guard = strrpos(substr($page, 0, $at), '<template v-if="owner">');
        $this->assertNotFalse($guard, 'the passkey line sits inside the signed-in guard');
        $this->assertFalse(strpos(substr($page, $guard, $at - $guard), '</template>'), 'no template closes between the guard and the line');
    }
}
