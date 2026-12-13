<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Auth\OidcClient;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use App\Support\LockedArea;
use App\Support\Totp;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The locked area (W-0607): a locked note is absent from the list and from a read until its owner
 * makes a second unlock in the session. The unlock works by PIN, by authenticator code and by
 * passkey, closes after the idle time, and never happens on a display session.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class LockedAreaTest extends TestCase
{
    private const PIN = '493817';

    private $deviceKey;

    private string $credentialId = 'locked-area-credential-1';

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
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_180000_passkeys_and_reset_links',
            '2026_12_24_140000_create_locked_areas',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function user(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes a note for $u straight into the table. Returns its id. */
    private function note(User $u, string $title, string $body, ?string $household = null): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $u->id, 'section' => 'note', 'title' => $title, 'body' => $body, 'household_id' => $household, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The titles of the notes the signed-in person gets from the list, sorted. */
    private function titles(): array
    {
        $titles = array_column($this->getJson('/workspace/api/notes')->assertOk()->json('data'), 'title');
        sort($titles);

        return $titles;
    }

    /** $u with a locked-area PIN and one locked note beside one open note. Returns the locked note id. */
    private function withLockedNote(User $u): string
    {
        $this->actingAs($u)->putJson('/locked-area/pin', ['pin' => self::PIN, 'password' => 'pw'])->assertOk()->assertJsonPath('methods.pin', true);
        $this->note($u, 'Open note', 'Buy bread');
        $locked = $this->note($u, 'Secret title', 'Secret words');
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertOk()->assertJsonPath('exists', true);

        return $locked;
    }

    public function test_a_locked_note_is_absent_until_the_pin_unlocks_and_the_area_closes_when_idle(): void
    {
        $a = $this->user('ann@example.test');
        // A wrong password and a weak PIN are refused. The PIN is kept as a hash.
        $this->actingAs($a)->putJson('/locked-area/pin', ['pin' => self::PIN, 'password' => 'nope'])->assertStatus(422);
        $this->putJson('/locked-area/pin', ['pin' => '111111', 'password' => 'pw'])->assertStatus(422);
        $this->putJson('/locked-area/pin', ['pin' => '1234', 'password' => 'pw'])->assertStatus(422);
        $locked = $this->withLockedNote($a);
        $this->assertNotSame(self::PIN, DB::table('locked_area_pins')->value('pin_hash'));
        $this->assertTrue(LockedArea::isLocked($a->id, 'note', $locked));

        // Closed: the list has no title and no content of the locked note, only that a locked area exists.
        $list = $this->getJson('/workspace/api/notes')->assertOk();
        $this->assertSame(['Open note'], array_column($list->json('data'), 'title'));
        $this->assertSame(['exists' => true, 'open' => false], $list->json('locked_area'));
        $this->assertStringNotContainsString('Secret', $list->getContent());
        // A read or a change of the one note finds nothing.
        $this->patchJson("/workspace/api/notes/$locked", ['title' => 'x'])->assertNotFound();
        $this->deleteJson("/workspace/api/notes/$locked")->assertNotFound();
        $state = $this->getJson('/locked-area/state')->assertOk();
        $this->assertSame([], $state->json('items'));
        $this->assertStringNotContainsString('Secret', $state->getContent());
        // The lock cannot be taken off while the area is closed.
        $this->deleteJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertStatus(423);

        // A wrong PIN opens nothing. The right PIN opens the area for this session.
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => '493818'])->assertStatus(422);
        $this->assertSame(['Open note'], $this->titles());
        $opened = $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk()->assertJsonPath('open', true);
        $this->assertSame('Secret title', $opened->json('items.0.title'));
        $this->assertSame(['Open note', 'Secret title'], $this->titles());
        $this->patchJson("/workspace/api/notes/$locked", ['pinned' => true])->assertOk();

        // After the idle time the area is closed again.
        $this->travel(LockedArea::idleSeconds() + 5)->seconds();
        $this->assertSame(['Open note'], $this->titles());
        $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('open', false)->assertJsonPath('items', []);

        // The person closes the area by hand, and takes the lock off while it is open.
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk();
        $this->postJson('/locked-area/close')->assertOk()->assertJsonPath('open', false);
        $this->assertSame(['Open note'], $this->titles());
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk();
        $this->deleteJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertOk()->assertJsonPath('exists', false);
        $this->postJson('/locked-area/close')->assertOk();
        $this->assertSame(['Open note', 'Secret title'], $this->titles());
    }

    public function test_an_api_key_and_the_assistant_never_read_a_locked_note(): void
    {
        $a = $this->user('ann@example.test');
        $locked = $this->withLockedNote($a);
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk();
        $this->assertSame(['Open note', 'Secret title'], $this->titles());

        // A reader with no screen of its own, such as the assistant, leaves the note out in the query.
        $query = DB::table('personal_notes')->where('personal_notes.user_id', $a->id);
        $this->assertSame(['Open note'], LockedArea::exclude($query, null, $a->id, 'note', 'personal_notes.id', 'personal_notes.user_id')->pluck('title')->all());
        $this->assertTrue(LockedArea::hides(null, $a->id, $a->id, 'note', $locked));

        // A call with an API key has no session, so the area is never open for it.
        app('auth')->forgetGuards();
        $key = ['Authorization' => 'Bearer '.ApiKeys::issue($a->id, 't', ['notes:read', 'notes:write'])['key'], 'Accept' => 'application/json'];
        $this->assertSame(['Open note'], array_column($this->getJson('/api/v1/notes', $key)->assertOk()->json('data'), 'title'));
        $this->patchJson("/api/v1/notes/$locked", ['title' => 'x'], $key)->assertNotFound();
    }

    public function test_too_many_wrong_pins_refuse_the_pin_for_a_time(): void
    {
        $a = $this->user('ann@example.test');
        $this->withLockedNote($a);
        foreach (range(1, 5) as $try) {
            $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => '000001'])->assertStatus(422);
        }
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertStatus(429);
        $this->assertSame(['Open note'], $this->titles());
        $this->travel(16)->minutes();
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk()->assertJsonPath('open', true);
    }

    public function test_an_authenticator_code_unlocks(): void
    {
        $a = $this->user('ann@example.test');
        $locked = $this->note($a, 'Secret title', 'Secret words');
        // With no way to unlock, nothing can be locked: it could never be opened again.
        $this->actingAs($a)->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertStatus(422);
        $secret = Totp::newSecret();
        DB::table('user_two_factor')->insert(['user_id' => $a->id, 'secret_encrypted' => Crypt::encryptString($secret), 'confirmed_at' => now(), 'last_step' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertOk()->assertJsonPath('methods.code', true);
        $this->assertSame([], $this->titles());

        $right = Totp::code($secret, Totp::step());
        $wrong = str_pad((string) (((int) $right + 7) % 1000000), 6, '0', STR_PAD_LEFT);
        $this->postJson('/locked-area/unlock', ['method' => 'code', 'code' => $wrong])->assertStatus(422);
        // A recovery code is for sign-in. It does not open the area.
        $this->postJson('/locked-area/unlock', ['method' => 'code', 'code' => 'abcde-fghij'])->assertStatus(422);
        $this->assertSame([], $this->titles());
        $this->postJson('/locked-area/unlock', ['method' => 'code', 'code' => $right])->assertOk()->assertJsonPath('open', true);
        $this->assertSame(['Secret title'], $this->titles());
    }

    /** What a device answers at the passkey step, signed with $key. */
    private function assertion(string $challenge, $key): array
    {
        $site = \Illuminate\Http\Request::create(url('/'));
        $client = OidcClient::b64url(json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $site->getSchemeAndHttpHost()]));
        $auth = hash('sha256', $site->getHost(), true).chr(0x05).pack('N', 0);
        openssl_sign($auth.hash('sha256', OidcClient::unb64url($client), true), $signature, $key, OPENSSL_ALGO_SHA256);

        return ['id' => $this->credentialId, 'clientDataJSON' => $client, 'authenticatorData' => OidcClient::b64url($auth), 'signature' => OidcClient::b64url($signature)];
    }

    public function test_a_passkey_unlocks_and_only_the_persons_own_passkey(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $this->deviceKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        DB::table('user_passkeys')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $a->id, 'credential_id' => $this->credentialId,
            'public_key_pem' => openssl_pkey_get_details($this->deviceKey)['key'], 'name' => 'Laptop', 'sign_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $locked = $this->note($a, 'Secret title', 'Secret words');
        $this->actingAs($a)->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertOk()->assertJsonPath('methods.passkey', true);
        $this->assertSame([], $this->titles());

        // A signature by another key is refused.
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $challenge = $this->postJson('/locked-area/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/locked-area/passkey', $this->assertion($challenge, $other))->assertStatus(422);
        $this->assertSame([], $this->titles());
        $challenge = $this->postJson('/locked-area/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/locked-area/passkey', $this->assertion($challenge, $this->deviceKey))->assertOk()->assertJsonPath('open', true);
        $this->assertSame(['Secret title'], $this->titles());

        // Ann's passkey does not open anything in Bo's session.
        $this->actingAs($b);
        $challenge = $this->postJson('/locked-area/passkey/options')->assertOk()->json('challenge');
        $this->postJson('/locked-area/passkey', $this->assertion($challenge, $this->deviceKey))->assertStatus(422);
        $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('open', false);
    }

    public function test_a_display_session_never_unlocks_whatever_is_entered(): void
    {
        $a = $this->user('ann@example.test');
        $locked = $this->withLockedNote($a);
        // The same person on a shared display: a kiosk session.
        $this->actingAs($a)->withSession(['kiosk' => true]);
        $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('shared_screen', true)->assertJsonPath('open', false);
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertStatus(403);
        $this->postJson('/locked-area/passkey/options')->assertStatus(403);
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $locked])->assertStatus(403);
        $this->putJson('/locked-area/pin', ['pin' => '728394', 'password' => 'pw'])->assertStatus(403);
        $this->assertSame(['Open note'], $this->titles());
        // Even a session that carries an "open" mark stays closed on a display.
        $this->withSession(['locked_area' => ['user' => (string) $a->id, 'at' => now()->timestamp, 'by' => 'pin']]);
        $this->assertSame(['Open note'], $this->titles());
        $this->patchJson("/workspace/api/notes/$locked", ['title' => 'x'])->assertNotFound();
        $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('open', false)->assertJsonPath('items', []);
    }

    public function test_another_person_never_sees_a_locked_note_and_cannot_lock_it(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $home = app(Households::class)->home($a->id);
        $this->actingAs($a)->postJson("/household/{$home->id}/invite", ['email' => $b->email, 'role' => 'adult', 'relationship' => 'partner'])->assertOk();
        $this->actingAs($b)->postJson("/household/{$home->id}/respond", ['accept' => true])->assertOk();
        $shared = $this->note($a, 'Family secret', 'Shared words', (string) $home->id);
        $this->actingAs($b);
        $this->assertSame(['Family secret'], $this->titles());
        // Bo cannot lock Ann's note, and a lock row Bo made would not count.
        $this->putJson('/locked-area/pin', ['pin' => self::PIN, 'password' => 'pw'])->assertOk();
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $shared])->assertStatus(422);
        $this->assertFalse(LockedArea::isLocked($b->id, 'note', $shared));

        // Ann locks it. Bo no longer sees it, also with Bo's own area open.
        $this->actingAs($a)->putJson('/locked-area/pin', ['pin' => '728394', 'password' => 'pw'])->assertOk();
        $this->postJson('/locked-area/items', ['kind' => 'note', 'id' => $shared])->assertOk();
        $this->actingAs($b);
        $this->assertSame([], $this->titles());
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk()->assertJsonPath('open', true);
        $this->assertSame([], $this->titles());
        $this->assertTrue(LockedArea::hides(null, $b->id, $a->id, 'note', $shared));
        $this->getJson('/workspace/api/notes')->assertOk()->assertJsonPath('locked_area.exists', false);
    }
}
