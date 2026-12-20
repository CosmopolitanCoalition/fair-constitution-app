<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\RoomDevices;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0994: the speaker, microphone and camera of the box answer only the browser on the box itself.
 *
 * On 2026-12-19 a PC browser and a second screen held a display session of the person of the box
 * Voyager. The gate looked only at the session and the person, so each of them asked the device
 * service every 6 seconds. The sound server of the box gave no answer, each call waited 6 seconds,
 * and the address answered 502. Pins: a browser that is not on the box gets 403 and no call is made;
 * a forged forwarding header does not help; the box's own display gets the state; one answer serves
 * the next callers; after a call with no answer the next callers get 503 at once and no call is made.
 *
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class RoomDeviceLocalDisplayTest extends TestCase
{
    private const GATEWAY = '172.18.0.1';

    private const STATE = ['speaker' => ['volume' => 45, 'muted' => false], 'mic' => ['muted' => false], 'camera' => ['present' => false, 'enabled' => false]];

    private User $ann;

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
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
        $this->ann = User::query()->findOrFail($id);
        config(['services.device.url' => 'http://'.self::GATEWAY.':8765', 'services.device.token' => 'x', 'services.device.user' => $id, 'services.device.local_addresses' => '']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** A display session of the person of the box, from the given address. */
    private function screen(string $address, array $headers = []): static
    {
        return $this->actingAs($this->ann)->withSession(['kiosk' => true])->withServerVariables(['REMOTE_ADDR' => $address])->withHeaders($headers);
    }

    public function test_a_browser_that_is_not_on_the_box_gets_403_and_no_call_is_made(): void
    {
        Http::fake(['*' => Http::response(self::STATE)]);

        // A PC in the home, with the display session of the same person.
        $this->screen('192.168.1.240')->getJson('/workspace/device')->assertStatus(403);
        $this->screen('192.168.1.240')->postJson('/workspace/device', ['action' => 'volume', 'value' => 10])->assertStatus(403);
        // The same PC names the box in a forwarding header.
        $this->screen('192.168.1.240', ['X-Forwarded-For' => self::GATEWAY])->getJson('/workspace/device')->assertStatus(403);
        $this->screen('192.168.1.240', ['X-Forwarded-For' => '127.0.0.1'])->getJson('/workspace/device')->assertStatus(403);
        // A proxy beside the app passes a caller from elsewhere.
        $this->screen('172.18.0.7', ['X-Forwarded-For' => '203.0.113.9'])->getJson('/workspace/device')->assertStatus(403);
        $this->screen(self::GATEWAY, ['X-Forwarded-For' => '192.168.1.240'])->getJson('/workspace/device')->assertStatus(403);
        // A container beside the app that is no proxy is not a browser on the box.
        $this->screen('172.18.0.7')->getJson('/workspace/device')->assertStatus(403);
        Http::assertNothingSent();
    }

    public function test_the_display_of_the_box_gets_the_state_and_one_answer_serves_the_next_callers(): void
    {
        Http::fake(['*' => Http::response(self::STATE)]);

        $this->screen(self::GATEWAY)->getJson('/workspace/device')->assertOk()->assertJsonPath('speaker.volume', 45);
        $this->screen('127.0.0.1')->getJson('/workspace/device')->assertOk();
        // The browser on the box behind a proxy beside the app.
        $this->screen('172.18.0.7', ['X-Forwarded-For' => self::GATEWAY])->getJson('/workspace/device')->assertOk();
        Http::assertSentCount(1);

        // An action reaches the service, and the next read asks the service again.
        $this->screen(self::GATEWAY)->postJson('/workspace/device', ['action' => 'volume', 'value' => 10])->assertOk();
        $this->screen(self::GATEWAY)->getJson('/workspace/device')->assertOk();
        Http::assertSentCount(3);
    }

    public function test_an_address_named_in_the_settings_counts_as_the_box(): void
    {
        Http::fake(['*' => Http::response(self::STATE)]);
        $this->screen('192.168.1.210')->getJson('/workspace/device')->assertStatus(403);
        config(['services.device.local_addresses' => '192.168.1.210, 10.9.0.0/24']);
        $this->screen('192.168.1.210')->getJson('/workspace/device')->assertOk();
        $this->screen('10.9.0.4')->getJson('/workspace/device')->assertOk();
    }

    public function test_a_service_with_no_answer_gives_503_at_once_and_is_left_alone(): void
    {
        $asked = 0;
        Http::fake(function () use (&$asked) {
            $asked++;
            throw new ConnectionException('no answer');
        });

        $first = $this->screen(self::GATEWAY)->getJson('/workspace/device')->assertStatus(503);
        $first->assertHeader('Retry-After', '15')->assertJsonPath('retry_seconds', 15);
        $this->assertSame(1, $asked);
        // The next callers get the same plain answer and the service is not asked.
        $this->screen(self::GATEWAY)->getJson('/workspace/device')->assertStatus(503);
        $this->screen('127.0.0.1')->getJson('/workspace/device')->assertStatus(503);
        $this->assertSame(1, $asked);

        // After the wait the service is asked again.
        $this->travel(16)->seconds();
        $this->screen(self::GATEWAY)->getJson('/workspace/device')->assertStatus(503);
        $this->assertSame(2, $asked);
    }

    public function test_the_state_read_waits_a_short_time_and_an_action_the_long_time(): void
    {
        $waits = [];
        Http::fake(function ($request, array $options) use (&$waits) {
            $waits[] = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

            return Http::response(self::STATE);
        });
        $room = app(RoomDevices::class);
        $room->polled();
        $room->act('volume', 10);
        $this->assertSame([[2, 3], [2, 8]], $waits);
    }

    public function test_the_local_check_needs_no_device_address_for_a_loopback_caller(): void
    {
        config(['services.device.url' => null]);
        $room = app(RoomDevices::class);
        $this->assertTrue($room->local(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '127.0.0.1'])));
        $this->assertTrue($room->local(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '::1'])));
        $this->assertFalse($room->local(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '172.18.0.1'])));
        $this->assertFalse($room->local(Request::create('/', 'GET', server: ['REMOTE_ADDR' => ''])));
    }
}
