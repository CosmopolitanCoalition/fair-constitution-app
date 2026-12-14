<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Permit;
use App\Services\Credentials\ServiceUses;
use App\Services\Integrations\AccountSync;
use App\Services\Integrations\DeviceActions;
use App\Services\Integrations\Integrations;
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
 * W-0509. Every outside service on the connections page with its owner, scopes, uses and last use;
 * the assistant reaches a service only for a use the person gave; stop is never held back.
 */
class ServiceScopesTest extends TestCase
{
    private const OWN_VALUE = 'own-token-value-778899';

    private const ORG_VALUE = 'org-token-value-445566';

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
            $t->boolean('is_operator')->default(false);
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types', '2026_12_28_150000_index_user_integrations_secret'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** An organization with this agent and these members. */
    private function organization(User $agent, User ...$members): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Rivers Co', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $m) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $m->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $org;
    }

    /** Stores a credential through the vault form and returns its id. */
    private function keep(User $u, string $name, string $provider, string $value, ?string $org = null): string
    {
        $this->actingAs($u)->postJson('/connections/secrets', ['name' => $name, 'provider' => $provider, 'value' => $value, 'organization_id' => $org])->assertCreated();

        return (string) DB::table('user_secrets')->where('user_id', $u->id)->where('name', $name)->value('id');
    }

    /** @return array<string, mixed>|null the row of the scopes list with this key */
    private function rowOf(User $u, string $key): ?array
    {
        return collect($this->actingAs($u)->getJson('/connections/scopes')->assertOk()->json('services'))->firstWhere('key', $key);
    }

    private function assertNoSecret(string $body): void
    {
        foreach ([self::OWN_VALUE, self::ORG_VALUE, 'ciphertext', 'wrapped_key', 'access-1', 'refresh-1'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_the_page_shows_a_person_owned_and_an_organization_owned_service_without_a_secret(): void
    {
        $ann = $this->person('Ann');
        $org = $this->organization($ann);
        $own = $this->keep($ann, 'home', 'home_assistant', self::OWN_VALUE);
        $orgKey = $this->keep($ann, 'flows', 'n8n', self::ORG_VALUE, $org);
        $this->putJson('/connections/services/home_assistant', ['config' => ['base_url' => 'http://192.168.1.50:8123'], 'secret_id' => $own])->assertNoContent();
        $this->putJson('/connections/services/n8n', ['config' => ['base_url' => 'http://192.168.1.60:5678'], 'secret_id' => $orgKey])->assertNoContent();
        // One use from a page, written to the owner's log.
        $this->assertSame(self::OWN_VALUE, app(Integrations::class)->load((string) $ann->id, 'home_assistant')['secret']);

        $response = $this->actingAs($ann)->getJson('/connections/scopes')->assertOk();
        $this->assertNoSecret($response->getContent());
        $rows = collect($response->json('services'));

        $home = $rows->firstWhere('key', 'home_assistant');
        $this->assertSame('connection', $home['kind']);
        $this->assertSame(['user', 'owner'], [$home['owner']['type'], $home['owner']['access']]);
        $this->assertSame(['connect', 'assistant_tools', 'routines'], array_column($home['uses'], 'id'));
        $this->assertTrue(collect($home['uses'])->every(fn ($u) => $u['on'] && $u['granted']));
        $this->assertContains('Play', $home['reach']['tools']);
        $this->assertContains('Start a scene', $home['reach']['routine_steps']);
        $this->assertSame('unknown', $home['provider_scopes']['kind'], 'a long-lived key has no list the node can read');
        $this->assertSame('connect', $home['last_used'][0]['use']);
        $this->assertSame('Ann', $home['last_used'][0]['by']);
        $this->assertFalse($home['stopped']);

        $flows = $rows->firstWhere('key', 'n8n');
        $this->assertSame(['organization', 'Rivers Co', 'owner'], [$flows['owner']['type'], $flows['owner']['label'], $flows['owner']['access']]);
        // The organization's credential is attached, so it is not listed a second time.
        $this->assertNull($rows->firstWhere('key', $orgKey));
    }

    public function test_a_tool_is_refused_for_a_use_the_person_switched_off_and_the_page_use_still_works(): void
    {
        $ann = $this->person('Ann');
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'shelly', 'enabled' => true,
            'config' => json_encode(['host' => '192.168.50.9', '_label' => 'Desk lamp']), 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['http://192.168.50.9/*' => Http::response(['was_on' => false]), '*' => Http::response([], 404)]);
        $this->actingAs($ann)->putJson('/connections/services/shelly/uses', ['uses' => ['connect']])->assertNoContent();

        $out = app(AssistantTools::class)->run(new Permit((string) $ann->id, 'pac_device', 'write'), ['device' => 'desk lamp', 'action' => 'on']);
        $this->assertStringContainsString('Your assistant may not use Shelly switch or plug', $out['text']);
        $this->assertStringContainsString('"Your assistant"', $out['text'], 'the sentence names the missing permission');
        $this->assertStringContainsString(ServiceUses::PAGE, $out['text'], 'the sentence names the page');
        $this->assertTrue($out['data']['refused']);
        Http::assertNothingSent();

        // The person's own page use is still allowed.
        $this->assertSame('', app(DeviceActions::class)->control((string) $ann->id, 'shelly', 'on'));
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'http://192.168.50.9/rpc/Switch.Set?id=0&on=true');

        // The page shows the switch as off for the assistant.
        $row = $this->rowOf($ann, 'shelly');
        $this->assertFalse(collect($row['uses'])->firstWhere('id', 'assistant_tools')['on']);
        $this->assertContains('Switch a home device', $row['reach']['tools']);

        // Turned on again, the tool reaches the device.
        $this->putJson('/connections/services/shelly/uses', ['uses' => ['connect', 'assistant_tools']])->assertNoContent();
        $this->assertSame('The desk lamp is on.', app(AssistantTools::class)->run(new Permit((string) $ann->id, 'pac_device', 'write'), ['device' => 'desk lamp', 'action' => 'on'])['text']);
    }

    public function test_a_grant_without_the_assistant_use_refuses_the_assistant_and_names_the_owner(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $org = $this->organization($ann, $bo);
        $key = $this->keep($ann, 'flows', 'n8n', self::ORG_VALUE, $org);
        $this->actingAs($ann)->postJson("/connections/secrets/$key/grants", ['email' => 'bo@example.test', 'uses' => ['connect']])->assertCreated();
        $this->actingAs($bo)->putJson('/connections/services/n8n', ['config' => ['base_url' => 'http://192.168.1.60:5678'], 'secret_id' => $key])->assertNoContent();

        // A page opens the credential. The assistant does not, and the sentence names the owner and the permission.
        $this->assertSame(self::ORG_VALUE, app(Integrations::class)->load((string) $bo->id, 'n8n')['secret']);
        $client = ServiceUses::within(ServiceUses::ASSISTANT_TOOLS, fn () => app(Integrations::class)->client((string) $bo->id, 'n8n'), $no);
        $this->assertNull($client);
        $this->assertStringContainsString('Ask Rivers Co to give it', (string) $no);
        $this->assertStringContainsString('"Your assistant"', (string) $no);
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $key)->where('use', 'assistant_tools')->where('outcome', 'refused')->exists());

        $response = $this->actingAs($bo)->getJson('/connections/scopes')->assertOk();
        $this->assertNoSecret($response->getContent());
        $row = collect($response->json('services'))->firstWhere('key', 'n8n');
        $this->assertSame(['organization', 'granted'], [$row['owner']['type'], $row['owner']['access']]);
        $uses = collect($row['uses'])->keyBy('id');
        $this->assertTrue($uses['connect']['granted']);
        $this->assertFalse($uses['assistant_tools']['granted']);
        // A grantee sees only their own lines of the owner's log.
        $this->assertTrue(collect($row['last_used'])->every(fn ($l) => $l['by'] === 'Bo'));
    }

    public function test_a_member_sees_an_organization_service_only_with_a_grant(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $cy = $this->person('Cy');
        $org = $this->organization($ann, $bo, $cy);
        $key = $this->keep($ann, 'flows', 'n8n', self::ORG_VALUE, $org);

        $agentRow = $this->rowOf($ann, $key);
        $this->assertSame(['credential', 'organization', 'owner'], [$agentRow['kind'], $agentRow['owner']['type'], $agentRow['owner']['access']]);
        $this->assertSame(0, $agentRow['connected_by']);
        $this->assertNull($this->rowOf($bo, $key), 'membership alone shows nothing');

        $this->actingAs($ann)->postJson("/connections/secrets/$key/grants", ['email' => 'bo@example.test'])->assertCreated();
        $seen = $this->rowOf($bo, $key);
        $this->assertSame(['credential', 'granted', 'Rivers Co'], [$seen['kind'], $seen['owner']['access'], $seen['owner']['label']]);
        $this->assertTrue(collect($seen['uses'])->every(fn ($u) => $u['granted']), 'a share made with no list gives every named use');
        $this->assertNull($this->rowOf($cy, $key), 'another member without a grant still sees nothing');
    }

    public function test_stop_is_never_held_back_by_a_running_copy(): void
    {
        $ann = $this->person('Ann');
        $tid = (string) Str::uuid();
        // The stored sign-in passed the end date of its short token. The account still works: the date is the token's, and it renews.
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $ann->id, $tid, json_encode(['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_at' => time() + 3600])) + [
            'id' => $tid, 'user_id' => $ann->id, 'name' => 'oauth:microsoft', 'provider' => 'microsoft', 'kind' => 'oauth', 'owner_type' => 'user', 'owner_id' => $ann->id,
            'expires_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'microsoft', 'config' => json_encode(['client_id' => 'app', '_token_id' => $tid]), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $day = now('UTC')->addDays(3)->format('Y-m-d');
        $seenRunning = null;
        Http::fake(function (OutRequest $r) use ($ann, $day, &$seenRunning) {
            if (str_contains($r->url(), '/me/calendarView')) {
                // The person presses stop while the copy runs. The control answers at once.
                $seenRunning = AccountSync::isRunning((string) $ann->id, 'microsoft');
                $this->assertTrue($this->rowOf($ann, 'microsoft')['copying']);
                $this->actingAs($ann)->postJson('/connections/services/microsoft/stop')->assertOk()->assertJson(['stopped' => true]);

                return Http::response(['value' => [['id' => 'e1', 'subject' => 'Review', 'start' => ['dateTime' => $day.'T15:00:00'], 'end' => ['dateTime' => $day.'T16:00:00']]]]);
            }

            return Http::response(['value' => []]);
        });

        $out = app(AccountSync::class)->run((string) $ann->id, 'microsoft');
        $this->assertTrue($seenRunning);
        $this->assertFalse($out['ok']);
        $this->assertSame(AccountSync::STOPPED, $out['message']);
        $this->assertSame(0, DB::table('personal_events')->where('user_id', $ann->id)->count(), 'a stopped copy saves nothing more');
        $this->assertFalse((bool) DB::table('user_integrations')->where('user_id', $ann->id)->value('enabled'));
        $this->assertFalse(AccountSync::isRunning((string) $ann->id, 'microsoft'));
        Http::assertSent(fn (OutRequest $r) => $r->hasHeader('Authorization', 'Bearer access-1'));

        // Stopped, nothing uses the service. The row says so, with the permissions asked of the provider and the sign-in times.
        $this->assertNull(app(Integrations::class)->client((string) $ann->id, 'microsoft'));
        $response = $this->actingAs($ann)->getJson('/connections/scopes')->assertOk();
        $this->assertNoSecret($response->getContent());
        $row = collect($response->json('services'))->firstWhere('key', 'microsoft');
        $this->assertTrue($row['stopped']);
        $this->assertSame('asked', $row['provider_scopes']['kind']);
        $this->assertContains('Read your calendar', array_column($row['provider_scopes']['items'], 'words'));
        $this->assertTrue($row['sign_in']['renews']);
        $this->assertNotNull($row['sign_in']['ends_at']);
        $this->assertContains('stop', array_column($row['last_used'], 'use'));

        $this->postJson('/connections/services/microsoft/start')->assertOk()->assertJson(['stopped' => false]);
        $this->assertTrue((bool) DB::table('user_integrations')->where('user_id', $ann->id)->value('enabled'));
        $this->postJson('/connections/services/nobody_here/stop')->assertNotFound();
    }
}
