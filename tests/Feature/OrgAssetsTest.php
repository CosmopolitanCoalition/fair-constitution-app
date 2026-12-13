<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Organizations\OrgAssets;
use App\Services\Sharing\Audience;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0603: an organization owns calendars, task lists, notes, files and media libraries.
 * An officer makes them, every current member sees them, a person who leaves loses sight at
 * once, and a sub-organization has a set of its own.
 * Runs on the sqlite fixture connection with small hand-made users and organization tables.
 */
class OrgAssetsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_24_100000_organizations_own_assets'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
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
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function key(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 't', ['calendar:read', 'calendar:write', 'tasks:read', 'tasks:write', 'notes:read', 'notes:write'])['key'], 'Accept' => 'application/json'];
    }

    /** An organization with this agent. Returns its id. */
    private function organization(string $name, User $agent, ?string $parentId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'parent_organization_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Makes the person an active member. Returns the id of the membership row. */
    private function join(string $organizationId, User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $organizationId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The officer makes one of each of the five kinds, with one event and one task. Returns the ids. */
    private function fill(User $officer, string $org, string $tag): array
    {
        $post = fn (array $d) => $this->actingAs($officer)->post("/organizations/$org/assets", $d, ['Accept' => 'application/json'])->assertOk();
        $post(['kind' => 'calendar', 'name' => "$tag meetings"]);
        $post(['kind' => 'task_list', 'name' => "$tag jobs"]);
        $post(['kind' => 'note', 'title' => "$tag rules", 'body' => "$tag door code is in the office"]);
        $post(['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent("$tag plan.pdf", str_repeat('x', 2048))]);
        $post(['kind' => 'media_library', 'name' => "$tag recordings"]);
        $ids = [
            'calendar' => (string) DB::table('personal_calendars')->where('organization_id', $org)->value('id'),
            'task_list' => (string) DB::table('task_projects')->where('organization_id', $org)->value('id'),
            'note' => (string) DB::table('personal_notes')->where('organization_id', $org)->value('id'),
            'file' => (string) DB::table('organization_files')->where('organization_id', $org)->whereNull('library_id')->value('id'),
            'media_library' => (string) DB::table('organization_media_libraries')->where('organization_id', $org)->value('id'),
        ];
        $this->actingAs($officer)->postJson("/organizations/$org/assets/calendar/{$ids['calendar']}/items",
            ['title' => "$tag board meeting", 'starts_at' => now()->addDays(10)->toIso8601String(), 'ends_at' => now()->addDays(10)->addHour()->toIso8601String(), 'location' => 'Hall'])->assertOk();
        $this->actingAs($officer)->postJson("/organizations/$org/assets/task_list/{$ids['task_list']}/items", ['title' => "$tag order chairs"])->assertOk();
        $this->actingAs($officer)->post("/organizations/$org/assets/media_library/{$ids['media_library']}/items",
            ['file' => UploadedFile::fake()->createWithContent("$tag talk.mp3", str_repeat('y', 1024))], ['Accept' => 'application/json'])->assertOk();

        return $ids;
    }

    public function test_an_officer_makes_the_five_kinds_and_the_organization_owns_them(): void
    {
        $agent = $this->person('ann@example.test');
        $staff = $this->person('sam@example.test');
        $member = $this->person('mia@example.test');
        $org = $this->organization('Rowing Club', $agent);
        $this->join($org, $member);

        // A member is not an officer. A person with the documents task is.
        $this->actingAs($member)->postJson("/organizations/$org/assets", ['kind' => 'calendar', 'name' => 'Nope'])->assertStatus(403);
        $this->actingAs($staff)->postJson("/organizations/$org/assets", ['kind' => 'calendar', 'name' => 'Nope'])->assertStatus(403);
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id, 'task' => 'documents',
            'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($staff)->postJson("/organizations/$org/assets", ['kind' => 'calendar', 'name' => 'Staff rota'])->assertOk()
            ->assertJsonPath('can_manage', true)->assertJsonPath('calendars.0.name', 'Staff rota');
        $this->actingAs($staff)->deleteJson("/organizations/$org/assets/calendar/".DB::table('personal_calendars')->where('organization_id', $org)->value('id'))->assertOk();
        $this->assertSame(0, DB::table('personal_calendars')->where('organization_id', $org)->count());

        $ids = $this->fill($agent, $org, 'Club');
        // The organization is the owner of each row. No person is.
        foreach (['personal_calendars', 'task_projects', 'personal_notes'] as $table) {
            $row = DB::table($table)->where('organization_id', $org)->first();
            $this->assertNotNull($row, $table);
            $this->assertNull($row->user_id, $table);
            $this->assertNull($row->household_id, $table);
        }
        $this->assertNull(DB::table('personal_events')->where('calendar_id', $ids['calendar'])->value('user_id'));
        $this->assertNull(DB::table('personal_tasks')->where('project_id', $ids['task_list'])->value('user_id'));
        $this->assertSame('organization', DB::table('personal_calendars')->where('id', $ids['calendar'])->value('source'));

        // A file of the wrong kind is refused, and a media library keeps sound and video only.
        $this->actingAs($agent)->post("/organizations/$org/assets", ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('run.exe', 'x')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($agent)->post("/organizations/$org/assets/media_library/{$ids['media_library']}/items",
            ['file' => UploadedFile::fake()->createWithContent('minutes.pdf', 'x')], ['Accept' => 'application/json'])->assertStatus(422);

        // The page section lists everything, for the officer and for the member.
        $view = $this->actingAs($member)->getJson("/organizations/$org/assets")->assertOk()->assertJsonPath('can_manage', false)->json();
        $this->assertSame('Rowing Club', $view['organization']['name']);
        $this->assertSame(['Club meetings'], array_column($view['calendars'], 'name'));
        $this->assertSame(['Club board meeting'], array_column($view['calendars'][0]['items'], 'title'));
        $this->assertSame(['Club jobs'], array_column($view['task_lists'], 'name'));
        $this->assertSame(['Club order chairs'], array_column($view['task_lists'][0]['items'], 'title'));
        $this->assertSame(['Club door code is in the office'], array_column($view['notes'], 'body'));
        $this->assertSame(['Club plan.pdf'], array_column($view['files'], 'name'));
        $this->assertSame(['Club recordings'], array_column($view['media_libraries'], 'name'));
        $this->assertSame(['Club talk.mp3'], array_column($view['media_libraries'][0]['items'], 'name'));
        // The member opens the file and plays the recording.
        $this->actingAs($member)->get($view['files'][0]['url'])->assertOk();
        $this->actingAs($member)->get($view['media_libraries'][0]['items'][0]['play_url'])->assertOk();
        // The member does not remove anything.
        $this->actingAs($member)->deleteJson("/organizations/$org/assets/note/{$ids['note']}")->assertStatus(403);
        $this->assertNull(DB::table('personal_notes')->where('id', $ids['note'])->value('deleted_at'));
    }

    public function test_a_member_sees_the_assets_in_the_normal_lists_and_a_person_who_is_not_a_member_is_refused(): void
    {
        $agent = $this->person('ann@example.test');
        $member = $this->person('mia@example.test');
        $stranger = $this->person('zed@example.test');
        $org = $this->organization('Rowing Club', $agent);
        $this->join($org, $member);
        $ids = $this->fill($agent, $org, 'Club');

        // A person who is not a member is refused everything.
        $this->actingAs($stranger)->getJson("/organizations/$org/assets")->assertStatus(403);
        $this->actingAs($stranger)->get("/organizations/$org/assets/files/{$ids['file']}")->assertStatus(403);
        $this->actingAs($stranger)->postJson("/organizations/$org/assets", ['kind' => 'note', 'body' => 'x'])->assertStatus(403);
        $this->actingAs($stranger)->deleteJson("/organizations/$org/assets/note/{$ids['note']}")->assertStatus(403);
        $this->assertSame([], $this->actingAs($stranger)->getJson('/organizations/assets/mine')->assertOk()->json('organizations'));
        // The member's own page of names says who owns what.
        $mine = $this->actingAs($member)->getJson('/organizations/assets/mine')->assertOk()->json();
        $this->assertSame([['id' => $org, 'name' => 'Rowing Club']], $mine['organizations']);
        $this->assertSame('Rowing Club', $mine['files'][0]['owner']);
        $this->assertSame('Rowing Club', $mine['media_libraries'][0]['owner']);

        $audience = app(Audience::class);
        foreach (['calendar', 'task_list', 'note'] as $kind) {
            $this->assertTrue($audience->may($member->id, $kind, $ids[$kind]), $kind);
            $this->assertTrue($audience->may($agent->id, $kind, $ids[$kind]), $kind);
            $this->assertFalse($audience->may($stranger->id, $kind, $ids[$kind]), $kind);
            $this->assertFalse($audience->may(null, $kind, $ids[$kind]), $kind);
            // Nobody opens an organization's item to other people one by one.
            $this->assertNotNull($audience->set($agent->id, $kind, $ids[$kind], [['ring' => 'public']]), $kind);
        }

        // The normal lists: the member reads the organization's rows beside their own, with the owner on each row.
        app('auth')->forgetGuards();
        [$km, $kz] = [$this->key($member), $this->key($stranger)];
        $this->postJson('/api/v1/notes', ['body' => 'My own note'], $km)->assertCreated();
        $calendars = $this->getJson('/api/v1/calendars', $km)->assertOk()->json('data');
        $this->assertSame([$org], array_values(array_filter(array_column($calendars, 'organization_id'))));
        $this->assertSame(['Club board meeting'], array_column($this->getJson('/api/v1/events', $km)->assertOk()->json('data'), 'title'));
        $this->assertSame(['Club jobs'], array_column($this->getJson('/api/v1/projects', $km)->assertOk()->json('data'), 'name'));
        $this->assertSame(['Club order chairs'], array_column($this->getJson('/api/v1/tasks', $km)->assertOk()->json('data'), 'title'));
        $notes = $this->getJson('/api/v1/notes', $km)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['My own note', 'Club door code is in the office'], array_column($notes, 'body'));
        $this->assertSame($org, collect($notes)->firstWhere('body', 'Club door code is in the office')['organization_id']);
        // A member reads. A member does not change the organization's rows through their own lists.
        $this->patchJson("/api/v1/notes/{$ids['note']}", ['body' => 'changed'], $km)->assertNotFound();
        $this->postJson('/api/v1/tasks', ['title' => 'Sneak', 'project_id' => $ids['task_list']], $km)->assertStatus(422);
        $this->postJson('/api/v1/events', ['title' => 'Sneak', 'starts_at' => '2030-02-01T09:00:00Z', 'ends_at' => '2030-02-01T10:00:00Z', 'calendar_id' => $ids['calendar']], $km)->assertNotFound();

        // The person who is not a member reads none of it.
        $this->assertSame([], $this->getJson('/api/v1/calendars', $kz)->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/events', $kz)->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/projects', $kz)->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/tasks', $kz)->assertOk()->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/notes', $kz)->assertOk()->json('data'));
    }

    public function test_a_person_who_leaves_loses_sight_at_once_and_so_does_an_officer_who_made_the_assets(): void
    {
        $agent = $this->person('ann@example.test');
        $next = $this->person('ned@example.test');
        $member = $this->person('mia@example.test');
        $org = $this->organization('Rowing Club', $agent);
        $membership = $this->join($org, $member);
        $ids = $this->fill($agent, $org, 'Club');
        $assets = app(OrgAssets::class);
        $audience = app(Audience::class);

        $this->actingAs($member)->getJson("/organizations/$org/assets")->assertOk();
        $this->assertSame([$ids['note']], $assets->readable($member->id, 'note'));

        // The member leaves. Nothing else changes.
        DB::table('org_memberships')->where('id', $membership)->update(['status' => 'ended']);
        $this->actingAs($member)->getJson("/organizations/$org/assets")->assertStatus(403);
        $this->actingAs($member)->get("/organizations/$org/assets/files/{$ids['file']}")->assertStatus(403);
        $this->assertSame([], $this->actingAs($member)->getJson('/organizations/assets/mine')->assertOk()->json('organizations'));
        foreach (['calendar', 'task_list', 'note'] as $kind) {
            $this->assertSame([], $assets->readable($member->id, $kind), $kind);
            $this->assertSame([], $audience->readable($member->id, $kind), $kind);
            $this->assertFalse($audience->may($member->id, $kind, $ids[$kind]), $kind);
        }

        // The agent who made every asset hands the organization on and is not a member. They lose sight too.
        DB::table('organizations')->where('id', $org)->update(['agent_user_id' => $next->id]);
        $this->actingAs($agent)->getJson("/organizations/$org/assets")->assertStatus(403);
        $this->actingAs($agent)->postJson("/organizations/$org/assets", ['kind' => 'note', 'body' => 'x'])->assertStatus(403);
        foreach (['calendar', 'task_list', 'note'] as $kind) {
            $this->assertFalse($audience->may($agent->id, $kind, $ids[$kind]), $kind);
        }
        $this->actingAs($next)->getJson("/organizations/$org/assets")->assertOk()->assertJsonPath('can_manage', true);

        // A dissolved organization shows its assets to nobody.
        DB::table('organizations')->where('id', $org)->update(['status' => 'dissolved']);
        $this->actingAs($next)->getJson("/organizations/$org/assets")->assertStatus(403);

        // The normal lists of the people who left are empty.
        app('auth')->forgetGuards();
        foreach ([$this->key($member), $this->key($agent)] as $key) {
            $this->assertSame([], $this->getJson('/api/v1/calendars', $key)->assertOk()->json('data'));
            $this->assertSame([], $this->getJson('/api/v1/events', $key)->assertOk()->json('data'));
            $this->assertSame([], $this->getJson('/api/v1/projects', $key)->assertOk()->json('data'));
            $this->assertSame([], $this->getJson('/api/v1/tasks', $key)->assertOk()->json('data'));
            $this->assertSame([], $this->getJson('/api/v1/notes', $key)->assertOk()->json('data'));
        }
    }

    public function test_a_sub_organization_owns_its_own_set(): void
    {
        $agent = $this->person('ann@example.test');
        $captain = $this->person('cal@example.test');
        $parentMember = $this->person('pam@example.test');
        $childMember = $this->person('kit@example.test');
        $parent = $this->organization('Rowing Club', $agent);
        $child = $this->organization('Junior Squad', $captain, $parent);
        $this->join($parent, $parentMember);
        $this->join($child, $childMember);
        $parentIds = $this->fill($agent, $parent, 'Club');
        $childIds = $this->fill($captain, $child, 'Squad');
        $assets = app(OrgAssets::class);

        // The two sets are separate rows.
        foreach ($parentIds as $kind => $id) {
            $this->assertNotSame($id, $childIds[$kind], $kind);
        }
        // An officer of the parent is not an officer of the sub-organization, and the other way round.
        $this->actingAs($agent)->postJson("/organizations/$child/assets", ['kind' => 'note', 'body' => 'x'])->assertStatus(403);
        $this->actingAs($captain)->postJson("/organizations/$parent/assets", ['kind' => 'note', 'body' => 'x'])->assertStatus(403);
        $this->actingAs($agent)->deleteJson("/organizations/$parent/assets/note/{$childIds['note']}")->assertStatus(422);
        $this->assertNull(DB::table('personal_notes')->where('id', $childIds['note'])->value('deleted_at'));

        // A member of the parent sees the parent's set and not the sub-organization's.
        $this->actingAs($parentMember)->getJson("/organizations/$child/assets")->assertStatus(403);
        $this->actingAs($parentMember)->get("/organizations/$child/assets/files/{$childIds['file']}")->assertStatus(403);
        // A file is found under its own organization only.
        $this->actingAs($parentMember)->get("/organizations/$parent/assets/files/{$childIds['file']}")->assertNotFound();
        $this->assertSame([$parentIds['note']], $assets->readable($parentMember->id, 'note'));
        $this->assertSame([$childIds['note']], $assets->readable($childMember->id, 'note'));
        $view = $this->actingAs($childMember)->getJson("/organizations/$child/assets")->assertOk()->json();
        $this->assertSame(['Squad meetings'], array_column($view['calendars'], 'name'));
        $this->assertSame(['Squad plan.pdf'], array_column($view['files'], 'name'));
        $this->actingAs($childMember)->getJson("/organizations/$parent/assets")->assertStatus(403);

        // A person who joins both sees both.
        $this->join($child, $parentMember);
        $this->assertEqualsCanonicalizing([$parentIds['note'], $childIds['note']], $assets->readable($parentMember->id, 'note'));
        $this->actingAs($parentMember)->getJson("/organizations/$child/assets")->assertOk();

        // Removing the sub-organization's calendar leaves the parent's calendar and its event.
        $this->actingAs($captain)->deleteJson("/organizations/$child/assets/calendar/{$childIds['calendar']}")->assertOk();
        $this->assertSame(0, DB::table('personal_events')->where('calendar_id', $childIds['calendar'])->count());
        $this->assertSame(1, DB::table('personal_events')->where('calendar_id', $parentIds['calendar'])->count());
    }
}
