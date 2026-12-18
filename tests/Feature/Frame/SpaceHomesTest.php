<?php

namespace Tests\Feature\Frame;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane F1 (the one frame): the space homes and Accounts and keys render for a plain member and
 * for the owner of the box. A person reads every page; the owner also gets the rows of the box.
 * Runs on the sqlite fixture connection with hand-made tables. Tables the pages read that are
 * not made here (elections, jurisdictions, payments, the notifier) read as empty.
 */
class SpaceHomesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['user_integrations', 'user_secrets', 'home_room_devices', 'home_rooms', 'household_members', 'households', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('type')->default('informal');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('kind')->default('member');
            $t->string('status')->default('active');
            $t->timestampTz('applied_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('households', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('created_by');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('household_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('household_id');
            $t->uuid('user_id');
            $t->string('role')->default('adult');
            $t->string('status')->default('active');
            $t->timestampsTz();
        });
        Schema::create('home_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('household_id');
            $t->string('name');
            $t->string('quiet_from')->nullable();
            $t->string('quiet_to')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('home_room_devices', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('room_id');
            $t->uuid('household_id');
            $t->string('kind');
            $t->timestampsTz();
        });
        Schema::create('user_secrets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->string('name');
            $t->string('provider')->nullable();
            $t->string('owner_type')->default('user');
            $t->string('owner_id')->nullable();
            $t->string('kind')->default('api_key');
            $t->timestampsTz();
        });
        Schema::create('user_integrations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider');
            $t->text('config')->nullable();
            $t->uuid('secret_id')->nullable();
            $t->boolean('enabled')->default(true);
            $t->string('last_status')->nullable();
            $t->string('last_message')->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')).' Test', 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A household with one room, the member in it, and an organization the member belongs to. */
    private function world(User $member): array
    {
        $hh = (string) Str::uuid();
        DB::table('households')->insert(['id' => $hh, 'name' => 'Test household', 'created_by' => $member->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hh, 'user_id' => $member->id, 'role' => 'head', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $room = (string) Str::uuid();
        DB::table('home_rooms')->insert(['id' => $room, 'household_id' => $hh, 'name' => 'Test room', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('home_room_devices')->insert(['id' => (string) Str::uuid(), 'room_id' => $room, 'household_id' => $hh, 'kind' => 'screen', 'created_at' => now(), 'updated_at' => now()]);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Test co-op', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'status' => 'active', 'applied_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $member->id, 'provider' => 'home_assistant', 'config' => '{}',
            'enabled' => true, 'last_status' => 'failed', 'last_message' => 'Token expired', 'created_at' => now(), 'updated_at' => now()]);

        return ['household' => $hh, 'room' => $room, 'organization' => $org];
    }

    public function test_each_space_home_renders_for_a_member_and_for_the_owner(): void
    {
        $member = $this->person('member@example.test');
        $owner = $this->person('owner@example.test', true);
        $this->world($member);

        foreach ([$member, $owner] as $who) {
            $this->actingAs($who)->get('/spaces/household')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/HouseholdHome', false)
                ->has('households')->has('people')->has('rooms')->has('accounts'));
            $this->actingAs($who)->get('/spaces/organizations')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/OrganizationsHome', false)
                ->has('organizations')->has('requests')->has('roles'));
            $this->actingAs($who)->get('/spaces/community')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/CommunityHome', false)
                ->has('places')->has('offices')->has('elections'));
            $this->actingAs($who)->get('/spaces/box')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/BoxHome', false)
                ->where('is_owner', (bool) $who->is_operator)->has('box')->has('people')
                // Lane F2: the box setup count comes from SetupProgress, the one owner; the old stamp flag is gone.
                ->missing('box.setup_complete')
                ->where('setup', fn ($setup) => $who->is_operator ? ($setup === null || (isset($setup['closed'], $setup['total']) && array_key_exists('done', (array) $setup))) : $setup === null));
            $this->actingAs($who)->get('/spaces/box/setup')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/BoxSetup', false));
        }
    }

    public function test_the_household_home_shows_the_real_household_and_nothing_made_up(): void
    {
        $member = $this->person('member@example.test');
        $this->world($member);
        $this->actingAs($member)->get('/spaces/household')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('current.name', 'Test household')
            ->has('people', 1)->where('people.0.role', 'head')
            ->has('rooms', 1)->where('rooms.0.name', 'Test room')->where('rooms.0.devices', 1));

        $alone = $this->person('alone@example.test');
        $this->actingAs($alone)->get('/spaces/household')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('current', null)->has('people', 0)->has('rooms', 0));
    }

    public function test_the_organizations_home_lists_the_member_organizations(): void
    {
        $member = $this->person('member@example.test');
        $this->world($member);
        $this->actingAs($member)->get('/spaces/organizations')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('organizations', 1)->where('organizations.0.name', 'Test co-op')->where('organizations.0.members', 1));
    }

    public function test_accounts_and_keys_renders_for_a_member_and_for_the_owner(): void
    {
        $member = $this->person('member@example.test');
        $owner = $this->person('owner@example.test', true);
        $this->world($member);

        $this->actingAs($member)->get('/keys')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Frame/AccountsKeys', false)
            ->where('is_owner', false)->where('filter', 'all')->has('addable')
            ->where('rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === 'svc:home_assistant' && $r['state'] === 'needs' && $r['owner'] === 'me'
                && $r['href'] === '/connections/services/home_assistant/setup')
                && collect($rows)->doesntContain(fn ($r) => $r['owner'] === 'box')));

        // A member asking for the box rows gets the full list, never the box rows.
        $this->actingAs($member)->get('/keys?owner=box')->assertOk()->assertInertia(fn (Assert $p) => $p->where('filter', 'all'));

        $this->actingAs($owner)->get('/keys?owner=box')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('is_owner', true)->where('filter', 'box')
            ->where('rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['owner'] === 'box')));
    }

    public function test_no_row_carries_a_secret(): void
    {
        $member = $this->person('member@example.test');
        $this->world($member);
        $res = $this->actingAs($member)->get('/keys')->assertOk();
        $rows = $res->viewData('page')['props']['rows'];
        foreach ($rows as $row) {
            $this->assertSame(['id', 'kind', 'name', 'detail', 'owner', 'owner_label', 'state', 'href'], array_keys($row));
        }
    }

    public function test_the_notices_name_the_account_that_needs_the_person(): void
    {
        $member = $this->person('member@example.test');
        $this->world($member);
        $this->actingAs($member)->getJson('/frame/notices')->assertOk()
            ->assertJsonPath('notice.id', 'svc:home_assistant')->assertJsonPath('needs', 1)->assertJsonStructure(['notice', 'needs', 'items']);
    }
}
