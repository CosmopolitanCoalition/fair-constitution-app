<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\VoiceCommands;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane network-voice (W-0738): the assistant tools for the network.
 *
 * "What problems are open" reads them one sentence each. "Acknowledge the disk problem" shows a card
 * first and, after the yes, sends one acknowledge call with the token in the header; two matches ask
 * which. "Graph WAN for the last day" returns the points and the spoken low, high and latest, and the
 * page draws them. "Which access point is the phone on" names the access point from the device table.
 * A person without the connection is refused, and a shared display with nobody signed in is not offered
 * the tools. Zabbix and UniFi are faked with Http::fake. Runs on the sqlite fixture connection.
 */
class NetworkVoiceTest extends TestCase
{
    private const ZABBIX_TOKEN = 'zbx-token-4e1d7c9b2a';

    private const UNIFI_KEY = 'unifi-key-8c3a5e7f1d';

    /** The open problems the fake Zabbix holds, by event id. */
    private array $zabbixOpen = [];

    /** The devices the fake UniFi controller holds. */
    private array $unifiDevices = [];

    /** The clients the fake UniFi controller says are on the network. */
    private array $unifiClients = [];

    /** The items and trend rows the fake Zabbix holds. */
    private array $items = [];

    private array $trends = [];

    /** @var list<OutRequest> the acknowledge calls the fake Zabbix received */
    private array $acks = [];

