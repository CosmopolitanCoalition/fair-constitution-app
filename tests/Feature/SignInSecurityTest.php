<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Services\Auth\TwoFactor;
use App\Support\Totp;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The second factor and sign-in through an outside provider. */
class SignInSecurityTest extends TestCase
{
    private $rsa;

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
        (require base_path('database/migrations/2026_11_02_120000_create_personal_workspace_tables.php'))->up();
        (require base_path('database/migrations/2026_12_12_140000_owned_credentials.php'))->up();
        (require base_path('database/migrations/2026_12_12_160000_signin_providers_and_two_factor.php'))->up();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
    }

    /** The logout route also touches tables this fixture does not hold, so the guard is cleared directly. */
    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function turnOn(User $u): array
    {
        $start = $this->actingAs($u)->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->assertOk();
        $secret = $start->json('secret');
        $codes = $this->postJson('/connections/security/two-factor/confirm', ['code' => Totp::code($secret, Totp::step())])->assertOk()->json('recovery_codes');

        return [$secret, $codes];
    }

    public function test_the_code_matches_the_published_test_vector(): void
    {
        // RFC 6238 appendix B: the ASCII secret 12345678901234567890 at time 59 gives 94287082.
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', Totp::step(59)));
        $this->assertNull(Totp::match('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '000000', 0, 59));
    }

    public function test_turning_it_on_needs_the_password_and_a_right_code(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u)->postJson('/connections/security/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $secret = $this->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->assertOk()->json('secret');
        $this->postJson('/connections/security/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $this->assertFalse(app(TwoFactor::class)->enabled((string) $u->id));
        $codes = $this->postJson('/connections/security/two-factor/confirm', ['code' => Totp::code($secret, Totp::step())])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->assertTrue(app(TwoFactor::class)->enabled((string) $u->id));
        $stored = DB::table('user_two_factor')->where('user_id', $u->id)->first();
        $this->assertStringNotContainsString($secret, (string) $stored->secret_encrypted);
        $this->assertStringNotContainsString($codes[0], (string) $stored->recovery_codes);
    }

    public function test_sign_in_stops_at_the_code_page_and_a_code_works_once(): void
    {
        $u = $this->user('a@example.test');
        [$secret, $codes] = $this->turnOn($u);
        $this->signOut();
        $this->assertGuest();

        $this->post('/login', ['email' => 'a@example.test', 'password' => 'pw-correct'])->assertRedirect('/login/verify');
        $this->assertGuest();
        $this->post('/login/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        // The step used to confirm is spent. The next step is still inside the accepted window.
        $next = Totp::code($secret, Totp::step() + 1);
        $this->post('/login/verify', ['code' => $next]);
        $this->assertAuthenticatedAs($u);

        $this->signOut();
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'pw-correct'])->assertRedirect('/login/verify');
        $this->post('/login/verify', ['code' => $next])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/verify', ['code' => $codes[0]]);
        $this->assertAuthenticatedAs($u);
        $this->assertSame(7, app(TwoFactor::class)->recoveryCodesLeft((string) $u->id));
    }

    public function test_the_code_page_is_closed_without_a_password_first(): void
    {
        $this->get('/login/verify')->assertRedirect('/login');
        $this->post('/login/verify', ['code' => '123456'])->assertRedirect('/login');
    }

    public function test_showing_a_stored_secret_needs_a_code_when_the_second_factor_is_on(): void
    {
        $u = $this->user('a@example.test');
        $this->actingAs($u)->postJson('/connections/secrets', ['name' => 'k', 'provider' => 'p', 'value' => 'client-secret-123456'])->assertCreated();
        $id = DB::table('user_secrets')->value('id');
        [$secret] = $this->turnOn($u);
        $this->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct'])->assertStatus(422);
        $this->postJson("/connections/secrets/$id/grants", ['email' => 'a@example.test'])->assertStatus(422);
        $this->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct', 'code' => Totp::code($secret, Totp::step() + 1)])
            ->assertOk()->assertJsonPath('value', 'client-secret-123456');
    }

    private function provider(bool $registration = false): object
    {
        $this->rsa = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $d = openssl_pkey_get_details($this->rsa);
        Http::fake([
            'https://id.example.test/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://id.example.test', 'authorization_endpoint' => 'https://id.example.test/authorize',
                'token_endpoint' => 'https://id.example.test/token', 'jwks_uri' => 'https://id.example.test/keys',
            ]),
            'https://id.example.test/keys' => Http::response(['keys' => [[
                'kty' => 'RSA', 'kid' => 'k1', 'n' => OidcClient::b64url($d['rsa']['n']), 'e' => OidcClient::b64url($d['rsa']['e']),
            ]]]),
            'https://id.example.test/token' => fn () => Http::response(['id_token' => $this->token]),
        ]);
        $id = (string) Str::uuid();
        DB::table('signin_providers')->insert(['id' => $id, 'slug' => 'test', 'name' => 'Test ID', 'issuer' => 'https://id.example.test', 'client_id' => 'client-1',
            'scopes' => 'openid email profile', 'enabled' => true, 'allow_registration' => $registration, 'created_by' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('signin_providers')->find($id);
    }

    private string $token = '';

    private function idToken(array $claims, ?\OpenSSLAsymmetricKey $key = null): string
    {
        $h = OidcClient::b64url(json_encode(['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT']));
        $p = OidcClient::b64url(json_encode($claims + ['iss' => 'https://id.example.test', 'aud' => 'client-1', 'exp' => time() + 300, 'iat' => time()]));
        openssl_sign("$h.$p", $sig, $key ?? $this->rsa, OPENSSL_ALGO_SHA256);

        return "$h.$p.".OidcClient::b64url($sig);
    }

    /** @return array{state: string, nonce: string} */
    private function begin(string $query = ''): array
    {
        $to = $this->get('/auth/test/redirect'.$query)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://id.example.test/authorize?', $to);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);

        return ['state' => $q['state'], 'nonce' => $q['nonce']];
    }

    public function test_a_signed_in_person_links_an_outside_account_and_then_signs_in_with_it(): void
    {
        $this->provider();
        $u = $this->user('a@example.test');
        $this->actingAs($u);
        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'email' => 'someone@elsewhere.test', 'nonce' => $f['nonce']]);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/connections/security');
        $this->assertSame(1, DB::table('user_identities')->where('user_id', $u->id)->where('subject', 'subject-1')->count());

        $this->signOut();
        $this->assertGuest();
        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => $f['nonce']]);
        $this->get('/auth/test/callback?code=c&state='.$f['state']);
        $this->assertAuthenticatedAs($u);
    }

    public function test_an_unknown_outside_account_does_not_sign_in_and_is_not_matched_by_email(): void
    {
        $this->provider();
        $this->user('victim@example.test');
        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'attacker', 'email' => 'victim@example.test', 'email_verified' => true, 'nonce' => $f['nonce']]);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(0, DB::table('user_identities')->count());
    }

    public function test_a_wrong_state_nonce_audience_or_signature_is_refused(): void
    {
        $this->provider();
        $u = $this->user('a@example.test');
        DB::table('user_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider_id' => DB::table('signin_providers')->value('id'),
            'subject' => 'subject-1', 'created_at' => now(), 'updated_at' => now()]);

        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => $f['nonce']]);
        $this->get('/auth/test/callback?code=c&state=wrong')->assertRedirect('/login');
        $this->assertGuest();

        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => 'other']);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/login');
        $this->assertGuest();

        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => $f['nonce'], 'aud' => 'another-client']);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/login');
        $this->assertGuest();

        $f = $this->begin();
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => $f['nonce']], $other);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_an_outside_sign_in_still_meets_the_second_factor(): void
    {
        $this->provider();
        $u = $this->user('a@example.test');
        $this->turnOn($u);
        DB::table('user_identities')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider_id' => DB::table('signin_providers')->value('id'),
            'subject' => 'subject-1', 'created_at' => now(), 'updated_at' => now()]);
        $this->signOut();
        $f = $this->begin();
        $this->token = $this->idToken(['sub' => 'subject-1', 'nonce' => $f['nonce']]);
        $this->get('/auth/test/callback?code=c&state='.$f['state'])->assertRedirect('/login/verify');
        $this->assertGuest();
    }

    public function test_only_the_operator_sets_up_a_provider_and_registration_through_it_obeys_the_node(): void
    {
        $this->provider(true);
        $person = $this->user('p@example.test');
        $body = ['slug' => 'second', 'name' => 'Second', 'issuer' => 'https://id.example.test', 'client_id' => 'c2'];
        $this->actingAs($person)->putJson('/connections/security/providers', $body)->assertForbidden();
        $this->actingAs($this->user('op@example.test', true))->putJson('/connections/security/providers', $body)->assertNoContent();
        $this->assertSame(2, DB::table('signin_providers')->count());
        $this->signOut();

        config(['cga.registration' => 'closed']);
        $this->get('/auth/test/redirect?intent=register&terms=1')->assertRedirect('/login');
        config(['cga.registration' => 'open']);
        $this->get('/auth/test/redirect?intent=register')->assertRedirect('/register');
    }
}
