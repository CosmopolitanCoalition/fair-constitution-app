<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Services\Auth\Passkeys;
use App\Support\Totp;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Passkeys, checked with a software authenticator built in the test, and the operator's one-use password link. */
class PasskeyAndResetTest extends TestCase
{
    private $key;

    private string $credentialId = 'credential-id-0001';

    /** The site as the test requests see it. It follows APP_URL, which differs between boxes. */
    private string $host;

    private string $origin;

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class]);
        Cache::flush();
        $site = \Illuminate\Http\Request::create(url('/'));
        $this->host = $site->getHost();
        $this->origin = $site->getSchemeAndHttpHost();
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $email, 'email' => $email, 'password' => Hash::make('pw-correct'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
    }

    private function bytes(string $s): string
    {
        return (strlen($s) < 24 ? chr(0x40 | strlen($s)) : (strlen($s) < 256 ? "\x58".chr(strlen($s)) : "\x59".pack('n', strlen($s)))).$s;
    }

    private function text(string $s): string
    {
        return chr(0x60 | strlen($s)).$s;
    }

    private function authData(int $flags, int $count, string $extra = ''): string
    {
        return hash('sha256', $this->host, true).chr($flags).pack('N', $count).$extra;
    }

    private function clientData(string $type, string $challenge, ?string $origin = null): string
    {
        $origin ??= $this->origin;
        return OidcClient::b64url(json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin]));
    }

    /** The attestation a device sends when it makes a passkey (format "none", an ES256 key). */
    private function attestation(): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $cose = "\xA5"."\x01\x02"."\x03\x26"."\x20\x01"."\x21".$this->bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))."\x22".$this->bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $auth = $this->authData(0x45, 0, str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$cose);

        return OidcClient::b64url("\xA3".$this->text('fmt').$this->text('none').$this->text('attStmt')."\xA0".$this->text('authData').$this->bytes($auth));
    }

    private function register(User $u): void
    {
        $challenge = $this->actingAs($u)->postJson('/connections/security/passkeys/options')->assertOk()->json('challenge');
        $this->postJson('/connections/security/passkeys', ['name' => 'Laptop', 'clientDataJSON' => $this->clientData('webauthn.create', $challenge), 'attestationObject' => $this->attestation()])->assertCreated();
    }

    /** What the device answers at sign-in. */
    private function assertion(string $challenge, int $count = 1, ?string $origin = null, $key = null): array
    {
        $client = $this->clientData('webauthn.get', $challenge, $origin);
        $auth = $this->authData(0x05, $count);
        openssl_sign($auth.hash('sha256', OidcClient::unb64url($client), true), $sig, $key ?? $this->key, OPENSSL_ALGO_SHA256);

        return ['id' => OidcClient::b64url($this->credentialId), 'clientDataJSON' => $client, 'authenticatorData' => OidcClient::b64url($auth), 'signature' => OidcClient::b64url($sig)];
    }

    public function test_the_cbor_reader_reads_what_a_passkey_sends(): void
    {
        [$v] = Passkeys::cbor("\xA2"."\x01\x02"."\x20".$this->bytes('abc'));
        $this->assertSame([1 => 2, -1 => 'abc'], $v);
        $this->expectException(\RuntimeException::class);
        Passkeys::cbor("\x5A\xFF\xFF\xFF\xFFabc"); // a length longer than the data
    }

    public function test_a_person_adds_a_passkey_and_signs_in_with_it(): void
    {
        $u = $this->user('a@example.test');
        $this->register($u);
        $row = DB::table('user_passkeys')->first();
        $this->assertSame((string) $u->id, (string) $row->user_id);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $row->public_key_pem);

        $this->signOut();
        $challenge = $this->postJson('/login/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/login/passkey', $this->assertion($challenge))->assertOk()->assertJsonStructure(['redirect']);
        $this->assertAuthenticatedAs($u);
    }

    public function test_a_wrong_key_site_challenge_or_replayed_counter_is_refused(): void
    {
        $u = $this->user('a@example.test');
        $this->register($u);
        $this->signOut();

        $c = $this->postJson('/login/passkey/options')->json('challenge');
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->postJson('/login/passkey', $this->assertion($c, 1, null, $other))->assertStatus(422);

        $c = $this->postJson('/login/passkey/options')->json('challenge');
        $this->postJson('/login/passkey', $this->assertion($c, 1, 'https://evil.example'))->assertStatus(422);

        $this->postJson('/login/passkey/options');
        $this->postJson('/login/passkey', $this->assertion('a-challenge-the-server-never-made'))->assertStatus(422);

        $c = $this->postJson('/login/passkey/options')->json('challenge');
        $answer = $this->assertion($c, 5);
        $this->postJson('/login/passkey', $answer)->assertOk();
        $this->signOut();
        // The same answer again: its challenge is spent.
        $this->postJson('/login/passkey', $answer)->assertStatus(422);
        // A fresh challenge with a counter that did not rise: the key was copied.
        $c = $this->postJson('/login/passkey/options')->json('challenge');
        $this->postJson('/login/passkey', $this->assertion($c, 5))->assertStatus(422);
        $this->assertGuest();
    }

    public function test_a_passkey_completes_the_code_page_only_for_the_waiting_person(): void
    {
        $u = $this->user('a@example.test');
        $this->register($u);
        $secret = $this->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->json('secret');
        $this->postJson('/connections/security/two-factor/confirm', ['code' => Totp::code($secret, Totp::step())])->assertOk();
        $this->signOut();

        $other = $this->user('b@example.test');
        DB::table('user_two_factor')->insert(['user_id' => $other->id, 'secret_encrypted' => DB::table('user_two_factor')->value('secret_encrypted'), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->post('/login', ['email' => 'b@example.test', 'password' => 'pw-correct'])->assertRedirect('/login/verify');
        $this->assertSame([], $this->postJson('/login/passkey/options')->json('allowCredentials'));
        $c = $this->postJson('/login/passkey/options')->json('challenge');
        $this->postJson('/login/passkey', $this->assertion($c))->assertStatus(422);
        $this->assertGuest();

        $this->post('/login', ['email' => 'a@example.test', 'password' => 'pw-correct'])->assertRedirect('/login/verify');
        $o = $this->postJson('/login/passkey/options')->json();
        $this->assertCount(1, $o['allowCredentials']);
        $this->postJson('/login/passkey', $this->assertion($o['challenge'], 2))->assertOk();
        $this->assertAuthenticatedAs($u);
    }

    public function test_the_operator_issues_a_link_that_sets_a_new_password_once(): void
    {
        $person = $this->user('p@example.test');
        $this->actingAs($person)->postJson('/connections/security/reset-links', ['email' => 'p@example.test'])->assertForbidden();
        $url = $this->actingAs($this->user('op@example.test', true))->postJson('/connections/security/reset-links', ['email' => 'p@example.test', 'clear_second_factor' => true])->assertCreated()->json('url');
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertStringNotContainsString(basename($path), (string) DB::table('account_reset_links')->value('token_hash'));
        DB::table('user_two_factor')->insert(['user_id' => $person->id, 'secret_encrypted' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->signOut();

        $this->post($path, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($path, ['password' => 'a-new-long-password-9', 'password_confirmation' => 'a-new-long-password-9'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('a-new-long-password-9', DB::table('users')->where('id', $person->id)->value('password')));
        $this->assertSame(0, DB::table('user_two_factor')->where('user_id', $person->id)->count());

        $this->post($path, ['password' => 'another-long-password-9', 'password_confirmation' => 'another-long-password-9'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('a-new-long-password-9', DB::table('users')->where('id', $person->id)->value('password')), 'the link works once');
        $this->get('/reset/'.str_repeat('a', 48))->assertRedirect('/login');
    }
}
