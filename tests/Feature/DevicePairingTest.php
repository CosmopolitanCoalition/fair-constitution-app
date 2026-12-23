<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Interfaces page (W-0510, W-0532): a device is paired by a short code and gets its own scoped
 * key only after a signed-in person approves. A code works once and for a few minutes. Guessing is
 * throttled. Removing a device revokes its key. A person sees only their own devices.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class DevicePairingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // public/build is not in git: a checkout with no built front end has no Vite manifest.
        $this->withoutVite();
        Schema::dropIfExists('device_pairings');
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_17_120000_create_device_pairings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A new device asks for a code. Returns the code and the device's poll secret. */
    private function device(string $name = 'Kitchen speaker', string $kind = 'voice'): array
    {
        return $this->postJson('/api/v1/devices/pair', ['name' => $name, 'kind' => $kind])->assertStatus(201)
            ->assertJsonStructure(['code', 'poll_token', 'expires_in', 'interval', 'approve_at'])->json();
    }

    private function bearer(string $key): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'];
    }

    public function test_a_device_gets_a_scoped_key_only_after_a_person_approves(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->device('Hall screen', 'tv');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $d['code']);

        // Before approval the device waits and no key exists.
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()
            ->assertJsonPath('status', 'waiting')->assertJsonMissingPath('key');
        $this->assertSame(0, DB::table('api_keys')->count());

        // The person types the code in lower case with a space. The page names the device first.
        $typed = strtolower(str_replace('-', ' ', $d['code']));
        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $typed])->assertOk()
            ->assertJsonPath('name', 'Hall screen')->assertJsonPath('kind', 'tv');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $typed, 'allowed' => 'display', 'name' => 'Hall TV'])->assertStatus(201)
            ->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.name', 'Hall TV')
            ->assertJsonPath('devices.0.allowed', 'display')->assertJsonPath('devices.0.collected', false);
        // Approval alone makes no key. The key is made when the device collects it.
        $this->assertSame(0, DB::table('api_keys')->count());

        $got = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()
            ->assertJsonPath('status', 'paired')->assertJsonPath('allowed', 'display')->assertJsonPath('scopes', ['kiosk:login'])->json();
        $this->assertStringStartsWith('cga_', $got['key']);
        $row = DB::table('api_keys')->first();
        $this->assertSame((string) $ann->id, (string) $row->user_id);
        $this->assertSame(['kiosk:login'], json_decode($row->scopes, true));
        // The stored row holds a hash. The key itself is nowhere in the database.
        $this->assertSame(hash('sha256', $got['key']), $row->key_hash);

        // The key does what was allowed and nothing more.
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($got['key']))->assertOk()->assertJsonStructure(['url']);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle'], $this->bearer($got['key']))->assertStatus(403);

        // The key is handed out once.
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410)->assertJsonMissingPath('key');
        $this->assertSame(1, DB::table('api_keys')->count());

        // The device is listed as connected. Its key is not in the list of hand-made keys.
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk()
            ->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.collected', true)->assertJsonCount(0, 'keys');
        $this->actingAs($ann)->get('/settings/interfaces')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Interfaces')->has('devices', 1)->has('scopes', count(ApiKeys::SCOPES))
                ->where('pair_address', fn ($a) => str_starts_with((string) $a, 'http') && str_ends_with((string) $a, '/pair'))->has('pair_note'));
    }

    public function test_each_choice_gives_only_its_own_scopes(): void
    {
        $ann = $this->person('ann@example.test');
        foreach (['voice' => ['assistant:voice'], 'both' => ['kiosk:login', 'assistant:voice']] as $allowed => $scopes) {
            $d = $this->device();
            $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => $allowed])->assertStatus(201);
            $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('scopes', $scopes);
        }
        $d = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'everything'])->assertStatus(422);
    }

    public function test_an_expired_code_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->device();
        $this->travelTo(now()->addMinutes(11));

        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(422);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410);
        $this->assertSame(0, DB::table('api_keys')->count());
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(0, 'devices');
    }

    public function test_an_approved_device_that_never_collects_loses_its_turn(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(201);
        $this->travelTo(now()->addMinutes(11));

        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410);
        $this->assertSame(0, DB::table('api_keys')->count());
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(0, 'devices');
    }

    public function test_a_code_works_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $d = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(201);

        // The same code again, by the same person or by another, is refused.
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'both'])->assertStatus(422);
        $this->actingAs($bo)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'both'])->assertStatus(422);
        $this->actingAs($bo)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertStatus(422);

        // The device still belongs to the first person, with the first choice.
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('scopes', ['assistant:voice']);
        $this->assertSame((string) $ann->id, (string) DB::table('api_keys')->value('user_id'));
    }

    public function test_guessing_codes_is_throttled(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $d = $this->device();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => 'ZZZZ-ZZZ'.$i, 'allowed' => 'voice'])->assertStatus(422);
        }
        // After five wrong codes even the right code is refused for a while, on both steps.
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(429);
        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertStatus(429);
        $this->assertNull(DB::table('device_pairings')->value('user_id'));

        // The limit is per person. Another person is not held back.
        $this->actingAs($bo)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertOk();

        // The limit ends after ten minutes. The code has run out by then, so the device asks for a new one.
        $this->travelTo(now()->addMinutes(11));
        $fresh = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $fresh['code'], 'allowed' => 'voice'])->assertStatus(201);
    }

    public function test_removing_a_device_revokes_its_key_at_once(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->device('Hall screen', 'tv');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display'])->assertStatus(201);
        $key = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->json('key');
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($key))->assertOk();
        $id = DB::table('device_pairings')->value('id');

        $this->actingAs($ann)->deleteJson("/settings/interfaces/devices/$id")->assertOk()->assertJsonCount(0, 'devices');
        $this->assertNotNull(DB::table('api_keys')->value('revoked_at'));
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($key))->assertStatus(401);
        $this->actingAs($ann)->deleteJson("/settings/interfaces/devices/$id")->assertStatus(404);
    }

    public function test_removing_a_device_before_it_collects_gives_it_no_key(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(201);
        $id = DB::table('device_pairings')->value('id');

        $this->actingAs($ann)->deleteJson("/settings/interfaces/devices/$id")->assertOk();
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410);
        $this->assertSame(0, DB::table('api_keys')->count());
    }

    public function test_a_person_never_sees_or_removes_another_persons_devices(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $d = $this->device();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display'])->assertStatus(201);
        $key = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->json('key');
        $id = DB::table('device_pairings')->value('id');
        $handMade = ApiKeys::issue($ann->id, 'Automation', ['calendar:read']);

        $this->actingAs($bo)->getJson('/settings/interfaces/list')->assertOk()->assertJsonCount(0, 'devices')->assertJsonCount(0, 'keys');
        $this->actingAs($bo)->deleteJson("/settings/interfaces/devices/$id")->assertStatus(404);
        $this->actingAs($bo)->putJson("/settings/interfaces/keys/{$handMade['id']}/expiry", ['days' => 1])->assertStatus(404);

        // The owner's device and key are untouched.
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($key))->assertOk();
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(1, 'devices')->assertJsonCount(1, 'keys');
    }

    public function test_a_key_gets_an_end_date_and_a_revoked_key_leaves_the_list(): void
    {
        $ann = $this->person('ann@example.test');
        $made = $this->actingAs($ann)->postJson('/connections/keys', ['name' => 'Automation', 'scopes' => ['calendar:read'], 'days' => null])->assertStatus(201)->json();
        $this->assertStringStartsWith('cga_', $made['key']);
        $this->getJson('/api/v1/ping', $this->bearer($made['key']))->assertOk();

        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(1, 'keys')
            ->assertJsonPath('keys.0.name', 'Automation')->assertJsonPath('keys.0.expires_at', null)->assertJsonMissingPath('keys.0.key_hash');
        $this->actingAs($ann)->putJson("/settings/interfaces/keys/{$made['id']}/expiry", ['days' => 2])->assertOk();
        $this->assertNotNull(DB::table('api_keys')->value('expires_at'));

        // The key stops on its end date.
        $this->travelTo(now()->addDays(3));
        $this->getJson('/api/v1/ping', $this->bearer($made['key']))->assertStatus(401);
        $this->travelBack();

        $this->actingAs($ann)->deleteJson("/connections/keys/{$made['id']}")->assertNoContent();
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(0, 'keys');
    }

    /**
     * W-0510 done-when, in one walk on the one page: the page holds the install part, the key part and
     * the pairing part; a scoped key is issued; a voice satellite is paired; both are listed and both
     * are revoked from the same page.
     */
    public function test_the_interfaces_page_walks_install_a_scoped_key_and_a_voice_satellite_and_revokes_them(): void
    {
        $ann = $this->person('ann@example.test');
        // The page offers each step: the scopes a key may carry and the voice choice of a pairing.
        $this->actingAs($ann)->get('/settings/interfaces')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Interfaces')
                ->where('allow', fn ($a) => in_array('voice', collect($a)->all(), true))
                ->where('scopes', fn ($s) => in_array('assistant:voice', collect($s)->all(), true))
                ->has('keys', 0)->has('devices', 0));
        // The install part is on the page itself: the button and the steps per platform.
        $page = (string) file_get_contents(resource_path('js/Pages/Personal/Interfaces.vue'));
        foreach (['ifc_install_title', 'installApp', 'ifc_pair_title', 'ifc_keys_title', 'ifc_devices_title', 'ifc_key_revoke', 'ifc_device_remove'] as $part) {
            $this->assertStringContainsString($part, $page, "The Interfaces page holds $part.");
        }

        // Issue a scoped key.
        $made = $this->actingAs($ann)->postJson('/connections/keys', ['name' => 'Calendar sync', 'scopes' => ['calendar:read'], 'days' => 30])->assertStatus(201)->json();
        $this->getJson('/api/v1/ping', $this->bearer($made['key']))->assertOk();

        // Pair a Jarvis voice satellite. Its key carries the voice scope only.
        $sat = $this->device('Kitchen satellite', 'voice');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $sat['code']])->assertOk()->assertJsonPath('kind', 'voice');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $sat['code'], 'allowed' => 'voice'])->assertStatus(201);
        $voice = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $sat['poll_token']])->assertOk()
            ->assertJsonPath('scopes', ['assistant:voice'])->json('key');
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($voice))->assertStatus(403);

        // Both are listed on the page.
        $list = $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk()
            ->assertJsonCount(1, 'keys')->assertJsonPath('keys.0.name', 'Calendar sync')->assertJsonPath('keys.0.scopes', ['calendar:read'])
            ->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.name', 'Kitchen satellite')->assertJsonPath('devices.0.allowed', 'voice')->json();

        // Both are revoked from the page and stop at once.
        $this->actingAs($ann)->deleteJson("/settings/interfaces/devices/{$list['devices'][0]['id']}")->assertOk()->assertJsonCount(0, 'devices');
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($voice))->assertStatus(401);
        $this->actingAs($ann)->deleteJson("/connections/keys/{$made['id']}")->assertNoContent();
        $this->getJson('/api/v1/ping', $this->bearer($made['key']))->assertStatus(401);
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertJsonCount(0, 'keys')->assertJsonCount(0, 'devices');
    }

    public function test_a_display_opened_with_a_pin_cannot_pair_a_device_or_change_a_key(): void
    {
        $ann = $this->person('ann@example.test');
        $paired = $this->device('Hall screen', 'tv');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $paired['code'], 'allowed' => 'display'])->assertStatus(201);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $paired['poll_token']])->assertOk();
        $id = DB::table('device_pairings')->value('id');
        $handMade = ApiKeys::issue((string) $ann->id, 'Automation', ['calendar:read']);
        $d = $this->device();

        // A short PIN must not be the way to a new key. The page is still readable.
        $this->withSession(['kiosk' => true, 'display' => ['opened_by' => 'pin']]);
        $this->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'both'])->assertForbidden();
        $this->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertForbidden();
        $this->deleteJson("/settings/interfaces/devices/$id")->assertForbidden();
        $this->putJson("/settings/interfaces/keys/{$handMade['id']}/expiry", ['days' => 700])->assertForbidden();
        $this->getJson('/settings/interfaces/list')->assertOk()->assertJsonCount(1, 'devices');

        $this->assertSame('waiting', DB::table('device_pairings')->where('name', 'Kitchen speaker')->value('status'));
        $this->assertSame('paired', DB::table('device_pairings')->where('id', $id)->value('status'));
        $this->assertNull(DB::table('api_keys')->where('id', $handMade['id'])->value('expires_at'));
        $this->assertSame(2, DB::table('api_keys')->whereNull('revoked_at')->count());
    }
}
