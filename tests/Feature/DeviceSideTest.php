<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Devices\DeviceDisplay;
use App\Services\Devices\DevicePairing;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The device side of pairing (W-0532) and the car layout (W-0549). A new screen opens /pair,
 * shows a code and is signed in only after a person approves the code. The device key goes into a
 * cookie the page cannot read and is never in an answer to the page. A code works once and for a
 * few minutes. A screen paired with the car layout opens its short set of pages only.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class DeviceSideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite(); // a lane folder has no built front end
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_17_120000_create_device_pairings', '2026_12_19_130000_add_layout_to_device_pairings'] as $m) {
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

    /** A new screen asks for a code, as the /pair page does. Returns the code and the poll secret. */
    private function screen(string $layout = 'standard'): array
    {
        return $this->postJson('/api/v1/devices/pair', ['name' => 'Hall screen', 'kind' => 'tv', 'layout' => $layout])->assertStatus(201)->json();
    }

    /** The person approves the code on their own device. No request of the screen is involved. */
    private function approveFor(User $who, string $code, string $allowed = 'display', ?string $layout = null): bool
    {
        return app(DevicePairing::class)->approve((string) $who->id, $code, $allowed, null, $layout);
    }

    /** The screen asks whether its code was approved. */
    private function ask(string $pollToken)
    {
        return $this->postJson('/pair/enter', ['poll_token' => $pollToken]);
    }

    /** A browser with no sign-in and no cookie, as after a restart of the screen. */
    private function freshBrowser(): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->defaultCookies = [];
    }

    public function test_the_pair_page_opens_with_no_sign_in_and_takes_the_name_and_layout_of_the_box(): void
    {
        $this->get('/pair')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Pair')
            ->where('layout', 'standard')->where('kind', 'tv')->where('name', '')->where('code_minutes', DevicePairing::CODE_MINUTES)->has('renewals'));
        $this->get('/pair?layout=car&name=Family+car')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Pair')
            ->where('layout', 'car')->where('name', 'Family car'));
        // An unknown layout is the standard layout.
        $this->get('/pair?layout=plane&kind=fridge')->assertOk()->assertInertia(fn (Assert $p) => $p->where('layout', 'standard')->where('kind', 'tv'));
        $this->assertGuest();
    }

    public function test_the_screen_of_a_box_whose_owner_stayed_signed_in_opens_its_pages_after_a_restart(): void
    {
        $ann = $this->person('ann@example.test');
        // The install script gives the name of the box in the address. A guest gets the code page.
        $this->get('/pair?name=stickbox&layout=standard&kind=tv')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Pair'));
        // Signed in on this screen (the first start keeps the device signed in): the pages open, with no code.
        $this->actingAs($ann)->get('/pair?name=stickbox&layout=standard&kind=tv')->assertRedirect('/workspace');
        $this->actingAs($ann)->get('/pair?name=car&layout=car')->assertRedirect('/car');
        // A signed-in person who opens the page by hand still gets a code.
        $this->actingAs($ann)->get('/pair')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Pair'));
    }

    public function test_an_unapproved_device_gets_nothing(): void
    {
        $this->person('ann@example.test');
        $d = $this->screen();

        $this->ask($d['poll_token'])->assertOk()->assertExactJson(['status' => 'waiting'])->assertCookieMissing(DeviceDisplay::COOKIE);
        // A secret the node never gave is refused.
        $this->ask(Str::random(48))->assertStatus(410)->assertExactJson(['status' => 'gone'])->assertCookieMissing(DeviceDisplay::COOKIE);
        $this->assertGuest();
        $this->assertSame(0, DB::table('api_keys')->count());
        // The pages behind the sign-in stay closed.
        $this->get('/car')->assertStatus(302);
        $this->assertGuest();
    }

    public function test_a_code_expires(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen();
        $this->travelTo(now()->addMinutes(DevicePairing::CODE_MINUTES + 1));

        $this->assertFalse($this->approveFor($ann, $d['code']));
        $this->ask($d['poll_token'])->assertStatus(410)->assertCookieMissing(DeviceDisplay::COOKIE);
        $this->assertGuest();
        $this->assertSame(0, DB::table('api_keys')->count());
    }

    public function test_a_code_works_once_and_the_device_key_is_given_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $d = $this->screen();
        $this->assertTrue($this->approveFor($ann, $d['code']));
        // The same code again, by anyone, is refused.
        $this->assertFalse($this->approveFor($bo, $d['code']));
        $this->assertFalse($this->approveFor($ann, $d['code'], 'both'));

        $res = $this->ask($d['poll_token'])->assertOk()
            ->assertJsonPath('status', 'paired')->assertJsonPath('display', true)->assertJsonPath('to', '/workspace')
            // The key is not in the answer. The page never holds it.
            ->assertJsonMissingPath('key')->assertJsonMissingPath('key_id')
            ->assertSessionHas('kiosk', true)->assertSessionHas(DeviceDisplay::SESSION_LAYOUT, 'standard');
        $this->assertAuthenticatedAs($ann);

        // The key is in a cookie that page scripts cannot read and that goes to /pair only.
        $cookie = $res->getCookie(DeviceDisplay::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(DeviceDisplay::COOKIE_PATH, $cookie->getPath());
        $row = DB::table('api_keys')->first();
        $this->assertSame(hash('sha256', (string) $cookie->getValue()), $row->key_hash);
        $this->assertSame((string) $ann->id, (string) $row->user_id);
        $this->assertSame(['kiosk:login'], json_decode($row->scopes, true));

        // A second ask with the same secret gets no key, on the page route and on the device route.
        $this->ask($d['poll_token'])->assertStatus(410)->assertJsonMissingPath('key')->assertCookieMissing(DeviceDisplay::COOKIE);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410)->assertJsonMissingPath('key');
        $this->assertSame(1, DB::table('api_keys')->count());
    }

    public function test_the_box_of_a_display_is_told_which_display_is_its_own(): void
    {
        // W-0741. The start program of a display box puts the box code of its box into the pair address. When a display
        // opens in that browser the node hands the code and the id of the display's key to the device service of the box.
        config(['services.device.url' => 'http://box.test:8765', 'services.device.token' => 'test-device-token']);
        \Illuminate\Support\Facades\Http::fake(['box.test:8765/display' => \Illuminate\Support\Facades\Http::response(['display_key' => 'set'], 200)]);
        $code = str_repeat('ab', 16);
        $ann = $this->person('ann@example.test');

        // A new screen: the code comes with the pair page, the claim goes out when the person approved.
        $this->get('/pair?kind=tv&box='.$code)->assertOk();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $d = $this->screen();
        $this->approveFor($ann, $d['code']);
        $key = (string) $this->ask($d['poll_token'])->assertOk()->assertJsonMissingPath('box')->getCookie(DeviceDisplay::COOKIE)->getValue();
        $keyId = (string) DB::table('api_keys')->value('id');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->url() === 'http://box.test:8765/display' && $r->hasHeader('X-Device-Token', 'test-device-token')
            && $r['code'] === $code && $r['display'] === $keyId && ! str_contains($r->body(), $key));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        // The code is used once in a browser session.
        $this->assertNull(session('pair_box_code'));

        // After a restart the screen opens the pair address again, with the code. The cookie opens the display and the box is told again.
        $this->freshBrowser();
        $this->withCookie(DeviceDisplay::COOKIE, $key)->get('/pair?kind=tv&box='.$code)->assertRedirect('/workspace');
        \Illuminate\Support\Facades\Http::assertSentCount(2);

        // No code, or a value that is not a box code: the box is not called. The display opens as before.
        foreach (['', '&box=short', '&box='.str_repeat('Z', 32), '&box[]=x'] as $more) {
            $this->freshBrowser();
            $this->withCookie(DeviceDisplay::COOKIE, $key)->get('/pair?kind=tv'.$more)->assertRedirect('/workspace');
        }
        \Illuminate\Support\Facades\Http::assertSentCount(2);

        // A box that does not answer changes nothing for the person.
        \Illuminate\Support\Facades\Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('no answer'));
        $this->freshBrowser();
        $this->withCookie(DeviceDisplay::COOKIE, $key)->get('/pair?kind=tv&box='.$code)->assertRedirect('/workspace')->assertSessionHas('kiosk', true);

        // A node with no device service calls nothing.
        config(['services.device.url' => null]);
        $this->assertFalse(app(\App\Services\Display\BoxHelper::class)->claim($code, $keyId));
    }

    public function test_a_paired_screen_signs_in_again_by_its_cookie_until_the_device_is_removed(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen();
        $this->approveFor($ann, $d['code']);
        $key = (string) $this->ask($d['poll_token'])->assertOk()->getCookie(DeviceDisplay::COOKIE)->getValue();

        // After a restart the screen opens /pair again. The cookie opens the display.
        $this->freshBrowser();
        $this->withCookie(DeviceDisplay::COOKIE, $key)->get('/pair')->assertRedirect('/workspace')->assertSessionHas('kiosk', true);
        $this->assertAuthenticatedAs($ann);

        // The person removes the device. The cookie stops working and the screen shows a new code page.
        $this->assertTrue(app(DevicePairing::class)->remove((string) $ann->id, (string) DB::table('device_pairings')->value('id')));
        $this->freshBrowser();
        $this->withCookie(DeviceDisplay::COOKIE, $key)->get('/pair')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Device/Pair'))->assertCookieExpired(DeviceDisplay::COOKIE);
        $this->assertGuest();

        // A cookie with a made-up key opens nothing.
        $this->freshBrowser();
        $this->withCookie(DeviceDisplay::COOKIE, 'cga_'.Str::random(40))->get('/pair')->assertOk();
        $this->assertGuest();
    }

    public function test_a_screen_allowed_voice_only_is_not_signed_in_and_keeps_no_key(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen();
        $this->approveFor($ann, $d['code'], 'voice');

        $this->ask($d['poll_token'])->assertOk()->assertJsonPath('status', 'paired')->assertJsonPath('display', false)
            ->assertJsonMissingPath('key')->assertJsonMissingPath('to')->assertCookieMissing(DeviceDisplay::COOKIE);
        $this->assertGuest();
        // The key a screen cannot use is revoked, and the device leaves the person's list.
        $this->assertSame(0, DB::table('api_keys')->whereNull('revoked_at')->count());
        $this->assertCount(0, app(DevicePairing::class)->devices((string) $ann->id));
    }

    public function test_the_layout_is_chosen_at_pairing_and_the_satellite_sequence_names_it(): void
    {
        $ann = $this->person('ann@example.test');

        // The device asked for the car layout. The approval page shows that, and an approval with no layout keeps it.
        $d = $this->screen('car');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair/check', ['code' => $d['code']])->assertOk()->assertJsonPath('layout', 'car');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'both'])->assertStatus(201)
            ->assertJsonPath('devices.0.layout', 'car')->assertJsonPath('layouts', DevicePairing::LAYOUTS);
        // The same two calls a voice satellite makes: the key comes once, with the layout.
        $got = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()
            ->assertJsonPath('status', 'paired')->assertJsonPath('layout', 'car')->assertJsonMissingPath('key_id')->json();
        $this->assertStringStartsWith('cga_', $got['key']);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertStatus(410)->assertJsonMissingPath('key');

        // The person who approves has the last word on the layout.
        $d = $this->screen('car');
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display', 'layout' => 'standard'])->assertStatus(201);
        $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->assertJsonPath('layout', 'standard');
        // An unknown layout is refused at both ends.
        $this->postJson('/api/v1/devices/pair', ['name' => 'Boat', 'layout' => 'boat'])->assertStatus(422);
        $d = $this->screen();
        $this->actingAs($ann)->postJson('/settings/interfaces/pair', ['code' => $d['code'], 'allowed' => 'display', 'layout' => 'boat'])->assertStatus(422);
    }

    public function test_the_car_mode_serves_only_its_pages(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen('car');
        $this->approveFor($ann, $d['code']);
        $this->ask($d['poll_token'])->assertOk()->assertJsonPath('to', '/car')->assertSessionHas(DeviceDisplay::SESSION_LAYOUT, 'car');
        $this->assertAuthenticatedAs($ann);

        // The car home page and the short fixed set.
        $this->get('/car')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Car')->where('on_car_screen', true)
            ->has('car.pages', count(DeviceDisplay::CAR_PAGES))->where('car.pages.0.href', '/car')->has('car.navigation_url'));
        foreach (DeviceDisplay::CAR_PAGES as $page) {
            $this->get($page['href'])->assertOk();
        }
        // Every other page goes back to the car home page, for a full page load and for a visit inside the app.
        foreach (['/', '/workspace', '/workspace/calendar', '/settings', '/settings/interfaces', '/civic'] as $path) {
            $this->get($path)->assertRedirect('/car');
            $this->get($path, ['X-Inertia' => 'true'])->assertRedirect('/car');
        }
        // Data calls of the pages are not page openings, so they pass.
        $this->getJson('/settings/interfaces/list')->assertOk()->assertJsonCount(1, 'devices');
    }

    public function test_a_car_device_that_signs_in_by_a_ticket_gets_the_car_layout_too(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen('car');
        $this->approveFor($ann, $d['code']);
        // The device collects its key by the API, as kiosk/kiosk.sh and the voice satellite do.
        $key = $this->postJson('/api/v1/devices/pair/poll', ['poll_token' => $d['poll_token']])->assertOk()->json('key');
        $url = $this->postJson('/api/v1/kiosk/ticket', [], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json'])->assertOk()->json('url');

        $this->get($url)->assertRedirect('/workspace')->assertSessionHas(DeviceDisplay::SESSION_LAYOUT, 'car');
        $this->assertAuthenticatedAs($ann);
        $this->get('/civic')->assertRedirect('/car');
        // A page address given as a list is read as absent, not as an error.
        $this->get('/pair?kind[]=tv&name[]=x&layout[]=car')->assertOk();
    }

    public function test_a_standard_screen_is_not_held_to_the_car_pages(): void
    {
        $ann = $this->person('ann@example.test');
        $d = $this->screen();
        $this->approveFor($ann, $d['code']);
        $this->ask($d['poll_token'])->assertOk()->assertJsonPath('to', '/workspace');

        $this->get('/settings/interfaces')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Interfaces'));
        // Any signed-in person can read the car page. It says that this screen is not a car screen.
        $this->get('/car')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Device/Car')->where('on_car_screen', false));
    }

    public function test_the_navigation_button_opens_only_a_web_or_map_address(): void
    {
        config(['devices.car_navigation_url' => 'geo:0,0']);
        $this->assertSame('geo:0,0', DeviceDisplay::carProps()['navigation_url']);
        config(['devices.car_navigation_url' => 'javascript:alert(1)']);
        $this->assertSame('https://www.openstreetmap.org/', DeviceDisplay::carProps()['navigation_url']);
    }
}
