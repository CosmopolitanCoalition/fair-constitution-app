<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use App\Services\Integrations\Integrations;
use App\Services\Monitoring\UniFiAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0724, W-0738, W-0739: the node reads a UniFi controller whose answers follow the official document.
 *
 * The files in tests/fixtures/monitoring/unifi_10_1 are the answers of the stand-in controller
 * scripts/ops/standins/unifi_controller.py. Its answers were checked field by field against the official
 * document of the UniFi Network API 10.1.68 on 2026-12-23. In that document the device list holds no
 * uplink, a client holds no network name, and the detail of a device holds the uplink. They are not
 * answers of a real controller. Runs on the sqlite fixture connection.
 */
class UniFiDocumentedAnswersTest extends TestCase
{
    /** @var array<string, string> the state of a device by its name, in place of ONLINE */
    private array $states = [];

    /** When false, the controller refuses the key for the older site calls. */
    private bool $olderCalls = true;

    /** When true, the controller gives no answer for the detail of a device. */
    private bool $detailSilent = false;

    /** @var list<string> the paths the controller was asked for */
    private array $paths = [];

    /** @var list<string> names of devices the owner took out of the controller */
    private array $removed = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_16_140000_create_node_assistant_tables', '2026_12_18_100000_create_item_audiences',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables', '2027_01_02_160000_create_monitoring_tables',
            '2027_01_02_170000_monitor_problems_acknowledged',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        $this->forget();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->fakeController();
    }

    protected function tearDown(): void
    {
        $this->forget();
        parent::tearDown();
    }

    private function forget(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
    }

    private static function answer(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/fixtures/monitoring/unifi_10_1/$name.json")), true, 64, JSON_THROW_ON_ERROR);
    }

    private function fakeController(): void
    {
        Http::fake(function (OutRequest $request) {
            $path = (string) preg_replace('#^/proxy/network#', '', (string) parse_url($request->url(), PHP_URL_PATH));
            $this->paths[] = $path;
            $state = function (array $d) {
                $d['state'] = $this->states[$d['name']] ?? $d['state'];
                if ($d['state'] === 'OFFLINE') {
                    unset($d['uplink']);
                }

                return $d;
            };
            if (str_starts_with($path, '/api/s/') && ! $this->olderCalls) {
                return Http::response(['meta' => ['rc' => 'error'], 'data' => []], 401);
            }
            if (preg_match('#/devices/([0-9a-f-]{36})$#', $path, $m)) {
                if ($this->detailSilent) {
                    throw new \Illuminate\Http\Client\ConnectionException('No answer.');
                }

                return Http::response($state(self::answer('device_details')[$m[1]]));
            }
            if (str_ends_with($path, '/devices')) {
                $a = self::answer('devices');
                $a['data'] = array_values(array_filter(array_map($state, $a['data']), fn ($d) => ! in_array($d['name'], $this->removed, true)));
                $a['totalCount'] = $a['count'] = count($a['data']);

                return Http::response($a);
            }

            return match (true) {
                str_ends_with($path, '/clients') => Http::response(self::answer('clients')),
                $path === '/integration/v1/sites' => Http::response(self::answer('sites')),
                $path === '/api/s/default/stat/health' => Http::response(self::answer('health')),
                $path === '/api/s/default/stat/sta' => Http::response(self::answer('sta')),
                default => Http::response('<!doctype html>', 200, ['Content-Type' => 'text/html']),
            };
        });
    }

    /** @return array{0: User, 1: string} the owner and the source */
    private function connected(): array
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::query()->findOrFail($id);
        $this->actingAs($owner)->putJson('/connections/services/unifi', ['config' => ['base_url' => 'https://unifi.example.test'], 'secret_value' => 'k-'.Str::random(20)])->assertNoContent();
        $row = DB::table('user_integrations')->where('user_id', $id)->where('provider', 'unifi')->first();

        return [$owner, (string) app(MonitorSources::class)->ensure($row)->id];
    }

    private function poll(string $source): ?string
    {
        return app(MonitorPoller::class)->poll(DB::table('monitor_sources')->where('id', $source)->first());
    }

    private function hears(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    /** @return list<string> */
    private static function signals(): array
    {
        return DB::table('notifier_signals')->where('source', 'monitoring')->orderBy('created_at')->pluck('title')->all();
    }

    public function test_the_tree_is_drawn_from_the_detail_of_each_device_and_a_device_that_is_down_keeps_its_place(): void
    {
        foreach (self::answer('devices')['data'] as $d) {
            $this->assertArrayNotHasKey('uplink', $d, 'The document holds no uplink in the device list.');
        }
        [$owner, $source] = $this->connected();
        $this->assertNull($this->poll($source));

        $tree = fn () => $this->actingAs($owner)->getJson('/machines/'.$source)->assertOk()->json('tree');
        $names = fn (array $nodes) => array_column($nodes, 'name');
        $this->assertSame(['Gateway'], $names($tree()));
        $this->assertSame(['Main switch'], $names($tree()[0]['children']));
        $points = ['Garden access point', 'Hall access point', 'Kitchen access point'];
        $this->assertSame($points, $names($tree()[0]['children'][0]['children']));
        $this->assertSame(['access_point'], array_values(array_unique(array_column($tree()[0]['children'][0]['children'], 'kind'))));

        $this->states['Garden access point'] = 'OFFLINE';
        $this->assertNull($this->poll($source));
        $now = $tree()[0]['children'][0]['children'];
        $this->assertSame($points, $names($now), 'The access point that is down stays under its switch.');
        $this->assertSame('offline', $now[0]['state']);
        $this->assertSame(['The access point Garden access point is offline'], self::signals());

        $this->states = [];
        $this->assertNull($this->poll($source));
        $this->assertSame(['The access point Garden access point is offline', 'The access point Garden access point is back online'], self::signals());
    }

    public function test_a_controller_that_stops_answering_is_asked_once_and_the_tree_is_kept(): void
    {
        [, $source] = $this->connected();
        $this->assertNull($this->poll($source));
        $before = DB::table('monitor_devices')->where('source_id', $source)->orderBy('name')->pluck('uplink_id', 'name')->all();
        $this->assertCount(4, array_filter($before));

        $this->detailSilent = true;
        $this->paths = [];
        $this->states['Garden access point'] = 'OFFLINE';
        $this->assertNull($this->poll($source));
        $this->assertCount(1, preg_grep('#/devices/[0-9a-f-]{36}$#', $this->paths), 'One silent answer ends the detail reads of this pass.');
        $this->assertSame($before, DB::table('monitor_devices')->where('source_id', $source)->orderBy('name')->pluck('uplink_id', 'name')->all());
        $this->assertSame(['The access point Garden access point is offline'], self::signals());
    }

    public function test_the_scheduler_reads_a_controller_each_minute_so_an_access_point_down_for_one_minute_is_seen(): void
    {
        [, $source] = $this->connected();
        $this->assertSame(1, app(MonitorPoller::class)->pass());
        $this->travel(60)->seconds();
        $this->states['Garden access point'] = 'OFFLINE';
        $this->assertSame(1, app(MonitorPoller::class)->pass());
        $this->travel(60)->seconds();
        $this->states = [];
        $this->assertSame(1, app(MonitorPoller::class)->pass());
        $this->assertCount(2, self::signals());
        // A Zabbix connection keeps its own, longer time.
        DB::table('monitor_sources')->where('id', $source)->update(['kind' => 'zabbix']);
        $this->travel(60)->seconds();
        $this->assertSame(0, app(MonitorPoller::class)->pass());
    }

    public function test_an_update_of_a_device_raises_nothing_and_a_removed_device_leaves_the_page(): void
    {
        [, $source] = $this->connected();
        $this->poll($source);
        $this->states['Hall access point'] = 'UPDATING';
        $this->assertNull($this->poll($source));
        $this->assertSame('online', DB::table('monitor_devices')->where('name', 'Hall access point')->value('state'));
        $this->assertSame([], self::signals());

        $this->removed = ['Hall access point'];
        $this->assertNull($this->poll($source));
        $this->assertSame(4, DB::table('monitor_devices')->where('source_id', $source)->count());
        $this->assertSame([], self::signals());
    }

    public function test_which_ap_is_the_phone_on_is_answered_with_the_signal_and_without_it_when_the_older_call_is_refused(): void
    {
        [$owner, $source] = $this->connected();
        $this->poll($source);
        $this->assertSame('Phone is on the access point Hall access point. The signal is -58 dBm, which is good.', $this->hears($owner, 'Which AP is the phone on?'));
        $this->assertSame('Phone is on the access point Hall access point. The signal is -58 dBm, which is good.', $this->hears($owner, 'Which A.P. is the phone on?'));

        // Only the official client list answers: it names the access point and no signal.
        $this->olderCalls = false;
        $this->paths = [];
        $this->assertSame('Phone is on the access point Hall access point.', $this->hears($owner, 'Which AP is the phone on?'));
        $this->assertContains('/integration/v1/sites/'.self::answer('sites')['data'][0]['id'].'/clients', $this->paths);
        $this->assertSame('Printer is wired. It is not on an access point.', $this->hears($owner, 'Which AP is the printer on?'));
    }

    public function test_an_unknown_client_on_a_protected_network_is_found_by_the_wifi_name_and_a_controller_that_does_not_say_is_told(): void
    {
        [$owner, $source] = $this->connected();
        $this->actingAs($owner)->putJson('/machines/'.$source.'/networks', ['networks' => ['Things']])->assertOk();
        $this->assertNull($this->poll($source));
        $this->assertSame(['Garden camera'], DB::table('monitor_clients')->where('source_id', $source)->pluck('name')->all());
        $this->assertSame(['An unknown device joined Things'], self::signals());

        $this->olderCalls = false;
        $this->assertStringContainsString('does not say which network a client is on', (string) $this->poll($source));
        $this->assertSame(5, DB::table('monitor_devices')->where('source_id', $source)->where('state', 'online')->count());
    }

    public function test_the_spoken_words_show_the_network_map_and_say_which_devices_are_offline(): void
    {
        [$owner, $source] = $this->connected();
        $this->poll($source);
        $this->assertSame('All 5 watched devices are online.', $this->hears($owner, 'Which network devices are offline'));
        $this->states['Garden access point'] = 'OFFLINE';
        $this->poll($source);
        $this->assertSame('The device Garden access point is offline.', $this->hears($owner, 'Which network devices are offline'));

        $this->assertSame('', $this->hears($owner, 'Show me the network map'));
        $this->assertSame('/machines', Cache::get('jarvis:act:'.$owner->id)['arg']);
    }

    // ── An account in place of a key ─────────────────────────────────────────────────────────
    // A UniFi Network program that a person hosts makes no API key (read in version 10.4.57, W-0739).

    private string $session = 's1';

    private int $logins = 0;

    private string $password = '';

    private string $prefix = '';

    private string $wan = 'ok';

    /** @var array<string, int> */
    private array $numbers = ['Hall access point' => 1, 'Garden access point' => 1, 'Main switch' => 1, 'Gateway' => 1];

    /** A controller that knows no key: it signs an account in and answers the older calls to its session only. */
    private function accountController(): void
    {
        $this->password = 'p-'.Str::random(20);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (OutRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($path === ($this->prefix === '' ? '/api/login' : '/api/auth/login')) {
                $this->logins++;
                if ($r['username'] !== 'viewer' || $r['password'] !== $this->password) {
                    return Http::response(['meta' => ['rc' => 'error', 'msg' => 'api.err.Invalid'], 'data' => []], 400);
                }

                return Http::response(['meta' => ['rc' => 'ok'], 'data' => []], 200, ['Set-Cookie' => ['unifises='.$this->session.'; Path=/; Secure; HttpOnly', 'csrf_token=c1; Path=/; Secure']]);
            }
            if (! str_starts_with($path, $this->prefix.'/api/s') || $r->method() !== 'GET') {
                return Http::response('<!doctype html>', $r->method() === 'GET' ? 200 : 404, ['Content-Type' => 'text/html']);
            }
            if (! str_contains($r->header('Cookie')[0] ?? '', 'unifises='.$this->session)) {
                return Http::response(['meta' => ['rc' => 'error', 'msg' => 'api.err.LoginRequired'], 'data' => []], 401);
            }
            $d = fn (string $id, string $name, string $type, string $mac, ?string $up) => ['_id' => $id, 'name' => $name, 'type' => $type, 'model' => 'M'.$id, 'mac' => $mac, 'adopted' => true,
                'state' => $this->numbers[$name]] + ($up !== null ? [$this->numbers[$name] === 1 ? 'uplink' : 'last_uplink' => ['uplink_mac' => $up]] : []);

            return match (substr($path, strlen($this->prefix))) {
                '/api/self' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['name' => 'viewer']]]),
                '/api/s/default/stat/device' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [
                    $d('a1', 'Gateway', 'ugw', '02:00:5E:00:00:01', null), $d('a2', 'Main switch', 'usw', '02:00:5e:00:00:02', '02:00:5e:00:00:01'),
                    $d('a3', 'Hall access point', 'uap', '02:00:5e:00:00:03', '02:00:5e:00:00:02'), $d('a4', 'Garden access point', 'uap', '02:00:5e:00:00:04', '02:00:5e:00:00:02'),
                    ['_id' => 'zz', 'type' => 'uap', 'mac' => '02:00:5e:00:00:99', 'adopted' => false, 'state' => 2],
                ]]),
                '/api/s/default/stat/health' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['subsystem' => 'wan', 'status' => $this->wan]]]),
                '/api/s/default/stat/sta' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['name' => 'Phone', 'mac' => '02:00:5e:00:01:01', 'ap_mac' => '02:00:5e:00:00:03', 'signal' => -58, 'is_wired' => false, 'essid' => 'Home']]]),
                default => Http::response(['meta' => ['rc' => 'error', 'msg' => 'api.err.NoSiteContext'], 'data' => []], 400),
            };
        });
    }

    /** @return array{0: User, 1: string} */
    private function account(?string $password = null, array $more = []): array
    {
        if ($this->password === '') {
            $this->accountController();
        }
        $password ??= $this->password;
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Owner', 'email' => Str::random(6).'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::query()->findOrFail($id);
        $this->actingAs($owner)->putJson('/connections/services/unifi', ['config' => ['base_url' => 'https://unifi.example.test:8443', 'username' => 'viewer'] + $more, 'secret_value' => $password])->assertNoContent();

        return [$owner, (string) app(MonitorSources::class)->ensure(DB::table('user_integrations')->where('user_id', $id)->first())->id];
    }

    public static function controllers(): array
    {
        return ['self-hosted' => [''], 'console' => ['/proxy/network']];
    }

    #[DataProvider('controllers')]
    public function test_an_account_reads_the_devices_the_tree_the_line_and_the_access_point(string $prefix): void
    {
        $this->prefix = $prefix;
        [$owner, $source] = $this->account();
        $this->assertSame(['ok' => true, 'message' => 'Connected.'], app(Integrations::class)->ping((string) $owner->id, 'unifi'));
        $this->assertNull($this->poll($source));
        $this->assertSame(1, $this->logins, 'One sign-in serves many reads.');
        $rows = DB::table('monitor_devices')->where('source_id', $source)->get()->keyBy('name');
        $this->assertCount(4, $rows, 'A device that waits to be added is not one of the network yet.');
        $this->assertSame(['gateway', null], [$rows['Gateway']->kind, $rows['Gateway']->uplink_id]);
        $this->assertSame(['switch', 'a1'], [$rows['Main switch']->kind, $rows['Main switch']->uplink_id]);
        $this->assertSame(['access_point', 'a2', 'online'], [$rows['Hall access point']->kind, $rows['Hall access point']->uplink_id, $rows['Hall access point']->state]);
        $this->assertSame('up', DB::table('monitor_sources')->where('id', $source)->value('wan_state'));
        $this->assertSame('Phone is on the access point Hall access point. The signal is -58 dBm, which is good.', app(VoiceCommands::class)->handle((string) $owner->id, 'Which AP is the phone on?', 'UTC'));

        // One missed report raises nothing. Offline raises one alert, and the device keeps its place.
        $this->numbers['Hall access point'] = 6;
        $this->assertNull($this->poll($source));
        $this->assertSame(0, DB::table('notifier_signals')->count());
        $this->numbers['Hall access point'] = 0;
        $this->assertNull($this->poll($source));
        $this->assertSame(['The access point Hall access point is offline'], DB::table('notifier_signals')->pluck('title')->all());
        $this->assertSame('a2', DB::table('monitor_devices')->where('name', 'Hall access point')->value('uplink_id'));
    }

    public function test_an_ended_session_is_opened_again_and_no_cookie_or_password_is_kept_in_the_open(): void
    {
        [, $source] = $this->account();
        $this->assertNull($this->poll($source));
        $this->session = 's2';
        $this->assertNull($this->poll($source));
        $this->assertSame(2, $this->logins);
        $this->assertStringNotContainsString($this->password, json_encode([DB::table('user_integrations')->get(), DB::table('user_secrets')->get(), DB::table('monitor_sources')->get()]));
    }

    public function test_a_refused_account_is_said_and_is_not_tried_at_each_read(): void
    {
        [$owner, $source] = $this->account('p-wrong');
        $this->assertFalse(app(Integrations::class)->ping((string) $owner->id, 'unifi')['ok']);
        foreach ([1, 2, 3] as $n) {
            $this->assertStringContainsString('refused the key or the account', (string) $this->poll($source));
        }
        $this->assertSame(1, $this->logins, 'A controller locks an account after many wrong tries.');
        $this->travel(3)->minutes();
        $this->poll($source);
        $this->assertSame(2, $this->logins);
    }

    public function test_an_unknown_site_is_named(): void
    {
        [, $source] = $this->account(null, ['site' => 'cabin']);
        $this->assertStringContainsString('no site named cabin', (string) $this->poll($source));
    }

    public function test_a_network_with_no_unifi_gateway_does_not_say_the_internet_line_is_down(): void
    {
        $this->wan = 'unknown';
        [, $source] = $this->account();
        $this->assertNull($this->poll($source));
        $this->assertSame('unknown', DB::table('monitor_sources')->where('id', $source)->value('wan_state'));
        $this->wan = 'error';
        $this->poll($source);
        $this->assertSame('down', DB::table('monitor_sources')->where('id', $source)->value('wan_state'));
        $this->assertSame([true, true, false, null, null], array_map(function (string $s) {
            $this->wan = $s;
            $id = (string) DB::table('user_integrations')->value('user_id');

            return app(UniFiAdapter::class)->wanUp(app(Integrations::class)->client($id, 'unifi'), 'default', '');
        }, ['ok', 'warning', 'error', 'unknown', '']));
    }
}
