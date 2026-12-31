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
            '2026_12_24_140000_create_locked_areas', '2026_12_22_120000_create_person_change_feed', '2026_12_24_110000_create_labels',
            '2026_12_24_120000_create_personal_groupings', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_22_160000_create_play_positions', '2026_12_27_150000_create_music_library_tables',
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

    /** Gives $u the three unlock methods: the PIN, an authenticator app and a passkey. Returns the authenticator secret. */
    private function allMethods(User $u): string
    {
        $this->actingAs($u)->putJson('/locked-area/pin', ['pin' => self::PIN, 'password' => 'pw'])->assertOk();
        $secret = Totp::newSecret();
        DB::table('user_two_factor')->insert(['user_id' => $u->id, 'secret_encrypted' => Crypt::encryptString($secret), 'confirmed_at' => now(), 'last_step' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->deviceKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        DB::table('user_passkeys')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'credential_id' => $this->credentialId,
            'public_key_pem' => openssl_pkey_get_details($this->deviceKey)['key'], 'name' => 'Laptop', 'sign_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $secret;
    }

    /** The names of the signed-in person's groupings of one kind, as the list gives them. */
    private function groupingNames(string $kind): array
    {
        return array_column($this->getJson("/workspace/groupings/$kind")->assertOk()->json('data'), 'name');
    }

    /**
     * Wave V (W-0607): a locked folder. The folder and every note in it are absent until the owner
     * unlocks on a personal device. Each unlock method the device offers opens it. It closes when
     * idle. On a shared TV it never opens.
     */
    public function test_a_locked_folder_hides_its_notes_until_each_unlock_method_opens_it_and_never_on_a_shared_tv(): void
    {
        $a = $this->user('ann@example.test');
        $b = $this->user('bo@example.test');
        $secret = $this->allMethods($a);
        $folder = $this->actingAs($a)->postJson('/workspace/groupings/note_folder', ['name' => 'Private papers'])->assertCreated()->json('data.id');
        $other = $this->postJson('/workspace/groupings/note_folder', ['name' => 'Work'])->assertCreated()->json('data.id');
        $inside = $this->note($a, 'Folder secret', 'Hidden words');
        $outside = $this->note($a, 'Open note', 'Buy bread');
        $this->postJson('/workspace/groupings/note_folder/move', ['item' => $inside, 'grouping' => $folder])->assertOk();

        // Only the person's own folder is locked. A folder id that is a library id, or the folder of another person, is refused.
        $theirs = $this->actingAs($b)->postJson('/workspace/groupings/note_folder', ['name' => 'Bo folder'])->assertCreated()->json('data.id');
        $this->actingAs($a)->postJson('/locked-area/items', ['kind' => 'folder', 'id' => $theirs])->assertStatus(422);
        $this->postJson('/locked-area/items', ['kind' => 'library', 'id' => $folder])->assertStatus(422);
        $this->postJson('/locked-area/items', ['kind' => 'folder', 'id' => (string) Str::uuid()])->assertStatus(422);

        // Lock the folder. The note itself has no lock row: the folder covers it.
        $this->postJson('/locked-area/items', ['kind' => 'folder', 'id' => $folder])->assertOk()->assertJsonPath('exists', true)
            ->assertJsonPath('methods', ['passkey' => true, 'code' => true, 'pin' => true]);
        $this->assertSame(0, DB::table('locked_areas')->where('kind', 'note')->count());
        $this->assertTrue(LockedArea::isLocked($a->id, 'note', $inside));
        $this->assertFalse(LockedArea::isLocked($a->id, 'note', $outside));

        $closed = function () use ($folder, $other, $inside, $outside) {
            $list = $this->getJson('/workspace/api/notes')->assertOk();
            $this->assertSame(['Open note'], array_column($list->json('data'), 'title'));
            $this->assertStringNotContainsString('Folder secret', $list->getContent());
            $this->assertStringNotContainsString('Hidden words', $list->getContent());
            $this->assertSame(['exists' => true, 'open' => false], $list->json('locked_area'));
            // The name of the folder is not listed, and the folder is answered as not found.
            $this->assertSame(['Work'], $this->groupingNames('note_folder'));
            $this->getJson("/workspace/api/notes?grouping=$folder")->assertNotFound();
            $this->assertSame(['Open note'], array_column($this->getJson('/workspace/api/notes?grouping=default')->assertOk()->json('data'), 'title'));
            $this->postJson('/workspace/groupings/note_folder/move', ['item' => $outside, 'grouping' => $folder])->assertNotFound();
            // The note inside is not moved out of the folder, to another folder or to no folder.
            $this->postJson('/workspace/groupings/note_folder/move', ['item' => $inside, 'grouping' => $other])->assertNotFound();
            $this->postJson('/workspace/groupings/note_folder/move', ['item' => $inside, 'grouping' => null])->assertNotFound();
            $this->assertSame($folder, DB::table('personal_notes')->where('id', $inside)->value('grouping_id'));
            $this->patchJson("/workspace/groupings/note_folder/$folder", ['name' => 'Seen'])->assertNotFound();
            $this->deleteJson("/workspace/groupings/note_folder/$folder")->assertNotFound();
            // The note inside is not read, not changed and not removed.
            $this->patchJson("/workspace/api/notes/$inside", ['title' => 'x'])->assertNotFound();
            $this->deleteJson("/workspace/api/notes/$inside")->assertNotFound();
            $state = $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('open', false)->assertJsonPath('items', []);
            $this->assertStringNotContainsString('Private papers', $state->getContent());
            // The other folder still works.
            $this->getJson("/workspace/api/notes?grouping=$other")->assertOk();
        };
        $open = function () use ($folder, $inside) {
            $this->assertSame(['Folder secret', 'Open note'], $this->titles());
            $this->assertSame(['Private papers', 'Work'], $this->groupingNames('note_folder'));
            $this->assertSame(['Folder secret'], array_column($this->getJson("/workspace/api/notes?grouping=$folder")->assertOk()->json('data'), 'title'));
            $this->patchJson("/workspace/api/notes/$inside", ['pinned' => true])->assertOk();
            $state = $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('open', true);
            $this->assertSame([['kind' => 'folder', 'id' => $folder, 'title' => 'Private papers']], $state->json('items'));
        };
        $closed();

        // Each unlock method opens the folder on the person's own device. Each time the idle time closes it again.
        $unlocks = [
            'pin' => fn () => $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN]),
            'code' => fn () => $this->postJson('/locked-area/unlock', ['method' => 'code', 'code' => Totp::code($secret, Totp::step())]),
            'passkey' => fn () => $this->postJson('/locked-area/passkey', $this->assertion($this->postJson('/locked-area/passkey/options')->assertOk()->json('challenge'), $this->deviceKey)),
        ];
        $this->assertSame(['pin', 'code', 'passkey'], array_keys($unlocks));
        $this->assertEqualsCanonicalizing(LockedArea::METHODS, array_keys($unlocks), 'every unlock method is tried');
        foreach ($unlocks as $method => $unlock) {
            $unlock()->assertOk()->assertJsonPath('open', true);
            $open();
            // Used a short time before the limit: still open. Left idle past the limit: closed.
            $this->travel(LockedArea::idleSeconds() - 20)->seconds();
            $this->assertSame(['Folder secret', 'Open note'], $this->titles(), "$method: still open while in use");
            $this->travel(LockedArea::idleSeconds() + 5)->seconds();
            $closed();
        }

        // Another person never sees the folder or the note, also with their own area open.
        $this->actingAs($b)->putJson('/locked-area/pin', ['pin' => '728394', 'password' => 'pw'])->assertOk();
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => '728394'])->assertOk();
        $this->assertSame([], $this->titles());
        $this->getJson("/workspace/api/notes?grouping=$folder")->assertNotFound();
        $this->assertTrue(LockedArea::hides(null, $b->id, $a->id, 'note', $inside));

        // The same person on a shared TV: no method opens the folder, whatever is entered.
        $this->travel(2)->minutes();
        $this->actingAs($a)->withSession(['kiosk' => true]);
        $this->getJson('/locked-area/state')->assertOk()->assertJsonPath('shared_screen', true)->assertJsonPath('open', false);
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertStatus(403);
        $this->postJson('/locked-area/unlock', ['method' => 'code', 'code' => Totp::code($secret, Totp::step())])->assertStatus(403);
        $this->postJson('/locked-area/passkey/options')->assertStatus(403);
        $this->postJson('/locked-area/passkey', $this->assertion('x', $this->deviceKey))->assertStatus(403);
        $closed();
        // Even a session that carries an "open" mark stays closed on a shared TV.
        $this->withSession(['kiosk' => true, 'locked_area' => ['user' => (string) $a->id, 'at' => now()->timestamp, 'by' => 'pin']]);
        $closed();

        // Back on the own device the person removes the lock while the area is open. The folder is a plain folder again.
        $this->withSession(['kiosk' => false, 'locked_area' => null]);
        $this->deleteJson('/locked-area/items', ['kind' => 'folder', 'id' => $folder])->assertStatus(423);
        $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk();
        $this->deleteJson('/locked-area/items', ['kind' => 'folder', 'id' => $folder])->assertOk()->assertJsonPath('exists', false);
        $this->postJson('/locked-area/close')->assertOk();
        $this->assertSame(['Folder secret', 'Open note'], $this->titles());
        $this->assertSame(['Private papers', 'Work'], $this->groupingNames('note_folder'));
    }

    /** Wave V (W-0607): a locked media library. Its files are absent from the lists and are not served until the unlock. */
    public function test_a_locked_library_hides_its_files_until_the_unlock(): void
    {
        $a = $this->user('ann@example.test');
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lck-'.Str::lower(Str::random(10));
        mkdir($dir.DIRECTORY_SEPARATOR.'Private', 0777, true);
        mkdir($dir.DIRECTORY_SEPARATOR.'Songs');
        file_put_contents($dir.DIRECTORY_SEPARATOR.'Private'.DIRECTORY_SEPARATOR.'diary.mp3', 'x');
        file_put_contents($dir.DIRECTORY_SEPARATOR.'Songs'.DIRECTORY_SEPARATOR.'tune.mp3', 'x');
        try {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
                'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->actingAs($a)->putJson('/locked-area/pin', ['pin' => self::PIN, 'password' => 'pw'])->assertOk();
            $library = $this->postJson('/workspace/groupings/media_library', ['name' => 'Private library'])->assertCreated()->json('data.id');
            $this->postJson('/workspace/groupings/media_library/move', ['item' => 'Private', 'grouping' => $library])->assertOk();
            $label = $this->postJson('/labels', ['kind' => 'project', 'name' => 'Keep'])->assertCreated()->json('data.id');
            foreach (['Private/diary.mp3', 'Songs/tune.mp3'] as $path) {
                $this->postJson("/labels/$label/items", ['kind' => 'media', 'key' => $path])->assertOk();
            }
            $names = fn (string $query) => array_column($this->getJson("/workspace/media/browse?$query")->assertOk()->json('items'), 'name');
            $this->assertSame(['Private', 'Songs'], $names('path='));
            $this->postJson('/locked-area/items', ['kind' => 'library', 'id' => $library])->assertOk();

            $closed = function () use ($names, $library, $label, $a) {
                $this->assertSame(['Songs'], $names('path='));
                $this->assertSame(['Songs'], $names('path=&library=all'));
                $this->getJson('/workspace/media/browse?path=Private')->assertNotFound();
                $this->getJson("/workspace/media/browse?path=&library=$library")->assertNotFound();
                $this->get('/workspace/media/stream?path=Private/diary.mp3')->assertNotFound();
                $this->get('/workspace/media/subtitles?path=Private/diary.mp3')->assertNotFound();
                $this->assertSame(['tune.mp3'], $names("label_id=$label"));
                $this->assertSame(['Songs/tune.mp3'], array_column($this->getJson("/labels/projects/$label/items")->assertOk()->json('items.media'), 'path'));
                $this->assertSame([], $this->groupingNames('media_library'));
                // A path of the locked library is not moved out of it.
                $this->postJson('/workspace/groupings/media_library/move', ['item' => 'Private', 'grouping' => null])->assertNotFound();
                $this->postJson('/workspace/groupings/media_library/move', ['item' => 'Private/diary.mp3', 'grouping' => null])->assertNotFound();
                $this->assertSame(1, DB::table('media_library_items')->where('user_id', $a->id)->where('path', 'Private')->where('grouping_id', $library)->count());
                $this->assertSame(1, DB::table('media_library_items')->where('user_id', $a->id)->count());
                $this->get('/workspace/media/stream?path=Songs/tune.mp3')->assertOk();
                // The music page finds no song of the locked library, and plays none.
                $music = app(\App\Services\Music\MusicLibrary::class);
                $this->assertSame(['tune'], array_column($music->search($a->id, ''), 'title'));
                $this->assertSame(['Songs/tune.mp3'], array_column($music->audible($a->id, DB::table('music_tracks')->pluck('id')->all()), 'path'));
                $this->assertFalse($music->mayHear($a->id, DB::table('music_tracks')->where('path', 'Private/diary.mp3')->first()));
                // Continue watching gives no title of the locked library, and no place to resume.
                $this->assertSame(['tune.mp3'], array_column($this->getJson('/workspace/media/continue')->assertOk()->json('items'), 'name'));
                $this->assertNull(app(\App\Services\Media\PlayPositions::class)->offer($a->id, 'Private/diary.mp3'));
            };
            app(\App\Services\Music\MusicLibrary::class)->startScan($a->id);
            app(\App\Services\Music\MusicLibrary::class)->scanChunk($a->id, 50);
            foreach (['Private/diary.mp3', 'Songs/tune.mp3'] as $path) {
                app(\App\Services\Media\PlayPositions::class)->save($a->id, ['path' => $path, 'kind' => 'audio', 'name' => basename($path)], 300, 900);
            }
            $closed();
            // A reader with no session of its own (the assistant in a room, a job) never finds the file by its name.
            app('auth')->forgetGuards();
            $this->app->instance('request', \Illuminate\Http\Request::create('/'));
            $this->assertSame([], app(\App\Services\Media\PersonalMediaFolder::class)->find($a->id, 'diary', ['audio']));
            $this->assertSame(['Songs/tune.mp3'], array_column(app(\App\Services\Media\PersonalMediaFolder::class)->find($a->id, 'tune', ['audio']), 'path'));

            // The unlock on the person's own device shows the library and serves its files.
            $this->actingAs($a)->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertOk();
            $this->assertSame(['Private', 'Songs'], $names('path='));
            $this->assertSame(['diary.mp3'], $names('path=Private'));
            $this->assertCount(2, app(\App\Services\Music\MusicLibrary::class)->search($a->id, ''));
            $this->assertCount(2, $this->getJson('/workspace/media/continue')->assertOk()->json('items'));
            $this->assertSame(['Private'], $names("path=&library=$library"));
            $this->get('/workspace/media/stream?path=Private/diary.mp3')->assertOk();
            $this->assertSame(['diary.mp3', 'tune.mp3'], $names("label_id=$label"));
            $this->assertSame(['Private library'], $this->groupingNames('media_library'));

            // Idle: closed again. A shared TV: never open.
            $this->travel(LockedArea::idleSeconds() + 5)->seconds();
            $closed();
            $this->withSession(['kiosk' => true, 'locked_area' => ['user' => (string) $a->id, 'at' => now()->timestamp, 'by' => 'pin']]);
            $this->postJson('/locked-area/unlock', ['method' => 'pin', 'code' => self::PIN])->assertStatus(403);
            $closed();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    /** Private media (operator, 2026-12-31): one press hides, a PIN is a choice, and it opens where the person is signed in, also on a television. */
    public function test_private_media_hides_with_one_press_and_opens_on_a_signed_in_screen_never_for_a_guest(): void
    {
        $a = $this->user('ann@example.test');
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lck-'.Str::lower(Str::random(10));
        mkdir($dir.DIRECTORY_SEPARATOR.'Mine', 0777, true);
        mkdir($dir.DIRECTORY_SEPARATOR.'Songs');
        file_put_contents($dir.DIRECTORY_SEPARATOR.'Mine'.DIRECTORY_SEPARATOR.'one.mp3', 'x');
        try {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'provider' => 'media', 'config' => json_encode(['root_path' => $dir]),
                'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $names = fn (string $library = 'default') => array_column($this->getJson("/workspace/media/browse?path=&library=$library")->assertOk()->json('items'), 'name');
            $this->actingAs($a)->withSession(['kiosk' => true]);
            // No PIN: one press hides, one press shows. A library named "private" that the person made is used.
            $made = $this->postJson('/workspace/groupings/media_library', ['name' => 'private'])->assertCreated()->json('data.id');
            $this->postJson('/locked-area/media/hide', ['path' => 'Mine', 'hide' => true])->assertOk()->assertJsonPath('media', ['exists' => true, 'open' => false, 'need' => null, 'id' => null]);
            $this->assertSame(1, DB::table('personal_groupings')->where('user_id', $a->id)->count());
            $this->assertSame(['Songs'], $names('all'));
            $this->get('/workspace/media/stream?path=Mine/one.mp3')->assertNotFound();
            // The small picture of a hidden file is not there either, also when it was made before.
            $pic = imagecreatetruecolor(20, 10);
            imagejpeg($pic, $dir.DIRECTORY_SEPARATOR.'Mine'.DIRECTORY_SEPARATOR.'two.jpg');
            $this->mock(\App\Services\Media\StillPicture::class)->shouldReceive('of')->andReturn($dir.DIRECTORY_SEPARATOR.'Mine'.DIRECTORY_SEPARATOR.'two.jpg');
            $this->get('/workspace/media/picture?path=Mine/two.jpg')->assertNotFound();
            $this->postJson('/locked-area/media/hide', ['path' => 'Mine', 'hide' => false])->assertNotFound();
            $id = $this->postJson('/locked-area/media/open')->assertOk()->assertJsonPath('media.open', true)->assertJsonPath('open', false)->json('media.id');
            $this->assertSame($made, $id);
            $this->assertSame(['Mine'], $names($id));
            $this->assertSame(['Songs'], $names());
            $this->get('/workspace/media/stream?path=Mine/one.mp3')->assertOk();
            $this->get('/workspace/media/picture?path=Mine/two.jpg')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
            $this->postJson('/locked-area/media/hide', ['path' => 'Mine/one.mp3', 'hide' => false])->assertStatus(422);

            // The first PIN asks for nothing but the PIN two times. After it the PIN is asked, and a change needs it.
            $this->putJson('/locked-area/pin', ['pin' => self::PIN, 'again' => '493818'])->assertStatus(422);
            $this->putJson('/locked-area/pin', ['pin' => self::PIN, 'again' => self::PIN])->assertOk()->assertJsonPath('media.need', 'pin');
            $this->postJson('/locked-area/close')->assertOk()->assertJsonPath('media.open', false);
            $this->assertSame(['Songs'], $names('all'));
            $this->postJson('/locked-area/media/open')->assertStatus(422);
            $this->postJson('/locked-area/media/open', ['pin' => '493818'])->assertStatus(422);
            $this->postJson('/locked-area/media/open', ['pin' => self::PIN])->assertOk()->assertJsonPath('media.open', true);
            $this->withSession(['kiosk' => false]);
            $this->putJson('/locked-area/pin', ['pin' => '728394', 'again' => '728394'])->assertStatus(422);
            $this->putJson('/locked-area/pin', ['pin' => '728394', 'again' => '728394', 'current' => '493818'])->assertStatus(422);
            $this->putJson('/locked-area/pin', ['pin' => '728394', 'again' => '728394', 'current' => self::PIN])->assertOk();

            // A guest, a locked display and another person never see it. Time with no use closes it.
            $this->assertSame(['Mine'], $names($id));
            foreach (['guest', 'locked'] as $mode) {
                $this->withSession(['display.mode' => $mode]);
                $this->assertFalse(LockedArea::librariesOpen(tap(\Illuminate\Http\Request::create('/'), function ($q) use ($a) {
                    $q->setLaravelSession(app('session.store'));
                    $q->setUserResolver(fn () => $a);
                })));
            }
            $this->withSession(['display.mode' => null]);
            $this->assertSame(['Mine'], $names($id));
            $this->travel((int) config('cga.private_media_idle_seconds') + 5)->seconds();
            $this->assertSame(['Songs'], $names('all'));
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    /** A locked note keeps the old rule: with no way to unlock left, a new PIN needs the password. */
    public function test_the_first_pin_is_not_free_while_a_note_is_locked(): void
    {
        $a = $this->user('ann@example.test');
        $this->withLockedNote($a);
        $this->deleteJson('/locked-area/pin', ['password' => 'pw'])->assertOk()->assertJsonPath('first_pin', false);
        $this->putJson('/locked-area/pin', ['pin' => '728394', 'again' => '728394'])->assertStatus(422);
        $this->putJson('/locked-area/pin', ['pin' => '728394', 'again' => '728394', 'password' => 'pw'])->assertOk();
    }
}
