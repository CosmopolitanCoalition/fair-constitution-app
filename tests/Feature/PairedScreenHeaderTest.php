<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Services\Devices\PairedScreen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A paired screen names itself in the header (Discovery test, 2026-12-17).
 *
 * A small box paired as a display showed the node's name only, so the screen looked like the node
 * itself. The shared prop pairedScreen gives the device name and room of a display session that a
 * paired device key opened, and null for every other session. The shell then shows, for example,
 * "Discovery, a screen of Voyager". Runs on the sqlite fixture connection.
 */
class PairedScreenHeaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('device_pairings');
        foreach (['2026_12_17_120000_create_device_pairings', '2026_12_27_180000_device_owner_room_level'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** A paired device row with a key id, as DevicePairing::collect leaves it. Returns the key id. */
    private function device(string $name, ?string $room, string $status = 'paired'): string
    {
        $keyId = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'tv',
            'code_hash' => hash('sha256', Str::random(20)), 'poll_hash' => hash('sha256', Str::random(20)),
            'status' => $status, 'allowed' => 'display', 'api_key_id' => $keyId, 'room' => $room,
            'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $keyId;
    }

    /** The pairedScreen prop for a request whose session holds $session. Null $session means no session (an API call). */
    private function shared(?array $session): ?array
    {
        $request = Request::create('/workspace', 'GET');
        if ($session !== null) {
            // A fresh store for each request, so no value of an earlier case is carried over.
            $store = new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(10));
            foreach ($session as $k => $v) {
                $store->put($k, $v);
            }
            $request->setLaravelSession($store);
        }
        $request->setUserResolver(fn () => null);
        $props = (new HandleInertiaRequests)->share($request);
        $this->assertArrayHasKey('pairedScreen', $props);

        return value($props['pairedScreen']);
    }

    public function test_a_paired_display_gets_its_device_name_and_room(): void
    {
        $key = $this->device('Discovery', 'Living room');
        $this->assertSame(['device' => 'Discovery', 'room' => 'Living room'], $this->shared(['kiosk' => true, 'kiosk_key' => $key, 'display.device' => $key]));
        // The sign-in link of a TV keeps the key as kiosk_key too. Either key names the device.
        $this->assertSame(['device' => 'Discovery', 'room' => 'Living room'], $this->shared(['kiosk' => true, 'kiosk_key' => $key]));
    }

    public function test_a_paired_display_with_no_room_gets_its_name_only(): void
    {
        $key = $this->device('Discovery', null);
        $this->assertSame(['device' => 'Discovery', 'room' => null], $this->shared(['kiosk' => true, 'display.device' => $key]));
        $blank = $this->device('Hall screen', '  ');
        $this->assertSame(['device' => 'Hall screen', 'room' => null], $this->shared(['kiosk' => true, 'display.device' => $blank]));
    }

    public function test_the_name_stays_while_a_guest_uses_the_screen_or_it_is_locked(): void
    {
        $key = $this->device('Discovery', 'Living room');
        foreach (['guest', 'locked'] as $mode) {
            $this->assertSame('Discovery', $this->shared(['kiosk' => true, 'display.device' => $key, 'display.mode' => $mode])['device'] ?? null);
        }
    }

    public function test_every_other_session_gets_null(): void
    {
        $key = $this->device('Discovery', 'Living room');
        // A person's own session, even one that holds a device key id, is not a paired screen.
        $this->assertNull($this->shared(['display.device' => $key]));
        $this->assertNull($this->shared([]));
        // A request with no session (an API key call) is never a display.
        $this->assertNull($this->shared(null));
        // A display session opened by a key that is not a paired device's key.
        $this->assertNull($this->shared(['kiosk' => true, 'display.device' => (string) Str::uuid()]));
        // A display session with no key id, or with a value that is not an id.
        $this->assertNull($this->shared(['kiosk' => true]));
        $this->assertNull($this->shared(['kiosk' => true, 'display.device' => "x' OR 1=1 --"]));
    }

    public function test_a_removed_device_is_no_longer_named(): void
    {
        $key = $this->device('Discovery', 'Living room', 'removed');
        $this->assertNull($this->shared(['kiosk' => true, 'display.device' => $key]));
        $waiting = $this->device('Kitchen', null, 'approved');
        $this->assertNull($this->shared(['kiosk' => true, 'display.device' => $waiting]));
    }

    public function test_a_box_with_no_pairing_table_gets_null(): void
    {
        $key = $this->device('Discovery', 'Living room');
        Schema::dropIfExists('device_pairings');
        $this->assertNull($this->shared(['kiosk' => true, 'display.device' => $key]));
        $this->assertNull(app(PairedScreen::class)->shared(Request::create('/')));
    }
}
