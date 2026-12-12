<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Owned credentials: the owner controls, a grant gives use without sight, a transfer needs acceptance, every use is logged. */
class OwnedCredentialsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users'] as $table) {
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
        (require base_path('database/migrations/2026_11_02_120000_create_personal_workspace_tables.php'))->up();
        (require base_path('database/migrations/2026_12_12_140000_owned_credentials.php'))->up();
        (require base_path('database/migrations/2026_12_12_160000_signin_providers_and_two_factor.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function store(User $u, string $name = 'graph', ?string $org = null): object
    {
        $this->actingAs($u)->postJson('/connections/secrets', ['name' => $name, 'provider' => 'microsoft', 'value' => 'client-secret-123456', 'organization_id' => $org])->assertCreated();

        return DB::table('user_secrets')->where('user_id', $u->id)->where('name', $name)->first();
    }

    public function test_a_new_secret_is_sealed_by_the_envelope_and_opens_for_its_owner(): void
    {
        $a = $this->user('a@example.test');
        $row = $this->store($a);
        $this->assertStringStartsWith('v2.', $row->ciphertext);
        $this->assertNotEmpty($row->wrapped_key);
        $this->assertSame('user', $row->owner_type);
        $this->assertSame((string) $a->id, (string) $row->owner_id);
        $this->assertSame('client-secret-123456', CredentialVault::open($row));
        $this->postJson("/connections/secrets/{$row->id}/reveal", ['password' => 'pw-correct'])->assertOk()->assertJsonPath('value', 'client-secret-123456');
    }

    public function test_a_grant_gives_use_but_never_sight_and_ends_when_revoked(): void
    {
        $a = $this->user('a@example.test');
        $b = $this->user('b@example.test');
        $row = $this->store($a);
        $access = app(CredentialAccess::class);
        $this->assertNull($access->open((string) $b->id, $row, 'connect'), 'no grant, no use');

        $this->actingAs($a)->postJson("/connections/secrets/{$row->id}/grants", ['email' => 'b@example.test'])->assertCreated();
        $this->assertSame('client-secret-123456', $access->open((string) $b->id, $row, 'connect'));
        $this->assertTrue($access->usableBy((string) $b->id)->contains('id', $row->id));

        // The grantee cannot reveal, share, transfer or delete it.
        $this->actingAs($b)->postJson("/connections/secrets/{$row->id}/reveal", ['password' => 'pw-correct'])->assertNotFound();
        $this->actingAs($b)->postJson("/connections/secrets/{$row->id}/grants", ['email' => 'a@example.test'])->assertNotFound();
        $this->actingAs($b)->postJson("/connections/secrets/{$row->id}/transfer", ['email' => 'b@example.test'])->assertNotFound();
        $this->actingAs($b)->deleteJson("/connections/secrets/{$row->id}")->assertNotFound();
        $this->actingAs($b)->getJson("/connections/secrets/{$row->id}/access")->assertNotFound();

        $list = $this->actingAs($a)->getJson("/connections/secrets/{$row->id}/access")->assertOk();
        $this->assertStringNotContainsString('client-secret', $list->getContent());
        $grantId = $list->json('grants.0.id');
        $this->deleteJson("/connections/secrets/{$row->id}/grants/$grantId")->assertNoContent();
        $this->assertNull($access->open((string) $b->id, $row, 'connect'), 'a revoked grant refuses at once');
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $row->id)->where('outcome', 'refused')->exists());
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $row->id)->where('use', 'grant')->exists());
    }

    public function test_an_expired_grant_refuses(): void
    {
        $a = $this->user('a@example.test');
        $b = $this->user('b@example.test');
        $row = $this->store($a);
        $this->actingAs($a)->postJson("/connections/secrets/{$row->id}/grants", ['email' => 'b@example.test', 'days' => 1])->assertCreated();
        DB::table('credential_grants')->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse(app(CredentialAccess::class)->mayUse((string) $b->id, $row, 'connect'));
    }

    public function test_a_transfer_needs_acceptance_then_moves_control_and_ends_every_grant(): void
    {
        $a = $this->user('a@example.test');
        $b = $this->user('b@example.test');
        $c = $this->user('c@example.test');
        $row = $this->store($a);
        $this->actingAs($a)->postJson("/connections/secrets/{$row->id}/grants", ['email' => 'c@example.test'])->assertCreated();
        $this->actingAs($a)->postJson("/connections/secrets/{$row->id}/transfer", ['email' => 'b@example.test'])->assertNoContent();

        $access = app(CredentialAccess::class);
        $this->assertTrue($access->manages((string) $a->id, DB::table('user_secrets')->find($row->id)), 'an offer changes nothing');
        $this->actingAs($c)->postJson("/connections/secrets/{$row->id}/transfer/accept")->assertNotFound();
        $this->actingAs($b)->postJson("/connections/secrets/{$row->id}/transfer/accept")->assertNoContent();

        $after = DB::table('user_secrets')->find($row->id);
        $this->assertTrue($access->manages((string) $b->id, $after));
        $this->assertFalse($access->manages((string) $a->id, $after));
        $this->assertFalse($access->mayUse((string) $c->id, $after, 'connect'), 'the former owner\'s grants end');
        $this->assertSame('client-secret-123456', CredentialVault::open($after));
        $this->assertSame($row->ciphertext, $after->ciphertext, 'only the data key is re-wrapped');
        $this->actingAs($a)->postJson("/connections/secrets/{$row->id}/reveal", ['password' => 'pw-correct'])->assertNotFound();

        // The former owner cannot take it back by storing the same name again.
        $this->actingAs($a)->postJson('/connections/secrets', ['name' => 'graph', 'provider' => 'microsoft', 'value' => 'other-value-000000'])->assertCreated();
        $this->assertSame('client-secret-123456', CredentialVault::open(DB::table('user_secrets')->find($row->id)));
    }

    public function test_an_organization_owns_a_credential_through_its_agent_and_shares_it_with_members(): void
    {
        $agent = $this->user('agent@example.test');
        $member = $this->user('member@example.test');
        $outsider = $this->user('out@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Rivers household', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $member->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($member)->postJson('/connections/secrets', ['name' => 'x', 'provider' => 'p', 'value' => 'client-secret-123456', 'organization_id' => $org])->assertForbidden();
        $row = $this->store($agent, 'house', $org);
        $this->assertSame('organization', $row->owner_type);

        $access = app(CredentialAccess::class);
        $this->assertTrue($access->manages((string) $agent->id, $row));
        $this->assertFalse($access->mayUse((string) $member->id, $row, 'connect'), 'membership alone gives no use');
        $this->actingAs($agent)->postJson("/connections/secrets/{$row->id}/grants", ['organization_id' => $org])->assertStatus(422);

        $mine = $this->store($agent, 'mine');
        $this->actingAs($agent)->postJson("/connections/secrets/{$mine->id}/grants", ['organization_id' => $org])->assertCreated();
        $this->assertTrue($access->mayUse((string) $member->id, $mine, 'connect'), 'a grant to the organization reaches its members');
        $this->assertFalse($access->mayUse((string) $outsider->id, $mine, 'connect'));
    }

    public function test_a_secret_sealed_by_the_first_scheme_still_opens_and_the_migration_reseals_it(): void
    {
        $a = $this->user('a@example.test');
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $id, 'user_id' => $a->id, 'name' => 'old', 'provider' => 'p', 'ciphertext' => SecretVault::seal((string) $a->id, 'legacy-value-1234'),
            'owner_type' => 'user', 'owner_id' => $a->id, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('user_secrets')->find($id);
        $this->assertSame('legacy-value-1234', CredentialVault::open($row));
        DB::table('user_secrets')->where('id', $id)->update(CredentialVault::rewrap($row, 'user', (string) $a->id));
        $after = DB::table('user_secrets')->find($id);
        $this->assertStringStartsWith('v2.', $after->ciphertext);
        $this->assertSame('legacy-value-1234', CredentialVault::open($after));
    }
}
