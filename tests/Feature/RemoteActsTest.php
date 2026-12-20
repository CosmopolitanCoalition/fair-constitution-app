<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\DevicePairing;
use App\Services\Devices\ScreenActs;
use App\Services\Household\Households;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Work row W-0923 - the phone as a remote and a keyboard for a television.
 *
 * A remote page on the phone sends key and text acts to a chosen paired screen of the same person.
 * This file pins the act kinds, the keys and the owner check. The screen side (the acts run through
 * the TV input layer) is pinned in tests/js/remoteActs.test.mjs.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RemoteActsTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_17_120000_create_device_pairings',
            '2026_12_19_130000_add_layout_to_device_pairings', '2026_12_22_130000_create_screen_acts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A paired screen of $owner. Returns the id of the device and the id of its key. */
    private function screenOf(User $owner, string $name, string $kind = 'tv', string $allowed = 'display'): array
    {
        $key = ApiKeys::issue((string) $owner->id, 'Device: '.$name, DevicePairing::ALLOW[$allowed]);
        $id = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $id, 'user_id' => $owner->id, 'name' => $name, 'kind' => $kind,
            'code_hash' => hash('sha256', $id.'code'), 'poll_hash' => hash('sha256', $id.'poll'),
            'status' => 'paired', 'allowed' => $allowed, 'api_key_id' => $key['id'], 'layout' => 'standard',
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'key' => $key['id']];
    }

    /** The request of a paired screen with $person on it. $display adds the state of a shared display, such as a mode. */
    private function tvRequest(User $person, string $keyId, array $display = []): Request
    {
        $store = new Store('screen', new ArraySessionHandler(10));
        $store->start();
        foreach (['kiosk' => true, 'kiosk_key' => $keyId, 'display' => ['device' => $keyId] + $display] as $key => $value) {
            $store->put($key, $value);
        }
        $request = Request::create('/workspace/overlay', 'GET');
        $request->setLaravelSession($store);
        $request->setUserResolver(fn () => $person);

        return $request;
    }

    /** The paired screen polls, as its overlay does: it is marked online and takes its remote acts. */
    private function tvPolls(User $onScreen, string $keyId, array $display = []): array
    {
        $acts = app(ScreenActs::class);
        $request = $this->tvRequest($onScreen, $keyId, $display);
        $acts->next($request);

        return $acts->remoteNext($request);
    }

    /** The phone of $person sends one act to one screen. */
    private function phoneSends(User $person, string $deviceId, string $kind, string $value)
    {
        return $this->actingAs($person)->postJson('/remote/'.$deviceId, ['kind' => $kind, 'value' => $value]);
    }

    public function test_the_act_kinds_and_the_keys_are_pinned(): void
    {
        $this->assertSame(['key', 'text'], ScreenActs::REMOTE_KINDS);
        $this->assertSame(['up', 'down', 'left', 'right', 'enter', 'back', 'delete'], ScreenActs::REMOTE_KEYS);
        $this->assertSame(200, ScreenActs::REMOTE_TEXT_MAX);

        $ann = $this->person('ann@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        $this->tvPolls($ann, $tv['key']);

        // A kind that is not a remote act, a key the screen does not know and text that is too long are refused.
        $this->phoneSends($ann, $tv['id'], 'navigate', '/workspace')->assertStatus(422);
        $this->phoneSends($ann, $tv['id'], 'key', 'F5')->assertStatus(422)->assertJsonPath('refused', 'unknown-key');
        $this->phoneSends($ann, $tv['id'], 'text', str_repeat('x', 201))->assertStatus(422);
        $this->phoneSends($ann, $tv['id'], 'text', "bad\x07bell")->assertStatus(422)->assertJsonPath('refused', 'bad-text');
        $this->assertSame([], $this->tvPolls($ann, $tv['key']), 'A refused act never reaches the screen.');
    }

    public function test_the_phone_sends_keys_and_text_to_the_chosen_screen_in_order_and_each_once(): void
    {
        $ann = $this->person('ann@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        $other = $this->screenOf($ann, 'Bedroom TV');
        $this->assertSame([], $this->tvPolls($ann, $tv['key']));
        $this->assertSame([], $this->tvPolls($ann, $other['key']));

        $this->phoneSends($ann, $tv['id'], 'key', 'down')->assertOk()->assertJsonPath('refused', null)->assertJsonPath('device', $tv['id']);
        $this->phoneSends($ann, $tv['id'], 'text', 'buy milk')->assertOk();
        $this->phoneSends($ann, $tv['id'], 'key', 'enter')->assertOk();

        // The other screen of the same person gets nothing: the act is for the chosen screen.
        $this->assertSame([], $this->tvPolls($ann, $other['key']));
        $got = $this->tvPolls($ann, $tv['key']);
        $this->assertSame([['key', 'down'], ['text', 'buy milk'], ['key', 'enter']], array_map(fn ($a) => [$a['kind'], $a['key'] ?? $a['text']], $got));
        $this->assertCount(3, array_unique(array_column($got, 'n')), 'Each act has its own name.');
        foreach ($got as $act) {
            $this->assertSame($act['kind'] === 'key' ? ['n', 'kind', 'key'] : ['n', 'kind', 'text'], array_keys($act), 'The screen gets the act and nothing about the person.');
        }
        $this->assertSame([], $this->tvPolls($ann, $tv['key']), 'An act is given once.');
        // Typed text is never written to the database.
        $this->assertSame(0, DB::table('screen_acts')->count());
    }

    public function test_only_the_owner_of_a_screen_sends_to_it(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        // Bo lives with Ann. Cy is a stranger.
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->tvPolls($ann, $tv['key']);

        // A stranger cannot name the screen. A member of the household can send a page to it, but is not its owner: no key, no text.
        $this->phoneSends($cy, $tv['id'], 'key', 'enter')->assertStatus(422)->assertJsonPath('refused', 'unknown-device');
        $this->assertContains($tv['id'], array_column(app(ScreenActs::class)->screens((string) $bo->id), 'id'));
        $this->phoneSends($bo, $tv['id'], 'key', 'enter')->assertStatus(422)->assertJsonPath('refused', 'unknown-device');
        $this->phoneSends($bo, $tv['id'], 'text', 'hello')->assertStatus(422)->assertJsonPath('refused', 'unknown-device');
        // A screen that does not exist is refused the same way.
        $this->phoneSends($ann, (string) Str::uuid(), 'key', 'enter')->assertStatus(422)->assertJsonPath('refused', 'unknown-device');
        $this->assertSame([], $this->tvPolls($ann, $tv['key']), 'Nothing reached the screen.');

        // A person who is not signed in sends nothing.
        $this->app['auth']->forgetGuards();
        $this->postJson('/remote/'.$tv['id'], ['kind' => 'key', 'value' => 'enter'])->assertStatus(401);

        // The owner sends.
        $this->phoneSends($ann, $tv['id'], 'key', 'enter')->assertOk();
        $this->assertCount(1, $this->tvPolls($ann, $tv['key']));
    }

    public function test_the_owner_must_be_signed_in_on_the_screen_and_the_screen_online(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');

        // The screen was never seen.
        $this->phoneSends($ann, $tv['id'], 'key', 'up')->assertStatus(422)->assertJsonPath('refused', 'device-offline');

        // Bo is signed in on Ann's screen: Ann's phone does not type into Bo's session.
        $this->tvPolls($bo, $tv['key']);
        $this->phoneSends($ann, $tv['id'], 'text', 'hello')->assertStatus(422)->assertJsonPath('refused', 'needs-sign-in');

        // A guest uses the screen, or it is locked: nobody is signed in.
        foreach (['guest', 'locked'] as $mode) {
            $this->tvPolls($ann, $tv['key'], ['mode' => $mode]);
            $this->phoneSends($ann, $tv['id'], 'key', 'up')->assertStatus(422)->assertJsonPath('refused', 'needs-sign-in');
        }

        // Ann signs in on it and sends. Then Bo takes the screen before it polls: the acts of Ann are dropped.
        $this->tvPolls($ann, $tv['key']);
        $this->phoneSends($ann, $tv['id'], 'text', 'for ann only')->assertOk();
        $this->assertSame([], $this->tvPolls($bo, $tv['key']));
        $this->assertSame([], $this->tvPolls($ann, $tv['key']), 'A dropped act does not come back.');

        // An act that waited too long is not given.
        $this->phoneSends($ann, $tv['id'], 'key', 'up')->assertOk();
        $this->travel(ScreenActs::REMOTE_SECONDS + 5)->seconds();
        $this->assertSame([], $this->tvPolls($ann, $tv['key']));
    }

    public function test_the_remote_page_lists_the_persons_own_screens_only(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $tv = $this->screenOf($ann, 'Living room TV');
        $this->screenOf($ann, 'Kitchen speaker', 'voice', 'voice');
        $this->screenOf($bo, 'Bo TV');
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $bo->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->tvPolls($ann, $tv['key']);

        $this->actingAs($ann)->get('/remote')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Remote')
            ->has('screens', 1)->where('screens.0.id', $tv['id'])->where('screens.0.name', 'Living room TV')->where('screens.0.online', true)
            ->where('keys', ScreenActs::REMOTE_KEYS)->where('text_max', ScreenActs::REMOTE_TEXT_MAX));
        $this->app['auth']->forgetGuards();
        $this->get('/remote')->assertRedirect();
    }

    public function test_the_overlay_of_a_paired_screen_carries_the_remote_acts(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Personal/OverlayController.php'));
        $this->assertStringContainsString("'screen_keys' => rescue(fn () => app(\\App\\Services\\Devices\\ScreenActs::class)->remoteNext(\$r), [], false)", $source);
    }
}