    /** @var list<array<string, mixed>> the params of each trend.get call */
    private array $trendCalls = [];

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
        // The smallest form of the table a push subscription points to.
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
        // No model is connected: typed words go to the phrase router. The vault needs an application key.
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        $this->fakeServices();
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One fake for both services. Zabbix answers JSON-RPC by method. UniFi answers by path. */
    private function fakeServices(): void
    {
        Http::fake(function (OutRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'zabbix.example.test')) {
                $body = $request->data();
                $params = $body['params'] ?? [];
                $method = (string) ($body['method'] ?? '');
                if ($method === 'problem.get') {
                    $rows = array_values($this->zabbixOpen);
                    if (isset($params['eventids'])) {
                        $rows = array_values(array_filter($rows, fn ($p) => in_array($p['eventid'], $params['eventids'], true)));
                    }

                    return Http::response(['jsonrpc' => '2.0', 'result' => $rows, 'id' => 1]);
                }
                if ($method === 'event.get') {
                    $rows = array_map(fn ($id) => ['eventid' => $id, 'hosts' => [['host' => 'nas', 'name' => 'Storage box']]], $params['eventids'] ?? []);

                    return Http::response(['jsonrpc' => '2.0', 'result' => $rows, 'id' => 1]);
                }
                if ($method === 'event.acknowledge') {
                    $this->acks[] = $request;

                    return Http::response(['jsonrpc' => '2.0', 'result' => ['eventids' => $params['eventids'] ?? []], 'id' => 1]);
                }
                if ($method === 'item.get') {
                    // As the real server: every search word must be somewhere in the name.
                    $words = (array) ($params['search']['name'] ?? []);
                    $found = array_values(array_filter($this->items, fn ($i) => array_filter($words, fn ($w) => ! str_contains(mb_strtolower($i['name']), $w)) === []));

                    return Http::response(['jsonrpc' => '2.0', 'result' => $found, 'id' => 1]);
                }
                if ($method === 'trend.get') {
                    $this->trendCalls[] = $params;

                    return Http::response(['jsonrpc' => '2.0', 'result' => $this->trends, 'id' => 1]);
                }
                if ($method === 'history.get') {
                    return Http::response(['jsonrpc' => '2.0', 'result' => [], 'id' => 1]);
                }

                return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'no'], 'id' => 1]);
            }
            if (str_contains($url, 'unifi.example.test')) {
                if (str_contains($url, '/stat/health')) {
                    return Http::response(['data' => [['subsystem' => 'wan', 'status' => 'ok']]]);
                }
                if (str_contains($url, '/stat/sta')) {
                    return Http::response(['data' => $this->unifiClients]);
                }
                if (str_contains($url, '/sites/site-1/devices')) {
                    return Http::response(['data' => array_values($this->unifiDevices), 'totalCount' => count($this->unifiDevices)]);
                }
                if (str_contains($url, '/sites/site-1/clients')) {
                    return Http::response(['data' => [], 'totalCount' => 0]);
                }
                if (str_contains($url, '/integration/v1/sites')) {
                    return Http::response(['data' => [['id' => 'site-1', 'internalReference' => 'default', 'name' => 'Default']], 'totalCount' => 1]);
                }
            }

            return Http::response('not found', 404);
        });
    }

    /** Connects a service for the person with a stored key, through the connected services page. Returns the source id. */
    private function connect(User $u, string $provider, array $config, string $key): string
    {
        $this->actingAs($u);
        $name = 's'.Str::random(8);
        $this->postJson('/connections/secrets', ['name' => $name, 'provider' => $provider, 'value' => $key])->assertCreated();
        $secretId = (string) DB::table('user_secrets')->where('name', $name)->value('id');
        $this->putJson('/connections/services/'.$provider, ['config' => $config, 'secret_id' => $secretId])->assertNoContent();
        $integration = DB::table('user_integrations')->where('user_id', $u->id)->where('provider', $provider)->first();

        return (string) app(MonitorSources::class)->ensure($integration)->id;
    }

    private function zabbix(User $u): string
    {
        return $this->connect($u, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
    }

    private function poll(string $sourceId): ?string
    {
        return app(MonitorPoller::class)->poll(DB::table('monitor_sources')->where('id', $sourceId)->first());
    }

    /** What the person's spoken words answer, through the voice commands. */
    private function hears(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    private function cards(User $u): int
    {
        return DB::table('assistant_approvals')->where('user_id', $u->id)->where('tool', NetworkTools::ACK)->count();
    }

    // ── The catalog ──────────────────────────────────────────────────────────────────────────

    public function test_the_tools_are_built_and_the_acknowledge_tool_makes_its_own_card(): void
    {
        foreach (NetworkTools::TOOLS as $id) {
            $tool = ToolCatalog::find($id);
            $this->assertNotNull($tool, $id);
            $this->assertSame('built', $tool['status'], $id);
            $this->assertSame('network', $tool['toolkit'], $id);
            $this->assertNotContains($id, ToolCatalog::GUEST_TOOLS);
            $this->assertNotContains($id, ToolCatalog::PREAPPROVE_SAFE);
        }
        $this->assertSame('W', ToolCatalog::find(NetworkTools::ACK)['class']);
        $this->assertSame('R', ToolCatalog::find(NetworkTools::PROBLEMS)['class']);
    }

    // ── Open problems ────────────────────────────────────────────────────────────────────────

    public function test_the_open_problems_are_read_one_sentence_each(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->zabbixOpen['502'] = ['eventid' => '502', 'name' => 'High memory use', 'severity' => '2', 'clock' => '1800000001'];
        $this->assertNull($this->poll($source));

        $said = (string) $this->hears($owner, 'What problems are open');
        $this->assertStringContainsString('2 problems are open.', $said);
        $this->assertStringContainsString('On Storage box, Disk space is low on /srv, since 12:00.', $said);
        $this->assertStringContainsString('On Storage box, High memory use, since 12:00.', $said);
        // The higher severity is read first.
        $this->assertLessThan(strpos($said, 'High memory use'), strpos($said, 'Disk space'));

        // Typed words with no model reach the same tool through the phrase router.
        $typed = app(AssistantService::class)->reply((string) $owner->id, 'What problems are open?');
        $this->assertSame(NetworkTools::PROBLEMS, $typed['tool']);
        $this->assertStringContainsString('2 problems are open.', $typed['text']);
    }

    // ── Acknowledge ──────────────────────────────────────────────────────────────────────────

    public function test_acknowledge_asks_first_and_then_sends_one_acknowledge_call_with_the_token(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->zabbixOpen['502'] = ['eventid' => '502', 'name' => 'High memory use', 'severity' => '2', 'clock' => '1800000001'];
        $this->poll($source);

        $said = (string) $this->hears($owner, 'Acknowledge the disk problem');
        $this->assertStringContainsString('Acknowledge Disk space is low on /srv, on Storage box?', $said);
        $this->assertSame([], $this->acks, 'Nothing is sent before the yes.');
        $card = DB::table('assistant_approvals')->where('user_id', $owner->id)->where('tool', NetworkTools::ACK)->where('status', 'pending')->first();
        $this->assertNotNull($card);
        $this->assertStringContainsString('Storage box', (string) $card->title);
        $this->assertStringContainsString('Acknowledged by Owner', (string) $card->detail);

        $this->assertTrue(app(Approvals::class)->decide((string) $owner->id, (string) $card->id, true, 'screen'));
        $ran = app(AssistantService::class)->runApproved((string) $owner->id, (string) $card->id);
        $this->assertSame('Acknowledged in Zabbix: Disk space is low on /srv, on Storage box.', $ran);

        $this->assertCount(1, $this->acks);
        $ack = $this->acks[0];
        $this->assertTrue($ack->hasHeader('Authorization', 'Bearer '.self::ZABBIX_TOKEN));
        $this->assertSame(['501'], $ack->data()['params']['eventids']);
        $this->assertSame(6, $ack->data()['params']['action']);
        $this->assertStringContainsString('Acknowledged by Owner', $ack->data()['params']['message']);

        $row = DB::table('monitor_problems')->where('external_id', '501')->first();
        $this->assertNotNull($row->acknowledged_at);
        $this->assertSame((string) $owner->id, (string) $row->acknowledged_by);
        $this->assertNull(DB::table('monitor_problems')->where('external_id', '502')->value('acknowledged_at'));
        $this->assertStringContainsString('Acknowledged in Zabbix by Owner', (string) DB::table('personal_tasks')->where('id', $row->task_id)->value('notes'));

        // The card runs once. A second run and a replay of the card values send nothing.
        $this->assertNull(app(AssistantService::class)->runApproved((string) $owner->id, (string) $card->id));
        $d = app(AssistantAccess::class)->call((string) $owner->id, NetworkTools::ACK);
        $this->assertStringContainsString('no longer waiting', app(AssistantTools::class)->run($d['permit'], ['card' => (string) $card->id])['text']);
        $this->assertCount(1, $this->acks);
        // The problem is open and acknowledged, so it is read with that word.
        $this->assertStringContainsString('Disk space is low on /srv, since 12:00, acknowledged.', (string) $this->hears($owner, 'What problems are open'));
    }

    public function test_two_matches_ask_which_and_make_no_card(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->zabbixOpen['503'] = ['eventid' => '503', 'name' => 'Disk space is low on /home', 'severity' => '4', 'clock' => '1800000002'];
        $this->poll($source);

        $said = (string) $this->hears($owner, 'Acknowledge the disk problem');
        $this->assertStringStartsWith('Two problems match. Which one:', $said);
        $this->assertStringContainsString('Disk space is low on /srv, on Storage box', $said);
        $this->assertStringContainsString('Disk space is low on /home, on Storage box', $said);
        $this->assertSame(0, $this->cards($owner));
        $this->assertSame([], $this->acks);

        // More words name one.
        $this->assertStringContainsString('Acknowledge Disk space is low on /home, on Storage box?', (string) $this->hears($owner, 'Acknowledge the disk home problem'));
        $this->assertSame(1, $this->cards($owner));
    }

    // ── Graph ────────────────────────────────────────────────────────────────────────────────

    public function test_a_graph_returns_the_points_and_the_spoken_summary_and_the_page_draws_them(): void
    {
        $owner = $this->person('owner@example.test');
        $this->zabbix($owner);
        $this->items = [['itemid' => '900', 'name' => 'Interface WAN: Bits received', 'units' => 'bps', 'value_type' => '3', 'hosts' => [['host' => 'gw', 'name' => 'Gateway']]]];
        $now = now()->getTimestamp();
        $this->trends = [
            ['itemid' => '900', 'clock' => (string) ($now - 3 * 3600), 'value_min' => '900', 'value_avg' => '1000', 'value_max' => '1100'],
            ['itemid' => '900', 'clock' => (string) ($now - 2 * 3600), 'value_min' => '4000', 'value_avg' => '5000', 'value_max' => '6000'],
            ['itemid' => '900', 'clock' => (string) ($now - 3600), 'value_min' => '2000', 'value_avg' => '3000', 'value_max' => '4000'],
        ];

        $said = (string) $this->hears($owner, 'Graph WAN for the last day');
        $this->assertSame('Interface WAN: Bits received on Gateway over the last day, in bits per second: low 1 thousand, high 5 thousand, latest 3 thousand. The graph is on your screen.', $said);
        $this->assertCount(1, $this->trendCalls);
        $this->assertSame($now - 86400, (int) $this->trendCalls[0]['time_from']);
        $this->assertSame(['900'], $this->trendCalls[0]['itemids']);

        $graph = NetworkTools::lastGraph((string) $owner->id);
        $this->assertNotNull($graph);
        $this->assertSame([[$now - 3 * 3600, 1000.0], [$now - 2 * 3600, 5000.0], [$now - 3600, 3000.0]], $graph['points']);
        $this->assertSame('bits per second', $graph['unit_words']);
        $this->assertSame('the last day', $graph['range_words']);
        $this->assertSame(NetworkTools::GRAPH_PAGE, VoiceCommands::screenAct((string) $owner->id)['arg']);

        $this->actingAs($owner)->get('/machines/graph')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/NetworkGraph')
            ->where('graph.title', 'Interface WAN: Bits received on Gateway')->has('graph.points', 3)->where('graph.latest', fn ($v) => (float) $v === 3000.0));
        // Another person sees no graph of the owner.
        $this->actingAs($this->person('other@example.test'))->getJson('/machines/graph/data')->assertOk()->assertJsonPath('graph', null);
    }

    /** Seen on the operator's restored Zabbix 7.0 on 2026-12-23: names with marks nobody says, and one name on three machines. */
    public function test_a_measure_is_found_by_its_words_and_by_its_machine(): void
    {
        $owner = $this->person('owner@example.test');
        $this->zabbix($owner);
        $item = fn (string $id, string $name, string $host, string $units = '%') => ['itemid' => $id, 'name' => $name, 'units' => $units, 'value_type' => '0', 'hosts' => [['host' => strtolower($host), 'name' => $host]]];
        $this->items = [$item('1', 'Value cache, % used', 'Monitor'), $item('2', 'Agent availability', 'Alpha', ''), $item('3', 'Agent availability', 'Beta', ''),
            $item('4', 'Number of processed values per second', 'Monitor', '!vps'), $item('5', 'Unused value cache space', 'Monitor')];
        $this->trends = [['itemid' => '1', 'clock' => (string) (now()->getTimestamp() - 3600), 'value_min' => '1', 'value_avg' => '2', 'value_max' => '3']];

        $this->assertStringStartsWith('Value cache, % used on Monitor over the last day, in percent: ', (string) $this->hears($owner, 'Graph value cache percent used for the last day'));
        $this->assertStringStartsWith('Number of processed values per second on Monitor over the last day, in values per second: ', (string) $this->hears($owner, 'Graph processed values'));
        $said = (string) $this->hears($owner, 'Graph agent availability for the last day');
        $this->assertStringContainsString('Two measures match. Which one: Agent availability on Alpha, or Agent availability on Beta?', $said);
        $this->assertStringContainsString('then the name of the machine', $said);
        $this->assertStringStartsWith('Agent availability on Beta over the last day: ', (string) $this->hears($owner, 'Graph agent availability on beta for the last day'));
        $this->assertStringContainsString('no measure', (string) $this->hears($owner, 'Graph agent availability on gamma'));
    }

    public function test_an_open_problem_is_said_with_the_time_zabbix_opened_it(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen = ['11' => ['eventid' => '11', 'name' => 'Disk is full', 'severity' => '4', 'clock' => (string) Carbon::parse('2026-12-20 08:30:00', 'UTC')->getTimestamp(), 'acknowledged' => '0']];
        // A push of the same problem came first. It carries no time, so the poll puts the right time in.
        app(\App\Services\Monitoring\MonitorProblems::class)->seen(DB::table('monitor_sources')->where('id', $source)->first(), ['id' => '11', 'host' => 'Storage box', 'name' => 'Disk is full', 'severity' => 4], 'push');
        $this->assertStringContainsString('since 12:00', (string) $this->hears($owner, 'What problems are open'));
        $this->poll($source);
        $this->assertStringContainsString('On Storage box, Disk is full, since Sun 20 Dec 08:30.', (string) $this->hears($owner, 'What problems are open'));
        $this->assertSame(1, DB::table('monitor_problems')->count());
        $this->poll($source);
        $this->assertStringStartsWith('2026-12-20 08:30:00', (string) DB::table('monitor_problems')->value('opened_at'));
    }

    public function test_the_points_fold_down_to_the_bound(): void
    {
        $points = [];
        for ($i = 0; $i < 1000; $i++) {
            $points[] = [$i, (float) $i];
        }
        $folded = NetworkTools::fold($points, 100);
        $this->assertCount(100, $folded);
        $this->assertEqualsWithDelta(4.5, $folded[0][1], 0.001);
        $this->assertSame('1.5 million', NetworkTools::amount(1500000));
        $this->assertSame('42', NetworkTools::amount(42));
    }

    // ── Access point ─────────────────────────────────────────────────────────────────────────

    public function test_the_access_point_of_a_device_is_named_with_its_signal(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://unifi.example.test'], self::UNIFI_KEY);
        $this->unifiDevices = [
            'gw' => ['id' => 'gw', 'name' => 'Gateway', 'model' => 'UDM-Pro', 'macAddress' => 'aa:aa:00:00:00:01', 'state' => 'ONLINE', 'features' => ['switching']],
            'ap' => ['id' => 'ap', 'name' => 'Hall', 'model' => 'U6-Lite', 'macAddress' => 'BB:BB:00:00:00:02', 'state' => 'ONLINE', 'features' => ['accessPoint'], 'uplink' => ['deviceId' => 'gw']],
        ];
        $this->assertNull($this->poll($source));
        $this->unifiClients = [
            ['name' => 'Phone', 'mac' => '11:22:33:44:55:66', 'ap_mac' => 'bb:bb:00:00:00:02', 'signal' => -58, 'is_wired' => false],
            ['hostname' => 'desk-pc', 'mac' => '11:22:33:44:55:77', 'is_wired' => true],
        ];

        $this->assertSame('Phone is on the access point Hall. The signal is -58 dBm, which is good.', $this->hears($owner, 'Which access point is the phone on'));
        $this->assertSame('desk-pc is wired. It is not on an access point.', $this->hears($owner, 'which ap is desk pc on'));
        $this->assertStringContainsString('No device named', (string) $this->hears($owner, 'Which access point is the tablet on'));
    }

    // ── Refusals ─────────────────────────────────────────────────────────────────────────────

    /**
     * Seen on Voyager, 2026-12-23: an older request also waited. The spoken "approve" and the card on the screen
     * must mean the request the assistant has just asked about. After two minutes the oldest request is first again.
     */
    public function test_a_spoken_yes_means_the_request_that_was_just_asked_about(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->poll($source);
        $uid = (string) $owner->id;
        $approvals = app(\App\Services\Assistant\Approvals::class);
        $older = $approvals->create($uid, ['kind' => 'tool', 'tool' => 'gde_start', 'title' => 'Run: Guides', 'risk' => 'normal']);
        $this->travel(5)->seconds();
        $this->hears($owner, 'Acknowledge the disk problem');
        $card = DB::table('assistant_approvals')->where('user_id', $uid)->where('tool', NetworkTools::ACK)->value('id');
        $this->assertSame([$card, $older->id], $approvals->pending($uid)->pluck('id')->all());
        $this->assertSame('Approved.', $approvals->spoken($uid, 'approve'));
        $this->assertSame('approved', DB::table('assistant_approvals')->where('id', $card)->value('status'));
        $this->assertSame('pending', DB::table('assistant_approvals')->where('id', $older->id)->value('status'));

        $this->zabbixOpen['502'] = ['eventid' => '502', 'name' => 'High memory use', 'severity' => '2', 'clock' => '1800000001'];
        $this->poll($source);
        $this->hears($owner, 'Acknowledge the memory problem');
        $this->travel(3)->minutes();
        $this->assertSame($older->id, $approvals->pending($uid)->first()->id);
    }

    /** The speech program of a box wrote these words for "AP" and "acknowledge" (Vinculum, 2026-12-23). */
    public function test_words_the_speech_program_mishears_reach_the_same_tools(): void
    {
        foreach (['which ap is the phone on', 'which a p is the phone on', 'which hp is the phone on', 'which app is the phone on'] as $said) {
            $this->assertSame([NetworkTools::AP, ['device' => 'phone']], NetworkTools::words($said), $said);
        }
        // Heard on Voyager, 2026-12-23. The words went to the language model, which said that it was done.
        foreach (['acknowledge the disk problem', 'acknowledged the disk problem', 'i acknowledged the disk problem', 'i acknowledge the disk problem'] as $said) {
            $this->assertSame([NetworkTools::ACK, ['problem' => 'the disk problem']], NetworkTools::words($said), $said);
        }
        $this->assertNull(NetworkTools::words('which app should i use'));
        $this->assertNull(NetworkTools::words('i acknowledged the invoice'));
    }

    public function test_a_person_without_the_connection_is_refused(): void
    {
        $lone = $this->person('lone@example.test');
        $this->assertSame('Zabbix is not connected. Connect it under Settings, Services.', $this->hears($lone, 'What problems are open'));

        $owner = $this->person('owner@example.test');
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->poll($source);
        $stranger = $this->person('stranger@example.test');

        foreach (['What problems are open', 'Acknowledge the disk problem', 'Graph WAN for the last day'] as $words) {
            $said = (string) $this->hears($stranger, $words);
            $this->assertStringStartsWith('You may not use the Zabbix connection on this box.', $said, $words);
            $this->assertStringNotContainsString('Disk space', $said, $words);
        }
        $this->assertSame(0, $this->cards($stranger));
        $this->assertSame([], $this->acks);
        $this->assertStringStartsWith('UniFi is not connected.', (string) $this->hears($stranger, 'Which access point is the phone on'));

        // A connection that is switched off counts as not connected, for its keeper too.
        DB::table('user_integrations')->where('user_id', $owner->id)->where('provider', 'zabbix')->update(['enabled' => false]);
        $this->assertSame('Zabbix is not connected. Connect it under Settings, Services.', $this->hears($owner, 'What problems are open'));
    }

    public function test_on_a_shared_display_with_nobody_signed_in_the_tools_are_not_offered(): void
    {
        $owner = $this->person('owner@example.test');
        $household = (string) app(\App\Services\Household\Households::class)->create((string) $owner->id, 'Home')->id;
        $source = $this->zabbix($owner);
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
        $this->poll($source);

        $offered = array_column(app(ToolCatalog::class)->forTurn(null, $household), 'id');
        $this->assertSame([], array_values(array_intersect(NetworkTools::TOOLS, $offered)));
        // The owner's own turn is offered them.
        $mine = array_column(app(ToolCatalog::class)->forTurn((string) $owner->id), 'id');
        $this->assertSame(NetworkTools::TOOLS, array_values(array_intersect(NetworkTools::TOOLS, $mine)));

        foreach (['What problems are open', 'Acknowledge the disk problem'] as $words) {
            $said = app(AssistantService::class)->reply((string) $owner->id, $words, [], ['guest_household' => $household]);
            $this->assertNotNull($said['denied'], $words);
            $this->assertStringNotContainsString('Disk space', (string) $said['text'], $words);
        }
        $this->assertSame(0, $this->cards($owner));
        $this->assertSame([], $this->acks);
    }
}
