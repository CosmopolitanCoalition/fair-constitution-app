<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane monitoring of wave O (W-0724, W-0738, W-0739): the node reads the answers a REAL server gave.
 *
 * The files in tests/fixtures/monitoring/zabbix_7_0 are the answers of a Zabbix 7.0.33 server to the
 * exact calls of ZabbixAdapter and ZabbixActs, recorded on 2026-12-23 from a test server with one
 * host (Test box), a filled test disk past its trigger and a WAN item with one day of readings.
 * No key is in any file. Zabbix is faked with Http::fake from those files.
 *
 * UniFi: a self-hosted UniFi Network Application 10.6.109 was started on 2026-12-23. Seen on it,
 * with no key: the path /integration/v1/sites is served with no prefix, and a path under
 * /proxy/network (the prefix of a UniFi console) is answered with a web page, code 200, type
 * text/html. The fake controller below answers the same way. The fields of a device and of a
 * client were not seen on a real controller with devices; they follow the fakes of MonitoringTest.
 * Runs on the sqlite fixture connection.
 */
class MonitoringRealAnswersTest extends TestCase
{
    /** The time of the recording: the trend rows of the fixture end just before it. */
    private const RECORDED_AT = 1798020000;

    /** When set, the fake Zabbix says this for "acknowledged" of the disk problem, in place of the recorded "1". */
    private ?string $diskAcknowledged = null;

    /** When true, the fake Zabbix holds no open problem any more. */
    private bool $allResolved = false;

    /** When true, an acknowledge call does not answer in time. */
    private bool $ackTimesOut = false;

    /** @var list<array<string, mixed>> the params of each acknowledge call */
    private array $acks = [];

    /** The devices the fake self-hosted UniFi controller holds. */
    private array $unifiDevices = [];

    /** @var list<string> the paths the fake self-hosted controller was asked for */
    private array $unifiPaths = [];

    /** When true, the address answers every path with a web page: it is not a UniFi controller. */
    private bool $unifiOnlyPage = false;

