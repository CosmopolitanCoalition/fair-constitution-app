<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Services\Auth\SecretTries;
use App\Services\Auth\SessionRegistry;
use App\Support\ApiKeys;
use App\Support\Totp;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane sec-signin (W-0655): every place a secret is tried, and the attempts made without the right.
 *
 * ENTRY_POINTS is the list of the places, read from routes/auth.php, routes/web.php, routes/personal.php,
 * routes/dav.php, routes/oidc.php, the Auth controllers and the middleware. Each row names the kind
 * recorded in sign_in_tries, the counts that apply (pair = account and address, subject = account from
 * every address, address = every account from one address, own = a count the place keeps itself), and
 * the test that makes the attempt. Runs on the sqlite fixture connection only. No request leaves the machine.
 */
class SecuritySignInTest extends TestCase
{
    /** @var list<array{kind: string, method: string, uri: string, secret: string, counts: string, test: string}> */
    public const ENTRY_POINTS = [
        ['kind' => 'password', 'method' => 'POST', 'uri' => 'login', 'secret' => 'account password', 'counts' => 'pair, subject, address', 'test' => 'test_wrong_passwords_are_slowed_then_held_with_one_answer_for_every_account'],
        ['kind' => 'operator_password', 'method' => 'POST', 'uri' => 'operator/login', 'secret' => 'operator password', 'counts' => 'pair, subject, address', 'test' => 'not in this fixture: needs operator_accounts and the instance identity (run sheet step)'],
        ['kind' => 'second_factor', 'method' => 'POST', 'uri' => 'login/verify', 'secret' => 'authenticator or recovery code', 'counts' => 'pair, subject, address', 'test' => 'test_wrong_codes_at_the_code_page_are_slowed_then_held'],
        ['kind' => 'passkey', 'method' => 'POST', 'uri' => 'login/passkey', 'secret' => 'passkey signature', 'counts' => 'pair, subject, address', 'test' => 'test_a_closed_or_deceased_account_is_refused_on_every_path'],
        ['kind' => 'reset_link', 'method' => 'GET', 'uri' => 'reset/{token}', 'secret' => 'operator-issued password link', 'counts' => 'pair, subject, address', 'test' => 'test_wrong_password_links_hold_the_address_for_a_time'],
        ['kind' => 'reset_link', 'method' => 'POST', 'uri' => 'reset/{token}', 'secret' => 'operator-issued password link', 'counts' => 'pair, subject, address', 'test' => 'test_wrong_password_links_hold_the_address_for_a_time'],
        ['kind' => 'provider_state', 'method' => 'GET', 'uri' => 'auth/{slug}/callback', 'secret' => 'outside sign-in state (hash_equals)', 'counts' => 'route throttle; one use, ten minutes', 'test' => 'SignInSecurityTest::test_a_wrong_state_nonce_audience_or_signature_is_refused'],
        ['kind' => 'kiosk_ticket', 'method' => 'GET', 'uri' => 'kiosk/enter', 'secret' => 'signed one-time screen link', 'counts' => 'signature; one use; two minutes; reuse recorded', 'test' => 'test_a_screen_link_works_once_and_ends_by_time'],
        ['kind' => 'api_key', 'method' => 'POST', 'uri' => 'api/v1/kiosk/ticket', 'secret' => 'API key', 'counts' => 'address', 'test' => 'test_a_closed_or_deceased_account_is_refused_on_every_path'],
        ['kind' => 'api_key', 'method' => 'GET', 'uri' => 'api/v1/tasks', 'secret' => 'API key', 'counts' => 'address', 'test' => 'test_wrong_api_keys_hold_one_address_and_not_another'],
        ['kind' => 'api_key', 'method' => 'GET', 'uri' => 'api/v1/device/self', 'secret' => 'paired device key', 'counts' => 'address', 'test' => 'PairSurfacesTest (device level); counted like the other key doors in ProveDeviceLevel'],
        ['kind' => 'app_password', 'method' => 'PROPFIND', 'uri' => 'dav/{path?}', 'secret' => 'calendar sync app password', 'counts' => 'pair, subject, address, own per address', 'test' => 'test_wrong_app_passwords_are_counted_per_user_name'],
        ['kind' => 'pairing_code', 'method' => 'POST', 'uri' => 'settings/interfaces/pair/check', 'secret' => 'device pairing code', 'counts' => 'own per person, address', 'test' => 'test_pairing_codes_are_counted_per_address_across_people'],
        ['kind' => 'pairing_code', 'method' => 'POST', 'uri' => 'settings/interfaces/pair', 'secret' => 'device pairing code', 'counts' => 'own per person, address', 'test' => 'DevicePairingTest::test_guessing_codes_is_throttled'],
        ['kind' => 'pairing_poll', 'method' => 'POST', 'uri' => 'api/v1/devices/pair/poll', 'secret' => 'device poll secret (48 letters, hash stored)', 'counts' => 'route throttle; one key, once', 'test' => 'DevicePairingTest::test_a_code_works_once'],
        ['kind' => 'display_pin', 'method' => 'POST', 'uri' => 'display/unlock', 'secret' => 'display PIN', 'counts' => 'own per person (5 in 15 minutes, 20 a day); recorded', 'test' => 'SharedDisplayTest (429 after the limit)'],
        ['kind' => 'display_passkey', 'method' => 'POST', 'uri' => 'display/passkey', 'secret' => 'passkey signature', 'counts' => 'route throttle', 'test' => 'SharedDisplayTest'],
        ['kind' => 'locked_area_pin', 'method' => 'POST', 'uri' => 'locked-area/unlock', 'secret' => 'locked area PIN or authenticator code', 'counts' => 'own per person (PIN); pair, subject, address (code); recorded', 'test' => 'LockedAreaTest::test_too_many_wrong_pins_refuse_the_pin_for_a_time'],
        ['kind' => 'second_factor_step', 'method' => 'POST', 'uri' => 'connections/secrets/{id}/reveal', 'secret' => 'authenticator code before a secret is shown', 'counts' => 'pair, subject, address', 'test' => 'test_a_secret_is_shown_or_shared_only_after_a_fresh_code_and_wrong_codes_are_held'],
        ['kind' => 'second_factor_step', 'method' => 'POST', 'uri' => 'connections/secrets/{id}/grants', 'secret' => 'authenticator code before a grant', 'counts' => 'pair, subject, address', 'test' => 'test_a_secret_is_shown_or_shared_only_after_a_fresh_code_and_wrong_codes_are_held'],
        ['kind' => 'second_factor_step', 'method' => 'POST', 'uri' => 'connections/secrets/{id}/transfer', 'secret' => 'authenticator code before a transfer', 'counts' => 'pair, subject, address', 'test' => 'SignInSecurityTest::test_showing_a_stored_secret_needs_a_code_when_the_second_factor_is_on'],
        ['kind' => 'second_factor_step', 'method' => 'POST', 'uri' => 'connections/security/two-factor/stop', 'secret' => 'password and authenticator code', 'counts' => 'pair, subject, address', 'test' => 'test_the_password_asked_again_is_counted'],
        ['kind' => 'password_check', 'method' => 'POST', 'uri' => 'connections/security/two-factor', 'secret' => 'account password asked again', 'counts' => 'pair, subject, address', 'test' => 'test_the_password_asked_again_is_counted'],
        // Lane credential-homes (W-0681): adding a home for the credentials asks for the password again, and the code when the second factor is on.
        ['kind' => 'password_check', 'method' => 'POST', 'uri' => 'connections/homes', 'secret' => 'account password asked again, then authenticator code', 'counts' => 'pair, subject, address; route throttle', 'test' => 'CredentialHomesTest::test_a_chosen_home_gets_a_key_only_it_can_open_and_a_node_not_chosen_gets_nothing'],
        ['kind' => 'hook_secret', 'method' => 'POST', 'uri' => 'hooks/routines/{secret}', 'secret' => 'routine hook address (48 letters, hash stored)', 'counts' => 'address', 'test' => 'test_unknown_hook_addresses_hold_the_address'],
        ['kind' => 'invite_code', 'method' => 'GET', 'uri' => 'i/{token}', 'secret' => 'invite code', 'counts' => 'own per address (20 in 10 minutes); recorded', 'test' => 'not in this fixture: the invites table lives in the baseline schema'],
        ['kind' => 'oidc_client', 'method' => 'POST', 'uri' => 'oauth/token', 'secret' => 'OIDC client secret and code', 'counts' => 'address', 'test' => 'test_the_oidc_token_door_holds_wrong_secrets_and_refuses_an_empty_secret'],
    ];

