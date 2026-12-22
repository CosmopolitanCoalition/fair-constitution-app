<?php

namespace Tests\Feature;

use App\Http\Controllers\Personal\DisplayController;
use App\Http\Controllers\Personal\SettingsController;
use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Services\Devices\Discovery\DeviceDiscovery;
use App\Services\Devices\Discovery\DeviceProbe;
use App\Services\Devices\Discovery\NetworkProbe;
use App\Services\Household\Households;
use App\Services\Household\SharedDisplay;
use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;
use App\Services\Setup\Connect\ConnectStepPage;
use App\Support\BoxChoices;
use App\Support\RegistrationGate;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** A probe that answers what the test sets. No test here looks at a real network. */
class FakeDeviceProbe implements DeviceProbe
{
    /** @var list<array<string, mixed>> */
    public static array $answers = [];

    public function look(float $seconds): array
    {
        return self::$answers;
    }
}

/**
 * Setup flow wave V2, lane connect (W-0781, W-0778, W-0770): the step handlers of stages 5 to 7,
 * the device look of S7.2, the defaults page and the box choices. Runs on the sqlite fixture
 * connection with the migrations the handlers read. No docker, no network.
 */
class SetupStages5to7Test extends TestCase
{
    /** step id => [component, part] */
    private const STEPS = [
        'S5.1' => ['Node/Reach', 'reach'],
        'S5.2' => [ConnectStepPage::SERVICES, 'no_account'],
        'S5.2a' => [ConnectStepPage::STEP_PAGE, 'screen'],
        'S5.3' => [ConnectStepPage::SERVICES, 'token'],
        'S5.4' => [ConnectStepPage::SERVICES, 'provider_app'],
        'S6.1' => [ConnectStepPage::STEP_PAGE, 'defaults'],
        'S6.2' => [ConnectStepPage::STEP_PAGE, 'box_defaults'],
        'S7.1' => ['Node/Bundles', 'features'],
        'S7.2' => [ConnectStepPage::SERVICES, 'devices'],
        'S7.3' => [ConnectStepPage::SERVICES, 'monitoring'],
        'S7.4' => ['Node/Bundles', 'server_tools'],
        'S7.5' => [ConnectStepPage::STEP_PAGE, 'routine'],
    ];

    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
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
            $t->string('locale')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_13_120000_create_households',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
            '2026_12_17_160000_create_node_measure_samples', '2026_12_25_110000_create_node_bundle_requests',
            '2027_01_09_130000_add_box_choices_to_instance_settings'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        if (! Route::has('setup.connect.discover')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/connect.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
        FakeDeviceProbe::$answers = [];
        $this->app->bind(DeviceProbe::class, FakeDeviceProbe::class);
    }

    protected function tearDown(): void
    {
        foreach (['node_bundle_requests', 'node_measure_samples'] as $table) {
            Schema::dropIfExists($table);
        }
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            foreach (glob($this->tmp.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmp);
        }
        parent::tearDown();
    }