    /** When true, the address is a UniFi console that refuses the key and shows its web page on any other path. */
    private bool $unifiConsoleRefuses = false;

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
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::createFromTimestamp(self::RECORDED_AT, 'UTC'));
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

    /** The recorded answer of one call, as the server sent it. */
    private static function recorded(string $folder, string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/fixtures/monitoring/$folder/$name.json")), true, 64, JSON_THROW_ON_ERROR);
    }

    private function fakeServices(): void
    {
        Http::fake(function (OutRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'zabbix.example.test')) {
                $body = $request->data();
                $params = $body['params'] ?? [];
                switch ((string) ($body['method'] ?? '')) {
                    case 'problem.get':
                        if ($this->allResolved) {
                            return Http::response(['jsonrpc' => '2.0', 'result' => [], 'id' => 1]);
                        }
                        $answer = self::recorded('zabbix_7_0', isset($params['eventids']) ? 'problem_get_still_open' : 'problem_get');
                        if (isset($params['eventids'])) {
                            // The real server lists the asked ids that are still open. Both recorded problems are open.
                            $answer['result'] = array_map(fn ($id) => ['eventid' => (string) $id], array_values(array_intersect($params['eventids'], ['25', '26'])));
                        } elseif ($this->diskAcknowledged !== null) {
                            $answer['result'][1]['acknowledged'] = $this->diskAcknowledged;
                        }

                        return Http::response($answer);
                    case 'event.get':
                        return Http::response(self::recorded('zabbix_7_0', 'event_get'));
                    case 'event.acknowledge':
                        $this->acks[] = $params;
                        if ($this->ackTimesOut) {
                            throw new ConnectionException('cURL error 28: Operation timed out');
                        }
                        // The real answer names the event as a number, not as text.
                        $answer = self::recorded('zabbix_7_0', 'event_acknowledge');
                        $answer['result']['eventids'] = array_map('intval', $params['eventids'] ?? []);

                        return Http::response($answer);
                    case 'item.get':
                        return Http::response(self::recorded('zabbix_7_0', 'item_get'));
                    case 'trend.get':
                        return Http::response(self::recorded('zabbix_7_0', 'trend_get'));
                    case 'history.get':
                        return Http::response(self::recorded('zabbix_7_0', 'history_get'));
                }

                return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'no'], 'id' => 1]);
            }

            // A self-hosted controller: no prefix. A console path gets the web page of the application.
            if (str_contains($url, 'selfhosted.example.test')) {
                $path = (string) parse_url($url, PHP_URL_PATH);
                $this->unifiPaths[] = $path;
                if ($this->unifiConsoleRefuses && str_starts_with($path, '/proxy/network')) {
                    return Http::response(['error' => ['code' => 401, 'message' => 'Unauthorized']], 401);
                }
                if (str_starts_with($path, '/proxy/network') || $this->unifiOnlyPage || $this->unifiConsoleRefuses) {
                    return Http::response('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>UniFi Network</title></head><body></body></html>', 200, ['Content-Type' => 'text/html']);
                }
                if ($request->header('X-API-KEY') === []) {
                    return Http::response(['statusCode' => 401, 'statusName' => 'UNAUTHORIZED', 'message' => 'Unauthorized'], 401);
                }
                if ($path === '/integration/v1/sites') {
                    return Http::response(['offset' => 0, 'limit' => 200, 'count' => 1, 'totalCount' => 1, 'data' => [['id' => 'site-1', 'internalReference' => 'default', 'name' => 'Default']]]);
                }
                if ($path === '/integration/v1/sites/site-1/devices') {
                    return Http::response(['offset' => 0, 'limit' => 100, 'count' => count($this->unifiDevices), 'totalCount' => count($this->unifiDevices), 'data' => array_values($this->unifiDevices)]);
                }
                if ($path === '/integration/v1/sites/site-1/clients') {
                    return Http::response(['offset' => 0, 'limit' => 100, 'count' => 0, 'totalCount' => 0, 'data' => []]);
                }
                if ($path === '/api/s/default/stat/health') {
                    return Http::response(['meta' => ['rc' => 'ok'], 'data' => [['subsystem' => 'wan', 'status' => 'ok']]]);
                }
                if ($path === '/api/s/default/stat/sta') {
                    return Http::response(['meta' => ['rc' => 'ok'], 'data' => [['name' => 'Phone', 'mac' => '11:22:33:44:55:66', 'ap_mac' => 'bb:bb:00:00:00:02', 'signal' => -61, 'is_wired' => false]]]);
                }
            }

            return Http::response('not found', 404);
        });
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make(Str::random(12)), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function connect(User $u, string $provider, array $config): string
    {
        $this->actingAs($u);
        $this->putJson('/connections/services/'.$provider, ['config' => $config, 'secret_value' => 'k-'.Str::random(20)])->assertNoContent();
        $integration = DB::table('user_integrations')->where('user_id', $u->id)->where('provider', $provider)->first();

        return (string) app(MonitorSources::class)->ensure($integration)->id;
    }

    private function poll(string $sourceId): ?string
    {
        return app(MonitorPoller::class)->poll(DB::table('monitor_sources')->where('id', $sourceId)->first());
    }

    private function hears(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    private function disk(): object
    {
        return DB::table('monitor_problems')->where('external_id', '26')->first();
    }

    // ── Zabbix 7.0.33 ────────────────────────────────────────────────────────────────────────

    public function test_the_recorded_disk_problem_of_a_real_zabbix_makes_one_alert_and_one_task_and_its_end_closes_the_task(): void
    {
        $owner = $this->person('owner@example.test');
        $this->diskAcknowledged = '0';
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test']);
        $this->assertNull($this->poll($source));

        $disk = $this->disk();
        $this->assertSame(['Test box', 'Disk space is low on /testdisk', 4, 1, 'open'], [$disk->host, $disk->name, (int) $disk->severity, (int) $disk->priority, $disk->status]);
        $this->assertNull($disk->acknowledged_at);
        $signal = DB::table('notifier_signals')->where('id', $disk->signal_id)->first();
        $this->assertSame('Test box: Disk space is low on /testdisk', $signal->title);
        $this->assertSame(1, (int) $signal->priority);
        $task = DB::table('personal_tasks')->where('id', $disk->task_id)->first();
        $this->assertSame(['Fix: Disk space is low on /testdisk on Test box', 'open', (string) $owner->id], [$task->title, $task->status, (string) $task->user_id]);
        // The second recorded problem is of the server itself: its host name comes from event.get.
        $this->assertSame('Zabbix server', DB::table('monitor_problems')->where('external_id', '25')->value('host'));

        // A second read makes nothing new.
        $this->assertNull($this->poll($source));
        $this->assertSame(2, DB::table('monitor_problems')->count());
        $this->assertSame(2, DB::table('personal_tasks')->where('external_source', 'monitoring')->count());

        // The disk is freed: Zabbix holds no open problem, and the task closes.
        $this->allResolved = true;
        $this->assertNull($this->poll($source));
        $this->assertSame('resolved', $this->disk()->status);
        $this->assertSame('done', DB::table('personal_tasks')->where('id', $disk->task_id)->value('status'));
    }

    public function test_an_acknowledgement_made_in_zabbix_itself_shows_on_the_node(): void
    {
        $owner = $this->person('owner@example.test');
        // The recorded list says acknowledged "1" for the disk problem and "0" for the other.
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test']);
        $this->assertNull($this->poll($source));

        $disk = $this->disk();
        $this->assertNotNull($disk->acknowledged_at);
        $this->assertNull($disk->acknowledged_by, 'Nobody on this box did it.');
        $this->assertStringContainsString('Zabbix says this problem was acknowledged.', (string) DB::table('personal_tasks')->where('id', $disk->task_id)->value('notes'));
        $this->assertSame('open', DB::table('personal_tasks')->where('id', $disk->task_id)->value('status'));
        $this->assertNull(DB::table('monitor_problems')->where('external_id', '25')->value('acknowledged_at'));

        // The line is written once.
        $this->poll($source);
        $this->assertSame(1, substr_count((string) DB::table('personal_tasks')->where('id', $disk->task_id)->value('notes'), 'Zabbix says this problem was acknowledged.'));
        // Nothing is left to acknowledge by voice for that problem.
        $this->assertStringContainsString('No open problem that is not acknowledged', (string) $this->hears($owner, 'Acknowledge the disk problem'));
    }

    public function test_a_spoken_acknowledge_takes_the_real_answer_that_names_the_event_as_a_number(): void
    {
        $owner = $this->person('owner@example.test');
        $this->diskAcknowledged = '0';
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test']);
        $this->poll($source);

        $this->assertStringContainsString('Acknowledge Disk space is low on /testdisk, on Test box?', (string) $this->hears($owner, 'Acknowledge the disk problem'));
        $card = DB::table('assistant_approvals')->where('user_id', $owner->id)->where('tool', NetworkTools::ACK)->where('status', 'pending')->first();
        $this->assertTrue(app(Approvals::class)->decide((string) $owner->id, (string) $card->id, true, 'voice'));
        $this->assertSame('Acknowledged in Zabbix: Disk space is low on /testdisk, on Test box.', app(AssistantService::class)->runApproved((string) $owner->id, (string) $card->id));
        $this->assertSame([['26'], 6], [$this->acks[0]['eventids'], $this->acks[0]['action']]);
        $this->assertSame((string) $owner->id, (string) $this->disk()->acknowledged_by);
    }

    public function test_an_acknowledge_with_no_answer_in_time_does_not_claim_that_nothing_was_sent_and_the_next_read_shows_the_truth(): void
    {
        $owner = $this->person('owner@example.test');
        $this->diskAcknowledged = '0';
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test']);
        $this->poll($source);
        $this->hears($owner, 'Acknowledge the disk problem');
        $card = DB::table('assistant_approvals')->where('user_id', $owner->id)->where('tool', NetworkTools::ACK)->where('status', 'pending')->first();
        $this->assertTrue(app(Approvals::class)->decide((string) $owner->id, (string) $card->id, true, 'voice'));

        // Seen on the real server under load: the call left the box, the wait ended, and Zabbix kept the acknowledgement.
        $this->ackTimesOut = true;
        $said = (string) app(AssistantService::class)->runApproved((string) $owner->id, (string) $card->id);
        $this->assertStringContainsString('did not answer in time', $said);
        $this->assertStringContainsString('may still have reached it', $said);
        $this->assertStringNotContainsString('Nothing was acknowledged', $said);
        $this->assertNull($this->disk()->acknowledged_at);

        $this->diskAcknowledged = '1';
        $this->assertNull($this->poll($source));
        $this->assertNotNull($this->disk()->acknowledged_at);
    }

    public function test_graph_wan_for_the_last_day_draws_the_recorded_hour_averages_of_a_real_zabbix(): void
    {
        $owner = $this->person('owner@example.test');
        $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test']);

        $said = (string) $this->hears($owner, 'Graph WAN for the last day');
        $this->assertStringStartsWith('Interface WAN: Bits received on Test box over the last day, in bits per second: low ', $said);
        $this->assertStringEndsWith('The graph is on your screen.', $said);
        $graph = NetworkTools::lastGraph((string) $owner->id);
        $rows = self::recorded('zabbix_7_0', 'trend_get')['result'];
        $this->assertCount(count($rows), $graph['points']);
        $this->assertGreaterThanOrEqual(20, count($graph['points']), 'One day of hour averages.');
        $this->assertSame([(int) $rows[0]['clock'], (float) $rows[0]['value_avg']], $graph['points'][0]);
        $this->assertSame('Interface WAN: Bits received on Test box', $graph['title']);

        // An hour is read from the single readings (history.get), which carry "value" and "ns" as text.
        $this->assertStringContainsString('over the last hour', (string) $this->hears($owner, 'Graph WAN for the last hour'));
        $this->assertCount(count(self::recorded('zabbix_7_0', 'history_get')['result']), NetworkTools::lastGraph((string) $owner->id)['points']);
    }

    // ── A self-hosted UniFi Network Application ──────────────────────────────────────────────

    public function test_a_self_hosted_unifi_controller_connects_and_an_access_point_taken_down_raises_one_alert_and_the_tree_draws(): void
    {
        $owner = $this->person('owner@example.test');
        $this->unifiDevices = [
            'gw' => ['id' => 'gw', 'name' => 'Gateway', 'model' => 'UXG-Lite', 'macAddress' => 'aa:aa:00:00:00:01', 'state' => 'ONLINE', 'features' => ['switching']],
            'ap' => ['id' => 'ap', 'name' => 'Hall', 'model' => 'U6-Lite', 'macAddress' => 'BB:BB:00:00:00:02', 'state' => 'ONLINE', 'features' => ['accessPoint'], 'uplink' => ['deviceId' => 'gw']],
        ];
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://selfhosted.example.test:8443']);

        // The test of the guided setup: the console path answers with a web page, so the plain path is tried and accepted.
        $this->actingAs($owner)->postJson('/connections/services/unifi/test')->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(['/proxy/network/integration/v1/sites', '/integration/v1/sites'], $this->unifiPaths);

        $this->assertNull($this->poll($source));
        $this->assertSame(0, DB::table('notifier_signals')->where('source', 'monitoring')->count());
        $this->assertSame('up', DB::table('monitor_sources')->where('id', $source)->value('wan_state'));
        $this->assertContains('/api/s/default/stat/health', $this->unifiPaths);
        $this->assertNotContains('/proxy/network/api/s/default/stat/health', $this->unifiPaths);

        // The access point is taken down.
        $this->unifiDevices['ap']['state'] = 'OFFLINE';
        $this->assertNull($this->poll($source));
        $this->assertNull($this->poll($source));
        $signals = DB::table('notifier_signals')->where('source', 'monitoring')->get();
        $this->assertCount(1, $signals);
        $this->assertSame('The access point Hall is offline', $signals[0]->title);

        // The topology the display draws: the access point hangs under the gateway.
        $this->actingAs($owner)->getJson('/machines/'.$source)->assertOk()
            ->assertJsonPath('tree.0.name', 'Gateway')->assertJsonPath('tree.0.children.0.name', 'Hall')->assertJsonPath('tree.0.children.0.state', 'offline');

        // The access point of a device is read from the plain path too.
        $this->assertSame('Phone is on the access point Hall. The signal is -61 dBm, which is good.', $this->hears($owner, 'Which access point is the phone on'));
        $this->assertContains('/api/s/default/stat/sta', $this->unifiPaths);
    }

    public function test_an_address_that_is_not_a_unifi_controller_is_told_in_plain_words(): void
    {
        $owner = $this->person('owner@example.test');
        $this->unifiOnlyPage = true;
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://selfhosted.example.test:8443']);

        $this->actingAs($owner)->postJson('/connections/services/unifi/test')->assertOk()
            ->assertJson(['ok' => false, 'message' => 'The address answers, but not as this service. Check the address and the port.']);
        $this->assertSame('The address answers, but not as a UniFi Network controller. Check the address and the port.', $this->poll($source));
        $this->assertSame(0, DB::table('monitor_devices')->count());
    }

    public function test_a_console_that_refuses_the_key_is_not_called_a_wrong_address(): void
    {
        $owner = $this->person('owner@example.test');
        $this->unifiConsoleRefuses = true;
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://selfhosted.example.test']);

        $this->actingAs($owner)->postJson('/connections/services/unifi/test')->assertOk()
            ->assertJson(['ok' => false, 'message' => 'The service answered with 401.']);
        $this->assertSame(['/proxy/network/integration/v1/sites'], $this->unifiPaths);
        $this->assertSame('The UniFi controller refused the key.', $this->poll($source));
    }
}