    private $passkey;

    private string $credentialId = 'credential-id-sec-0001';

    private string $host;

    private string $origin;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('device_pairings');
        Schema::dropIfExists('users');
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
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links',
            '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households', '2026_12_17_120000_create_device_pairings',
            '2026_12_22_120000_create_person_change_feed', '2027_01_03_120000_create_dav_objects', '2027_01_05_100000_create_sign_in_tries',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $site = Request::create(url('/'));
        $this->host = $site->getHost();
        $this->origin = $site->getSchemeAndHttpHost();
        $this->passkey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw-correct'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The next requests come from this address. */
    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
    }

    /** The first error the last request flashed for one field. */
    private function errorFor(string $field): ?string
    {
        $bag = $this->app['session.store']->get('errors');

        return $bag ? $bag->getBag('default')->first($field) : null;
    }

    private function login(string $email, string $password)
    {
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    /** @return array{0: string, 1: list<string>} the authenticator secret and the recovery codes */
    private function turnOnSecondFactor(User $u): array
    {
        $secret = $this->actingAs($u)->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->assertOk()->json('secret');
        $codes = $this->postJson('/connections/security/two-factor/confirm', ['code' => Totp::code($secret, Totp::step())])->assertOk()->json('recovery_codes');

        return [$secret, $codes];
    }

    private function tries(string $kind, ?string $outcome = null): int
    {
        return DB::table('sign_in_tries')->where('kind', $kind)->when($outcome !== null, fn ($q) => $q->where('outcome', $outcome))->count();
    }

    private function bearer(string $key): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'];
    }

    /** A key that has the right shape and belongs to nobody. Built from pieces so no scan reads it as a real key. */
    private function strangerKey(): string
    {
        return 'cga'.'_'.Str::random(40);
    }

    private function propfind(string $user, string $password)
    {
        $body = '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>';

        return $this->call('PROPFIND', '/dav/', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode($user.':'.$password), 'HTTP_DEPTH' => '0', 'CONTENT_TYPE' => 'application/xml; charset=utf-8',
        ], $body);
    }

    public function test_the_list_names_a_live_route_for_every_entry_point(): void
    {
        $have = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $m) {
                $have[$m.' '.$route->uri()] = true;
            }
        }
        foreach (self::ENTRY_POINTS as $e) {
            $this->assertArrayHasKey($e['method'].' '.$e['uri'], $have, 'The list names a route that does not exist: '.$e['method'].' '.$e['uri']);
            $this->assertNotSame('', $e['test']);
        }
    }

    public function test_wrong_passwords_are_slowed_then_held_with_one_answer_for_every_account(): void
    {
        $ann = $this->person('ann@example.test');
        $failed = trans('auth.failed');

        // Five wrong passwords from one address: each answer is the same for a known and an unknown account.
        foreach (range(1, 5) as $i) {
            $this->fromIp('10.0.0.1')->login('ann@example.test', 'wrong-'.$i)->assertSessionHasErrors('email');
            $this->assertSame($failed, $this->errorFor('email'));
            $this->fromIp('10.0.0.9')->login('nobody@example.test', 'wrong-'.$i)->assertSessionHasErrors('email');
            $this->assertSame($failed, $this->errorFor('email'));
        }
        // The sixth try is held, even with the right password. Known and unknown accounts read alike.
        $this->fromIp('10.0.0.1')->login('ann@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $heldKnown = (string) $this->errorFor('email');
        $this->assertGuest();
        $this->fromIp('10.0.0.9')->login('nobody@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $heldUnknown = (string) $this->errorFor('email');
        $this->assertNotSame($failed, $heldKnown);
        $this->assertSame(preg_replace('/\d+/', 'N', $heldKnown), preg_replace('/\d+/', 'N', $heldUnknown));

        // One address cannot lock the person out: from another address the right password works.
        $this->fromIp('10.0.0.2')->login('ann@example.test', 'pw-correct')->assertRedirect();
        $this->assertAuthenticatedAs($ann);
        $this->signOut();

        // The hold on the first address ends by time.
        $this->travel(61)->seconds();
        $this->fromIp('10.0.0.1')->login('ann@example.test', 'pw-correct')->assertRedirect();
        $this->assertAuthenticatedAs($ann);

        // Every try is recorded. The known account's rows name it, the unknown account's rows do not.
        $this->assertSame(5, DB::table('sign_in_tries')->where('kind', 'password')->where('outcome', 'wrong')->where('user_id', $ann->id)->count());
        $this->assertSame(5, DB::table('sign_in_tries')->where('kind', 'password')->where('outcome', 'wrong')->whereNull('user_id')->count());
        $this->assertSame(1, DB::table('sign_in_tries')->where('kind', 'password')->where('outcome', 'held')->where('user_id', $ann->id)->count());
        // The typed account is never stored as text.
        $this->assertSame(0, DB::table('sign_in_tries')->where('subject_hash', 'like', '%@%')->count());
    }

    public function test_many_addresses_cannot_try_one_account_without_limit_and_the_operator_can_end_the_hold(): void
    {
        config(['signin.defaults.subject.tries' => 6, 'signin.defaults.share.tries' => 3]);
        $ann = $this->person('ann@example.test');
        // Each address adds at most three tries to the account count. Two addresses reach the limit of six.
        foreach (['10.0.1.1', '10.0.1.2'] as $ip) {
            foreach (range(1, 4) as $i) {
                $this->fromIp($ip)->login('ann@example.test', 'guess-'.$i)->assertSessionHasErrors('email');
            }
        }
        // A third address, with the right password, is held: the account is held from every address.
        $this->fromIp('10.0.1.3')->login('ann@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $this->assertNotSame(trans('auth.failed'), $this->errorFor('email'));
        $this->assertGuest();

        // The operator ends the hold at once. The act is recorded.
        $this->artisan('signin:release', ['kind' => 'password', 'subject' => 'ann@example.test'])->assertSuccessful();
        $this->assertSame(1, $this->tries('password', 'released'));
        $this->fromIp('10.0.1.3')->login('ann@example.test', 'pw-correct')->assertRedirect();
        $this->assertAuthenticatedAs($ann);
    }

    public function test_the_check_command_reads_the_limits_and_the_records(): void
    {
        $this->fromIp('10.0.1.9')->login('nobody@example.test', 'guess')->assertSessionHasErrors('email');
        $this->artisan('signin:check', ['--hours' => 1])->assertSuccessful();
        $this->assertSame(1, $this->tries('password', 'wrong'));
    }

    public function test_one_address_cannot_try_many_accounts_without_limit(): void
    {
        config(['signin.defaults.address.tries' => 6]);
        $this->person('ann@example.test');
        foreach (range(1, 6) as $i) {
            $this->fromIp('10.0.2.1')->login("person$i@example.test", 'guess')->assertSessionHasErrors('email');
            $this->assertSame(trans('auth.failed'), $this->errorFor('email'));
        }
        // The seventh account from the same address is held, the right password too. Another address is free.
        $this->fromIp('10.0.2.1')->login('ann@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->fromIp('10.0.2.2')->login('ann@example.test', 'pw-correct')->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_wrong_codes_at_the_code_page_are_slowed_then_held(): void
    {
        $ann = $this->person('ann@example.test');
        [$secret] = $this->turnOnSecondFactor($ann);
        $this->signOut();

        $this->fromIp('10.0.3.1')->login('ann@example.test', 'pw-correct')->assertRedirect('/login/verify');
        foreach (range(1, 5) as $i) {
            $this->fromIp('10.0.3.1')->post('/login/verify', ['code' => '00000'.$i])->assertSessionHasErrors('code');
            $this->assertSame('That code is not right.', $this->errorFor('code'));
        }
        // Held: the right code is refused for a time, and the person is not signed in.
        $this->fromIp('10.0.3.1')->post('/login/verify', ['code' => Totp::code($secret, Totp::step() + 1)])->assertSessionHasErrors('code');
        $this->assertNotSame('That code is not right.', $this->errorFor('code'));
        $this->assertGuest();
        $this->assertSame(5, DB::table('sign_in_tries')->where('kind', 'second_factor')->where('outcome', 'wrong')->where('user_id', $ann->id)->count());

        $this->travel(61)->seconds();
        $this->fromIp('10.0.3.1')->post('/login/verify', ['code' => Totp::code($secret, Totp::step() + 1)]);
        $this->assertAuthenticatedAs($ann);
    }

    public function test_a_secret_is_shown_or_shared_only_after_a_fresh_code_and_wrong_codes_are_held(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/connections/secrets', ['name' => 'k', 'provider' => 'p', 'value' => 'stored-value-123456'])->assertCreated();
        $id = (string) DB::table('user_secrets')->value('id');
        [$secret] = $this->turnOnSecondFactor($ann);

        // A signed-in session alone does not show the secret or make a grant.
        $this->fromIp('10.0.4.1')->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct'])->assertStatus(422);
        $this->fromIp('10.0.4.1')->postJson("/connections/secrets/$id/grants", ['email' => 'ann@example.test'])->assertStatus(422);
        foreach (range(1, 3) as $i) {
            $this->fromIp('10.0.4.1')->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct', 'code' => '11111'.$i])->assertStatus(422);
        }
        // Five wrong codes in all: the sixth is held, even when right.
        $this->fromIp('10.0.4.1')->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct', 'code' => Totp::code($secret, Totp::step() + 1)])->assertStatus(429);
        $this->assertSame(5, $this->tries('second_factor_step', 'wrong'));

        $this->travel(61)->seconds();
        $this->fromIp('10.0.4.1')->postJson("/connections/secrets/$id/reveal", ['password' => 'pw-correct', 'code' => Totp::code($secret, Totp::step() + 1)])
            ->assertOk()->assertJsonPath('value', 'stored-value-123456');
    }

    public function test_the_password_asked_again_is_counted(): void
    {
        // Three tries per address here, so the route's own limit of six a minute is not reached first.
        config(['signin.defaults.pair.tries' => 3]);
        $ann = $this->person('ann@example.test');
        foreach (range(1, 3) as $i) {
            $this->actingAs($ann)->fromIp('10.0.5.1')->postJson('/connections/security/two-factor', ['password' => 'wrong-'.$i])->assertStatus(422);
        }
        $this->actingAs($ann)->fromIp('10.0.5.1')->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->assertStatus(429);
        $this->assertSame(3, DB::table('sign_in_tries')->where('kind', 'password_check')->where('user_id', $ann->id)->where('outcome', 'wrong')->count());
        // The same person from another address is not held by the first address.
        $this->actingAs($ann)->fromIp('10.0.5.2')->postJson('/connections/security/two-factor', ['password' => 'pw-correct'])->assertOk();
    }

    public function test_wrong_password_links_hold_the_address_for_a_time(): void
    {
        config(['signin.defaults.address.tries' => 3]);
        $ann = $this->person('ann@example.test');
        $token = Str::random(48);
        DB::table('account_reset_links')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'token_hash' => hash('sha256', $token),
            'issued_by' => $ann->id, 'clears_second_factor' => false, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (range(1, 3) as $i) {
            $this->fromIp('10.0.6.1')->get('/reset/'.Str::random(48))->assertRedirect('/login');
        }
        // Held: the live link reads like a dead link from this address, and the password does not change.
        $this->fromIp('10.0.6.1')->post('/reset/'.$token, ['password' => 'a-new-long-password-9', 'password_confirmation' => 'a-new-long-password-9'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('pw-correct', (string) DB::table('users')->where('id', $ann->id)->value('password')));
        $this->assertSame(3, $this->tries('reset_link', 'wrong'));

        $this->travel(16)->minutes();
        $this->fromIp('10.0.6.1')->post('/reset/'.$token, ['password' => 'a-new-long-password-9', 'password_confirmation' => 'a-new-long-password-9'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('a-new-long-password-9', (string) DB::table('users')->where('id', $ann->id)->value('password')));
    }

    public function test_wrong_api_keys_hold_one_address_and_not_another(): void
    {
        config(['signin.kinds.api_key.address.tries' => 3]);
        $ann = $this->person('ann@example.test');
        $key = ApiKeys::issue($ann->id, 'Script', ['tasks:read'])['key'];
        foreach (range(1, 3) as $i) {
            $this->fromIp('10.0.7.1')->getJson('/api/v1/tasks', $this->bearer($this->strangerKey()))->assertStatus(401)->assertJsonPath('message', 'Missing or invalid API key.');
        }
        $this->fromIp('10.0.7.1')->getJson('/api/v1/tasks', $this->bearer($key))->assertStatus(429);
        $this->fromIp('10.0.7.2')->getJson('/api/v1/tasks', $this->bearer($key))->assertOk();
        $this->assertSame(3, $this->tries('api_key', 'wrong'));
        // A call with no key is not counted as a guess.
        $this->fromIp('10.0.7.3')->getJson('/api/v1/tasks')->assertStatus(401);
        $this->assertSame(3, $this->tries('api_key', 'wrong'));
    }

    public function test_wrong_app_passwords_are_counted_per_user_name(): void
    {
        $ann = $this->person('ann@example.test');
        $appPassword = ApiKeys::issue($ann->id, 'Phone', ['dav'])['key'];
        foreach (range(1, 5) as $i) {
            $this->fromIp('10.0.8.1')->propfind('ann@example.test', $this->strangerKey())->assertStatus(401);
        }
        // The sixth try with this user name from this address waits, even with the right app password.
        $this->fromIp('10.0.8.1')->propfind('ann@example.test', $appPassword)->assertStatus(429);
        // Another address is not held by the first one.
        $this->fromIp('10.0.8.2')->propfind('ann@example.test', $appPassword)->assertStatus(207);
        // The owner reads the wrong tries: the rows name the account the user name points at.
        $this->assertSame(5, DB::table('sign_in_tries')->where('kind', 'app_password')->where('outcome', 'wrong')->where('user_id', $ann->id)->count());
    }

    public function test_pairing_codes_are_counted_per_address_across_people(): void
    {
        config(['signin.kinds.pairing_code.address.tries' => 3]);
        foreach (['a', 'b', 'c'] as $n) {
            $this->actingAs($this->person("$n@example.test"))->fromIp('10.0.9.1')->postJson('/settings/interfaces/pair/check', ['code' => 'ABCD-EFGH'])->assertStatus(422);
        }
        // A fourth account from the same address is held. One wrong code per account stayed under each person's own limit.
        $this->actingAs($this->person('d@example.test'))->fromIp('10.0.9.1')->postJson('/settings/interfaces/pair/check', ['code' => 'ABCD-EFGH'])->assertStatus(429);
        $this->actingAs($this->person('e@example.test'))->fromIp('10.0.9.2')->postJson('/settings/interfaces/pair/check', ['code' => 'ABCD-EFGH'])->assertStatus(422);
        $this->assertSame(4, $this->tries('pairing_code', 'wrong'));
    }

    public function test_unknown_hook_addresses_hold_the_address(): void
    {
        config(['signin.kinds.hook_secret.address.tries' => 3]);
        foreach (range(1, 4) as $i) {
            $this->fromIp('10.0.10.1')->postJson('/hooks/routines/'.Str::random(48), [])->assertNotFound();
        }
        $this->assertSame(3, $this->tries('hook_secret', 'wrong'));
        $this->assertSame(1, $this->tries('hook_secret', 'held'));
        $this->assertGreaterThan(0, app(SecretTries::class)->wait('hook_secret', null, Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '10.0.10.1'])));
    }

    public function test_the_oidc_token_door_holds_wrong_secrets_and_refuses_an_empty_secret(): void
    {
        config(['signin.kinds.oidc_client.address.tries' => 3, 'matrix.oidc.client.id' => 'client-one', 'matrix.oidc.client.secret' => 'right-'.'value-1']);
        foreach (range(1, 3) as $i) {
            $this->fromIp('10.0.11.1')->post('/oauth/token', ['client_id' => 'client-one', 'client_secret' => 'wrong-'.$i, 'grant_type' => 'authorization_code'])
                ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        }
        // Held: the right secret now gets the same answer as a wrong one.
        $this->fromIp('10.0.11.1')->post('/oauth/token', ['client_id' => 'client-one', 'client_secret' => 'right-'.'value-1', 'grant_type' => 'authorization_code', 'code' => 'x', 'code_verifier' => 'y', 'redirect_uri' => 'z'])
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        // A node with no client secret set refuses an empty secret.
        config(['matrix.oidc.client.secret' => null]);
        $this->fromIp('10.0.11.2')->post('/oauth/token', ['client_id' => 'client-one', 'client_secret' => '', 'grant_type' => 'authorization_code'])
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_screen_link_works_once_and_ends_by_time(): void
    {
        $ann = $this->person('ann@example.test');
        $key = ApiKeys::issue($ann->id, 'Hall screen', ['kiosk:login'])['key'];
        $url = $this->postJson('/api/v1/kiosk/ticket', ['to' => '/connections/security'], $this->bearer($key))->assertOk()->json('url');
        $this->get($url)->assertRedirect('/connections/security');
        $this->assertAuthenticatedAs($ann, 'web');
        $this->signOut();
        // A copied link does not work a second time. The reuse is recorded for the owner.
        $this->get($url)->assertStatus(403);
        $this->assertGuest();
        $this->assertSame(1, DB::table('sign_in_tries')->where('kind', 'kiosk_ticket')->where('user_id', $ann->id)->count());

        // A link that was never used ends after two minutes.
        $late = $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($key))->assertOk()->json('url');
        $this->travel(3)->minutes();
        $this->get($late)->assertStatus(403);
        $this->assertGuest();
    }

    public function test_the_session_id_changes_at_sign_in_and_at_the_code_page(): void
    {
        $ann = $this->person('ann@example.test');
        $cookie = (string) config('session.cookie');
        $first = Str::random(40);
        $this->withCookie($cookie, $first)->login('ann@example.test', 'pw-correct')->assertRedirect();
        $this->assertAuthenticatedAs($ann);
        $this->assertNotSame($first, $this->app['session.store']->getId());

        [$secret] = $this->turnOnSecondFactor($ann);
        $this->signOut();
        $this->withCookie($cookie, Str::random(40))->login('ann@example.test', 'pw-correct')->assertRedirect('/login/verify');
        $waiting = $this->app['session.store']->getId();
        $this->withCookie($cookie, $waiting)->post('/login/verify', ['code' => Totp::code($secret, Totp::step() + 1)])->assertRedirect();
        $this->assertAuthenticatedAs($ann);
        $this->assertNotSame($waiting, $this->app['session.store']->getId());
    }

    public function test_a_copied_session_stops_after_sign_out_everywhere_and_after_a_password_change(): void
    {
        $ann = $this->person('ann@example.test');
        $cookie = (string) config('session.cookie');

        // Sign in, then use the session once so it is listed.
        $this->withCookie($cookie, Str::random(40))->login('ann@example.test', 'pw-correct')->assertRedirect();
        $copied = $this->app['session.store']->getId();
        $this->app['auth']->forgetGuards();
        $this->withCookie($cookie, $copied)->get('/connections/security', ['X-Inertia' => 'true'])->assertOk();
        $this->assertSame(1, DB::table('user_sessions')->where('session_hash', hash('sha256', $copied))->count());
        $remember = DB::table('users')->where('id', $ann->id)->value('remember_token');

        // Sign out everywhere (from another device). The copied cookie no longer opens a page.
        app(SessionRegistry::class)->revoke((string) $ann->id);
        $this->app['auth']->forgetGuards();
        $this->withCookie($cookie, $copied)->get('/connections/security')->assertRedirect('/login');
        $this->assertNotSame($remember, DB::table('users')->where('id', $ann->id)->value('remember_token'));

        // A password change on the node console signs every session out too.
        $this->app['auth']->forgetGuards();
        $this->withCookie($cookie, Str::random(40))->login('ann@example.test', 'pw-correct')->assertRedirect();
        $second = $this->app['session.store']->getId();
        $this->app['auth']->forgetGuards();
        $this->withCookie($cookie, $second)->get('/connections/security', ['X-Inertia' => 'true'])->assertOk();
        $this->artisan('user:reset-password', ['email' => 'ann@example.test', '--password' => 'another-long-password-9'])->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $this->withCookie($cookie, $second)->get('/connections/security')->assertRedirect('/login');
        $this->assertNotNull(DB::table('user_sessions')->where('session_hash', hash('sha256', $second))->value('revoked_at'));
    }

    public function test_a_signed_out_session_stays_out_when_the_cache_is_cleared(): void
    {
        $ann = $this->person('ann@example.test');
        $id = Str::random(40);
        DB::table('user_sessions')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'session_hash' => hash('sha256', $id),
            'created_at' => now(), 'last_seen_at' => now(), 'revoked_at' => now()]);
        Cache::flush();

        $store = $this->app['session.store'];
        $store->setId($id);
        $store->start();
        $store->forget('session_registry');
        $this->app['auth']->forgetGuards();
        $store->put(Auth::guard('web')->getName(), (string) $ann->id);
        $request = Request::create('/connections/security', 'GET');
        $request->setLaravelSession($store);
        $this->app->instance('request', $request);

        $this->assertFalse(app(SessionRegistry::class)->touch($request, (string) $ann->id));
        $response = app(TrackSignedInSession::class)->handle($request, fn () => response('opened'));
        $this->assertTrue($response->isRedirect());
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_a_closed_or_deceased_account_is_refused_on_every_path(): void
    {
        $open = $this->person('open@example.test');
        $closed = $this->person('closed@example.test');
        $dead = $this->person('dead@example.test');
        $closedKey = ApiKeys::issue($closed->id, 'Script', ['tasks:read', 'kiosk:login'])['key'];
        $closedApp = ApiKeys::issue($closed->id, 'Phone', ['dav'])['key'];
        $this->registerPasskey($closed);
        $this->signOut();
        DB::table('users')->where('id', $closed->id)->update(['status' => 'closed']);
        DB::table('users')->where('id', $dead->id)->update(['status' => 'deceased']);

        // Password: the same answer as a wrong password.
        $this->fromIp('10.0.12.1')->login('open@example.test', 'wrong')->assertSessionHasErrors('email');
        $wrong = $this->errorFor('email');
        $this->fromIp('10.0.12.2')->login('closed@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $this->assertSame($wrong, $this->errorFor('email'));
        $this->fromIp('10.0.12.3')->login('dead@example.test', 'pw-correct')->assertSessionHasErrors('email');
        $this->assertSame($wrong, $this->errorFor('email'));
        $this->assertGuest();

        // API key and the screen ticket: the same answer as a key nobody holds.
        $this->fromIp('10.0.12.4')->getJson('/api/v1/tasks', $this->bearer($closedKey))->assertStatus(401)->assertJsonPath('message', 'Missing or invalid API key.');
        $this->fromIp('10.0.12.4')->postJson('/api/v1/kiosk/ticket', [], $this->bearer($closedKey))->assertStatus(401);

        // Calendar sync app password: the same answer as a wrong one.
        $wrongBody = $this->fromIp('10.0.12.5')->propfind('open@example.test', $this->strangerKey())->assertStatus(401)->getContent();
        $this->assertSame($wrongBody, $this->fromIp('10.0.12.6')->propfind('closed@example.test', $closedApp)->assertStatus(401)->getContent());

        // Passkey: refused like a key the node does not know.
        $challenge = $this->fromIp('10.0.12.7')->postJson('/login/passkey/options')->json('challenge');
        $this->fromIp('10.0.12.7')->postJson('/login/passkey', $this->assertion($challenge))->assertStatus(422)->assertJsonPath('message', 'That passkey was not accepted.');
        $this->assertGuest();

        // The code page: an account closed while it waits gets the answer of a wrong code.
        [$secret] = $this->turnOnSecondFactor($open);
        $this->signOut();
        $this->fromIp('10.0.12.8')->login('open@example.test', 'pw-correct')->assertRedirect('/login/verify');
        DB::table('users')->where('id', $open->id)->update(['status' => 'closed']);
        $this->fromIp('10.0.12.8')->post('/login/verify', ['code' => Totp::code($secret, Totp::step() + 1)])->assertSessionHasErrors('code');
        $this->assertSame('That code is not right.', $this->errorFor('code'));
        $this->assertGuest();
    }

    public function test_only_the_hash_of_a_secret_is_stored_and_compares_are_constant_time(): void
    {
        $ann = $this->person('ann@example.test');
        $issued = ApiKeys::issue($ann->id, 'Script', ['tasks:read']);
        foreach ((array) DB::table('api_keys')->where('id', $issued['id'])->first() as $value) {
            $this->assertStringNotContainsString(substr($issued['key'], 4), (string) $value, 'The key is stored only as a hash.');
        }
        $this->assertSame(hash('sha256', $issued['key']), DB::table('api_keys')->where('id', $issued['id'])->value('key_hash'));

        [, $codes] = $this->turnOnSecondFactor($ann);
        $stored = (string) DB::table('user_two_factor')->where('user_id', $ann->id)->value('recovery_codes');
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $stored, 'Recovery codes are stored only as hashes.');
        }

        // The compares of secrets that are not found by their hash use hash_equals.
        foreach (['app/Support/Totp.php', 'app/Services/Auth/TwoFactor.php', 'app/Services/Oidc/OidcProviderService.php', 'app/Http/Controllers/Auth/ExternalSignInController.php'] as $file) {
            $this->assertStringContainsString('hash_equals(', (string) file_get_contents(base_path($file)), $file);
        }
    }

    public function test_the_owner_and_the_operator_read_the_tries(): void
    {
        $ann = $this->person('ann@example.test');
        $op = $this->person('op@example.test', true);
        $this->fromIp('10.0.13.1')->login('ann@example.test', 'wrong')->assertSessionHasErrors('email');
        $this->fromIp('10.0.13.1')->login('nobody@example.test', 'wrong')->assertSessionHasErrors('email');

        $own = $this->actingAs($ann)->get('/connections/security', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertCount(1, $own['signInTries']);
        $this->assertSame('password', $own['signInTries'][0]['kind']);
        $this->assertSame([], $own['nodeSignInTries'], 'Only the operator reads the whole node.');

        $node = $this->actingAs($op)->get('/connections/security', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertCount(2, $node['nodeSignInTries']);
        $this->assertSame([false, true], collect($node['nodeSignInTries'])->pluck('known_account')->sort()->values()->all());
    }

    // Passkey helpers, the same software authenticator as PasskeyAndResetTest.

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

    private function clientData(string $type, string $challenge): string
    {
        return OidcClient::b64url(json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin]));
    }

    private function attestation(): string
    {
        $ec = openssl_pkey_get_details($this->passkey)['ec'];
        $cose = "\xA5"."\x01\x02"."\x03\x26"."\x20\x01"."\x21".$this->bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))."\x22".$this->bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $auth = $this->authData(0x45, 0, str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$cose);

        return OidcClient::b64url("\xA3".$this->text('fmt').$this->text('none').$this->text('attStmt')."\xA0".$this->text('authData').$this->bytes($auth));
    }

    private function registerPasskey(User $u): void
    {
        $challenge = $this->actingAs($u)->postJson('/connections/security/passkeys/options')->assertOk()->json('challenge');
        $this->postJson('/connections/security/passkeys', ['name' => 'Laptop', 'clientDataJSON' => $this->clientData('webauthn.create', $challenge), 'attestationObject' => $this->attestation()])->assertCreated();
    }

    private function assertion(string $challenge, int $count = 1): array
    {
        $client = $this->clientData('webauthn.get', $challenge);
        $auth = $this->authData(0x05, $count);
        openssl_sign($auth.hash('sha256', OidcClient::unb64url($client), true), $sig, $this->passkey, OPENSSL_ALGO_SHA256);

        return ['id' => OidcClient::b64url($this->credentialId), 'clientDataJSON' => $client, 'authenticatorData' => OidcClient::b64url($auth), 'signature' => OidcClient::b64url($sig)];
    }
}
