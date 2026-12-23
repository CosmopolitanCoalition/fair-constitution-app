<?php

namespace Tests\Feature\FirstStart;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\FirstStart\FirstStart;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenWords;
use App\Services\Node\NodeChoices;
use App\Support\Appearance;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\FirstStart\Concerns\OnTheFlowEngine;
use Tests\TestCase;

/**
 * Lane GF7 - the first start on the guided-flow engine: what the engine gained for it.
 *
 *   - the run before sign-in is bound to one device: a second device reads nothing and changes
 *     nothing (423), on the flow API, on the page and on the address that makes the owner;
 *     the token is in no answer; an old claim is taken only from the home network;
 *   - the hand-over to the first person clears the claim and keeps the run;
 *   - Next with "skip" passes an optional step that is not filled in, and no other step;
 *   - a run the box holds never starts again through the API;
 *   - the earlier table goes forward: its rows become rows of flow_runs, and back again;
 *   - by voice: the steps with a spoken form are walked by voice and write the real settings;
 *     every other step says it needs a screen and opens the run on the paired screen.
 *
 * Runs on the sqlite fixture connection with minimal users, settings and choices tables.
 */
class FirstStartOnEngineTest extends TestCase
{
    use OnTheFlowEngine;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('node_choices');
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
        (require base_path('database/migrations/2027_01_09_130000_add_box_choices_to_instance_settings.php'))->up();
        (require base_path('database/migrations/2026_11_04_200000_create_node_choices_table.php'))->up();
        $this->fsTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));

        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->fsDropTables();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The token the first device holds after its first change. It is in the session, never in an answer. */
    private function tokenOfThisDevice(): string
    {
        $token = $this->app['session']->get(BoxClaim::SESSION);
        $this->assertIsString($token);
        $this->assertSame(64, strlen($token));

        return $token;
    }

    // ── The run before sign-in belongs to one device ────────────────────────────────────────

    public function test_a_read_takes_no_claim_and_the_first_change_binds_the_run_to_the_device(): void
    {
        $this->fsState()->assertOk()->assertJsonPath('variant', 'box');
        $this->get('/first-start')->assertOk();
        $this->assertNull($this->fsRun('box')->claim_hash, 'looking takes nothing');

        $res = $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $row = $this->fsRun('box');
        $token = $this->tokenOfThisDevice();
        $this->assertSame(hash('sha256', $token), $row->claim_hash, 'the box keeps the hash, never the token');
        $this->assertNotNull($row->claimed_at);
        $this->assertStringNotContainsString($token, (string) $res->getContent());
        $this->assertStringNotContainsString($row->claim_hash, (string) $res->getContent());
        $res->assertCookie(BoxClaim::COOKIE, $token);
        $cookie = collect($res->headers->getCookies())->first(fn ($c) => $c->getName() === BoxClaim::COOKIE);
        $this->assertTrue($cookie->isHttpOnly(), 'page scripts never read the token');

        // The same device goes on, with its session.
        $this->fsAt('colours')->assertOk();
        $this->fsState()->assertOk()->assertJsonPath('at', 'colours');
    }

    public function test_a_second_device_reads_nothing_and_changes_nothing(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->fsAnswer('start', ['choice' => 'new'])->assertOk();
        $this->fsAt('who')->assertOk();
        $token = $this->tokenOfThisDevice();
        $before = (array) $this->fsRun('box');

        // Another device on the same home network: no session of the first, no cookie.
        $this->fsSecondDevice();
        $held = $this->fsState()->assertStatus(423)->assertJsonPath('message', BoxClaim::HELD);
        $this->assertStringNotContainsString('dark', (string) $held->getContent(), 'no answer of the run is shown');
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);
        $this->fsAnswer('sound', ['all' => false, 'music' => false])->assertStatus(423);
        $this->fsAt('welcome')->assertStatus(423);
        $this->fsNext('who')->assertStatus(423);
        $this->postJson(self::FS.'/back', ['from' => 'who'])->assertStatus(423);
        $this->postJson(self::FS.'/restart')->assertStatus(423);
        $this->fsFinish()->assertStatus(423);
        $this->fsData('language')->assertStatus(423);
        $this->postJson(self::FS.'/speak', ['text' => 'Hello.'])->assertStatus(423);
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Flows/Held', false)->where('minutes', BoxClaim::minutes())->missing('run'));
        // It cannot make itself the owner, and it cannot start a join or a restore.
        $this->postJson('/first-start/who', ['name' => 'Mallory', 'box_name' => 'Mine', 'sign_in' => 'pair'])->assertStatus(423);
        $this->assertSame(0, DB::table('users')->count());
        $this->assertFalse(FirstStart::deviceFree($this->requestOfThisDevice()));
        // A wrong token is no token. (withCredentials: the JSON requests of a test carry cookies only then.)
        $this->withCredentials();
        $this->withCookie(BoxClaim::COOKIE, Str::random(64))->getJson(self::FS)->assertStatus(423);

        $after = (array) $this->fsRun('box');
        unset($before['claimed_at'], $after['claimed_at'], $before['updated_at'], $after['updated_at']);
        $this->assertSame($before, $after, 'the second device changed nothing');
        $this->assertSame('dark', Appearance::box()['theme']);

        // The first device goes on: with its cookie alone (its session ended), it is still the holder.
        $this->fsSecondDevice();
        $this->withCookie(BoxClaim::COOKIE, $token);
        $this->fsState()->assertOk()->assertJsonPath('at', 'who')->assertJsonPath('answers.look.theme', 'dark');
        $this->postJson('/first-start/who', ['name' => 'Lena', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk();
        $owner = User::query()->firstOrFail();

        // The hand-over: the run is the owner's, the claim is gone, the box holds no run.
        $row = $this->fsRun('person:'.$owner->id);
        $this->assertNotNull($row);
        $this->assertNull($row->claim_hash);
        $this->assertNull($row->claimed_at);
        $this->assertSame('box', $row->variant);
        $this->assertNull($this->fsRun('box'));
        $this->assertSame('dark', Appearance::personal((string) $owner->id)['theme'], 'the box answers are the owner\'s own now');

        // From here the run is keyed to the person: a guest of any device is refused, the owner reads it anywhere.
        $this->fsSecondDevice();
        $this->fsState()->assertForbidden();
        $this->fsAnswer('look', ['theme' => 'light'])->assertForbidden();
        $this->get('/first-start')->assertRedirect('/login');
        $this->postJson('/first-start/who', ['name' => 'Mallory', 'box_name' => 'Mine', 'sign_in' => 'pair'])->assertStatus(409);
        $this->actingAs($owner)->fsState()->assertOk()->assertJsonPath('at', 'who')->assertJsonPath('signed_in', true);
    }

    private function requestOfThisDevice(): \Illuminate\Http\Request
    {
        $request = \Illuminate\Http\Request::create('/first-start/who', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->setLaravelSession($this->app['session']->driver());

        return $request;
    }

    public function test_an_old_claim_is_taken_only_from_the_home_network(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $first = $this->tokenOfThisDevice();
        $this->assertSame(min(10, (int) config('session.lifetime')), BoxClaim::minutes());

        // The first device stopped: its claim is older than the limit.
        DB::table('flow_runs')->where('holder', 'box')->update(['claimed_at' => now()->subMinutes(BoxClaim::minutes() + 1)]);
        $this->fsSecondDevice();

        // From outside the home network the old claim still holds.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->fsState()->assertStatus(423);
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Flows/Held', false));
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->getJson(self::FS, ['X-Forwarded-For' => '203.0.113.9'])->assertStatus(423);

        // A device in the home goes on with the run: it reads it, and its first change takes it.
        $this->fsState()->assertOk()->assertJsonPath('answers.look.theme', 'dark');
        $this->assertSame(hash('sha256', $first), $this->fsRun('box')->claim_hash, 'a read takes nothing');
        $this->fsAnswer('colours', ['scheme' => 'shades'])->assertOk();
        $second = $this->tokenOfThisDevice();
        $this->assertNotSame($first, $second);
        $this->assertSame(hash('sha256', $second), $this->fsRun('box')->claim_hash);

        // Now the first device is the other one.
        $this->fsSecondDevice();
        $this->withCredentials()->withCookie(BoxClaim::COOKIE, $first);
        $this->fsState()->assertStatus(423);
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);

        // The limit is a setting, never longer than a session.
        config(['flows.box_claim_minutes' => 3]);
        $this->assertSame(3, BoxClaim::minutes());
        config(['flows.box_claim_minutes' => 100000]);
        $this->assertSame((int) config('session.lifetime'), BoxClaim::minutes());
    }

    // Review 2026-12-19, finding 1: every address that makes the first owner keeps the device claim.
    public function test_a_second_device_makes_no_owner_by_any_of_the_three_addresses(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $token = $this->tokenOfThisDevice();
        DB::table('instance_settings')->update(['first_run' => json_encode(['kind_at' => now()->toIso8601String()])]);
        $account = ['name' => 'Mallory', 'email' => 'mallory@example.test', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'];

        // Device B on the same home network, while A holds a fresh claim.
        $this->fsSecondDevice();
        $this->postJson('/first-start/who', ['name' => 'Mallory', 'box_name' => 'Mine', 'sign_in' => 'pair'])->assertStatus(423);
        $this->postJson('/api/setup/step/S1.3', $account + ['timezone' => 'UTC', 'node_name' => 'Mine'])->assertStatus(423)->assertJsonPath('error', BoxClaim::HELD);
        $this->postJson('/api/setup/bootstrap/create-founder', $account)->assertStatus(423)->assertJsonPath('error', BoxClaim::HELD);
        $this->assertSame(0, DB::table('users')->count(), 'device B made no account');

        // Device A, with its claim, makes the founder.
        $this->fsSecondDevice();
        $this->withCredentials()->withCookie(BoxClaim::COOKIE, $token);
        $this->postJson('/api/setup/bootstrap/create-founder', ['name' => 'Lena', 'email' => 'lena@example.test', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])
            ->assertOk()->assertJsonPath('user.email', 'lena@example.test');
        $this->assertSame(1, DB::table('users')->count());
        // W-0666 (one sign-in): the founder of a community node is its first owner too.
        $this->assertSame(DB::table('users')->value('id'), DB::table('instance_settings')->value('first_run_owner_id'));
    }

    public function test_the_device_with_the_claim_makes_the_owner_at_setup_step_s1_3(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $token = $this->tokenOfThisDevice();
        DB::table('instance_settings')->update(['first_run' => json_encode(['kind_at' => now()->toIso8601String()])]);
        $account = ['email' => 'lena@example.test', 'password' => 'a-long-password', 'password_confirmation' => 'a-long-password', 'timezone' => 'UTC', 'node_name' => 'Kitchen box'];

        $this->fsSecondDevice();
        $this->postJson('/api/setup/step/S1.3', ['name' => 'Mallory'] + $account)->assertStatus(423);
        $this->assertSame(0, DB::table('users')->count());

        $this->fsSecondDevice();
        $this->withCredentials()->withCookie(BoxClaim::COOKIE, $token);
        $this->postJson('/api/setup/step/S1.3', ['name' => 'Lena'] + $account)->assertOk();
        $this->assertSame(['Lena'], DB::table('users')->pluck('name')->all());
    }

    // Review 2026-12-19, finding 2: the claim rule. A cloud box or a box behind a tunnel runs its first start from outside.
    public function test_an_unclaimed_run_is_taken_from_any_network_and_an_outside_claim_waits_for_another_outside_device(): void
    {
        // An unclaimed run: an outside device takes it, and the row says so.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $first = $this->tokenOfThisDevice();
        $row = $this->fsRun('box');
        $this->assertSame(hash('sha256', $first), $row->claim_hash);
        $this->assertTrue((bool) $row->claim_outside);

        // Another outside device (a tunnel here) waits while the claim is fresh.
        $this->fsSecondDevice();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->getJson(self::FS, ['CF-Ray' => 'abc'])->assertStatus(423);
        $this->putJson(self::FS.'/answer', ['step' => 'look', 'answer' => (object) ['theme' => 'light']], ['CF-Ray' => 'abc'])->assertStatus(423);
        $this->assertSame(hash('sha256', $first), $this->fsRun('box')->claim_hash);

        // When the claim is old, the other outside device takes it.
        DB::table('flow_runs')->where('holder', 'box')->update(['claimed_at' => now()->subMinutes(BoxClaim::minutes() + 1)]);
        $this->putJson(self::FS.'/answer', ['step' => 'look', 'answer' => (object) ['theme' => 'light']], ['CF-Ray' => 'abc'])->assertOk();
        $row = $this->fsRun('box');
        $this->assertSame(hash('sha256', $this->tokenOfThisDevice()), $row->claim_hash);
        $this->assertTrue((bool) $row->claim_outside);

        // An unclaimed run taken in the home is recorded as a home claim.
        BoxClaim::clear((string) $row->id);
        $this->fsSecondDevice();
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->assertFalse((bool) $this->fsRun('box')->claim_outside);

        // A home claim: an outside device never takes it, not even when it is old.
        $this->fsSecondDevice();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);
        DB::table('flow_runs')->where('holder', 'box')->update(['claimed_at' => now()->subMinutes(BoxClaim::minutes() + 1)]);
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);
        $this->assertFalse((bool) $this->fsRun('box')->claim_outside);
    }

    public function test_a_home_device_takes_over_a_claim_used_from_outside_at_once_and_waits_for_a_home_claim(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $first = $this->tokenOfThisDevice();

        // Another home device waits while the claim is fresh and was used in the home.
        $this->fsSecondDevice();
        $this->fsAnswer('look', ['theme' => 'light'])->assertStatus(423);
        $this->fsState()->assertStatus(423);

        // The holder goes on from outside the home: the row records it.
        $this->fsSecondDevice();
        $this->withCredentials()->withCookie(BoxClaim::COOKIE, $first);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->fsState()->assertOk();
        $this->assertTrue((bool) $this->fsRun('box')->claim_outside);
        $this->assertTrue(BoxClaim::fresh($this->fsRun('box')), 'the claim is fresh');

        // A home device takes it at once, with no wait.
        $this->fsSecondDevice();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->fsState()->assertOk()->assertJsonPath('answers.look.theme', 'dark');
        $this->fsAnswer('colours', ['scheme' => 'shades'])->assertOk();
        $second = $this->tokenOfThisDevice();
        $row = $this->fsRun('box');
        $this->assertSame(hash('sha256', $second), $row->claim_hash);
        $this->assertFalse((bool) $row->claim_outside);

        // The outside device has nothing now.
        $this->fsSecondDevice();
        $this->withCredentials()->withCookie(BoxClaim::COOKIE, $first);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->fsState()->assertStatus(423);
    }

    // Review 2026-12-19, finding 3: the claim ends with the box run.
    public function test_the_claim_ends_when_the_box_run_finishes(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->fsSecondDevice();
        $this->assertFalse(FirstStart::deviceFree($this->requestOfThisDevice()));

        $this->fsSecondDevice();
        DB::table('flow_runs')->where('holder', 'box')->update(['finished_at' => now()]);
        $this->assertTrue(FirstStart::deviceFree($this->requestOfThisDevice()), 'a finished run holds no device');

        // FirstStartHost::done clears the claim of the box run.
        $row = $this->fsRun('box');
        $this->assertNotNull($row->claim_hash);
        $def = app(FlowRegistry::class)->get('first-start');
        app(\App\Services\FirstStart\FirstStartHost::class)->done($def, $row, FlowHolder::box());
        $row = $this->fsRun('box');
        $this->assertNull($row->claim_hash);
        $this->assertNull($row->claimed_at);
        // Another device in the home is the first visitor again: it makes the owner.
        $this->fsSecondDevice();
        $this->postJson('/first-start/who', ['name' => 'Ann', 'box_name' => 'Kitchen box', 'sign_in' => 'pair'])->assertOk();
        $this->assertSame(['Ann'], DB::table('users')->pluck('name')->all());
    }

    // Lane GF10: a box run with answers and no claim (a finished run whose claim was cleared) is read by any device,
    // from outside the home too. The read shows the position only, never an answer.
    public function test_a_read_of_an_unclaimed_run_shows_the_step_and_no_answer(): void
    {
        $this->fsAnswer('look', ['theme' => 'dark'])->assertOk();
        $this->fsAnswer('start', ['choice' => 'new'])->assertOk();
        $this->fsAt('who')->assertOk();
        DB::table('flow_runs')->where('holder', 'box')->update(['claim_hash' => null, 'claimed_at' => null, 'claim_outside' => false]);

        $this->fsSecondDevice();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']); // outside the home network
        $res = $this->fsState()->assertOk();
        $this->assertIsString($res->json('at'));
        $this->assertSame([], (array) $res->json('answers'));
        $this->assertSame([], (array) $res->json('acts'));
        $this->assertStringNotContainsString('dark', (string) $res->getContent());
        $this->get('/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.answers', []));
        $this->assertNull($this->fsRun('box')->claim_hash, 'the read took nothing');
        $this->assertSame('dark', FlowRuns::decode($this->fsRun('box')->answers)['look']['theme'], 'the answers stay on the box');
    }

    public function test_two_devices_at_the_same_moment_and_only_one_takes_the_run(): void
    {
        $this->fsState()->assertOk();
        $row = $this->fsRun('box');
        // Both read the run with no claim. The first change of one lands.
        $one = \Illuminate\Http\Request::create(self::FS.'/answer', 'PUT', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $two = \Illuminate\Http\Request::create(self::FS.'/answer', 'PUT', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $taken = BoxClaim::admit($one, clone $row, true);
        $this->assertNotNull($taken->claim_hash);
        try {
            BoxClaim::admit($two, clone $row, true); // it still holds the row it read before
            $this->fail('the second device took the run too');
        } catch (\App\Services\Flows\FlowRefusal $e) {
            $this->assertSame(423, $e->status);
        }
        $this->assertSame($taken->claim_hash, $this->fsRun('box')->claim_hash);
    }

    // ── The engine: skip, restart, the variant of a run ─────────────────────────────────────

    public function test_skip_passes_an_optional_step_only(): void
    {
        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner);
        $this->fsAnswer('uses', ['uses' => ['business'], 'steps' => ['organization']])->assertOk();
        $this->fsAt('orgstart')->assertOk();
        // The organization screen goes on with a shape, or by "Skip for now".
        $this->fsNext('orgstart')->assertStatus(422);
        $this->fsNext('orgstart', true)->assertOk()->assertJsonPath('at', 'done');
        // A step that must be answered is not skipped.
        $this->fsAt('language')->assertOk();
        $this->fsNext('language', true)->assertStatus(422);
        $this->fsAnswer('language', ['locale' => 'fr'])->assertOk();
        $this->fsNext('language')->assertOk()->assertJsonPath('at', 'look');
    }

    public function test_a_run_the_box_holds_never_starts_again_and_a_person_follows_the_list_they_have_now(): void
    {
        $this->fsFinish()->assertOk()->assertJsonPath('next', '/setup');
        $this->postJson(self::FS.'/restart')->assertStatus(409);
        $this->get('/first-start?again=1')->assertRedirect('/setup');
        $this->assertTrue(FirstStart::boxFinished());

        // The owner made later takes the finished run; "run it again" follows the owner list.
        $owner = $this->person('owner@example.test', true);
        $this->actingAs($owner)->fsState()->assertOk()->assertJsonPath('finished', true)->assertJsonPath('variant', 'box');
        $this->get('/first-start?again=1')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.variant', 'owner')->where('run.finished', false)
            ->where('run.pass', 2));
        $path = $this->fsState()->json('path');
        $this->assertNotContains('who', $path);
        $this->assertNotContains('start', $path);
        $this->assertContains('uses', $path);
    }

    // ── The earlier table goes forward ──────────────────────────────────────────────────────

    public function test_the_migration_moves_the_earlier_runs_into_flow_runs_and_back(): void
    {
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('first_start_runs');
        // A box as it was before this lane: flow_runs without the new columns, and the first-start table.
        Schema::create('flow_runs', function ($t) {
            $t->uuid('id')->primary();
            $t->string('flow_id', 40);
            $t->integer('flow_version')->default(1);
            $t->string('holder', 60);
            $t->uuid('user_id')->nullable()->index();
            $t->string('mode', 10)->default('real');
            $t->string('subject_ref', 80)->default('');
            $t->string('at', 40)->nullable();
            $t->text('answers')->nullable();
            $t->text('acts')->nullable();
            $t->integer('pass')->default(1);
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
            $t->unique(['holder', 'flow_id', 'mode', 'subject_ref']);
        });
        (require base_path('database/migrations/2027_01_12_100000_create_first_start_runs_table.php'))->up();
        $owner = (string) Str::uuid();
        $ann = (string) Str::uuid();
        $old = fn (string $holder, ?string $user, string $mode, ?string $at, array $answers, bool $finished) => DB::table('first_start_runs')->insert([
            'id' => (string) Str::uuid(), 'holder' => $holder, 'user_id' => $user, 'mode' => $mode, 'at' => $at,
            'answers' => json_encode($answers), 'finished_at' => $finished ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
        $old('box', null, 'box', 'who', ['look' => ['theme' => 'dark'], 'start' => ['choice' => 'new']], false);
        $old('person:'.$owner, $owner, 'owner', 'uses', ['look' => ['theme' => 'dark'], 'start' => ['choice' => 'new'], 'who' => ['name' => 'Lena']], false);
        $old('person:'.$ann, $ann, 'person', 'home', ['language' => ['locale' => 'es']], true);
        DB::table('flow_runs')->insert(['id' => (string) Str::uuid(), 'flow_id' => 'add-task', 'holder' => 'person:'.$ann, 'user_id' => $ann,
            'answers' => '{}', 'acts' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        $migration = require base_path('database/migrations/2027_01_14_100000_first_start_runs_into_flow_runs.php');
        $migration->up();
        FirstStart::forget();
        $this->assertFalse(Schema::hasTable('first_start_runs'), 'flow_runs replaces it');
        $this->assertTrue(Schema::hasColumns('flow_runs', ['variant', 'claim_hash', 'claimed_at', 'claim_outside']));
        $this->assertSame(3, FirstStart::runs()->count());
        $this->assertSame(1, DB::table('flow_runs')->where('flow_id', 'add-task')->count(), 'the other runs stay as they are');
        $box = FirstStart::boxRun();
        $this->assertSame(['box', 'who', null, null], [$box->variant, $box->at, $box->finished_at, $box->claim_hash]);
        // The owner made in the middle of an open box run was on the box list: the run stays on it.
        $mine = FirstStart::runOf($owner);
        $this->assertSame(['box', 'uses', $owner], [$mine->variant, $mine->at, $mine->user_id]);
        $this->assertSame('Lena', FirstStart::answersOf($owner)['who']['name']);
        $hers = FirstStart::runOf($ann);
        $this->assertSame(['person', 'home'], [$hers->variant, $hers->at]);
        $this->assertNotNull($hers->finished_at);
        $this->assertSame('es', FirstStart::answersOf($ann)['language']['locale']);
        $migration->up(); // safe twice
        $this->assertSame(3, FirstStart::runs()->count());

        // The engine reads the moved run as it stands: the same screen, the same answers.
        DB::table('users')->insert(['id' => $owner, 'name' => 'Lena', 'email' => 'lena@example.test', 'password' => Hash::make('pw'), 'is_operator' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::query()->findOrFail($owner))->fsState()->assertOk()->assertJsonPath('at', 'uses')->assertJsonPath('variant', 'box')
            ->assertJsonPath('answers.who.name', 'Lena');

        // And back.
        $migration->down();
        $this->assertTrue(Schema::hasTable('first_start_runs'));
        $this->assertFalse(Schema::hasColumn('flow_runs', 'claim_hash'));
        $this->assertSame(0, DB::table('flow_runs')->where('flow_id', 'first-start')->count());
        $this->assertEquals(['box' => 'box', 'person:'.$ann => 'person', 'person:'.$owner => 'owner'],
            DB::table('first_start_runs')->pluck('mode', 'holder')->all());
        $this->assertSame('uses', DB::table('first_start_runs')->where('holder', 'person:'.$owner)->value('at'));
    }

    // ── By voice ────────────────────────────────────────────────────────────────────────────

    public function test_the_first_start_walked_by_voice_with_a_screen_for_the_steps_that_need_one(): void
    {
        $this->person('owner@example.test', true);
        $ann = $this->person('ann@example.test');
        $def = app(FlowRegistry::class)->get('first-start');
        $holder = FlowHolder::person($ann);
        $runs = app(FlowRuns::class);
        $words = app(SpokenWords::class);
        $t = fn (string $key) => $words->t($def, $key);
        $carry = null;
        $say = function (string $said) use ($ann, &$carry): array {
            $out = app(SpokenFlows::class)->turn($ann, $said, $carry);
            $carry = $out['carry'];
            $this->assertSame('flow', $out['mode'], '"'.$said.'" went to the assistant');
            $this->assertNotSame('', $out['speech']);
            $this->assertDoesNotMatchRegularExpression('/\{[a-z_]+\}/', $out['speech'], 'an unfilled name: '.$out['speech']);
            $this->assertDoesNotMatchRegularExpression('/\b(spoken|say|theme|scheme|size|assistant)_[a-z_]+/', $out['speech'], 'a raw key: '.$out['speech']);

            return $out;
        };
        // A step that needs a screen: the words say so, the paired screen opens the run, nothing is asked by voice.
        $needsScreen = function (array $out, string $step) use ($ann, $t) {
            $this->assertSame($step, $out['step']);
            $this->assertTrue(! empty($out['needs_screen']), $step.' needs a screen');
            $this->assertTrue(str_contains($out['speech'], $t('spoken_needs_screen')) || str_contains($out['speech'], $t('spoken_opened')), $step.': '.$out['speech']);
            $sent = (array) Cache::get('jarvis:act:'.$ann->id);
            $this->assertSame(['nav', '/flows/first-start?mode=real'], [$sent['act'] ?? null, $sent['arg'] ?? null], $step.': the paired screen opens the run');
            Cache::forget('jarvis:act:'.$ann->id);
        };
        // The screen does that step; the run is the same run.
        $onScreen = function (string $step, array $answer) use ($ann) {
            $this->actingAs($ann)->fsAnswer($step, $answer)->assertOk();
            $this->actingAs($ann)->fsNext($step)->assertOk();
        };

        // The flow opens by its spoken name. Welcome: nothing to choose.
        $out = $say('Start the first start guide');
        $this->assertSame(['first-start', 'welcome', 'next'], [$out['flow'], $out['step'], $out['wants']]);
        $this->assertStringContainsString($t('say_welcome'), $out['speech']);
        $this->assertSame('person', $this->fsRun('person:'.$ann->id)->variant);

        // Language: the list of languages is a screen.
        $needsScreen($say('next'), 'language');
        $onScreen('language', ['locale' => 'en']);

        // Light or dark: by voice, and the choice is real at once. (The runner sees that the screen moved the run.)
        $out = $say('next');
        $this->assertSame(['look', 'option'], [$out['step'], $out['wants']]);
        $this->assertStringContainsString($t('spoken_moved'), $out['speech']);
        foreach (['theme_dark', 'theme_light', 'theme_device'] as $key) {
            $this->assertStringContainsString($t($key), $out['speech']);
        }
        $out = $say('purple');
        $this->assertSame('look', $out['step'], 'no option fits: the step asks again');
        $out = $say('Dark');
        $this->assertSame('dark', Appearance::personal((string) $ann->id)['theme']);
        $this->assertNotSame('dark', Appearance::box()['theme'] ?? null, 'a later person leaves the box default');

        // Colours by number, text size by name.
        $this->assertSame(['colours', 'option'], [$out['step'], $out['wants']]);
        $out = $say('two');
        $this->assertSame('blue-orange', Appearance::personal((string) $ann->id)['scheme']);
        $this->assertSame('size', $out['step']);
        $out = $say('Largest');
        $this->assertSame('largest', Appearance::personal((string) $ann->id)['text']);

        // Sounds and words has a volume slider: a screen.
        $needsScreen($out, 'hearing');
        $onScreen('hearing', ['sounds' => true, 'captions' => true, 'volume' => 100]);

        // The assistant: by voice. A person who comes back later says "continue".
        $carry = null;
        $out = $say('Continue the guide');
        $this->assertSame(['assistant', 'option'], [$out['step'], $out['wants']]);
        $out = $say('next');
        $this->assertSame('assistant', $out['step'], 'the step is not passed without a choice');
        $out = $say('Show words only');
        $this->assertSame('quiet', FirstStart::answersOf((string) $ann->id)['assistant']['mode']);
        $this->assertFalse(app(NodeChoices::class)->one((string) $ann->id, 'voice')['read_aloud']);

        // Home (the household) is a screen. The voice step is not on the path: the assistant stays quiet.
        $needsScreen($out, 'home');
        $this->actingAs($ann)->fsAnswer('home', ['member' => 'guest'])->assertOk();
        $this->actingAs($ann)->fsNext('home')->assertOk()->assertJsonPath('at', 'done');

        // All set: by voice, and the run ends.
        $out = $say('next');
        $this->assertSame('done', $out['step']);
        $this->assertStringContainsString($t('say_done'), $out['speech']);
        $out = $say('next');
        $this->assertTrue(! empty($out['finished']));
        $this->assertNotNull($this->fsRun('person:'.$ann->id)->finished_at);
        $this->assertSame(1, DB::table('flow_runs')->count(), 'voice and screen walked one run');
    }

    public function test_every_step_has_a_spoken_form_or_says_it_needs_a_screen_and_no_secret_is_asked_by_voice(): void
    {
        $def = app(FlowRegistry::class)->get('first-start');
        $byVoice = [];
        $screen = [];
        foreach ($def['steps'] as $s) {
            if (! empty($s['overlay'])) {
                continue;
            }
            $this->assertArrayHasKey('spoken', $s, $s['id']);
            $s['spoken'] === 'screen' ? $screen[] = $s['id'] : $byVoice[] = $s['id'];
        }
        $this->assertSame(['welcome', 'look', 'colours', 'size', 'assistant', 'done'], $byVoice);
        // Who asks for a password or a passkey; start, find and restore ask for a code or a backup
        // password; accounts opens key pages; reach may show a tunnel token. None is spoken.
        foreach (['who', 'start', 'find', 'restore', 'accounts', 'reach', 'people', 'orgstart'] as $id) {
            $this->assertContains($id, $screen, $id.' is done on a screen');
        }
        $this->assertSame(['first start'], $def['spoken_names']);
    }
}
