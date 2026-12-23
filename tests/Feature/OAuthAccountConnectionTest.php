<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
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

/** An outside account connected by OAuth: the tokens are an owned credential and renew themselves. */
class OAuthAccountConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function connect(User $u, array $tokenAnswer, ?array $renewal = null): void
    {
        $this->actingAs($u)->postJson('/connections/secrets', ['name' => 'ms app', 'provider' => 'microsoft', 'value' => 'app-client-secret-1'])->assertCreated();
        $this->putJson('/connections/services/microsoft', ['config' => ['client_id' => 'app-1', 'tenant' => 'contoso.example'], 'secret_id' => DB::table('user_secrets')->value('id')])->assertNoContent();
        $to = $this->get('/connections/services/microsoft/oauth/start')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/contoso.example/oauth2/v2.0/authorize?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertStringContainsString('offline_access', $q['scope']);
        $this->assertStringEndsWith('/connections/services/microsoft/oauth/callback', $q['redirect_uri']);
        // The first stub that matches an address answers, so both token answers are queued here.
        Http::fake(['https://login.microsoftonline.com/*' => Http::sequence()->push($tokenAnswer)->push($renewal ?? [], $renewal ? 200 : 400), 'https://graph.microsoft.com/*' => Http::response(['displayName' => 'A'])]);
        $this->get('/connections/services/microsoft/oauth/callback?code=the-code&state='.$q['state'])->assertRedirect('/connections/services/microsoft/setup');
    }

    public function test_connecting_stores_the_tokens_sealed_and_calls_use_the_access_token(): void
    {
        $u = $this->user('a@example.test');
        $this->connect($u, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]);

        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), '/contoso.example/oauth2/v2.0/token') && $r['grant_type'] === 'authorization_code'
            && $r['code'] === 'the-code' && $r['client_secret'] === 'app-client-secret-1' && strlen((string) $r['code_verifier']) >= 43);
        $row = DB::table('user_secrets')->where('kind', 'oauth')->first();
        $this->assertSame('oauth:microsoft', $row->name);
        $this->assertStringNotContainsString('access-1', $row->ciphertext);
        $this->assertStringNotContainsString('refresh-1', $row->ciphertext);
        $this->assertSame('refresh-1', json_decode((string) CredentialVault::open($row), true)['refresh_token']);

        $this->postJson('/connections/services/microsoft/test')->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://graph.microsoft.com/v1.0/me' && $r->hasHeader('Authorization', 'Bearer access-1'));

        // Saving the settings again keeps the connected account. The page never receives the token id.
        $this->putJson('/connections/services/microsoft', ['config' => ['client_id' => 'app-1'], 'secret_id' => DB::table('user_secrets')->where('kind', 'api_key')->value('id')])->assertNoContent();
        $this->assertNotNull(app(Integrations::class)->client((string) $u->id, 'microsoft'));
    }

    /** W-0606: the same outside account is not stored twice, and the provider asks which account to use. */
    public function test_the_same_account_is_refused_a_second_time_and_another_one_is_stored(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u);
        foreach (['google' => 'Home', 'google.work' => 'Work'] as $key => $name) {
            $this->putJson('/connections/services/'.$key, ['config' => ['client_id' => 'app-1'], 'secret_value' => 'made-up-value', 'label' => $name])->assertNoContent();
        }
        $who = null;
        Http::fake(['https://oauth2.googleapis.com/token' => function () use (&$who) {
            return Http::response(['access_token' => 'access-'.$who, 'expires_in' => 3600]);
        },
            'https://www.googleapis.com/oauth2/v3/userinfo' => function (OutRequest $r) use (&$who) {
                return Http::response(['sub' => substr($r->header('Authorization')[0], 14), 'email' => $who.'@example.org']);
            }]);
        $signIn = function (string $key) {
            parse_str((string) parse_url($this->get("/connections/services/$key/oauth/start")->headers->get('Location'), PHP_URL_QUERY), $q);
            $this->assertStringContainsString('select_account', $q['prompt']);

            return $this->get('/connections/services/google/oauth/callback?code=c&state='.$q['state'])->assertRedirect("/connections/services/$key/setup");
        };
        $who = 'pat';
        $signIn('google')->assertSessionHas('status', 'The account is connected.');
        // An account that was stored before the box kept its number is asked one time.
        $row = DB::table('user_integrations')->where('provider', 'google')->first();
        DB::table('user_integrations')->where('id', $row->id)->update(['config' => json_encode(array_diff_key(json_decode($row->config, true), ['_account_id' => 1, '_account' => 1]))]);
        $signIn('google.work')->assertSessionHas('status', 'pat@example.org is stored on this box already, under the name Home. Sign in again and pick a different account at the provider.');
        $this->assertSame(1, DB::table('user_secrets')->where('kind', 'oauth')->count());
        // The guide second-account: one account is not enough, two are tested both.
        $guide = fn () => [app(\App\Services\Flows\Box\KeysGuide::class)->run('keys.second', \App\Services\Flows\FlowHolder::person($u), ['answers' => ['which' => ['value' => 'google']]])['done'],
            app(\App\Services\Flows\Box\KeysGuide::class)->run('keys.secondtest', \App\Services\Flows\FlowHolder::person($u), ['provider' => 'google'])['status']];
        $this->assertSame([false, 'refused'], $guide());
        $who = 'kim';
        $signIn('google.work')->assertSessionHas('status', 'The account is connected.');
        $this->assertSame(2, DB::table('user_secrets')->where('kind', 'oauth')->count());
        $this->assertSame([true, 'accepted'], $guide());
        // The same account signs in again on its own card.
        $signIn('google.work')->assertSessionHas('status', 'The account is connected.');
        $this->assertSame('kim@example.org', json_decode((string) DB::table('user_integrations')->where('provider', 'google.work')->value('config'), true)['_account']);
    }

    public function test_a_token_near_its_end_is_renewed_and_the_refresh_token_is_kept(): void
    {
        $u = $this->user('a@example.test');
        $this->connect($u, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 60], ['access_token' => 'access-2', 'expires_in' => 3600]);

        app(Integrations::class)->client((string) $u->id, 'microsoft')->get('/me');
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), '/token') && ($r['grant_type'] ?? '') === 'refresh_token' && $r['refresh_token'] === 'refresh-1');
        Http::assertSent(fn (OutRequest $r) => $r->url() === 'https://graph.microsoft.com/v1.0/me' && $r->hasHeader('Authorization', 'Bearer access-2'));
        $stored = json_decode((string) CredentialVault::open(DB::table('user_secrets')->where('kind', 'oauth')->first()), true);
        $this->assertSame('access-2', $stored['access_token']);
        $this->assertSame('refresh-1', $stored['refresh_token']);
        $this->assertSame(1, DB::table('credential_uses')->where('use', 'renew')->where('outcome', 'ok')->count());
    }

    public function test_a_wrong_state_or_a_refused_renewal_leaves_no_usable_account(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u)->putJson('/connections/services/microsoft', ['config' => ['client_id' => 'app-1']])->assertNoContent();
        $this->get('/connections/services/microsoft/oauth/start')->assertRedirect();
        Http::fake(['https://login.microsoftonline.com/*' => Http::response(['access_token' => 'x', 'expires_in' => 60])]);
        $this->get('/connections/services/microsoft/oauth/callback?code=c&state=wrong')->assertRedirect('/connections/services/microsoft/setup');
        $this->assertSame(0, DB::table('user_secrets')->where('kind', 'oauth')->count());
        Http::assertNothingSent();
        $this->assertNull(app(Integrations::class)->client((string) $u->id, 'microsoft'));
        $this->postJson('/connections/services/microsoft/test')->assertOk()->assertJsonPath('ok', false);

        $this->get('/connections/services/home_assistant/oauth/start')->assertNotFound();
    }

    public function test_a_refused_renewal_gives_no_client_and_is_logged(): void
    {
        $u = $this->user('a@example.test');
        $this->connect($u, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 60]);
        $this->assertNull(app(Integrations::class)->client((string) $u->id, 'microsoft'));
        $this->assertSame(1, DB::table('credential_uses')->where('use', 'renew')->where('outcome', 'refused')->count());
    }

    public function test_removing_the_service_deletes_the_stored_tokens(): void
    {
        $u = $this->user('a@example.test');
        $this->connect($u, ['access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_in' => 3600]);
        $this->deleteJson('/connections/services/microsoft')->assertNoContent();
        $this->assertSame(0, DB::table('user_secrets')->where('kind', 'oauth')->count());
        $this->assertSame(1, DB::table('user_secrets')->where('kind', 'api_key')->count());
    }
}
