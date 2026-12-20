<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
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
        // Wave V: the organization's audit record. The audit chain is a PostgreSQL statement; here an
        // append writes one plain row, so the test reads what was recorded.
        foreach (['org_audit_entries', 'audit_log', 'instance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        (require base_path('database/migrations/2027_01_25_100000_create_org_audit_entries.php'))->up();
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
        });
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                $seq = DB::table('audit_log')->insertGetId(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason], 'seq');

                return (new AuditEntry)->forceFill(['id' => $id, 'seq' => $seq, 'module' => $module, 'event' => $event, 'actor_user_id' => $actorId, 'rejected' => $rejected]);
            }
        });
        // The agent of an organization holds R-23. Everyone signed in holds R-01.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('organizations')->where('agent_user_id', $user->getKey())->exists() ? ['R-01', 'R-23'] : ['R-01'];
            }
        });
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

    /**
     * Wave V, W-0720: the whole done-when through the real doors. The agent files the staff
     * delegation form (F-ORG-011) for the credentials task. The staff member, not the agent, grants
     * another member use of a credential. The agent revokes the task with the same form, and the
     * staff member can no longer grant. Each grant and each revoke is an entry of the audit chain
     * and shows in the organization's audit record.
     */
    public function test_the_task_goes_through_staff_delegation_and_every_grant_and_revoke_is_in_the_audit_record(): void
    {
        [$agent, $staff, $m, $n] = [$this->user('agent@example.test'), $this->user('staff@example.test'), $this->user('mo@example.test'), $this->user('ned@example.test')];
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Repair Shop', 'agent_user_id' => $agent->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$staff, $m, $n] as $u) {
            $this->member($org, $u);
        }
        $value = implode('-', ['test', 'value', 'for', 'the', 'shop']);
        $this->actingAs($agent)->postJson('/connections/secrets', ['name' => 'mail', 'provider' => 'microsoft', 'value' => $value, 'organization_id' => $org])->assertCreated();
        $row = DB::table('user_secrets')->where('owner_type', 'organization')->where('owner_id', $org)->first();
        $access = app(CredentialAccess::class);

        // Before the task: the staff member cannot grant, and cannot give the task to anybody.
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $m->id, 'days' => 30])->assertStatus(422);
        $this->actingAs($staff)->post("/organizations/$org/delegations", ['grantee_user_id' => $staff->id, 'bucket' => 'credentials']);
        $this->assertSame(0, DB::table('org_staff_grants')->count(), 'only the agent delegates');

        // The agent grants the credentials task through staff delegation (F-ORG-011).
        $this->actingAs($agent)->post("/organizations/$org/delegations", ['grantee_user_id' => $staff->id, 'bucket' => 'credentials'])->assertRedirect();
        $task = DB::table('org_staff_grants')->where('organization_id', $org)->where('grantee_user_id', $staff->id)->where('task', 'credentials')->where('status', 'active')->first();
        $this->assertNotNull($task);
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-ORG-011')->where('event', 'organization.delegated')->where('rejected', false)->exists());

        // The staff member, not the agent, grants another member use of the credential.
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $m->id, 'days' => 30])->assertOk();
        $this->assertTrue($access->mayUse((string) $m->id, $row, 'connect'));
        $grant = DB::table('credential_grants')->where('credential_id', $row->id)->where('grantee_id', $m->id)->whereNull('revoked_at')->first();
        $this->assertSame((string) $staff->id, (string) $grant->granted_by);
        // A second grant, then the staff member takes it back.
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $n->id, 'days' => 5])->assertOk();
        $nGrant = DB::table('credential_grants')->where('credential_id', $row->id)->where('grantee_id', $n->id)->whereNull('revoked_at')->value('id');
        $this->actingAs($staff)->deleteJson("/organizations/$org/credential-grants/$nGrant")->assertOk();

        // The agent revokes the task with the same form. The staff member can no longer grant or take back.
        $this->actingAs($agent)->delete("/organizations/$org/delegations/{$task->id}")->assertRedirect();
        $this->assertSame('revoked', DB::table('org_staff_grants')->where('id', $task->id)->value('status'));
        $this->actingAs($staff)->postJson("/organizations/$org/credential-grants", ['credential_id' => $row->id, 'member_id' => $n->id, 'days' => 5])->assertStatus(422);
        $this->actingAs($staff)->deleteJson("/organizations/$org/credential-grants/{$grant->id}")->assertStatus(422);
        $this->assertFalse($access->mayUse((string) $n->id, $row, 'connect'));
        $this->assertTrue($access->mayUse((string) $m->id, $row, 'connect'), 'the grant made before stays');
        // After the task ended the staff member reads nothing of the section.
        $this->actingAs($staff)->getJson("/organizations/$org/credential-grants")->assertOk()->assertJsonPath('may_grant', false)->assertJsonPath('record', []);

        // The audit chain holds one entry for each act, and none holds the secret.
        $chain = DB::table('audit_log')->where('rejected', false)->orderBy('seq')->get();
        $this->assertSame(['organization.delegated', 'organization.credential_use_granted', 'organization.credential_use_granted',
            'organization.credential_use_withdrawn', 'organization.delegated'], $chain->pluck('event')->all());
        $this->assertStringNotContainsString($value, json_encode($chain));

        // The organization's audit record shows each grant and each revoke, newest first, with who did it and to whom.
        $record = $this->actingAs($agent)->getJson("/organizations/$org/credential-grants")->assertOk()->json('record');
        $this->assertSame(['task_revoked', 'credential_use_withdrawn', 'credential_use_granted', 'credential_use_granted', 'task_granted'], array_column($record, 'event'));
        $this->assertSame(['Agent', 'Staff', 'Staff', 'Staff', 'Agent'], array_column($record, 'actor'));
        $this->assertSame(['Staff', 'Ned', 'Ned', 'Mo', 'Staff'], array_column($record, 'subject'));
        $this->assertSame('credentials', $record[0]['task']);
        $this->assertSame('F-ORG-011', $record[4]['form']);
        $this->assertSame('mail', $record[2]['credential']);
        $this->assertSame('by a staff member with the credentials task', $record[2]['by']);
        // Each row of the record names its entry of the chain.
        $this->assertSame($chain->pluck('seq')->map(fn ($v) => (int) $v)->reverse()->values()->all(), array_column($record, 'audit_seq'));
        $this->assertStringNotContainsString($value, json_encode($record));

        // Another organization's agent reads none of it.
        $other = $this->user('other@example.test');
        DB::table('organizations')->insert(['id' => (string) Str::uuid(), 'name' => 'Other', 'agent_user_id' => $other->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($other)->getJson("/organizations/$org/credential-grants")->assertOk()->assertJsonPath('record', []);
    }
}
