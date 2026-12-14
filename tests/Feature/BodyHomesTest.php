<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Bodies\BodyMenu;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane body-homes (W-0624): one menu entry for each household and each organization of a person,
 * and the home page of each body. The entries are kept in the cache per person and follow a
 * change of membership. Runs on the sqlite fixture connection with small hand-made tables.
 */
class BodyHomesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the belonging rule reads.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('kind')->default('member');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(string $name, ?User $agent = null): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent?->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $organizationId, User $u, string $kind = 'member'): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $organizationId, 'user_id' => $u->id, 'kind' => $kind, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A person in two households and three organizations: as officer, as member, and by a staff task. */
    private function busyPerson(): array
    {
        $ann = $this->person('ann@example.test');
        $svc = app(Households::class);
        $home = (string) $svc->home($ann->id)->id;
        $cabin = (string) $svc->create($ann->id, 'Cabin')->id;
        $choir = $this->organization('Choir', $ann);
        $club = $this->organization('Club');
        $this->join($club, $ann);
        $shop = $this->organization('Shop');
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $shop, 'grantee_user_id' => $ann->id, 'task' => 'documents', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return [$ann, $home, $cabin, $choir, $club, $shop];
    }

    public function test_a_person_in_two_households_and_three_organizations_gets_five_entries(): void
    {
        [$ann, $home, $cabin, $choir, $club, $shop] = $this->busyPerson();
        // An organization she does not belong to, and a household she was only invited to, give no entry.
        $this->organization('Other');
        $bo = $this->person('bo@example.test');
        $bosHome = (string) app(Households::class)->home($bo->id)->id;
        app(Households::class)->invite($bo->id, $bosHome, $ann->email, 'adult', null);

        $menu = app(BodyMenu::class)->forPerson($ann->id);
        // Two households made in the same second may come in either order.
        $this->assertEqualsCanonicalizing([$home, $cabin], array_column($menu['households'], 'id'));
        $this->assertSame(['Choir', 'Club', 'Shop'], array_column($menu['organizations'], 'name'));
        $this->assertSame([$choir, $club, $shop], array_column($menu['organizations'], 'id'));
        $this->assertFalse($menu['households_more']);
        $this->assertFalse($menu['organizations_more']);
        // The same entries as data, for a signed-in person.
        $this->actingAs($ann)->getJson('/homes/menu')->assertOk()->assertJsonPath('organizations.2.name', 'Shop')->assertJsonCount(2, 'households');
    }

    public function test_a_stranger_gets_no_entries_and_no_home(): void
    {
        [$ann, $home, , $choir] = $this->busyPerson();
        $cy = $this->person('cy@example.test');

        $menu = app(BodyMenu::class)->forPerson($cy->id);
        $this->assertSame([], $menu['households'], 'Reading the menu never makes a household.');
        $this->assertSame([], $menu['organizations']);
        $this->assertSame(0, DB::table('household_members')->where('user_id', $cy->id)->count());

        $this->actingAs($cy)->getJson("/household/$home/home")->assertNotFound();
        $this->actingAs($cy)->getJson("/organizations/$choir/members")->assertNotFound();
        $this->actingAs($cy)->getJson('/homes/menu')->assertOk()->assertJsonCount(0, 'organizations');
        // A guest has no menu at all.
        app('auth')->forgetGuards();
        $this->getJson('/homes/menu')->assertUnauthorized();
    }

    public function test_the_home_shows_only_what_the_person_may_read(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $svc = app(Households::class);
        $hid = (string) $svc->home($ann->id)->id;
        $svc->invite($ann->id, $hid, $bo->email, 'guest', null);
        $svc->respond($bo->id, $hid, true);
        $this->assertNull($svc->addSpace($ann->id, $hid, 'calendar', 'Family'));
        $this->assertNull($svc->addSpace($ann->id, $hid, 'tasks', 'Chores'));
        $cal = (string) DB::table('personal_calendars')->where('household_id', $hid)->value('id');
        $list = (string) DB::table('task_projects')->where('household_id', $hid)->value('id');
        $own = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $own, 'user_id' => $ann->id, 'name' => 'Ann only', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        $event = fn (string $calendar, string $title) => DB::table('personal_events')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'calendar_id' => $calendar, 'title' => $title,
            'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        $event($cal, 'Dinner');
        $event($own, 'Doctor');
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'project_id' => $list, 'title' => 'Bins', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'project_id' => null, 'title' => 'Private task', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $note = fn (?string $household, string $body) => DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'household_id' => $household,
            'section' => 'note', 'body' => $body, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $note($hid, 'Wi-Fi name is on the fridge');
        $note(null, 'Private note');

        // A guest member reads what the household holds, and nothing that is Ann's alone.
        $view = $this->actingAs($bo)->getJson("/household/$hid/home")->assertOk()->json();
        $this->assertSame(['Family'], array_column($view['calendars'], 'name'));
        $this->assertSame(['Dinner'], array_column($view['calendars'][0]['items'], 'title'));
        $this->assertSame(['Bins'], array_column($view['task_lists'][0]['items'], 'title'));
        $this->assertSame(['Wi-Fi name is on the fridge'], array_column($view['notes'], 'body'));
        $this->assertStringNotContainsString('Doctor', json_encode($view));
        $this->assertStringNotContainsString('Private', json_encode($view));

        // A person who left reads nothing.
        $this->assertNull($svc->remove($bo->id, $hid, $bo->id));
        $this->actingAs($bo)->getJson("/household/$hid/home")->assertNotFound();

        // The members of an organization show to a person who belongs, with the officer marked.
        $org = $this->organization('Choir', $ann);
        $this->join($org, $bo, 'partner');
        $members = $this->actingAs($bo)->getJson("/organizations/$org/members")->assertOk()->json('members');
        $this->assertEqualsCanonicalizing(['Ann', 'Bo'], array_column($members, 'name'));
        $this->assertTrue(collect($members)->firstWhere('name', 'Ann')['agent']);
        $this->assertSame('partner', collect($members)->firstWhere('name', 'Bo')['kind']);
        $this->assertTrue(collect($members)->firstWhere('name', 'Bo')['me']);
    }

    public function test_the_kept_entries_follow_a_membership_change(): void
    {
        [$ann, $home, $cabin, , $club] = $this->busyPerson();
        $menu = app(BodyMenu::class);
        $this->assertCount(2, $menu->forPerson($ann->id)['households']);

        // A second read with no change comes from the cache: no membership table is read.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $menu->forPerson($ann->id);
        $reads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains((string) $q['query'], 'household_members') || str_contains((string) $q['query'], 'org_memberships'));
        $this->assertCount(0, $reads, 'The entries were read from the tables again with no change.');
        DB::disableQueryLog();

        // A new household shows at once.
        $this->actingAs($ann)->postJson('/household', ['name' => 'Flat'])->assertOk();
        $this->assertEqualsCanonicalizing(['Ann household', 'Cabin', 'Flat'], array_column($menu->forPerson($ann->id)['households'], 'name'));

        // Leaving an organization takes its entry away at once, wherever the write is made.
        DB::table('org_memberships')->where('organization_id', $club)->where('user_id', $ann->id)->update(['status' => 'ended', 'updated_at' => now()]);
        $this->assertSame(['Choir', 'Shop'], array_column($menu->forPerson($ann->id)['organizations'], 'name'));

        // A write inside a transaction drops the entries again after the commit.
        DB::transaction(function () use ($club, $ann, $menu) {
            $this->join($club, $ann);
            $menu->forPerson($ann->id);
        });
        $this->assertSame(['Choir', 'Club', 'Shop'], array_column($menu->forPerson($ann->id)['organizations'], 'name'));

        // More than the menu shows: the menu keeps the first ones and says there are more.
        for ($i = 0; $i < BodyMenu::LIMIT; $i++) {
            $this->join($this->organization('Team '.$i), $ann);
        }
        $after = $menu->forPerson($ann->id);
        $this->assertCount(BodyMenu::LIMIT, $after['organizations']);
        $this->assertTrue($after['organizations_more']);
        $this->assertSame(['Choir', 'Club', 'Shop', 'Team 0', 'Team 1'], array_column($after['organizations'], 'name'));
        $this->assertContains($cabin, array_column($after['households'], 'id'));
    }

    public function test_the_page_of_every_organization_lists_them_all(): void
    {
        [$ann] = $this->busyPerson();
        $this->actingAs($ann)->get('/organizations/mine')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Organizations/Mine')
            ->where('organizations.0.name', 'Choir')->where('organizations.0.officer', true)
            ->where('organizations.1.name', 'Club')->where('organizations.2.name', 'Shop')->has('organizations', 3));
    }
}
