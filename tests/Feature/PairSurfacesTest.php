<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\DeviceIdentity;
use App\Services\Devices\ScreenActs;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane pair-surfaces (W-0510, W-0532). A simulated device pairs by a short code and gets an owner,
 * a room and a level. Wrong codes lock the form. The level is proved on every call. A removed
 * device is refused at its next call. A page sent to one screen reaches that screen only. A device
 * of household A cannot read household B. The channels list says which ways reach the assistant.
 * Runs on the sqlite fixture connection with a minimal users table. No real device is used.
 */
class PairSurfacesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('screen_acts');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_120000_create_device_pairings',
            '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_22_130000_create_screen_acts',
            '2026_12_27_180000_device_owner_room_level'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function bearer(string $key): array
    {
        return ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'];
    }

    /** A simulated device asks for a code. Returns the code and its poll secret. */
    private function deviceAsks(string $name, string $kind): array
    {
        return $this->postJson('/api/v1/devices/pair', ['name' => $name, 'kind' => $kind])->assertStatus(201)->json();
    }

    /**
     * A simulated device pairs: it asks for a code, $owner approves it with $extra, and the device
     * collects its key. Returns the device id and its key.
     *
     * @return array{id: string, key: string}
     */
    private function pairDevice(User $owner, string $name, string $kind, string $allowed, array $extra = []): array
    {
        $d = $this->deviceAsks($name, $kind);
        $this->actingAs($owner)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => $allowed] + $extra)->assertStatus(201);
        $key = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('status', 'paired')->json('key');
        $keyId = (string) DB::table('api_keys')->where('key_hash', hash('sha256', $key))->value('id');

        return ['id' => (string) DB::table('device_pairings')->where('api_key_id', $keyId)->value('id'), 'key' => $key, 'key_id' => $keyId];
    }

    /** $member joins the household $head leads. Returns the household id. */
    private function household(User $head, ?User $member = null, string $role = 'adult'): string
    {
        $hid = (string) app(Households::class)->home((string) $head->id)->id;
        if ($member !== null) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $member->id, 'role' => $role, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $hid;
    }

    /** A paired screen asks for its next act, with $onScreen signed in on it. No route runs. */
    private function screenTakes(User $onScreen, string $keyId): ?array
    {
        $store = new Store('screen', new ArraySessionHandler(10));
        $store->start();
        $store->put('kiosk', true);
        $store->put('kiosk_key', $keyId);
        $store->put('display', ['device' => $keyId]);
        $request = Request::create('/display/acts/take', 'POST');
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $onScreen);

        return app(ScreenActs::class)->next($request);
    }

    public function test_a_device_pairs_by_code_with_an_owner_a_room_and_a_level(): void
    {
        $ann = $this->person('ann@example.test');
        $hid = $this->household($ann);

        $speaker = $this->pairDevice($ann, 'Kitchen speaker', 'voice', 'voice', ['owner_type' => 'household', 'owner_id' => $hid, 'room' => '  Kitchen ', 'level' => 'S2']);
        $row = DB::table('device_pairings')->find($speaker['id']);
        $this->assertSame(['household', $hid, 'Kitchen', 'S2'], [$row->owner_type, (string) $row->owner_id, $row->room, $row->level]);
        // The key is stored as a hash only.
        $this->assertSame(0, DB::table('api_keys')->where('key_hash', $speaker['key'])->count());

        // The device reads what it is, with its own key.
        $this->getJson('/api/v1/device/self', $this->bearer($speaker['key']))->assertOk()
            ->assertJsonPath('room', 'Kitchen')->assertJsonPath('level', 'S2')->assertJsonPath('owner_type', 'household')->assertJsonPath('kind', 'voice');

        // With no level picked, a speaker speaks only and a person's own screen is full after sign-in.
        $plain = $this->pairDevice($ann, 'Hall speaker', 'voice', 'voice');
        $this->assertSame('S1', DB::table('device_pairings')->where('id', $plain['id'])->value('level'));
        $tv = $this->pairDevice($ann, 'Bedroom TV', 'tv', 'display');
        $this->assertSame(['person', (string) $ann->id, 'S3'], [DB::table('device_pairings')->where('id', $tv['id'])->value('owner_type'), (string) DB::table('device_pairings')->where('id', $tv['id'])->value('owner_id'), DB::table('device_pairings')->where('id', $tv['id'])->value('level')]);

        // A household the person does not belong to cannot own the device. The code is not used up.
        $bo = $this->person('bo@example.test');
        $d = $this->deviceAsks('Garage speaker', 'voice');
        $this->actingAs($bo)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice', 'owner_type' => 'household', 'owner_id' => $hid])->assertStatus(422);
        $this->assertSame('waiting', DB::table('device_pairings')->where('name', 'Garage speaker')->value('status'));
    }

    public function test_wrong_codes_lock_the_form_and_a_code_runs_out(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->deviceAsks('Kitchen speaker', 'voice');
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => 'ZZZZ-ZZZ'.$i, 'allowed' => 'voice'])->assertStatus(422);
        }
        // After five wrong codes even the right code is refused for a while.
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(429);
        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertStatus(429);
        $this->assertSame('waiting', DB::table('device_pairings')->value('status'));

        // Another person types the right code after it ran out. It is refused and nothing is paired.
        $bo = $this->person('bo@example.test');
        $this->travel(11)->minutes();
        $this->actingAs($bo)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'voice'])->assertStatus(422);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410);
        $this->assertSame(0, DB::table('api_keys')->count());
    }

    public function test_the_level_is_proved_on_every_call(): void
    {
        $ann = $this->person('ann@example.test');
        $tv = $this->pairDevice($ann, 'Living room TV', 'tv', 'both', ['level' => 'S1']);

        // S1 speaks only: no screen session and no shared items.
        $this->getJson('/api/v1/device/self', $this->bearer($tv['key']))->assertOk()->assertJsonPath('level', 'S1');
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($tv['key']))->assertStatus(403);
        $this->getJson('/api/v1/device/home', $this->bearer($tv['key']))->assertStatus(403);

        // The owner raises the level. The next call is allowed.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['level' => 'S2', 'room' => 'Living room', 'name' => 'Big TV'])->assertOk();
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($tv['key']))->assertOk();
        $this->getJson('/api/v1/device/home', $this->bearer($tv['key']))->assertOk()->assertJsonPath('owner_type', 'person');
        $this->assertSame(['Big TV', 'Living room'], [DB::table('device_pairings')->where('id', $tv['id'])->value('name'), DB::table('device_pairings')->where('id', $tv['id'])->value('room')]);

        // The owner lowers it again. The very next call is refused.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['level' => 'S1'])->assertOk();
        $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($tv['key']))->assertStatus(403);
        // A level that does not exist is refused.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['level' => 'S9'])->assertStatus(422);

        // A hand-made key is not a device. The device routes refuse it.
        $plain = ApiKeys::issue((string) $ann->id, 'script', ['assistant:voice'])['key'];
        $this->getJson('/api/v1/device/self', $this->bearer($plain))->assertStatus(403);
    }

    public function test_a_revoked_device_is_refused_at_its_next_call(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $hid = $this->household($ann, $cy);
        $speaker = $this->pairDevice($ann, 'Kitchen speaker', 'voice', 'voice');
        $this->getJson('/api/v1/device/self', $this->bearer($speaker['key']))->assertOk();

        $this->actingAs($ann)->postJson("/settings/interfaces/devices/{$speaker['id']}/revoke")->assertOk()->assertJsonCount(0, 'devices');
        $this->getJson('/api/v1/device/self', $this->bearer($speaker['key']))->assertStatus(401);
        $this->postJson('/api/v1/assistant/presence', ['state' => 'idle'], $this->bearer($speaker['key']))->assertStatus(401);

        // A device a member gave to the household: the head may remove it. A person outside may not.
        $shared = $this->pairDevice($cy, 'Hall speaker', 'voice', 'voice', ['owner_type' => 'household', 'owner_id' => $hid]);
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson("/settings/interfaces/devices/{$shared['id']}/revoke")->assertStatus(404);
        $this->getJson('/api/v1/device/self', $this->bearer($shared['key']))->assertOk();
        $this->actingAs($ann)->postJson("/settings/interfaces/devices/{$shared['id']}/revoke")->assertOk();
        $this->getJson('/api/v1/device/self', $this->bearer($shared['key']))->assertStatus(401);
        $this->assertSame('removed', DB::table('device_pairings')->where('id', $shared['id'])->value('status'));
    }

    public function test_a_page_sent_to_one_screen_reaches_that_screen_only(): void
    {
        $ann = $this->person('ann@example.test');
        $one = $this->pairDevice($ann, 'Living room TV', 'tv', 'display', ['level' => 'S3']);
        $two = $this->pairDevice($ann, 'Kitchen screen', 'tv', 'display', ['level' => 'S3']);
        // Both screens poll with the person signed in. Both are online.
        $this->assertNull($this->screenTakes($ann, $one['key_id']));
        $this->assertNull($this->screenTakes($ann, $two['key_id']));

        $this->actingAs($ann)->postJson("/settings/interfaces/devices/{$one['id']}/show", ['page' => 'workspace-media'])->assertOk()->assertJsonPath('refused', null);
        $this->assertSame(1, DB::table('screen_acts')->count());
        $this->assertSame($one['id'], (string) DB::table('screen_acts')->value('device_id'));
        $this->assertNull($this->screenTakes($ann, $two['key_id']));
        $this->assertSame('/workspace/media', $this->screenTakes($ann, $one['key_id'])['href']);
        $this->assertNull($this->screenTakes($ann, $one['key_id']));

        // A screen below S3 shows only shared things: a private page is refused and nothing is filed.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$two['id']}", ['level' => 'S2'])->assertOk();
        $this->actingAs($ann)->postJson("/settings/interfaces/devices/{$two['id']}/show", ['page' => 'workspace-calendar'])->assertStatus(422)->assertJsonPath('refused', 'level');
        $this->assertSame(0, DB::table('screen_acts')->count());

        // A speaker sends a page to one screen by its id. Only that screen gets it.
        $speaker = $this->pairDevice($ann, 'Kitchen speaker', 'voice', 'voice');
        $this->postJson('/api/v1/device/show', ['page' => 'workspace-media', 'screen' => $two['id']], $this->bearer($speaker['key']))->assertOk();
        $this->assertNull($this->screenTakes($ann, $one['key_id']));
        $this->assertSame('/workspace/media', $this->screenTakes($ann, $two['key_id'])['href']);

        // Another person cannot send to these screens.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson("/settings/interfaces/devices/{$one['id']}/show", ['page' => 'workspace-media'])->assertStatus(422)->assertJsonPath('refused', 'unknown-device');
        $this->assertSame(0, DB::table('screen_acts')->count());
    }

    public function test_a_device_of_household_a_cannot_read_household_b(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $bo = $this->person('bo@example.test');
        $a = $this->household($ann, $cy);
        $b = $this->household($bo);
        $tvA = $this->pairDevice($ann, 'Family TV', 'tv', 'display', ['owner_type' => 'household', 'owner_id' => $a, 'room' => 'Living room']);
        $tvB = $this->pairDevice($bo, 'Den TV', 'tv', 'display', ['owner_type' => 'household', 'owner_id' => $b]);
        // A household screen with no level picked shows what the household shares.
        $this->assertSame('S2', DB::table('device_pairings')->where('id', $tvA['id'])->value('level'));

        $this->getJson('/api/v1/device/home', $this->bearer($tvA['key']))->assertOk()
            ->assertJsonPath('owner_id', $a)->assertJsonPath('owner_name', 'Ann household')->assertJsonCount(1, 'screens');
        $this->getJson('/api/v1/device/home?household_id='.$b, $this->bearer($tvA['key']))->assertStatus(403);
        $this->getJson('/api/v1/device/home?household_id='.$a, $this->bearer($tvB['key']))->assertStatus(403);
        $this->getJson('/api/v1/device/home', $this->bearer($tvB['key']))->assertOk()->assertJsonPath('owner_id', $b)->assertJsonCount(1, 'screens');

        // People see and change only the devices they may.
        $listOf = fn (User $u) => collect($this->actingAs($u)->getJson('/settings/interfaces/devices')->assertOk()->json('devices'))->keyBy('id');
        $this->assertFalse($listOf($bo)->has($tvA['id']));
        $this->assertTrue($listOf($ann)->get($tvA['id'])['manage']);
        $cyView = $listOf($cy)->get($tvA['id']);
        $this->assertSame([false, false, 'Living room', 'Ann household'], [$cyView['mine'], $cyView['manage'], $cyView['room'], $cyView['owner_name']]);
        $this->actingAs($bo)->patchJson("/settings/interfaces/devices/{$tvA['id']}", ['name' => 'Mine now'])->assertStatus(404);
        $this->actingAs($cy)->patchJson("/settings/interfaces/devices/{$tvA['id']}", ['name' => 'Mine now'])->assertStatus(404);
        // A device cannot be moved to a household its pairer does not belong to.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$tvA['id']}", ['owner_type' => 'household', 'owner_id' => $b])->assertStatus(422);
        $this->assertSame($a, (string) DB::table('device_pairings')->where('id', $tvA['id'])->value('owner_id'));
    }

    public function test_the_sign_in_link_follows_the_level_and_only_the_pairer_moves_a_device(): void
    {
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $hid = $this->household($ann, $cy);
        $tv = $this->pairDevice($cy, 'Family TV', 'tv', 'display', ['owner_type' => 'household', 'owner_id' => $hid]);
        $ticket = fn () => $this->postJson('/api/v1/kiosk/ticket', [], $this->bearer($tv['key']))->assertOk()->json('url');

        // A link made before the level was lowered does not open the screen.
        $old = $ticket();
        $this->actingAs($cy)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['level' => 'S1'])->assertOk();
        $this->get($old)->assertStatus(403);
        $this->actingAs($cy)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['level' => 'S2'])->assertOk();

        // The head manages the household's device. The head does not make it one person's own device.
        $this->actingAs($ann)->patchJson("/settings/interfaces/devices/{$tv['id']}", ['owner_type' => 'person'])->assertStatus(422);
        $this->assertSame('household', DB::table('device_pairings')->where('id', $tv['id'])->value('owner_type'));

        // A device that only shows pages cannot be speak-only. The code is not used up.
        $d = $this->deviceAsks('Hall screen', 'tv');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display', 'level' => 'S1'])->assertStatus(422);
        $this->assertSame('waiting', DB::table('device_pairings')->where('name', 'Hall screen')->value('status'));

        // The sign-in link of an S2 screen opens it in guest mode for its household.
        $this->get($ticket())->assertRedirect()->assertSessionHas('display.mode', 'guest')->assertSessionHas('display.household', $hid);
    }

    public function test_the_channels_list_shows_which_ways_reach_the_assistant(): void
    {
        $ann = $this->person('ann@example.test');
        $rows = fn () => collect($this->actingAs($ann)->getJson('/settings/interfaces/devices')->assertOk()->json('channels'))->keyBy('id');
        $this->assertSame(['none', 'none', 'none', 'none', 'none', 'none'], $rows()->pluck('state')->values()->all());

        $this->pairDevice($ann, 'Kitchen speaker', 'voice', 'voice');
        ApiKeys::issue((string) $ann->id, 'Intake', ['assistant:chat']);
        $now = $rows();
        $this->assertSame(['on', 1, 'assistant'], [$now['voice']['state'], $now['voice']['count'], $now['voice']['reaches']]);
        $this->assertSame(['on', 1], [$now['message']['state'], $now['message']['count']]);
        $this->assertSame(['none', 'inbox'], [$now['phone']['state'], $now['phone']['reaches']]);
        $this->assertSame('none', $now['screen']['state']);
        // The same list rides on the Interfaces page.
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk()->assertJsonCount(6, 'channels')->assertJsonPath('levels', DeviceIdentity::LEVELS);
    }
}
