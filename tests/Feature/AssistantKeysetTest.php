<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Credentials\CredentialAccess;
use App\Services\Household\Households;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0518, W-0530. The assistant keyset: the order of a person's model sources, and shared keys with
 * limits. No model service is contacted: every outgoing call is faked.
 * Runs on the sqlite fixture connection with hand-made users and organizations tables.
 */
class AssistantKeysetTest extends TestCase
{
    private const ISSUER_KEY = 'issuer-key-do-not-show-77zqxw';

    private const OWN_KEY = 'own-cloud-key-do-not-show-112233';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_130000_create_assistant_keyset'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello from the model.']]], 'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 10]])]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Stores a sealed key owned by the person, or by an organization the person holds it for. Returns the credential id. */
    private function keep(User $holder, string $name, string $value, ?string $organizationId = null): string
    {
        $id = (string) Str::uuid();
        $ownerType = $organizationId ? 'organization' : 'user';
        $ownerId = $organizationId ?: (string) $holder->id;
        DB::table('user_secrets')->insert(CredentialVault::seal($ownerType, $ownerId, $id, $value) + [
            'id' => $id, 'user_id' => $holder->id, 'name' => $name, 'provider' => 'model', 'hint' => SecretVault::hint($value),
            'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Connects a model service for the person: the local model (no key) or their own cloud key. */
    private function connect(User $u, string $provider, string $endpoint, ?string $secretId = null): void
    {
        DB::table('user_integrations')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider, 'config' => json_encode(['endpoint' => $endpoint, 'model' => 'model-'.$provider]),
            'secret_id' => $secretId, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The operator shares their key with one person. Returns the response. */
    private function share(User $issuer, User $to, string $credentialId, array $extra = [])
    {
        return $this->actingAs($issuer)->postJson('/assistant-keys/subkeys', $extra + [
            'credential_id' => $credentialId, 'as' => 'operator', 'email' => $to->email, 'label' => 'Shared model',
            'endpoint' => 'https://203.0.113.7/v1', 'model' => 'shared-model', 'requests_per_day' => 50,
        ]);
    }

    /** @return array<string, mixed> one assistant turn that no phrase tool matches, so only a model can answer it */
    private function ask(User $u, array $chat = []): array
    {
        return app(AssistantService::class)->reply((string) $u->id, 'Tell me a short story about the sea', [], $chat);
    }

    /** @return array{0: string, 1: string} the address and the Authorization header of the last outgoing call */
    private function lastCall(): array
    {
        /** @var OutRequest $request */
        $request = Http::recorded()->last()[0];

        return [$request->url(), (string) ($request->header('Authorization')[0] ?? '')];
    }

    public function test_the_assistant_uses_the_sources_in_the_order_the_person_sets(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->connect($bo, 'local_model', 'http://10.0.0.5:11434/v1');
        $this->connect($bo, 'model', 'https://cloud.example.test/v1', $this->keep($bo, 'my cloud', self::OWN_KEY));
        $this->share($op, $bo, $this->keep($op, 'node key', self::ISSUER_KEY))->assertCreated();

        // Nothing saved: the person's own cloud key answers.
        $this->assertSame('model', $this->ask($bo)['mode']);
        $this->assertSame(['https://cloud.example.test/v1/chat/completions', 'Bearer '.self::OWN_KEY], $this->lastCall());

        // The shared key first: the node calls the issuer's service with the issuer's key.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['subkey', 'self_hosted', 'own_key']])->assertOk()
            ->assertJsonPath('order', ['subkey', 'self_hosted', 'own_key'])->assertJsonPath('saved', true);
        $this->ask($bo);
        $this->assertSame(['https://203.0.113.7/v1/chat/completions', 'Bearer '.self::ISSUER_KEY], $this->lastCall());

        // The self-hosted model first.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['self_hosted', 'own_key']])->assertOk();
        $this->ask($bo);
        $this->assertSame('http://10.0.0.5:11434/v1/chat/completions', $this->lastCall()[0]);

        // A kind left out is not used. A conversation that asks for the local model still gets it.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['own_key']])->assertOk();
        $this->ask($bo);
        $this->assertSame('https://cloud.example.test/v1/chat/completions', $this->lastCall()[0]);
        $this->ask($bo, ['brain' => 'local']);
        $this->assertSame('http://10.0.0.5:11434/v1/chat/completions', $this->lastCall()[0]);

        // An unknown kind is refused.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['someone_elses_key']])->assertStatus(422);
        // A source that is not set up is passed over: with only the shared key in the list, it answers.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['subkey']])->assertOk();
        $this->ask($bo);
        $this->assertSame('https://203.0.113.7/v1/chat/completions', $this->lastCall()[0]);
    }

    public function test_a_local_model_that_is_the_only_model_answers_without_a_saved_order(): void
    {
        $bo = $this->person('bo@example.test');
        $this->connect($bo, 'local_model', 'http://10.0.0.5:11434/v1');
        DB::table('user_integrations')->where('user_id', $bo->id)->update(['config' => json_encode(['endpoint' => 'http://10.0.0.5:11434/v1', 'model' => 'small', 'context' => '4k'])]);
        $reply = $this->ask($bo);
        $this->assertSame(['model', 'local'], [$reply['mode'], $reply['answered_by']]);
        $this->assertSame('http://10.0.0.5:11434/v1/chat/completions', $this->lastCall()[0]);
        $this->assertSame(4000, app(\App\Services\Assistant\AssistantKeyset::class)->contextSize((string) $bo->id));

        // A person who left the local model out of the order keeps that choice, and so does a person who chose the built-in rules.
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['own_key']])->assertOk();
        $this->assertSame('rules', $this->ask($bo)['answered_by']);
        $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['self_hosted']])->assertOk();
        $this->assertSame('rules', $this->ask($bo, ['brain' => 'rules'])['answered_by']);
    }

    public function test_the_model_of_the_box_still_goes_before_a_local_model_with_no_saved_order(): void
    {
        config(['assistant.endpoint' => 'https://203.0.113.9/v1', 'assistant.model' => 'box-model']);
        $bo = $this->person('bo@example.test');
        $this->connect($bo, 'local_model', 'http://10.0.0.5:11434/v1');
        $this->assertSame('node', $this->ask($bo)['answered_by']);
        $this->assertSame('https://203.0.113.9/v1/chat/completions', $this->lastCall()[0]);
    }

    public function test_a_spent_quota_stops_the_call_with_a_plain_sentence(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $key = $this->keep($op, 'node key', self::ISSUER_KEY);
        $this->share($op, $bo, $key, ['requests_per_day' => 2])->assertCreated();
        $subkey = (string) DB::table('assistant_subkeys')->where('receiver_id', $bo->id)->value('id');

        $this->assertSame('model', $this->ask($bo)['mode']);
        $this->assertSame('model', $this->ask($bo)['mode']);
        Http::assertSentCount(2);
        $stopped = $this->ask($bo);
        $this->assertSame('limit', $stopped['mode']);
        $this->assertStringContainsString('reached its limit for today', $stopped['text']);
        Http::assertSentCount(2);

        // The issuer reads counts: two requests, the tokens of both, and one stop at the limit.
        $log = $this->actingAs($op)->getJson("/assistant-keys/subkeys/$subkey/uses")->assertOk()->json();
        $this->assertSame(2, $log['days'][0]['requests']);
        $this->assertSame(100, $log['days'][0]['tokens']);
        $this->assertSame(1, $log['days'][0]['stopped']);
        $this->actingAs($op)->getJson('/assistant-keys/list')->assertOk()->assertJsonPath('issued.0.used.day.requests', 2)->assertJsonPath('issued.0.receiver', 'Bo');
        // The receiver sees their own counts and cannot read the issuer's log.
        $this->actingAs($bo)->getJson('/assistant-keys/list')->assertOk()->assertJsonPath('received.0.used.day.requests', 2)->assertJsonPath('received.0.limits.requests_per_day', 2);
        $this->actingAs($bo)->getJson("/assistant-keys/subkeys/$subkey/uses")->assertNotFound();

        // A token limit: the first call spends 50 tokens of 50, so the second is stopped.
        $this->share($op, $cy, $key, ['requests_per_day' => null, 'tokens_per_day' => 50])->assertCreated();
        $this->assertSame('model', $this->ask($cy)['mode']);
        $this->assertSame('limit', $this->ask($cy)['mode']);
        Http::assertSentCount(3);

        // The next day the daily limit is new.
        $this->travel(1)->days();
        $this->assertSame('model', $this->ask($bo)['mode']);
        Http::assertSentCount(4);
    }

    public function test_a_revoked_or_expired_share_stops_the_call(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $key = $this->keep($op, 'node key', self::ISSUER_KEY);
        $this->share($op, $bo, $key)->assertCreated();
        $this->share($op, $cy, $key)->assertCreated();
        $this->share($op, $dee, $key, ['days' => 1])->assertCreated();
        $forBo = DB::table('assistant_subkeys')->where('receiver_id', $bo->id)->first();
        $forCy = DB::table('assistant_subkeys')->where('receiver_id', $cy->id)->first();

        $this->assertSame('model', $this->ask($bo)['mode']);
        $this->assertSame('model', $this->ask($cy)['mode']);
        $this->assertSame('model', $this->ask($dee)['mode']);
        Http::assertSentCount(3);

        // A stranger cannot end the share. The issuer can.
        $this->actingAs($dee)->deleteJson("/assistant-keys/subkeys/{$forBo->id}")->assertNotFound();
        $after = $this->actingAs($op)->deleteJson("/assistant-keys/subkeys/{$forBo->id}")->assertOk()->json('issued');
        $this->assertSame('ended', collect($after)->firstWhere('id', $forBo->id)['state']);
        $this->assertSame('live', collect($after)->firstWhere('id', $forCy->id)['state']);
        $this->assertSame('router', $this->ask($bo)['mode']);
        $this->assertNotNull(DB::table('credential_grants')->where('id', $forBo->grant_id)->value('revoked_at'));

        // An ordinary grant of the same key to the same person leaves the share in force.
        $this->actingAs($op)->postJson("/connections/secrets/$key/grants", ['email' => $cy->email])->assertCreated();
        $this->assertNull(DB::table('credential_grants')->where('id', $forCy->grant_id)->value('revoked_at'));
        $this->assertSame('model', $this->ask($cy)['mode']);
        Http::assertSentCount(4);

        // The owner of the key ends the grant on the key's own page. The share stops too.
        $this->actingAs($op)->deleteJson("/connections/secrets/$key/grants/{$forCy->grant_id}")->assertNoContent();
        $this->assertSame('router', $this->ask($cy)['mode']);

        // A share with an end date stops after it.
        $this->travel(2)->days();
        $this->assertSame('router', $this->ask($dee)['mode']);
        Http::assertSentCount(4);
    }

    public function test_the_key_never_appears_in_any_response(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $key = $this->keep($op, 'node key', self::ISSUER_KEY);
        $seen = [];
        $seen[] = $this->share($op, $bo, $key)->assertCreated()->getContent();
        $subkey = (string) DB::table('assistant_subkeys')->where('receiver_id', $bo->id)->value('id');
        $seen[] = json_encode($this->ask($bo));
        $seen[] = $this->actingAs($op)->getJson('/assistant-keys/list')->assertOk()->getContent();
        $seen[] = $this->actingAs($op)->getJson("/assistant-keys/subkeys/$subkey/uses")->assertOk()->getContent();
        $seen[] = $this->actingAs($bo)->getJson('/assistant-keys/list')->assertOk()->getContent();
        $seen[] = $this->actingAs($bo)->putJson('/assistant-keys/order', ['order' => ['subkey']])->assertOk()->getContent();
        $seen[] = $this->actingAs($bo)->deleteJson("/assistant-keys/subkeys/$subkey")->assertOk()->getContent();
        foreach ($seen as $body) {
            $this->assertStringNotContainsString(self::ISSUER_KEY, (string) $body);
            $this->assertStringNotContainsString(substr(self::ISSUER_KEY, -4), (string) $body, 'Not even the hint of the key is sent.');
        }
        $this->actingAs($bo)->get('/assistant-keys')->assertInertia(fn (Assert $p) => $p->component('Personal/AssistantKeys')
            ->has('received', 1)->where('received.0.state', 'ended')->where('received.0.issuer', 'the community of this box')->missing('received.0.endpoint'));

        // The grant behind a share lets the node call a model. It does not let the receiver attach the key to a connection.
        $this->share($op, $bo, $key)->assertCreated();
        $access = app(CredentialAccess::class);
        $row = DB::table('user_secrets')->where('id', $key)->first();
        $this->assertCount(0, $access->usableBy((string) $bo->id));
        $this->assertNull($access->open((string) $bo->id, $row, 'connect'));
        $this->assertFalse($access->mayUse((string) $bo->id, $row, 'connect'));
        // The owner's log of the key records the share and the use.
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $key)->where('use', 'subkey_issue')->exists());
        $this->assertTrue(DB::table('credential_uses')->where('credential_id', $key)->where('use', 'assistant')->where('actor_id', $bo->id)->where('outcome', 'ok')->exists());
    }

    public function test_only_the_operator_a_household_head_and_an_organization_agent_share_and_only_inside_their_group(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $annKey = $this->keep($ann, 'family key', self::OWN_KEY);
        $base = ['email' => $bo->email, 'label' => 'Family model', 'endpoint' => 'https://203.0.113.7/v1', 'model' => 'shared-model', 'requests_per_day' => 5];

        // A person who is not the operator cannot share for the node. Nobody shares a key they do not hold.
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', $base + ['credential_id' => $annKey, 'as' => 'operator'])->assertStatus(422);
        $this->actingAs($op)->postJson('/assistant-keys/subkeys', $base + ['credential_id' => $annKey, 'as' => 'operator'])->assertStatus(422);

        // A household head shares with a member, and with nobody outside the household.
        $households = app(Households::class);
        $home = (string) $households->home((string) $ann->id)->id;
        $this->assertNull($households->invite((string) $ann->id, $home, $bo->email, 'adult', null));
        $this->assertTrue($households->respond((string) $bo->id, $home, true));
        $asHead = ['credential_id' => $annKey, 'as' => 'household', 'issuer_id' => $home];
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', ['email' => $cy->email] + $base + $asHead)->assertStatus(422);
        $this->actingAs($bo)->postJson('/assistant-keys/subkeys', ['email' => $cy->email] + $base + $asHead)->assertStatus(422);
        // A share needs at least one limit.
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', ['requests_per_day' => null] + $base + $asHead)->assertStatus(422);
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', $base + $asHead)->assertCreated()
            ->assertJsonPath('issued.0.issuer', 'Ann household')->assertJsonPath('issued.0.receiver', 'Bo');
        $this->assertSame('model', $this->ask($bo)['mode']);
        $this->assertSame('Bearer '.self::OWN_KEY, $this->lastCall()[1]);
        // After Bo leaves the household, the share no longer works.
        $households->remove((string) $bo->id, $home, (string) $bo->id);
        $this->assertSame('router', $this->ask($bo)['mode']);

        // An organization's agent shares the organization's key with a member.
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Makers Club', 'agent_user_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $cy->id, 'created_at' => now(), 'updated_at' => now()]);
        $orgKey = $this->keep($ann, 'club key', self::ISSUER_KEY, $org);
        $asOrg = ['credential_id' => $orgKey, 'as' => 'organization', 'issuer_id' => $org, 'label' => 'Club model'];
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', $asOrg + $base)->assertStatus(422); // Bo is not a member
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', ['credential_id' => $annKey] + $asOrg + $base)->assertStatus(422); // not the organization's key
        $this->actingAs($ann)->postJson('/assistant-keys/subkeys', ['email' => $cy->email] + $asOrg + $base)->assertCreated();
        $this->assertSame('model', $this->ask($cy)['mode']);
        $this->assertSame('Bearer '.self::ISSUER_KEY, $this->lastCall()[1]);
        $this->actingAs($cy)->getJson('/assistant-keys/list')->assertOk()->assertJsonPath('received.0.issuer', 'Makers Club')->assertJsonPath('can_issue.as', []);

        // W-0518: the third issuer is the community of this box, through its operator, to any account on the box.
        $this->actingAs($op)->getJson('/assistant-keys/list')->assertOk()->assertJsonPath('can_issue.as.0', ['type' => 'operator', 'id' => null, 'label' => 'The community of this box']);
        $this->share($op, $cy, $this->keep($op, 'community key', self::ISSUER_KEY))->assertCreated();
        // The order of the received shares depends on the second they were made in, so the test reads the set.
        $this->assertContains('the community of this box', array_column($this->actingAs($cy)->getJson('/assistant-keys/list')->assertOk()->json('received'), 'issuer'));
        // A share lends compute only: its grant carries the one use "assistant".
        foreach (DB::table('assistant_subkeys')->pluck('grant_id') as $grant) {
            $this->assertSame([CredentialAccess::ASSISTANT], json_decode((string) DB::table('credential_grants')->where('id', $grant)->value('uses'), true));
        }
    }
}
