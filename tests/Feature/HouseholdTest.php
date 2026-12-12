<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Households: a person's own household, invitations, roles, and what members share.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class HouseholdTest extends TestCase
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function key(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 't', ['calendar:read', 'calendar:write', 'tasks:read', 'tasks:write', 'notes:read', 'notes:write'])['key'], 'Accept' => 'application/json'];
    }

    /** Head $a with $b joined in the given role. Returns the household id. */
    private function pair(User $a, User $b, string $role = 'adult'): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => strtoupper($b->email), 'role' => $role, 'relationship' => 'partner'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    public function test_a_person_gets_one_household_of_their_own_and_only_the_head_invites(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $svc = app(Households::class);
        $this->assertSame($svc->home($a->id)->id, $svc->home($a->id)->id);
        $this->assertSame('Ann household', $svc->home($a->id)->name);
        $hid = $svc->home($a->id)->id;

        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => 'nobody@example.test', 'role' => 'adult'])->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        // An invitation gives nothing until it is accepted.
        $this->assertSame([], array_values(array_intersect($svc->ids($b->id), [$hid])));
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $view = $this->actingAs($b)->postJson("/household/$hid/respond", ['accept' => true])->assertOk()->json();
        $joined = collect($view['households'])->firstWhere('id', $hid);
        $this->assertSame('adult', $joined['my_role']);
        $this->assertNull($joined['members'][0]['email'], 'Only the head sees email addresses.');
        // A member who is not the head still cannot invite. A stranger cannot answer an invitation they do not have.
        $this->actingAs($b)->postJson("/household/$hid/invite", ['email' => $c->email, 'role' => 'adult'])->assertStatus(422);
        $this->actingAs($c)->postJson("/household/$hid/respond", ['accept' => true])->assertNotFound();
        // The only head cannot leave or step down. A member leaves freely.
        $this->actingAs($a)->deleteJson("/household/$hid/members/{$a->id}")->assertStatus(422);
        $this->actingAs($a)->postJson("/household/$hid/members/{$a->id}", ['role' => 'adult'])->assertStatus(422);
        $this->actingAs($b)->deleteJson("/household/$hid/members/{$b->id}")->assertOk();
        $this->assertNotContains($hid, $svc->ids($b->id));
    }

    public function test_members_share_a_calendar_a_task_list_and_notes_and_nothing_else(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $hid = $this->pair($a, $b);
        $this->actingAs($a)->postJson("/household/$hid/spaces", ['kind' => 'calendar', 'name' => 'Family'])->assertOk();
        $this->actingAs($b)->postJson("/household/$hid/spaces", ['kind' => 'tasks', 'name' => 'Chores'])->assertOk();
        $cal = DB::table('personal_calendars')->where('household_id', $hid)->value('id');
        $list = DB::table('task_projects')->where('household_id', $hid)->value('id');
        app('auth')->forgetGuards();
        [$ka, $kb, $kc] = [$this->key($a), $this->key($b), $this->key($c)];

        // Ann's private event and task stay hers.
        $this->postJson('/api/v1/events', ['title' => 'Private', 'starts_at' => '2027-01-05T09:00:00Z', 'ends_at' => '2027-01-05T10:00:00Z'], $ka)->assertCreated();
        $this->postJson('/api/v1/tasks', ['title' => 'Mine'], $ka)->assertCreated();
        $shared = $this->postJson('/api/v1/events', ['title' => 'Dinner', 'starts_at' => '2027-01-06T18:00:00Z', 'ends_at' => '2027-01-06T19:00:00Z', 'calendar_id' => $cal], $ka)->assertCreated()->json('data.id');
        $task = $this->postJson('/api/v1/tasks', ['title' => 'Bins', 'project_id' => $list], $ka)->assertCreated()->json('data.id');
        $note = $this->postJson('/api/v1/notes', ['body' => 'Wi-Fi name is on the fridge', 'household_id' => $hid], $ka)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/notes', ['body' => 'Private note'], $ka)->assertCreated();

        $this->assertSame(['Dinner'], array_column($this->getJson('/api/v1/events', $kb)->assertOk()->json('data'), 'title'));
        $this->assertSame(['Bins'], array_column($this->getJson('/api/v1/tasks', $kb)->assertOk()->json('data'), 'title'));
        $this->assertSame(['Wi-Fi name is on the fridge'], array_column($this->getJson('/api/v1/notes', $kb)->assertOk()->json('data'), 'body'));
        $this->assertSame(['Family'], array_column($this->getJson('/api/v1/calendars', $kb)->assertOk()->json('data'), 'name'));
        // Bo changes what is shared.
        $this->patchJson("/api/v1/tasks/$task", ['status' => 'done'], $kb)->assertOk();
        $this->patchJson("/api/v1/events/$shared", ['title' => 'Dinner at 6'], $kb)->assertOk();
        $this->patchJson("/api/v1/notes/$note", ['body' => 'Wi-Fi name changed'], $kb)->assertOk();
        // A person outside the household sees and changes nothing.
        $this->assertSame([], $this->getJson('/api/v1/events', $kc)->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/notes', $kc)->json('data'));
        $this->patchJson("/api/v1/tasks/$task", ['status' => 'open'], $kc)->assertNotFound();
        $this->postJson('/api/v1/events', ['title' => 'X', 'starts_at' => '2027-01-07T18:00:00Z', 'ends_at' => '2027-01-07T19:00:00Z', 'calendar_id' => $cal], $kc)->assertNotFound();
        $this->postJson('/api/v1/notes', ['body' => 'x', 'household_id' => $hid], $kc)->assertStatus(422);
        // After Bo leaves, the shared items are gone from his view.
        app(Households::class)->remove($b->id, $hid, $b->id);
        $this->assertSame([], $this->getJson('/api/v1/events', $kb)->json('data'));
        $this->assertSame([], $this->getJson('/api/v1/notes', $kb)->json('data'));
    }

    public function test_a_guest_reads_and_does_not_write(): void
    {
        $a = $this->user('ann@example.test');
        $g = $this->user('gus@example.test');
        $hid = $this->pair($a, $g, 'guest');
        $this->actingAs($a)->postJson("/household/$hid/spaces", ['kind' => 'tasks', 'name' => 'Chores'])->assertOk();
        $this->actingAs($g)->postJson("/household/$hid/spaces", ['kind' => 'calendar', 'name' => 'Nope'])->assertStatus(422);
        $list = DB::table('task_projects')->where('household_id', $hid)->value('id');
        app('auth')->forgetGuards();
        $task = $this->postJson('/api/v1/tasks', ['title' => 'Bins', 'project_id' => $list], $this->key($a))->assertCreated()->json('data.id');
        $kg = $this->key($g);
        $this->assertSame(['Bins'], array_column($this->getJson('/api/v1/tasks', $kg)->json('data'), 'title'));
        $this->patchJson("/api/v1/tasks/$task", ['status' => 'done'], $kg)->assertNotFound();
        $this->postJson('/api/v1/tasks', ['title' => 'Mine', 'project_id' => $list], $kg)->assertStatus(422);
        $this->postJson('/api/v1/notes', ['body' => 'x', 'household_id' => $hid], $kg)->assertStatus(422);
    }
}
