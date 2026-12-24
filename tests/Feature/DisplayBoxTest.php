<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Display\BoxHelper;
use App\Services\Display\BoxTools;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Home\BluetoothGuide;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0740, W-0741 (lane display-box): the touch settings of displays, and the USB drives and
 * Bluetooth of the display box. The box's device service is faked with Http::fake.
 * Pins: only the display's own session reaches the box; the owner and a household officer manage;
 * a guest ejects and connects but does not open a drive or pair unless the household allowed it;
 * a malformed drive id or device address never reaches the box; the call names the display.
 * Runs on the sqlite fixture connection with a minimal users table and a minimal settings table.
 */
class DisplayBoxTest extends TestCase
{
    private const BOX = 'http://device.test';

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
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table', '2026_12_15_170000_create_display_settings_table',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_19_140000_create_display_shell_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'services.device.url' => self::BOX, 'services.device.token' => 'test-device-token']);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The device key of a display, owned by $owner. Returns the key id. */
    private function displayKey(User $owner): string
    {
        $id = (string) Str::uuid();
        DB::table('api_keys')->insert(['id' => $id, 'user_id' => $owner->id, 'name' => 'Display', 'key_hash' => hash('sha256', $id), 'key_prefix' => 'cga_test',
            'scopes' => json_encode(['kiosk:login']), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role, 'status' => 'active',
            'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function onDisplay(User $u, string $key, string $household, array $more = []): static
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => $key, 'household' => $household] + $more]);
    }

    /** The fake box: answers each part and records nothing beyond what Http keeps. */
    private function fakeBox(): void
    {
        Http::fake(function (HttpRequest $req) {
            $body = $req->data();
            if (str_ends_with($req->url(), '/drives')) {
                return match ($body['action'] ?? '') {
                    'list' => Http::response(['drives' => [['id' => 'sdb1', 'disk' => 'sdb', 'label' => 'STICK', 'size' => 8000000000, 'fstype' => 'vfat', 'mounted' => false, 'mountpoint' => null, 'read_only' => false]]]),
                    'mount' => Http::response(['id' => 'sdb1', 'mounted' => true, 'read_only' => ! ($body['write'] ?? false)]),
                    'eject' => Http::response(['id' => 'sdb1', 'ejected' => true]),
                    'files' => Http::response(['id' => 'sdb1', 'path' => '', 'entries' => [['name' => 'Photos', 'folder' => true, 'size' => 0]], 'more' => false]),
                    default => Http::response(['error' => 'Unknown action.'], 400),
                };
            }
            if (str_ends_with($req->url(), '/bluetooth')) {
                return Http::response(($body['action'] ?? '') === 'list' || ($body['action'] ?? '') === 'scan'
                    ? ['devices' => [['address' => 'AA:BB:CC:DD:EE:01', 'name' => 'Speaker', 'kind' => 'speaker', 'paired' => true, 'trusted' => true, 'connected' => false]]]
                    : ['address' => $body['address'] ?? '', 'name' => 'Speaker', 'kind' => 'speaker', 'paired' => true, 'trusted' => false, 'connected' => ($body['action'] ?? '') === 'connect']);
            }

            return Http::response([], 404);
        });
    }

    public function test_touch_settings_have_defaults_and_only_the_operator_changes_them(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->getJson('/display/box/touch')->assertOk()->assertJsonPath('edge_pct', 4)->assertJsonPath('long_press_ms', 600);
        $this->actingAs($ann)->putJson('/display/box/touch', ['edge_pct' => 6])->assertForbidden();
        $this->actingAs($op)->putJson('/display/box/touch', ['edge_pct' => 99])->assertUnprocessable();
        $this->actingAs($op)->putJson('/display/box/touch', ['edge_pct' => 6, 'long_press_ms' => 900])->assertOk()->assertJsonPath('edge_pct', 6)->assertJsonPath('long_press_ms', 900);
        $this->actingAs($ann)->getJson('/display/box/touch')->assertOk()->assertJsonPath('edge_pct', 6)->assertJsonPath('long_press_ms', 900);
    }

    public function test_the_owner_lists_opens_read_only_and_ejects_a_drive_on_the_display(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);

        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives')->assertOk()->assertJsonPath('drives.0.id', 'sdb1');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/drives/mount', ['id' => 'sdb1'])->assertOk()->assertJsonPath('read_only', true);
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives/files?id=sdb1&path=')->assertOk()->assertJsonPath('entries.0.name', 'Photos');
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/drives/eject', ['id' => 'sdb1'])->assertOk()->assertJsonPath('ejected', true);

        // Every call names this display and the caller's level, and carries the box's token.
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::BOX.'/drives' && $r['action'] === 'mount' && $r['write'] === false
            && $r['display'] === $key && $r['caller']['level'] === 'manager' && $r->hasHeader('X-Device-Token', 'test-device-token'));
    }

    public function test_only_the_displays_own_session_reaches_the_box(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);

        // On her own phone or laptop: no kiosk session.
        $this->actingAs($ann)->withSession(['kiosk' => false])->getJson('/display/box/drives')->assertForbidden();
        // A kiosk session with no device key, and one whose key was revoked.
        $this->actingAs($ann)->withSession(['kiosk' => true, 'display' => []])->getJson('/display/box/drives')->assertForbidden();
        DB::table('api_keys')->where('id', $key)->update(['revoked_at' => now()]);
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives')->assertForbidden();
        // A stranger on someone else's display.
        $other = $this->person('cy@example.test');
        $live = $this->displayKey($ann);
        $this->onDisplay($other, $live, $h)->getJson('/display/box/drives')->assertForbidden();
        Http::assertNothingSent();
        // The page itself is readable by anyone signed in; it says why the controls are off.
        $this->actingAs($other)->withSession(['kiosk' => false])->get('/display/box')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/DisplayBox')->where('level', null)->where('display_key', null));
    }

    public function test_a_malformed_drive_id_or_device_address_never_reaches_the_box(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);
        foreach (['sdb1; reboot', '../sda', 'dm-0', ''] as $bad) {
            $this->onDisplay($ann, $key, $h)->postJson('/display/box/drives/mount', ['id' => $bad])->assertUnprocessable();
        }
        foreach (['AA:BB:CC:DD:EE', 'AA:BB:CC:DD:EE:0G', 'AA:BB:CC:DD:EE:01 x', 'aa-bb-cc-dd-ee-01'] as $bad) {
            $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/act', ['action' => 'pair', 'address' => $bad])->assertUnprocessable();
        }
        $this->onDisplay($ann, $key, $h)->postJson('/display/box/bluetooth/act', ['action' => 'reboot', 'address' => 'AA:BB:CC:DD:EE:01'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_a_guest_ejects_and_connects_but_pairs_only_when_the_household_allows_it(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);
        $guest = ['mode' => 'guest'];

        $this->onDisplay($ann, $key, $h, $guest)->getJson('/display/box/drives')->assertOk();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/drives/eject', ['id' => 'sdb1'])->assertOk();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/drives/mount', ['id' => 'sdb1'])->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->getJson('/display/box/drives/files?id=sdb1')->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/act', ['action' => 'connect', 'address' => 'AA:BB:CC:DD:EE:01'])->assertOk();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/scan')->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/act', ['action' => 'pair', 'address' => 'AA:BB:CC:DD:EE:02'])->assertForbidden();
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/act', ['action' => 'forget', 'address' => 'AA:BB:CC:DD:EE:01'])->assertForbidden();
        // A guest cannot change the household's choice either.
        $this->onDisplay($ann, $key, $h, $guest)->putJson('/display/box/guest-pairing', ['allowed' => true])->assertForbidden();
        Http::assertNotSent(fn (HttpRequest $r) => in_array($r['action'] ?? '', ['mount', 'files', 'scan', 'pair', 'forget'], true));
        Http::assertSent(fn (HttpRequest $r) => ($r['action'] ?? '') === 'connect' && $r['caller']['level'] === 'limited' && $r['caller']['guest_pair'] === false);

        // The owner allows guests to pair. A guest now pairs, and the box is told so.
        $this->onDisplay($ann, $key, $h)->putJson('/display/box/guest-pairing', ['allowed' => true])->assertOk()->assertJsonPath('guest_pair', true);
        $this->onDisplay($ann, $key, $h, $guest)->postJson('/display/box/bluetooth/act', ['action' => 'pair', 'address' => 'aa:bb:cc:dd:ee:02'])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => ($r['action'] ?? '') === 'pair' && $r['address'] === 'AA:BB:CC:DD:EE:02' && $r['caller']['guest_pair'] === true);
    }

    public function test_a_household_officer_manages_and_another_member_is_limited(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $this->join($h, $bo, 'head');
        $this->join($h, $cy, 'adult');
        $key = $this->displayKey($ann);

        $this->onDisplay($bo, $key, $h)->postJson('/display/box/drives/mount', ['id' => 'sdb1', 'write' => true])->assertOk()->assertJsonPath('read_only', false);
        $this->onDisplay($bo, $key, $h)->postJson('/display/box/bluetooth/scan')->assertOk();
        $this->onDisplay($cy, $key, $h)->postJson('/display/box/drives/mount', ['id' => 'sdb1'])->assertForbidden();
        $this->onDisplay($cy, $key, $h)->postJson('/display/box/drives/eject', ['id' => 'sdb1'])->assertOk();
        $this->onDisplay($cy, $key, $h)->getJson('/display/box')->assertOk();
        $this->onDisplay($bo, $key, $h)->get('/display/box')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/DisplayBox')->where('level', 'manager')->where('display_key', $key));
    }

    // ── Lane display (W-0741, W-0730): words, the assistant and the guide ─────────────────────────

    /** A request at the display, as a typed or spoken command has it. */
    private function at(User $u, string $key, string $household, array $more = []): BoxTools
    {
        $session = app('session')->driver();
        $session->flush();
        $session->put(['kiosk' => true, 'display' => ['device' => $key, 'household' => $household] + $more]);
        $request = \Illuminate\Http\Request::create('/assistant');
        $request->setLaravelSession($session);
        $this->actingAs($u);
        $this->app->instance('request', $request); // the request takes its person from the sign-in

        return app(BoxTools::class);
    }

    public function test_words_list_open_and_eject_a_drive(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $box = $this->at($ann, $this->displayKey($ann), $h);
        $this->assertSame('One USB drive is plugged in: STICK.', $box->handle($ann->id, 'what usb drives are plugged in'));
        $this->assertSame('I open the drive STICK on the screen. It is read only.', $box->handle($ann->id, 'open the usb drive'));
        $this->assertSame('nav', Cache::get('jarvis:act:'.$ann->id)['act']);
        $this->assertMatchesRegularExpression('#^/display/box\?open=sdb1&at=\d+$#', Cache::get('jarvis:act:'.$ann->id)['arg']);
        Http::assertNotSent(fn (HttpRequest $r) => in_array($r['action'] ?? '', ['mount', 'files'], true));
        $this->assertSame('No drive with the name photos is plugged in. I see: STICK.', $box->handle($ann->id, 'eject the usb drive called photos'));
        $this->assertSame('It is safe to pull out the drive STICK.', $box->handle($ann->id, 'eject the usb drive'));
        Http::assertSent(fn (HttpRequest $r) => ($r['action'] ?? '') === 'eject' && $r['id'] === 'sdb1');
        $this->assertNull($box->handle($ann->id, 'open the garage'));
    }

    public function test_words_do_not_say_that_a_drive_opens_when_it_does_not(): void
    {
        $locked = false;
        Http::fake(function () use (&$locked) {
            return Http::response(['drives' => [['id' => 'sdb1', 'disk' => 'sdb', 'label' => 'STICK', 'locked' => $locked]]]);
        });
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);
        $this->assertSame('Only the display\'s owner or a household officer opens a drive.', $this->at($ann, $key, $h, ['mode' => 'guest'])->handle($ann->id, 'open the usb drive'));
        $locked = true;
        $this->assertStringStartsWith('This drive is locked with a password.', (string) $this->at($ann, $key, $h)->handle($ann->id, 'open the usb drive'));
        $this->assertNull(Cache::get('jarvis:act:'.$ann->id), 'The screen stays where it is.');
    }

    /** A controller connects while it pairs, and a guest may not connect one by hand. The guide does not call that a failure. */
    public function test_the_guide_pairs_a_game_controller_for_a_guest_the_household_allowed(): void
    {
        $asked = [];
        Http::fake(function (HttpRequest $r) use (&$asked) {
            $asked[] = $r['action'];
            $d = ['address' => 'AA:BB:CC:DD:EE:02', 'name' => 'Pad', 'kind' => 'gamepad', 'paired' => in_array('pair', $asked, true), 'connected' => in_array('pair', $asked, true)];

            return $r['action'] === 'connect' ? Http::response(['error' => 'A guest can connect a paired speaker or headset only.'], 403)
                : Http::response($r['action'] === 'list' ? ['devices' => [$d]] : $d);
        });
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        app(\App\Services\Display\BoxAccess::class)->setGuestPair($h, true, $ann->id);
        $this->at($ann, $this->displayKey($ann), $h, ['mode' => 'guest']);
        $this->assertSame(['status' => 'accepted', 'words' => 'Pad is connected.'], app(BluetoothGuide::class)->run('bluetooth.pair', FlowHolder::person($ann), ['address' => 'AA:BB:CC:DD:EE:02']));
    }

    /** A connect waits for the sound output of the box, so the page gives it the long time, as the words do. */
    public function test_the_page_waits_long_enough_for_a_connect(): void
    {
        $waited = null;
        $this->mock(BoxHelper::class, function ($m) use (&$waited) {
            $m->shouldReceive('available')->andReturn(true);
            $m->shouldReceive('call')->andReturnUsing(function ($part, $body, $seconds) use (&$waited) {
                $waited = $seconds;

                return [200, ['connected' => true]];
            });
        });
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $this->onDisplay($ann, $this->displayKey($ann), $h)->postJson('/display/box/bluetooth/act', ['action' => 'connect', 'address' => 'AA:BB:CC:DD:EE:01'])->assertOk();
        $this->assertSame((int) config('display.box_long_seconds'), $waited);
    }

    public function test_words_connect_a_paired_speaker_and_a_new_device_is_paired_on_the_screen_only(): void
    {
        $this->fakeBox();
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);
        $box = $this->at($ann, $key, $h);
        $this->assertSame('Speaker is connected.', $box->handle($ann->id, 'connect the speaker'));
        $this->assertNull($box->handle($ann->id, 'connect my headset'), 'A device nobody paired goes on to the assistant.');
        $this->assertSame('No paired Bluetooth device has that name. Say: pair a Bluetooth speaker.', $box->handle($ann->id, 'connect my bluetooth headset'));
        $this->assertStringStartsWith('Put the device in pairing mode.', (string) $box->handle($ann->id, 'pair a bluetooth headset'));
        Http::assertNotSent(fn (HttpRequest $r) => in_array($r['action'] ?? '', ['pair', 'scan'], true));
        // The page of that display gets the wish once.
        $this->onDisplay($ann, $key, $h)->get('/display/box')->assertInertia(fn (Assert $p) => $p->where('look_for.kind', 'headset'));
        $this->onDisplay($ann, $key, $h)->get('/display/box')->assertInertia(fn (Assert $p) => $p->where('look_for', null));
        // A guest may not pair by words either.
        $guest = $this->at($ann, $key, $h, ['mode' => 'guest']);
        $this->assertSame('The household has not allowed guests to pair new devices.', $guest->handle($ann->id, 'pair a bluetooth headset'));
        $this->assertNull(Cache::get(BoxTools::wantKey($key)));
    }

    public function test_the_guide_pairs_trusts_and_connects_and_says_where_the_sound_plays(): void
    {
        $paired = false;
        Http::fake(function (HttpRequest $r) use (&$paired) {
            $d = ['address' => 'AA:BB:CC:DD:EE:02', 'name' => 'Kitchen', 'kind' => 'speaker', 'paired' => $paired, 'connected' => false];

            return match ($r['action'] ?? '') {
                'list', 'scan' => Http::response(['adapter' => ['present' => true, 'powered' => true], 'devices' => [$d]]),
                'connect' => Http::response(['sound' => true, 'connected' => true] + $d),
                default => Http::response($d),
            };
        });
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $this->at($ann, $this->displayKey($ann), $h);
        $guide = app(BluetoothGuide::class);
        $holder = FlowHolder::person($ann);
        $this->assertSame('AA:BB:CC:DD:EE:02', $guide->run('bluetooth.look', $holder, [])['items'][0]['id']);
        $this->assertSame(['status' => 'accepted', 'words' => 'Kitchen is connected. The sound plays on it.'], $guide->run('bluetooth.pair', $holder, ['address' => 'aa:bb:cc:dd:ee:02']));
        $done = Http::recorded()->map(fn ($p) => $p[0]['action'])->all();
        $this->assertSame(['scan', 'list', 'pair', 'trust', 'connect'], array_values($done));
        $this->assertSame('refused', $guide->run('bluetooth.pair', $holder, ['address' => '; reboot'])['status']);
    }

    /** The box writes English. Each sentence it can say stands in the list that carries the translation. */
    public function test_every_sentence_of_the_box_has_a_translation_key(): void
    {
        $known = BoxHelper::sentences();
        foreach (['removable.py', 'drive_files.py'] as $file) {
            preg_match_all('/(?:Refused\(\d+, |PathRefused\(\d+, |"error": | else )"([^"]+\.)"/', (string) file_get_contents(base_path("device-control/$file")), $m);
            $this->assertNotEmpty($m[1]);
            $this->assertSame([], array_values(array_diff($m[1], $known)), $file);
        }
    }

    public function test_a_box_with_no_device_service_says_so(): void
    {
        Http::fake();
        config(['services.device.url' => null]);
        $ann = $this->person('ann@example.test');
        $h = (string) app(Households::class)->home($ann->id)->id;
        $key = $this->displayKey($ann);
        $this->onDisplay($ann, $key, $h)->getJson('/display/box/drives')->assertStatus(503);
        Http::assertNothingSent();
    }
}