    private function person(bool $operator, string $name = 'Sam Rivera'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => $id.'@example.org', 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A request of a signed-in person on their own session. */
    private function request(User $user, array $body = []): Request
    {
        $request = Request::create('/api/setup/step/x', 'POST', $body);
        $session = app('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function ctx(string $role): array
    {
        return ['role' => $role, 'operator' => $role === 'owner', 'secure' => false, 'light' => false];
    }

    public function test_every_step_has_its_handler_component_and_part(): void
    {
        foreach (self::STEPS as $id => [$component, $part]) {
            $handler = SetupSteps::handler($id);
            $this->assertNotNull($handler, "$id has no handler.");
            $this->assertSame($id, $handler->id());
            $this->assertSame($component, $handler->component(), "$id renders the wrong page.");
            $this->assertSame($part, $handler->part(), "$id has the wrong part.");
        }
    }

    public function test_every_sample_has_the_part_and_reads_no_database(): void
    {
        // The rehearsal reads sample props: they need no table at all.
        foreach (['users', 'instance_settings', 'user_integrations', 'node_bundles', 'node_bundle_requests', 'household_members'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (self::STEPS as $id => [, $part]) {
            foreach (['owner', 'later'] as $role) {
                $sample = SetupSteps::handler($id)->sample($this->ctx($role));
                $this->assertSame($part, $sample['part'] ?? null, "$id sample for $role has no part.");
            }
        }
        // A later person sees no operator-only card in the rehearsal either.
        $later = SetupSteps::handler('S7.3')->sample($this->ctx('later'));
        $this->assertSame([], array_merge($later['arranged']['shown'], $later['arranged']['more']));
        // The sample person chose other tiles, so the monitoring cards fold under More.
        $owner = SetupSteps::handler('S7.3')->sample($this->ctx('owner'));
        $this->assertSame(['zabbix', 'unifi', 'snmp'], array_merge($owner['arranged']['shown'], $owner['arranged']['more']));
    }

    public function test_the_card_parts_hide_operator_only_cards_from_a_later_person(): void
    {
        $owner = $this->person(true);
        $later = $this->person(false, 'Kim Lee');
        $ownerProps = SetupSteps::handler('S5.2')->props($this->request($owner), $this->ctx('owner'));
        $laterProps = SetupSteps::handler('S5.2')->props($this->request($later), $this->ctx('later'));
        $this->assertTrue($ownerProps['is_owner']);
        $this->assertFalse($laterProps['is_owner']);
        $this->assertContains('geocoder', array_merge($ownerProps['arranged']['shown'], $ownerProps['arranged']['more']));
        $this->assertNotContains('geocoder', array_merge($laterProps['arranged']['shown'], $laterProps['arranged']['more']));
        $this->assertNotContains('geocoder', array_column($laterProps['providers'], 'id'));
        $this->assertSame(['id' => (string) $later->id, 'name' => 'Kim Lee'], $laterProps['me']);

        // The tiles of S1.5 order the cards when the person chose some. They are the S1.5 step
        // state that GetToKnow owns (assistant_first_steps.help_tiles), not a summary line.
        foreach (['2026_12_16_140000_create_node_assistant_tables', '2027_01_09_140000_assistant_first_steps_help_tiles'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('assistant_first_steps')->insert(['user_id' => (string) $later->id, 'finished_at' => now(), 'help_tiles' => json_encode(['films_music']),
            'created_at' => now(), 'updated_at' => now()]);
        $token = SetupSteps::handler('S5.3')->props($this->request($later), $this->ctx('later'));
        $this->assertSame(['films_music'], $token['tiles']);
        $this->assertSame('tmdb', $token['arranged']['shown'][0]);
        $this->assertContains('cloudflare', $token['arranged']['more']);
        foreach (['assistant_first_steps', 'node_assistant_usage', 'node_assistant_settings'] as $table) {
            Schema::dropIfExists($table);
        }

        // The monitoring part is the owner's.
        $this->assertFalse(SetupSteps::handler('S7.3')->authorize($this->request($later), $this->ctx('later')));
        $this->assertTrue(SetupSteps::handler('S7.3')->authorize($this->request($owner), $this->ctx('owner')));
    }

    public function test_the_device_look_classifies_answers_and_puts_home_assistant_first(): void
    {
        FakeDeviceProbe::$answers = [
            ['source' => 'ssdp', 'address' => '192.168.1.40', 'port' => 8060, 'server' => 'Roku/9.10 UPnP/1.0 MiniUPnPd/1.4'],
            ['source' => 'mdns', 'address' => '192.168.1.10', 'port' => 8123, 'name' => 'Home', 'service' => '_home-assistant._tcp'],
            ['source' => 'port', 'address' => '192.168.1.10', 'port' => 8123],
            ['source' => 'ssdp', 'address' => '192.168.1.55', 'server' => 'Linux UPnP/1.0 unknown thing'],
            ['source' => 'mdns', 'address' => 'not an address!', 'service' => '_hue._tcp'],
        ];
        $owner = $this->person(true);
        $json = $this->actingAs($owner)->postJson('/api/setup/connect/discover')->assertOk()->json();
        $this->assertTrue($json['looked']);
        $this->assertSame(['home_assistant', 'roku'], array_column($json['found'], 'kind'));
        $ha = $json['found'][0];
        $this->assertSame('192.168.1.10', $ha['address']);
        $this->assertSame('http://192.168.1.10:8123', $ha['fields']['base_url']);
        $this->assertSame('/connections/services/home_assistant/setup', $ha['setup_href']);
        $this->assertSame('Home', $ha['name']);

        // Only the owner looks at the home network. A later person (and so a house guest) adds
        // devices by address: the route refuses, and the page offers no look.
        $later = $this->person(false);
        $this->actingAs($later)->postJson('/api/setup/connect/discover')->assertForbidden();
        $this->assertNull(SetupSteps::handler('S7.2')->props($this->request($later), $this->ctx('later'))['extra']['discovery']['scan_url']);
        $this->assertSame('/api/setup/connect/discover', SetupSteps::handler('S7.2')->props($this->request($owner), $this->ctx('owner'))['extra']['discovery']['scan_url']);
        $this->assertSame('/api/setup/connect/device', SetupSteps::handler('S7.2')->props($this->request($later), $this->ctx('later'))['extra']['discovery']['manual_url']);
    }

    public function test_a_device_added_by_address_always_works_without_a_look(): void
    {
        FakeDeviceProbe::$answers = [];
        $later = $this->person(false);
        $card = $this->actingAs($later)->postJson('/api/setup/connect/device', ['address' => '192.168.1.50', 'kind' => 'home_assistant'])->assertOk()->json('card');
        $this->assertSame(['home_assistant', '192.168.1.50', 'typed'], [$card['kind'], $card['address'], $card['source']]);
        $this->assertSame('http://192.168.1.50:8123', $card['fields']['base_url']);

        $card = $this->actingAs($later)->postJson('/api/setup/connect/device', ['address' => 'http://ha.home.lan:8124/', 'kind' => 'home_assistant'])->assertOk()->json('card');
        $this->assertSame('http://ha.home.lan:8124', $card['fields']['base_url']);

        $this->actingAs($later)->postJson('/api/setup/connect/device', ['address' => 'bad address/x', 'kind' => 'home_assistant'])->assertStatus(422)->assertJsonPath('errors.address.0', fn ($v) => is_string($v));
        $this->actingAs($later)->postJson('/api/setup/connect/device', ['address' => '192.168.1.50', 'kind' => 'toaster'])->assertStatus(422);
        $this->assertTrue(DeviceDiscovery::addressShape('kitchen-speaker.local'));
        $this->assertFalse(DeviceDiscovery::addressShape('a b'));
    }

    public function test_the_network_packets_are_read(): void
    {
        // An SSDP answer.
        $row = NetworkProbe::parseSsdp("HTTP/1.1 200 OK\r\nLOCATION: http://192.168.1.40:8060/\r\nSERVER: Roku/9.10 UPnP/1.0\r\nST: roku:ecp\r\n\r\n", '192.168.1.99');
        $this->assertSame(['ssdp', '192.168.1.40', 8060], [$row['source'], $row['address'], $row['port']]);
        $this->assertStringContainsString('Roku', $row['server']);
        $this->assertNull(NetworkProbe::parseSsdp('M-SEARCH * HTTP/1.1', '192.168.1.99'));
        // The port probe connects only to the senders of answers, never to an address an answer
        // names (a LOCATION that points at another host).
        $this->assertSame(['192.168.1.99', '192.168.1.40'], NetworkProbe::probeTargets(['192.168.1.99', null, '192.168.1.99', 'example.com', '192.168.1.40']));
        $this->assertStringContainsString('ssdp:discover', NetworkProbe::ssdpQuery());

        // An mDNS answer: PTR to the instance, SRV with the port and target, A with the address.
        $name = fn (string $n) => implode('', array_map(fn ($l) => chr(strlen($l)).$l, explode('.', $n)))."\0";
        $rr = fn (string $owner, int $type, string $data) => $name($owner).pack('nnNn', $type, 1, 120, strlen($data)).$data;
        $packet = pack('nnnnnn', 0, 0x8400, 0, 3, 0, 0)
            .$rr('_home-assistant._tcp.local', 12, $name('Home._home-assistant._tcp.local'))
            .$rr('Home._home-assistant._tcp.local', 33, pack('nnn', 0, 0, 8123).$name('ha.local'))
            .$rr('ha.local', 1, chr(192).chr(168).chr(1).chr(10));
        $answers = NetworkProbe::parseMdns($packet, '192.168.1.99');
        $this->assertCount(1, $answers);
        $this->assertSame(['mdns', '192.168.1.10', 8123, 'Home', '_home-assistant._tcp'],
            [$answers[0]['source'], $answers[0]['address'], $answers[0]['port'], $answers[0]['name'], $answers[0]['service']]);
        $this->assertSame([], NetworkProbe::parseMdns('short', '192.168.1.99'));
        $this->assertSame([], NetworkProbe::parseMdns(NetworkProbe::mdnsQuery(['_hue._tcp.local']), '192.168.1.99'), 'A query is not an answer.');
    }

    public function test_the_owner_sets_the_registration_mode_and_a_later_person_cannot(): void
    {
        config(['cga.registration' => 'open']);
        $owner = $this->person(true);
        $later = $this->person(false);
        $this->actingAs($later)->postJson('/api/setup/connect/registration', ['mode' => 'closed'])->assertForbidden();
        $this->assertSame('open', RegistrationGate::mode());
        $this->actingAs($owner)->postJson('/api/setup/connect/registration', ['mode' => 'nobody'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/connect/registration', ['mode' => 'invite'])->assertOk()->assertJson(['mode' => 'invite', 'source' => 'stored']);
        $this->actingAs($owner)->postJson('/api/setup/connect/registration', ['mode' => 'file'])->assertOk()->assertJson(['mode' => 'open', 'source' => 'file']);

        // The defaults page (S6.1) shows the same control and has no save path of its own (one control, one save path).
        $s61 = SetupSteps::handler('S6.1');
        $this->assertArrayNotHasKey('registration_mode', $s61->rules($this->request($owner), $this->ctx('owner')));
        $this->assertSame(['mode' => 'open', 'source' => 'file', 'modes' => RegistrationGate::MODES], $s61->props($this->request($owner), $this->ctx('owner'))['registration']);
        $s61->save($this->request($owner), ['registration_mode' => 'closed'], $this->ctx('owner'));
        $this->assertSame('file', RegistrationGate::source());
    }

    public function test_the_defaults_read_live_values(): void
    {
        config(['cga.registration' => 'invite']);
        $owner = $this->person(true);
        $later = $this->person(false);
        $rows = collect(SettingsController::defaults($owner, true))->keyBy('id');
        foreach (['private', 'sharing', 'profile_findable', 'memory', 'quiet_hours', 'previews', 'digests', 'theme', 'language',
            'join_requests', 'second_factor', 'backups', 'text_size', 'guest_link', 'money', 'registration'] as $id) {
            $this->assertTrue($rows->has($id), "The defaults have no line $id.");
            $this->assertContains($rows[$id]['kind'], ['live', 'rule', 'not_built']);
        }
        $this->assertSame('invite', $rows['registration']['value']);
        $this->assertSame('not_built', $rows['text_size']['kind']);
        $backups = $rows['backups']['value'];
        $this->assertIsArray($backups);
        $this->assertNotEmpty($backups['people']);
        $this->assertFalse(collect(SettingsController::defaults($later, false))->contains('id', 'registration'));

        $props = SetupSteps::handler('S6.1')->props($this->request($later), $this->ctx('later'));
        $this->assertNull($props['registration']);
        $this->assertFalse($props['is_owner']);
        // The theme has one page (W-0781 merged pages): S6.1 links to it and sets no theme itself.
        $this->assertArrayNotHasKey('themes', $props);
        $this->assertArrayNotHasKey('theme', SetupSteps::handler('S6.1')->rules($this->request($later), $this->ctx('later')));
        $this->assertSame(\App\Support\ThemeChoice::PAGE, $rows['theme']['href']);
    }

    public function test_the_household_head_answers_screen_guests_and_the_guest_door_follows(): void
    {
        $head = $this->person(true);
        $adult = $this->person(false);
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => (string) $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$adult, 'adult']] as [$u, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => (string) $u->id,
                'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $s52a = SetupSteps::handler('S5.2a');
        $props = $s52a->props($this->request($head), $this->ctx('owner'));
        $this->assertTrue($props['ask_guests']);
        $this->assertTrue($props['screen_guests']);
        $this->assertFalse($s52a->props($this->request($adult), $this->ctx('later'))['ask_guests']);

        $s52a->save($this->request($head), ['screen_guests' => false], $this->ctx('owner'));
        $this->assertFalse(BoxChoices::screenGuests($home));
        try {
            $s52a->save($this->request($adult), ['screen_guests' => true], $this->ctx('later'));
            $this->fail('A person who is not the head answered for the household.');
        } catch (HttpResponseException $e) {
            $this->assertSame(403, $e->getResponse()->getStatusCode());
        }
        $this->assertFalse(BoxChoices::screenGuests($home));
    }

    public function test_the_features_panel_marks_each_tile_and_saves_the_choice(): void
    {
        $owner = $this->person(true);
        $features = app(Bundles::class)->features(['memory_mb' => 4096, 'memory_free_mb' => 1, 'disk_free_gb' => 20]);
        $this->assertSame(array_keys(Bundles::CATALOG), array_column($features['tiles'], 'id'));
        foreach ($features['tiles'] as $tile) {
            $this->assertContains($tile['memory_kind'], ['none', 'measured', 'estimate']);
            if ($tile['memory_kind'] === 'none') {
                $this->assertNull($tile['memory_bytes']);
                $this->assertFalse($tile['short']);
            } else {
                // One megabyte free: every tile that runs a program is short.
                $this->assertTrue($tile['short']);
            }
        }

        $first = array_key_first(Bundles::CATALOG);
        $s71 = SetupSteps::handler('S7.1');
        $this->assertNull($s71->probe($owner));
        $s71->save($this->request($owner), ['tiles' => [$first]], $this->ctx('owner'));
        $this->assertSame('done', $s71->probe($owner));
        $tiles = collect(app(Bundles::class)->features(['memory_mb' => null, 'memory_free_mb' => null, 'disk_free_gb' => null])['tiles'])->keyBy('id');
        $this->assertTrue($tiles[$first]['on']);
        $s71->save($this->request($owner), ['tiles' => []], $this->ctx('owner'));
        $tiles = collect(app(Bundles::class)->features(['memory_mb' => null, 'memory_free_mb' => null, 'disk_free_gb' => null])['tiles'])->keyBy('id');
        $this->assertFalse($tiles[$first]['on']);
    }

    public function test_the_server_tools_save_the_home_network_and_ask_the_host(): void
    {
        $this->tmp = sys_get_temp_dir().'/cga-s74-'.bin2hex(random_bytes(6));
        mkdir($this->tmp);
        config(['folders.network_file' => $this->tmp.'/folders-network.json']);
        $owner = $this->person(true);
        $s74 = SetupSteps::handler('S7.4');
        $this->assertNull($s74->probe($owner));
        $props = $s74->props($this->request($owner), $this->ctx('owner'));
        $this->assertSame(BundlePrograms::SERVER_TOOLS, array_column($props['tools'], 'id'));
        $this->assertFalse($props['calls_ready']);

        $s74->save($this->request($owner), ['start' => ['chat_calls'], 'folders_bind_address' => '192.168.1.20', 'folders_home_network' => '192.168.1.0/24'], $this->ctx('owner'));
        $this->assertSame(['bind_address' => '192.168.1.20', 'home_network' => '192.168.1.0/24'], BoxChoices::get('folders'));
        $this->assertSame(['bind_address' => '192.168.1.20', 'home_network' => '192.168.1.0/24'], json_decode((string) file_get_contents($this->tmp.'/folders-network.json'), true));
        $this->assertSame('192.168.1.20', config('folders.bind_address'));
        // A cached config still holds the old value: the page reads the saved choice, not the stale config.
        config(['folders.bind_address' => '127.0.0.1', 'folders.home_network' => '']);
        $this->assertSame(['bind_address' => '192.168.1.20', 'home_network' => '192.168.1.0/24'], $s74->props($this->request($owner), $this->ctx('owner'))['folders']);
        // A start of chat and calls asks for the call server too. Both are made through the setup flow.
        $this->assertSame(['call_server', 'chat_calls'], DB::table('node_bundle_requests')->where('status', 'pending')->orderBy('program')->pluck('program')->all());
        $this->assertSame(['setup'], DB::table('node_bundle_requests')->distinct()->pluck('via')->all());

        // A later person cannot open the part.
        $this->assertFalse($s74->authorize($this->request($this->person(false)), $this->ctx('later')));
    }

    /** Setup flow wave V7 (W-0781): a start that needs a program the same save stops is refused, and nothing is written. */
    public function test_the_server_tools_refuse_a_start_that_needs_a_program_the_save_stops(): void
    {
        $this->tmp = sys_get_temp_dir().'/cga-s74-'.bin2hex(random_bytes(6));
        mkdir($this->tmp);
        config(['folders.network_file' => $this->tmp.'/folders-network.json']);
        $owner = $this->person(true);
        $s74 = SetupSteps::handler('S7.4');
        // The owner asked earlier for a stop of the call server. It still waits.
        app(BundlePrograms::class)->request('call_server', 'stop', (string) $owner->id, 'setup');
        foreach ([['start' => ['chat_calls'], 'stop' => ['call_server']], ['start' => ['file_share'], 'stop' => ['file_share']]] as $body) {
            try {
                $s74->save($this->request($owner), $body + ['folders_bind_address' => '192.168.1.20'], $this->ctx('owner'));
                $this->fail('The save started a program that the same save stops.');
            } catch (HttpResponseException $e) {
                $this->assertSame(422, $e->getResponse()->getStatusCode());
                $this->assertNotSame('', (string) ($e->getResponse()->getData(true)['error'] ?? ''));
            }
        }
        // The waiting stop is kept, no start was recorded, and the home address was not written.
        $this->assertSame([['call_server', 'stop']], DB::table('node_bundle_requests')->where('status', 'pending')->get(['program', 'action'])
            ->map(fn ($r) => [$r->program, $r->action])->all());
        $this->assertFileDoesNotExist($this->tmp.'/folders-network.json');
        $this->assertNull(BoxChoices::get('folders'));
        $this->assertArrayHasKey(':program needs :needed. Do not stop :needed when you start :program.', (array) json_decode((string) file_get_contents(lang_path('en.json')), true));
    }

    /** Setup flow wave V7 (W-0781): the home network is four numbers from 0 to 255 and a size from 0 to 32. */
    public function test_the_server_tools_check_the_home_network(): void
    {
        $owner = $this->person(true);
        $rules = SetupSteps::handler('S7.4')->rules($this->request($owner), $this->ctx('owner'));
        $ok = fn (string $v) => \Illuminate\Support\Facades\Validator::make(['folders_home_network' => $v], ['folders_home_network' => $rules['folders_home_network']])->passes();
        foreach (['192.168.1.0/24', '10.0.0.0/8', '0.0.0.0/0', '172.16.5.0/32'] as $good) {
            $this->assertTrue($ok($good), $good);
        }
        foreach (['999.1.1.1/24', '192.168.1.256/24', '192.168.1.0/33', '192.168.1.0', '192.168.1/24', '192.168.1.0/024', '192.168.1.0/05', '192.168.1.0/00', 'a.b.c.d/8', '192.168.1.0/24 '] as $bad) {
            $this->assertFalse($ok($bad), $bad);
        }
    }

    /** Setup flow wave V7 (W-0781): a new home address while the file share runs asks the host for a start, so the port follows. */
    public function test_a_new_home_address_starts_a_running_file_share_again(): void
    {
        $this->tmp = sys_get_temp_dir().'/cga-s74-'.bin2hex(random_bytes(6));
        mkdir($this->tmp);
        config(['folders.network_file' => $this->tmp.'/folders-network.json', 'folders.bind_address_env' => null, 'folders.bind_address' => '127.0.0.1']);
        $owner = $this->person(true);
        $s74 = SetupSteps::handler('S7.4');
        $at = now()->subMinute();
        DB::table('node_bundle_requests')->insert(['id' => (string) Str::uuid(), 'program' => 'file_share', 'action' => 'start', 'status' => 'done', 'via' => 'host',
            'state' => json_encode(['services' => ['folders' => ['running' => true, 'health' => 'none']]]), 'requested_at' => $at, 'finished_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $pending = fn () => DB::table('node_bundle_requests')->where('status', 'pending')->pluck('action', 'program')->all();

        $s74->save($this->request($owner), ['folders_bind_address' => '192.168.1.20'], $this->ctx('owner'));
        $this->assertSame(['file_share' => 'start'], $pending());
        DB::table('node_bundle_requests')->where('status', 'pending')->delete();
        // The same address again changes nothing on the host.
        $s74->save($this->request($owner), ['folders_bind_address' => '192.168.1.20', 'folders_home_network' => '192.168.1.0/24'], $this->ctx('owner'));
        $this->assertSame([], $pending());
        // A stop of the file share in the same save is kept as asked.
        $s74->save($this->request($owner), ['folders_bind_address' => '192.168.1.21', 'stop' => ['file_share']], $this->ctx('owner'));
        $this->assertSame(['file_share' => 'stop'], $pending());
        // A later new address does not replace that waiting stop. The host report still says running.
        $s74->save($this->request($owner), ['folders_bind_address' => '192.168.1.22'], $this->ctx('owner'));
        $this->assertSame(['file_share' => 'stop'], $pending());
    }

    public function test_the_shared_screen_guest_door_closes_when_the_household_says_no(): void
    {
        $head = $this->person(true);
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => (string) $head->id, 'created_at' => now(), 'updated_at' => now()]);
        // A display of that household that one member can unlock. Nothing else of the display is under test.
        $display = new class(app(Households::class)) extends SharedDisplay
        {
            public function canUnlock(string $householdId): bool
            {
                return true;
            }

            public function people(string $householdId): array
            {
                return [];
            }
        };
        $controller = new DisplayController($display);
        $kiosk = function () use ($head, $home): Request {
            $request = $this->request($head);
            // The array session driver is shared between these requests: each one starts unlocked.
            $request->session()->forget('display.mode');
            $request->session()->put(['kiosk' => true, 'display.household' => $home]);

            return $request;
        };

        // No answer yet: guests may use the screen.
        $this->assertTrue($controller->people($kiosk())['guests_allowed']);
        $this->assertSame('/display/guest', $controller->guest($kiosk())->getData(true)['redirect']);

        // The household said no: the guest button is hidden and the guest door answers 403.
        BoxChoices::setScreenGuests($home, false);
        $this->assertFalse($controller->people($kiosk())['guests_allowed']);
        $request = $kiosk();
        try {
            $controller->guest($request);
            $this->fail('A guest started on a screen of a household that said no.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertNotSame('guest', $request->session()->get('display.mode'));

        // A person on their own device is not a shared screen: no guest button rule applies there.
        $own = $this->request($head);
        $own->session()->forget(['kiosk', 'display.mode']);
        $own->session()->put('display.household', $home);
        $this->assertTrue($controller->people($own)['guests_allowed']);
    }
}
