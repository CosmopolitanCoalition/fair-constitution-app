<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The shared display, proven further: take-over by passkey, no operator rights for a display a PIN
 * opened, guest turns that never use a member's own model key, and the idle lock.
 * Runs on the sqlite fixture connection with a minimal users table. Passkeys are made by a software
 * authenticator built in the test, as in PasskeyAndResetTest.
 */
class DisplayProofTest extends TestCase
{
    /** The site as the test requests see it. It follows APP_URL, which differs between boxes. */
    private string $host;

    private string $origin;

    /** One software authenticator per person: email => [credential id, private key]. */
    private array $devices = [];

    protected function setUp(): void
    {
        parent::setUp();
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_12_180000_passkeys_and_reset_links', '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_14_140000_create_display_pins_table', '2026_12_15_170000_create_display_settings_table'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null, 'display.idle_minutes' => 15]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
        $site = \Illuminate\Http\Request::create(url('/'));
        $this->host = $site->getHost();
        $this->origin = $site->getSchemeAndHttpHost();
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Head $a with $b joined as an adult. Returns the household id. */
    private function pair(User $a, User $b): string
    {
        $h = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$h->id}/invite", ['email' => $b->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$h->id}/respond", ['accept' => true])->assertOk();

        return $h->id;
    }

    /** The display of $a: a kiosk session signed in as $a. */
    private function display(User $a): void
    {
        $this->actingAs($a)->withSession(['kiosk' => true, 'jarvis_shell' => true]);
    }

    private function bytes(string $s): string
    {
        return (strlen($s) < 24 ? chr(0x40 | strlen($s)) : (strlen($s) < 256 ? "\x58".chr(strlen($s)) : "\x59".pack('n', strlen($s)))).$s;
    }

    private function text(string $s): string
    {
        return chr(0x60 | strlen($s)).$s;
    }

    private function clientData(string $type, string $challenge): string
    {
        return OidcClient::b64url(json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin]));
    }

    /** The person makes a passkey on their own sign-in. The device keeps the private key. */
    private function addPasskey(User $u): void
    {
        $credentialId = 'credential-'.substr((string) $u->id, 0, 8);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->devices[$u->email] = [$credentialId, $key];
        $ec = openssl_pkey_get_details($key)['ec'];
        $cose = "\xA5"."\x01\x02"."\x03\x26"."\x20\x01"."\x21".$this->bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))."\x22".$this->bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
        $auth = hash('sha256', $this->host, true).chr(0x45).pack('N', 0).str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.$cose;
        $attestation = OidcClient::b64url("\xA3".$this->text('fmt').$this->text('none').$this->text('attStmt')."\xA0".$this->text('authData').$this->bytes($auth));
        $challenge = $this->actingAs($u)->postJson('/connections/security/passkeys/options')->assertOk()->json('challenge');
        $this->postJson('/connections/security/passkeys', ['name' => 'Phone', 'clientDataJSON' => $this->clientData('webauthn.create', $challenge), 'attestationObject' => $attestation])->assertCreated();
    }

    /** What the person's device answers to a passkey request. */
    private function assertion(User $u, string $challenge, int $count): array
    {
        [$credentialId, $key] = $this->devices[$u->email];
        $client = $this->clientData('webauthn.get', $challenge);
        $auth = hash('sha256', $this->host, true).chr(0x05).pack('N', $count);
        openssl_sign($auth.hash('sha256', OidcClient::unb64url($client), true), $sig, $key, OPENSSL_ALGO_SHA256);

        return ['id' => OidcClient::b64url($credentialId), 'clientDataJSON' => $client, 'authenticatorData' => OidcClient::b64url($auth), 'signature' => OidcClient::b64url($sig)];
    }

    /** One assistant turn from the display. */
    private function say(string $message): array
    {
        return $this->postJson('/node/assistant/chat', ['message' => $message])->assertOk()->json();
    }

    public function test_a_member_takes_over_the_display_with_their_passkey(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $c = $this->user('cy@example.test');
        $this->pair($a, $b);
        $this->addPasskey($b);
        $this->addPasskey($c);

        // A session that is not a shared display gets no passkey request for another person.
        $this->actingAs($a)->postJson('/display/passkey/options', ['user_id' => $b->id])->assertStatus(403);

        $this->display($a);
        $people = $this->getJson('/display/people')->assertOk()->json('people');
        $this->assertEquals(['Ann' => false, 'Bo' => true], array_column($people, 'has_passkey', 'name'));

        // No passkey request is made for a person outside the household.
        $this->postJson('/display/passkey/options', ['user_id' => $c->id])->assertNotFound();

        // The request for Bo offers only Bo's passkey.
        $options = $this->postJson('/display/passkey/options', ['user_id' => $b->id])->assertOk()->json();
        $this->assertSame([OidcClient::b64url($this->devices[$b->email][0])], array_column($options['allowCredentials'], 'id'));

        // A valid passkey of a person outside the household does not open the display.
        $this->postJson('/display/passkey', $this->assertion($c, $options['challenge'], 1))->assertStatus(422);
        $this->assertAuthenticatedAs($a);
        $this->assertNull(session('display.opened_by'));

        // The challenge works once. Bo's answer to the used challenge is refused.
        $this->postJson('/display/passkey', $this->assertion($b, $options['challenge'], 1))->assertStatus(422);
        $this->assertAuthenticatedAs($a);

        // Bo answers a fresh challenge and the display becomes his.
        $challenge = $this->postJson('/display/passkey/options', ['user_id' => $b->id])->assertOk()->json('challenge');
        $this->postJson('/display/passkey', $this->assertion($b, $challenge, 2))->assertOk()->assertJsonPath('redirect', '/workspace');
        $this->assertAuthenticatedAs($b);
        $this->assertTrue(session('kiosk'), 'The display stays a display.');
        $this->assertSame('passkey', session('display.opened_by'));
        $this->assertNull(session('jarvis_shell'), 'Nothing of the session before is kept.');
        $view = $this->getJson('/display/people')->assertOk()->json();
        $this->assertSame($b->id, $view['me']);
        $this->assertFalse($view['limited'], 'A passkey is a full sign-in.');
    }

    public function test_a_display_opened_with_a_pin_has_no_operator_rights(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test', true); // Bo is the operator of the node
        $this->pair($a, $b);
        $this->addPasskey($b);
        app(SharedDisplay::class)->setPin($b->id, '4071');
        $people = fn () => $this->get('/node/people', ['X-Inertia' => 'true']);

        // On his own sign-in, Bo opens an operator page and changes an operator setting.
        $this->actingAs($b);
        $people()->assertOk();
        $this->putJson('/display/idle', ['minutes' => 20])->assertOk()->assertJsonPath('minutes', 20);

        // Bo takes the display over with his PIN. The session carries the display mark.
        $this->display($a);
        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertOk();
        $this->assertAuthenticatedAs($b);
        $this->assertSame('pin', session('display.opened_by'));
        $this->assertTrue($this->getJson('/display/people')->assertOk()->json('limited'));

        // Operator pages and operator settings refuse him there.
        $people()->assertForbidden();
        $this->putJson('/display/idle', ['minutes' => 1])->assertForbidden();
        $this->assertFalse($this->getJson('/display/idle')->assertOk()->json('can_set'));
        $this->assertSame(20, app(SharedDisplay::class)->idleMinutes());
        // His own pages still open, and his account is still the operator's account.
        $this->getJson('/workspace/api/tasks')->assertOk();
        $this->assertTrue((bool) DB::table('users')->where('id', $b->id)->value('is_operator'));

        // He signs in fully with his passkey on the same display. The operator pages open again.
        $challenge = $this->postJson('/display/passkey/options', ['user_id' => $b->id])->assertOk()->json('challenge');
        $this->postJson('/display/passkey', $this->assertion($b, $challenge, 1))->assertOk();
        $this->assertAuthenticatedAs($b);
        $this->assertSame('passkey', session('display.opened_by'));
        $people()->assertOk();
        $this->putJson('/display/idle', ['minutes' => 30])->assertOk()->assertJsonPath('minutes', 30);
    }

    public function test_a_guest_turn_never_uses_a_members_own_model_key(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $hid = $this->pair($a, $b);
        $this->assertNull(app(Households::class)->addSpace($a->id, $hid, 'tasks', 'Chores'));
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'title' => 'Bins', 'status' => 'open', 'priority' => 3,
            'project_id' => DB::table('task_projects')->where('household_id', $hid)->value('id'), 'created_at' => now(), 'updated_at' => now()]);
        app(SharedDisplay::class)->setPin($b->id, '4071');

        // Ann connected her own model with her own key.
        $sid = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', $a->id, $sid, 'member-key') + [
            'id' => $sid, 'user_id' => $a->id, 'name' => 'model key', 'provider' => 'model', 'kind' => 'api_key', 'owner_type' => 'user', 'owner_id' => $a->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'model', 'secret_id' => $sid,
            'config' => json_encode(['endpoint' => 'http://member-model.test/v1', 'model' => 'member-model']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake([
            'member-model.test/*' => Http::response(['choices' => [['message' => ['content' => 'From the member model.']]]]),
            'node-model.test/*' => Http::response(['choices' => [['message' => ['content' => 'From the node model.']]]]),
        ]);
        $toMember = fn () => Http::recorded(fn ($request) => str_contains($request->url(), 'member-model.test'))->count();
        $toNode = fn () => Http::recorded(fn ($request) => str_contains($request->url(), 'node-model.test'))->count();

        // Ann's own turn on the display uses her model and her key.
        $this->display($a);
        $own = $this->say('hello there');
        $this->assertSame('model', $own['mode']);
        $this->assertSame('From the member model.', $own['text']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'member-model.test') && $request->hasHeader('Authorization', 'Bearer member-key'));
        $this->assertSame(1, $toMember());

        // A guest takes the display. With no node-wide model, the guest gets the phrase commands and no model is called.
        $this->postJson('/display/guest')->assertOk();
        $free = $this->say('hello there');
        $this->assertSame('router', $free['mode']);
        $tasks = $this->say('show the tasks');
        $this->assertSame('router', $tasks['mode']);
        $this->assertStringContainsString('Bins', $tasks['text']);
        $this->assertSame(1, $toMember(), 'A guest turn did not reach the member model.');
        $this->assertSame(0, $toNode());

        // With a node-wide model set, the guest turn uses the node's own key. Ann's key is still not used.
        config(['assistant.endpoint' => 'http://node-model.test/v1', 'assistant.model' => 'node-model', 'assistant.api_key' => 'node-key']);
        $node = $this->say('hello there');
        $this->assertSame('model', $node['mode']);
        $this->assertSame('From the node model.', $node['text']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'node-model.test') && $request->hasHeader('Authorization', 'Bearer node-key'));
        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer member-key') && str_contains($request->url(), 'node-model.test'));
        $this->assertSame(1, $toMember(), 'A guest turn did not reach the member model.');
        $this->assertSame(1, $toNode());

        // The guest's turns are not stored.
        $this->assertSame(0, DB::table('assistant_conversations')->count());
        $this->assertSame(0, DB::table('assistant_messages')->count());
    }

    public function test_an_idle_display_goes_back_to_the_picker(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $op = $this->user('op@example.test', true);
        $this->pair($a, $b);

        // The wait comes from the config until the operator sets one. Only the operator sets it.
        $view = $this->actingAs($a)->getJson('/display/idle')->assertOk()->json();
        $this->assertSame(15, $view['minutes']);
        $this->assertFalse($view['active'], 'A person on their own device has no idle lock.');
        $this->assertFalse($view['can_set']);
        $this->putJson('/display/idle', ['minutes' => 5])->assertForbidden();
        $this->postJson('/display/idle/lock')->assertForbidden();
        $this->actingAs($op)->putJson('/display/idle', ['minutes' => 100000])->assertStatus(422);
        $this->putJson('/display/idle', ['minutes' => 5])->assertOk()->assertJsonPath('minutes', 5);
        $this->assertTrue($this->getJson('/display/idle')->assertOk()->json('can_set'));
        $this->assertSame('5', DB::table('display_settings')->where('key', 'idle_minutes')->value('value'));
        $this->assertSame((string) $op->id, (string) DB::table('display_settings')->where('key', 'idle_minutes')->value('updated_by'));

        // A display nobody can unlock does not lock itself.
        $this->display($a);
        $this->assertFalse($this->getJson('/display/idle')->assertOk()->json('active'));
        $this->postJson('/display/idle/lock')->assertOk()->assertJsonPath('locked', false);
        $this->assertNull(session('display.mode'));
        $this->getJson('/workspace/api/tasks')->assertOk();

        // With one member who can unlock, the idle display locks and shows the picker only.
        app(SharedDisplay::class)->setPin($b->id, '4071');
        $view = $this->getJson('/display/idle')->assertOk()->json();
        $this->assertTrue($view['active']);
        $this->assertSame(5, $view['minutes']);
        $this->postJson('/display/idle/lock')->assertOk()->assertJsonPath('locked', true)->assertJsonPath('redirect', '/display');
        $this->assertSame('locked', session('display.mode'));
        $this->assertNull(session('jarvis_shell'));
        $this->get('/workspace')->assertRedirect('/display');
        $this->getJson('/workspace/api/tasks')->assertStatus(403);
        $this->assertSame('', $this->getJson('/display/people')->assertOk()->json('me'));
        // A locked display reads the wait and changes nothing.
        $this->assertFalse($this->getJson('/display/idle')->assertOk()->json('active'));
        $this->putJson('/display/idle', ['minutes' => 9])->assertForbidden();

        // A member unlocks it. A guest page nobody uses ends the same way.
        $this->postJson('/display/unlock', ['user_id' => $b->id, 'pin' => '4071'])->assertOk();
        $this->assertNull(session('display.mode'));
        $this->postJson('/display/guest')->assertOk();
        $this->assertTrue($this->getJson('/display/idle')->assertOk()->json('active'));
        $this->postJson('/display/idle/lock')->assertOk()->assertJsonPath('locked', true);
        $this->assertSame('locked', session('display.mode'));
        $this->getJson('/display/guest/data')->assertStatus(403);

        // Zero turns the idle timer off.
        app(SharedDisplay::class)->setIdleMinutes(0, (string) $op->id);
        $this->assertSame(0, app(SharedDisplay::class)->idleMinutes());
        // With no stored value the config default applies.
        DB::table('display_settings')->delete();
        config(['display.idle_minutes' => 7]);
        $this->assertSame(7, app(SharedDisplay::class)->idleMinutes());
    }
}
