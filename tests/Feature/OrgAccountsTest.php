<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Services\Organizations\OrgAccounts;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0641: outside accounts connected in the name of an organization.
 * An officer connects, a second officer and a staff member use it, a member with no task and a person
 * who left cannot, the person's own account of the same provider is untouched, the log holds each use,
 * and no answer carries a secret. Runs on the sqlite fixture connection. Only a fake provider answers.
 */
class OrgAccountsTest extends TestCase
{
    private const SECRETS = ['app-secret-xyz', 'org-access-1', 'org-refresh-1', 'person-access', 'org-code'];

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_30_100000_create_org_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the officer and staff checks read.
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
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw-for-tests'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Riverside Choir', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $org, User $u): string
    {
        $id = (string) Str::uuid();
        DB::table('org_memberships')->insert(['id' => $id, 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function grantTask(string $org, User $u, string $task): string
    {
        $id = (string) Str::uuid();
        DB::table('org_staff_grants')->insert(['id' => $id, 'organization_id' => $org, 'grantee_user_id' => $u->id, 'task' => $task, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The fake provider: the token address, and the account address that answers by token. */
    private function fakeProvider(): void
    {
        Http::fake(function (OutRequest $r) {
            if (str_contains($r->url(), '/oauth2/v2.0/token')) {
                return Http::response(['access_token' => 'org-access-1', 'refresh_token' => 'org-refresh-1', 'expires_in' => 3600, 'scope' => 'User.Read']);
            }
            if (str_contains($r->url(), 'graph.microsoft.com')) {
                if ($r->hasHeader('Authorization', 'Bearer org-access-1')) {
                    return Http::response(['displayName' => 'Riverside Choir']);
                }
                if ($r->hasHeader('Authorization', 'Bearer person-access')) {
                    return Http::response(['displayName' => 'Person']);
                }

                return Http::response([], 401);
            }

            return Http::response([], 404);
        });
    }

    private function assertNoSecret(string $content): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $content);
        }
    }

    /** The officer adds an account and signs in at the fake provider. Returns the account id. */
    private function connect(User $officer, string $org, string $name = 'Main channel'): string
    {
        $made = $this->actingAs($officer)->postJson("/organizations/$org/accounts", [
            'service' => 'microsoft', 'name' => $name, 'config' => ['client_id' => 'app-1', 'tenant' => 'contoso.example'],
            'client_secret' => 'app-secret-xyz', 'uses' => ['read', 'post'],
        ])->assertCreated();
        $this->assertNoSecret($made->getContent());
        $id = (string) $made->json('id');
        $to = $this->get((string) $made->json('start'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/contoso.example/oauth2/v2.0/authorize?', (string) $to);
        parse_str((string) parse_url((string) $to, PHP_URL_QUERY), $q);
        $this->assertStringEndsWith('/connections/services/microsoft/oauth/callback', $q['redirect_uri'], 'the same return address as a person\'s own connection');
        $this->get('/connections/services/microsoft/oauth/callback?code=org-code&state='.$q['state'])->assertRedirect("/organizations/$org?section=accounts");

        return $id;
    }

    public function test_an_officer_connects_and_officers_and_staff_use_it_while_others_are_refused(): void
    {
        $this->fakeProvider();
        $agent = $this->person('agent@example.test');
        $second = $this->person('second@example.test');
        $staff = $this->person('staff@example.test');
        $member = $this->person('member@example.test');
        $leaver = $this->person('leaver@example.test');
        $org = $this->organization($agent);
        foreach ([$second, $staff, $member, $leaver] as $u) {
            $this->join($org, $u);
        }
        $this->grantTask($org, $second, StaffTask::CREDENTIALS);
        $staffGrant = $this->grantTask($org, $staff, StaffTask::DOCUMENTS);
        $this->grantTask($org, $leaver, StaffTask::DOCUMENTS);

        $id = $this->connect($agent, $org);
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), '/token') && $r['grant_type'] === 'authorization_code' && $r['code'] === 'org-code' && $r['client_secret'] === 'app-secret-xyz');

        // The account is one organization-owned credential. Its tokens are sealed.
        $row = DB::table('org_accounts')->find($id);
        $cred = DB::table('user_secrets')->find($row->credential_id);
        $this->assertSame('organization', $cred->owner_type);
        $this->assertSame($org, (string) $cred->owner_id);
        $this->assertSame(CredentialAccess::ORG_ACCOUNT_KIND, $cred->kind);
        $this->assertStringNotContainsString('org-access-1', $cred->ciphertext);
        $this->assertSame('org-refresh-1', json_decode((string) CredentialVault::open($cred), true)['refresh_token']);
        $this->assertNotNull($row->connected_at);

        // A second officer (the credentials task) and a staff member use it.
        $this->assertNoSecret($this->actingAs($second)->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', true)->getContent());
        $this->actingAs($staff)->postJson("/organizations/$org/accounts/$id/check")->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://graph.microsoft.com/v1.0/me' && $r->hasHeader('Authorization', 'Bearer org-access-1'));

        // A member with no task cannot use it, or add one.
        $this->actingAs($member)->postJson("/organizations/$org/accounts/$id/check")->assertForbidden();
        $this->actingAs($member)->postJson("/organizations/$org/accounts", ['service' => 'microsoft', 'name' => 'Mine', 'config' => ['client_id' => 'x']])->assertForbidden();
        $list = $this->actingAs($member)->getJson("/organizations/$org/accounts")->assertOk();
        $this->assertFalse($list->json('can_use'));
        $this->assertSame([], $list->json('services'));
        $this->assertNoSecret($list->getContent());
        $this->assertStringNotContainsString('app-1', $list->getContent(), 'the app id stays on the node');

        // A person who leaves the organization is refused from that moment, even with the task still on record.
        DB::table('org_memberships')->where('user_id', $leaver->id)->update(['status' => 'ended']);
        $this->actingAs($leaver)->postJson("/organizations/$org/accounts/$id/check")->assertForbidden();
        $this->actingAs($leaver)->getJson("/organizations/$org/accounts")->assertForbidden();

        // A delegation that ends ends the use at once.
        DB::table('org_staff_grants')->where('id', $staffGrant)->update(['status' => 'revoked']);
        $this->actingAs($staff)->postJson("/organizations/$org/accounts/$id/check")->assertForbidden();

        // A use the organization did not allow is refused.
        $this->assertNull(app(OrgAccounts::class)->client($id, $second, 'stream', $no));
        $this->assertSame(403, $no['code']);

        // The officers read the log: who, when, which use and the outcome. Others do not.
        $this->actingAs($member)->getJson("/organizations/$org/accounts/$id/log")->assertForbidden();
        $this->actingAs($staff)->getJson("/organizations/$org/accounts/$id/log")->assertForbidden();
        $log = $this->actingAs($second)->getJson("/organizations/$org/accounts/$id/log")->assertOk();
        $this->assertNoSecret($log->getContent());
        $entries = collect($log->json('entries'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Second' && $e['use'] === 'read' && $e['outcome'] === 'ok'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Staff' && $e['use'] === 'read' && $e['outcome'] === 'ok'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Member' && $e['use'] === 'read' && $e['outcome'] === 'refused'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Leaver' && $e['outcome'] === 'refused'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Agent' && $e['use'] === 'sign_in' && $e['outcome'] === 'ok'));
        $this->assertTrue($entries->contains(fn ($e) => $e['who'] === 'Second' && $e['use'] === 'stream' && $e['outcome'] === 'refused'));
        foreach ($entries as $e) {
            $this->assertNotEmpty($e['at']);
        }
    }

    public function test_the_person_s_own_account_of_the_same_provider_stays_separate(): void
    {
        $this->fakeProvider();
        $agent = $this->person('agent@example.test');
        $org = $this->organization($agent);

        // The agent's own Microsoft account, with a fake sign-in.
        $this->actingAs($agent)->putJson('/connections/services/microsoft', ['config' => ['client_id' => 'own-app', 'tenant' => 'contoso.example'], 'label' => 'Home'])->assertNoContent();
        $tid = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $agent->id, $tid, json_encode(['access_token' => 'person-access', 'refresh_token' => 'r', 'expires_at' => time() + 3600])) + [
            'id' => $tid, 'user_id' => $agent->id, 'name' => 'oauth:microsoft', 'provider' => 'microsoft', 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $agent->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $own = DB::table('user_integrations')->where(['user_id' => $agent->id, 'provider' => 'microsoft'])->first();
        $config = json_decode((string) $own->config, true);
        $config['_token_id'] = $tid;
        DB::table('user_integrations')->where('id', $own->id)->update(['config' => json_encode($config)]);
        $ownBefore = DB::table('user_integrations')->where('id', $own->id)->value('config');
        $tokenBefore = DB::table('user_secrets')->where('id', $tid)->value('ciphertext');

        $id = $this->connect($agent, $org);
        $orgCred = (string) DB::table('org_accounts')->where('id', $id)->value('credential_id');

        // The person's connection and its sign-in are unchanged, and still answer with the person's token.
        $this->assertSame($ownBefore, DB::table('user_integrations')->where('id', $own->id)->value('config'));
        $this->assertSame($tokenBefore, DB::table('user_secrets')->where('id', $tid)->value('ciphertext'));
        $this->assertSame(1, DB::table('user_integrations')->where('user_id', $agent->id)->count());
        app(Integrations::class)->client((string) $agent->id, 'microsoft')->get('/me');
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://graph.microsoft.com/v1.0/me' && $r->hasHeader('Authorization', 'Bearer person-access'));

        // The lists are not mixed: the person's lists hold no account of the organization, and the other way round.
        $services = $this->actingAs($agent)->getJson('/connections/services/list')->assertOk()->json('data');
        $this->assertSame(['microsoft'], array_keys($services));
        $this->assertFalse(app(CredentialAccess::class)->usableBy((string) $agent->id)->contains('id', $orgCred));
        $accounts = $this->getJson("/organizations/$org/accounts")->assertOk();
        $this->assertSame([$id], array_column($accounts->json('accounts'), 'id'));
        $this->assertNoSecret($accounts->getContent());

        // The organization's account is never revealed, shared or opened through the person's credential pages.
        $this->postJson("/connections/secrets/$orgCred/reveal", ['password' => 'pw-for-tests'])->assertNotFound();
        $this->postJson("/connections/secrets/$orgCred/grants", ['email' => 'agent@example.test'])->assertNotFound();
        $this->assertNull(app(CredentialAccess::class)->open((string) $agent->id, DB::table('user_secrets')->find($orgCred), 'connect'));
    }

    public function test_several_accounts_of_one_provider_and_removing_one_ends_its_use_at_once(): void
    {
        $this->fakeProvider();
        $agent = $this->person('agent@example.test');
        $second = $this->person('second@example.test');
        $org = $this->organization($agent);
        $this->join($org, $second);
        $this->grantTask($org, $second, StaffTask::CREDENTIALS);

        $first = $this->connect($agent, $org, 'Main channel');
        // A second officer adds another account of the same provider. The same name is refused.
        $this->actingAs($second)->postJson("/organizations/$org/accounts", ['service' => 'microsoft', 'name' => 'main channel', 'config' => ['client_id' => 'app-1']])->assertStatus(422);
        $other = (string) $this->postJson("/organizations/$org/accounts", ['service' => 'microsoft', 'name' => 'Events channel', 'config' => ['client_id' => 'app-1']])->assertCreated()->json('id');
        $this->assertCount(2, $this->getJson("/organizations/$org/accounts")->assertOk()->json('accounts'));
        $this->postJson("/organizations/$org/accounts/$other/check")->assertStatus(409);
        $this->postJson("/organizations/$org/accounts", ['service' => 'bluesky', 'name' => 'Nope', 'config' => []])->assertStatus(422);

        // The uses are the organization's choice. With "read" off, the account is refused for reading.
        $this->patchJson("/organizations/$org/accounts/$first", ['uses' => ['post']])->assertOk();
        $this->postJson("/organizations/$org/accounts/$first/check")->assertForbidden();
        $this->patchJson("/organizations/$org/accounts/$first", ['uses' => ['read', 'post']])->assertOk();
        $this->postJson("/organizations/$org/accounts/$first/check")->assertOk()->assertJsonPath('ok', true);

        // Removing ends the use at once. The sealed part is gone. The log stays for the officers.
        $credential = (string) DB::table('org_accounts')->where('id', $first)->value('credential_id');
        $this->actingAs($agent)->deleteJson("/organizations/$org/accounts/$first")->assertOk();
        $this->assertFalse(DB::table('user_secrets')->where('id', $credential)->exists());
        $this->actingAs($second)->postJson("/organizations/$org/accounts/$first/check")->assertNotFound();
        $this->assertNull(app(OrgAccounts::class)->client($first, $second, 'post', $no));
        $this->assertSame(410, $no['code']);
        $this->assertSame([$other], array_column($this->getJson("/organizations/$org/accounts")->json('accounts'), 'id'));
        $log = $this->getJson("/organizations/$org/accounts/$first/log")->assertOk();
        $this->assertTrue($log->json('account.removed'));
        $this->assertTrue(collect($log->json('entries'))->contains(fn ($e) => $e['use'] === 'remove' && $e['who'] === 'Agent'));
        $this->assertTrue(collect($log->json('entries'))->contains(fn ($e) => $e['use'] === 'post' && $e['outcome'] === 'refused'));
        $this->assertNoSecret($log->getContent());
    }

    /** Work row W-0641: the account still works after the officer who added it is removed from the node for good. */
    public function test_the_stored_secret_stays_with_the_organization_when_the_officer_who_added_it_is_removed(): void
    {
        $this->fakeProvider();
        [$agent, $officer, $staff] = [$this->person('agent@example.org'), $this->person('officer@example.org'), $this->person('staff@example.org')];
        $org = $this->organization($agent);
        foreach ([$officer, $staff] as $member) {
            $this->join($org, $member);
        }
        $this->grantTask($org, $officer, StaffTask::CREDENTIALS);
        $this->grantTask($org, $staff, StaffTask::DOCUMENTS);
        $id = $this->connect($officer, $org);
        $credential = (string) DB::table('org_accounts')->where('id', $id)->value('credential_id');
        $this->assertSame((string) $officer->id, (string) DB::table('user_secrets')->where('id', $credential)->value('user_id'));
        // The officer's own stored secret is the officer's: it goes with the account.
        $own = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $own, 'user_id' => $officer->id, 'name' => 'own-key', 'provider' => 'other', 'ciphertext' => 'x',
            'owner_type' => 'user', 'owner_id' => $officer->id, 'created_at' => now(), 'updated_at' => now()]);

        // With the foreign keys on, the rows of the removed account go with it (user_secrets.user_id cascades).
        $was = (int) (DB::selectOne('PRAGMA foreign_keys')->foreign_keys ?? 0);
        DB::statement('PRAGMA foreign_keys = ON');
        try {
            $officer->forceDelete();
        } finally {
            DB::statement('PRAGMA foreign_keys = '.($was === 1 ? 'ON' : 'OFF'));
        }
        $this->assertSame(0, DB::table('users')->where('id', $officer->id)->count());
        $this->assertSame(0, DB::table('user_secrets')->where('id', $own)->count(), 'the person\'s own secret goes with the account');
        $row = DB::table('user_secrets')->where('id', $credential)->first();
        $this->assertNotNull($row, 'the secret of the organization stays');
        $this->assertSame([(string) $agent->id, 'organization', $org], [(string) $row->user_id, $row->owner_type, (string) $row->owner_id]);
        // The account is still used: the staff member reads it at the provider with the stored sign-in.
        $accounts = app(OrgAccounts::class);
        $this->assertCount(1, $accounts->usable($staff, $org, 'read'));
        $use = $this->actingAs($staff)->postJson("/organizations/$org/accounts/$id/check");
        $use->assertOk()->assertJsonPath('ok', true);
        $this->assertNoSecret($use->getContent());

        // With no other officer the row stays with its holder: nothing is moved to a person who is not an officer.
        $lone = $this->person('lone@example.org');
        $soloOrg = $this->organization($lone);
        $this->join($soloOrg, $staff);
        $soloId = $this->connect($lone, $soloOrg, 'Solo');
        $this->assertSame(0, $accounts->keepWhenHolderLeaves((string) $lone->id));
        $this->assertSame((string) $lone->id, (string) DB::table('user_secrets')->where('id', DB::table('org_accounts')->where('id', $soloId)->value('credential_id'))->value('user_id'));
    }
}
