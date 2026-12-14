<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * household-rules lane (W-0720): a member who holds the credentials task grants another member the
 * use of an organization credential. The member uses it and never sees it. The staff member cannot
 * reveal, move or remove it. A member without the task cannot grant. After the task ends, the grants
 * made stay and no new one is possible. The agent sees every grant and who made it.
 * Runs on the sqlite fixture connection.
 */
class OrgCredentialGrantsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'org_staff_grants', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_09_13_190000_org_staff_grants'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw-correct'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function member(string $orgId, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function task(string $orgId, User $agent, User $to): string
    {
        $id = (string) Str::uuid();
        DB::table('org_staff_grants')->insert(['id' => $id, 'organization_id' => $orgId, 'grantee_user_id' => $to->id, 'task' => 'credentials', 'status' => 'active',
            'granted_by_user_id' => $agent->id, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_a_staff_member_with_the_credentials_task_grants_use_and_the_task_ending_stops_new_grants(): void
    {
        [$agent, $staff, $m, $n, $o] = [$this->user('agent@example.test'), $this->user('staff@example.test'), $this->user('mo@example.test'),
            $this->user('ned@example.test'), $this->user('ola@example.test')];
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Repair Shop', 'agent_user_id' => $agent->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$staff, $m, $n, $o] as $u) {
            $this->member($org, $u);
        }
        // The agent stores a credential the organization owns. Built from pieces, so it reads as no real key.
        $value = implode('-', ['test', 'value', 'for', 'the', 'shop']);
        $this->actingAs($agent)->postJson('/connections/secrets', ['name' => 'mail', 'provider' => 'microsoft', 'value' => $value, 'organization_id' => $org])->assertCreated();
        $row = DB::table('user_secrets')->where('owner_type', 'organization')->where('owner_id', $org)->first();
        $this->assertNotNull($row);
        $taskId = $this->task($org, $agent, $staff);
        $access = app(CredentialAccess::class);

        // A member without the task cannot grant.
        $this->actingAs($o)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $m->id, 'days' => 30])->assertStatus(422);
        $this->assertFalse($access->mayUse((string) $m->id, $row, 'connect'));

        // The staff member grants use with named uses and an end time. The member then uses it.
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $m->id, 'days' => 30, 'uses' => ['routines']])->assertOk();
        $this->assertTrue($access->mayUse((string) $m->id, $row, 'connect'));
        $this->assertTrue($access->mayUse((string) $m->id, $row, 'routines'));
        $this->assertFalse($access->mayUse((string) $m->id, $row, 'assistant_tools'));
        $this->assertSame($value, $access->open((string) $m->id, $row, 'connect'));
        $grant = DB::table('credential_grants')->where('credential_id', $row->id)->where('grantee_id', $m->id)->whereNull('revoked_at')->first();
        $this->assertSame((string) $staff->id, (string) $grant->granted_by);
        $this->assertNotNull($grant->expires_at);
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $row->id)->where('use', 'grant')->where('actor_id', $staff->id)->exists());

        // The staff member never reveals, moves or removes the credential. That stays with the agent.
        $this->actingAs($staff)->postJson("/connections/secrets/{$row->id}/reveal", ['password' => 'pw-correct'])->assertNotFound();
        $this->actingAs($staff)->postJson("/connections/secrets/{$row->id}/transfer", ['email' => 'staff@example.test'])->assertNotFound();
        $this->actingAs($staff)->deleteJson("/connections/secrets/{$row->id}")->assertNotFound();
        $this->assertTrue(DB::table('user_secrets')->where('id', $row->id)->exists());
        // The section never carries the secret.
        $view = $this->actingAs($staff)->getJson("/organizations/$org/credential-grants")->assertOk();
        $this->assertStringNotContainsString($value, $view->getContent());

        // The staff member withdraws a grant they made.
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $n->id, 'days' => 5])->assertOk();
        $nGrant = DB::table('credential_grants')->where('credential_id', $row->id)->where('grantee_id', $n->id)->whereNull('revoked_at')->value('id');
        $this->actingAs($staff)->deleteJson("/organizations/$org/credential-grants/$nGrant")->assertOk();
        $this->assertFalse($access->mayUse((string) $n->id, $row, 'connect'));

        // The task ends. The grant made stays. No new grant is possible.
        DB::table('org_staff_grants')->where('id', $taskId)->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $n->id, 'days' => 5])->assertStatus(422);
        $this->assertFalse($access->mayUse((string) $n->id, $row, 'connect'));
        $this->assertTrue($access->mayUse((string) $m->id, $row, 'connect'), 'the grant made before stays');

        // The agent sees every grant and who made it.
        $agentView = $this->actingAs($agent)->getJson("/organizations/$org/credential-grants")->assertOk();
        $this->assertTrue($agentView->json('is_agent'));
        $rows = collect($agentView->json('grants'));
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($g) => $g['granted_by'] === 'Staff' && $g['by_agent'] === false));
        $this->assertSame(1, $rows->where('active', true)->count());
    }
}
