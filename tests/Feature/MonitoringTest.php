<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Monitoring\Topology;
use App\Services\Monitoring\ZabbixAdapter;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane monitoring (W-0724, W-0739): machine and network monitoring from the owner's own Zabbix and UniFi.
 *
 * A disk problem makes one alert and one task, and a repeat poll makes no second. A resolved problem
 * closes the task. An access point going offline raises one signal. The page lists the devices and the
 * tree for the owner and answers "not found" to a stranger. The push address refuses a wrong secret.
 * No key appears in a response or a log. Zabbix and UniFi are faked with Http::fake. Runs on the sqlite
 * fixture connection with a minimal users table.
 */
class MonitoringTest extends TestCase
{
    private const ZABBIX_TOKEN = 'zbx-token-7f3c9a1e5b';

    private const UNIFI_KEY = 'unifi-key-2d8e4f6a0c';

    /** The open problems the fake Zabbix holds, by event id. */
    private array $zabbixOpen = [];

    /** The devices the fake UniFi controller holds. */
    private array $unifiDevices = [];

    /** @var list<string> */
    private array $logged = [];

    /** When true, the fake Zabbix refuses every call as a wrong token would. */
    private bool $zabbixRefuses = false;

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
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables', '2026_12_27_190000_create_home_rooms',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_160000_create_monitoring_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message.' '.json_encode($e->context));
        $this->fakeServices();
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        parent::tearDown();
    }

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
                if ($this->zabbixRefuses) {
                    return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'Not authorized'], 'id' => 1]);
                }
                $body = $request->data();
                $params = $body['params'] ?? [];
                if (($body['method'] ?? '') === 'problem.get') {
                    $rows = array_values($this->zabbixOpen);
                    if (isset($params['eventids'])) {
                        $rows = array_values(array_filter($rows, fn ($p) => in_array($p['eventid'], $params['eventids'], true)));
                    }

                    return Http::response(['jsonrpc' => '2.0', 'result' => $rows, 'id' => 1]);
                }
                if (($body['method'] ?? '') === 'event.get') {
                    $rows = array_map(fn ($id) => ['eventid' => $id, 'hosts' => [['host' => 'nas', 'name' => 'Storage box']]], $params['eventids'] ?? []);

                    return Http::response(['jsonrpc' => '2.0', 'result' => $rows, 'id' => 1]);
                }

                return Http::response(['jsonrpc' => '2.0', 'error' => ['message' => 'no'], 'id' => 1]);
            }
            if (str_contains($url, 'unifi.example.test')) {
                if (str_contains($url, '/stat/health')) {
                    return Http::response(['data' => [['subsystem' => 'wan', 'status' => 'ok']]]);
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

    /** Connects a service for the person with a stored key, through the connected services page. */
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

    private function source(string $id): object
    {
        return DB::table('monitor_sources')->where('id', $id)->first();
    }

    private function poll(string $id): ?string
    {
        return app(MonitorPoller::class)->poll($this->source($id));
    }

    private function diskProblem(): void
    {
        $this->zabbixOpen['501'] = ['eventid' => '501', 'name' => 'Disk space is low on /srv', 'severity' => '4', 'clock' => '1800000000'];
    }

    public function test_a_disk_problem_makes_one_alert_and_one_household_task_and_a_repeat_poll_makes_no_second(): void
    {
        $owner = $this->person('owner@example.test');
        $householdId = (string) app(\App\Services\Household\Households::class)->create((string) $owner->id, 'Home')->id;
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $this->assertSame('household', $this->source($source)->owner_type);
        $this->assertSame($householdId, $this->source($source)->owner_id);

        $this->diskProblem();
        $this->assertNull($this->poll($source));
        $this->assertNull($this->poll($source));

        $signals = DB::table('notifier_signals')->where('source', 'monitoring')->get();
        $this->assertCount(1, $signals);
        $this->assertSame('household', $signals[0]->audience_kind);
        $this->assertSame('host:Storage box', $signals[0]->correlation_key);
        // Severity 4 (high) is priority 1 in the default table.
        $this->assertSame(1, (int) $signals[0]->priority);
        $tasks = DB::table('personal_tasks')->where('external_source', 'monitoring')->get();
        $this->assertCount(1, $tasks);
        $this->assertSame('open', $tasks[0]->status);
        $this->assertSame($householdId, DB::table('task_projects')->where('id', $tasks[0]->project_id)->value('household_id'));
        $this->assertSame(1, DB::table('monitor_problems')->count());
        $this->assertSame('ok', $this->source($source)->last_status);
    }

    public function test_a_resolved_problem_closes_the_task(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $this->assertSame('person', $this->source($source)->owner_type);
        $this->diskProblem();
        $this->poll($source);
        $task = DB::table('personal_tasks')->where('external_source', 'monitoring')->first();
        $this->assertSame((string) $owner->id, (string) $task->user_id);

        unset($this->zabbixOpen['501']);
        $this->poll($source);

        $task = DB::table('personal_tasks')->where('id', $task->id)->first();
        $this->assertSame('done', $task->status);
        $this->assertNotNull($task->completed_at);
        $this->assertSame('resolved', DB::table('monitor_problems')->value('status'));
        // The fix is told once, at the digest level.
        $this->assertSame(1, DB::table('notifier_signals')->where('source', 'monitoring')->where('priority', 3)->count());
        $this->assertSame(1, DB::table('personal_tasks')->where('external_source', 'monitoring')->count());
    }

    public function test_the_scheduler_pass_reads_a_due_connection_once(): void
    {
        $owner = $this->person('owner@example.test');
        $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $this->diskProblem();

        $this->assertSame(1, app(MonitorPoller::class)->pass());
        // Read a moment ago: not due yet.
        $this->assertSame(0, app(MonitorPoller::class)->pass());
        $this->travel((int) config('monitoring.poll_seconds') + 1)->seconds();
        $this->assertSame(1, app(MonitorPoller::class)->pass());
        $this->assertSame(1, DB::table('personal_tasks')->where('external_source', 'monitoring')->count());
    }

    public function test_an_access_point_going_offline_raises_one_signal(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://unifi.example.test'], self::UNIFI_KEY);
        $this->unifiDevices = [
            'gw' => ['id' => 'gw', 'name' => 'Gateway', 'model' => 'UDM-Pro', 'macAddress' => 'aa:aa', 'state' => 'ONLINE', 'features' => ['switching']],
            'ap' => ['id' => 'ap', 'name' => 'Hall', 'model' => 'U6-Lite', 'macAddress' => 'bb:bb', 'state' => 'ONLINE', 'features' => ['accessPoint'], 'uplink' => ['deviceId' => 'gw']],
        ];
        $this->assertNull($this->poll($source));
        $this->assertSame(0, DB::table('notifier_signals')->where('source', 'monitoring')->count());

        $this->unifiDevices['ap']['state'] = 'OFFLINE';
        $this->poll($source);
        $this->poll($source);

        $signals = DB::table('notifier_signals')->where('source', 'monitoring')->get();
        $this->assertCount(1, $signals);
        $this->assertSame('The access point Hall is offline', $signals[0]->title);
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertSame('offline', DB::table('monitor_devices')->where('external_id', 'ap')->value('state'));
        $this->assertSame('access_point', DB::table('monitor_devices')->where('external_id', 'ap')->value('kind'));
        $this->assertSame('up', $this->source($source)->wan_state);
    }

    public function test_the_page_lists_devices_and_the_tree_for_the_owner_and_hides_them_from_a_stranger(): void
    {
        $owner = $this->person('owner@example.test');
        $stranger = $this->person('stranger@example.test');
        $source = $this->connect($owner, 'unifi', ['base_url' => 'https://unifi.example.test'], self::UNIFI_KEY);
        $this->unifiDevices = [
            'gw' => ['id' => 'gw', 'name' => 'Gateway', 'model' => 'UDM-Pro', 'state' => 'ONLINE', 'features' => []],
            'sw' => ['id' => 'sw', 'name' => 'Desk switch', 'model' => 'USW-Lite-8', 'state' => 'ONLINE', 'features' => ['switching'], 'uplink' => ['deviceId' => 'gw']],
            'ap' => ['id' => 'ap', 'name' => 'Hall', 'model' => 'U6-Lite', 'state' => 'OFFLINE', 'features' => ['accessPoint'], 'uplink' => ['deviceId' => 'sw']],
        ];
        $this->poll($source);

        $this->actingAs($owner)->get('/machines')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/Machines')
            ->has('sources', 1)->where('sources.0.id', $source)->where('sources.0.keeper', true)
            ->has('sources.0.devices', 3)
            ->has('sources.0.tree', 1)->where('sources.0.tree.0.name', 'Gateway')->where('sources.0.tree.0.kind', 'gateway')
            ->where('sources.0.tree.0.children.0.name', 'Desk switch')
            ->where('sources.0.tree.0.children.0.children.0.name', 'Hall')
            ->where('sources.0.tree.0.children.0.children.0.state', 'offline'));
        $this->getJson('/machines/'.$source)->assertOk()->assertJsonPath('tree.0.children.0.children.0.kind', 'access_point');

        $this->actingAs($stranger)->getJson('/machines/'.$source)->assertNotFound();
        $this->putJson('/machines/'.$source.'/priorities', ['priorities' => ['device_offline' => 1]])->assertNotFound();
        $this->getJson('/machines/data')->assertOk()->assertJsonCount(0, 'sources');
    }

    public function test_a_household_member_reads_but_only_the_keeper_changes(): void
    {
        $owner = $this->person('owner@example.test');
        $member = $this->person('member@example.test');
        $householdId = (string) app(\App\Services\Household\Households::class)->create((string) $owner->id, 'Home')->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $member->id,
            'role' => 'adult', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);

        $this->actingAs($member)->getJson('/machines/'.$source)->assertOk()->assertJsonPath('keeper', false)->assertJsonPath('push', null);
        $this->putJson('/machines/'.$source.'/priorities', ['priorities' => ['4' => 3]])->assertForbidden();

        $this->actingAs($owner)->putJson('/machines/'.$source.'/priorities', ['priorities' => ['4' => 3]])->assertOk()->assertJsonPath('priorities.4', 3);
        $this->diskProblem();
        $this->poll($source);
        $this->assertSame(3, (int) DB::table('notifier_signals')->where('source', 'monitoring')->value('priority'));
    }

    public function test_the_push_address_refuses_a_wrong_secret_and_handles_a_right_one_like_a_poll(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $body = ['event_id' => '777', 'status' => 'problem', 'host' => 'Backup box', 'name' => 'Disk is full', 'severity' => 'high'];

        // No secret made yet: the address is closed.
        $this->postJson('/api/v1/monitor/'.$source.'/push', $body, ['X-Monitor-Secret' => 'anything'])->assertNotFound();
        $secret = $this->actingAs($owner)->postJson('/machines/'.$source.'/push-secret')->assertOk()->json('secret');
        $this->assertNotEmpty($secret);
        $this->assertNotSame($secret, $this->source($source)->push_hash);

        $this->postJson('/api/v1/monitor/'.$source.'/push', $body, ['X-Monitor-Secret' => 'wrong-secret'])->assertNotFound();
        $this->postJson('/api/v1/monitor/'.$source.'/push', $body)->assertNotFound();
        $this->assertSame(0, DB::table('monitor_problems')->count());

        $this->postJson('/api/v1/monitor/'.$source.'/push', $body, ['X-Monitor-Secret' => $secret])->assertOk()->assertJsonPath('changed', true);
        $this->postJson('/api/v1/monitor/'.$source.'/push', $body, ['X-Monitor-Secret' => $secret])->assertOk()->assertJsonPath('changed', false);
        $this->assertSame(1, DB::table('personal_tasks')->where('external_source', 'monitoring')->count());
        $this->assertSame(4, (int) DB::table('monitor_problems')->value('severity'));
        $this->assertSame('push', DB::table('monitor_problems')->value('heard_by'));

        $this->postJson('/api/v1/monitor/'.$source.'/push', ['event_id' => '777', 'status' => 'resolved'], ['Authorization' => 'Bearer '.$secret])->assertOk();
        $this->assertSame('done', DB::table('personal_tasks')->where('external_source', 'monitoring')->value('status'));

        // A new secret ends the old one.
        $this->actingAs($owner)->postJson('/machines/'.$source.'/push-secret')->assertOk();
        $this->postJson('/api/v1/monitor/'.$source.'/push', $body, ['X-Monitor-Secret' => $secret])->assertNotFound();
    }

    public function test_no_key_appears_in_a_response_or_a_log(): void
    {
        $owner = $this->person('owner@example.test');
        $zabbix = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $unifi = $this->connect($owner, 'unifi', ['base_url' => 'https://unifi.example.test'], self::UNIFI_KEY);
        $this->unifiDevices = ['gw' => ['id' => 'gw', 'name' => 'Gateway', 'model' => 'UDM', 'state' => 'ONLINE', 'features' => []]];
        $this->diskProblem();
        $this->poll($zabbix);
        $this->poll($unifi);
        $secret = (string) $this->actingAs($owner)->postJson('/machines/'.$zabbix.'/push-secret')->json('secret');

        // The keys went out to the services, and only there.
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), 'zabbix.example.test') && $r->hasHeader('Authorization', 'Bearer '.self::ZABBIX_TOKEN));
        Http::assertSent(fn (OutRequest $r) => str_contains($r->url(), 'unifi.example.test') && $r->hasHeader('X-API-KEY', self::UNIFI_KEY));

        $answers = [
            $this->get('/machines')->getContent(),
            $this->getJson('/machines/data')->getContent(),
            $this->getJson('/machines/'.$zabbix)->getContent(),
            $this->getJson('/machines/'.$unifi)->getContent(),
            $this->postJson('/machines/'.$zabbix.'/poll')->getContent(),
        ];
        foreach ($answers as $answer) {
            $this->assertStringNotContainsString(self::ZABBIX_TOKEN, (string) $answer);
            $this->assertStringNotContainsString(self::UNIFI_KEY, (string) $answer);
            $this->assertStringNotContainsString($secret, (string) $answer);
        }
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString(self::ZABBIX_TOKEN, $line);
            $this->assertStringNotContainsString(self::UNIFI_KEY, $line);
            $this->assertStringNotContainsString($secret, $line);
        }
        foreach (DB::table('monitor_sources')->get() as $row) {
            $this->assertStringNotContainsString(self::ZABBIX_TOKEN, json_encode($row));
            $this->assertStringNotContainsString($secret, json_encode($row));
        }
    }

    public function test_a_failed_read_says_so_in_plain_words(): void
    {
        $owner = $this->person('owner@example.test');
        $source = $this->connect($owner, 'zabbix', ['base_url' => 'https://zabbix.example.test'], self::ZABBIX_TOKEN);
        $this->zabbixRefuses = true;

        $this->assertSame('Zabbix refused the request. Check the API token and its read rights.', $this->poll($source));
        $this->assertSame('failed', $this->source($source)->last_status);
        $this->assertSame(0, DB::table('personal_tasks')->count());
    }

    public function test_a_pushed_severity_name_and_a_loop_of_uplinks_are_handled(): void
    {
        $this->assertSame(5, ZabbixAdapter::fromPush(['event_id' => '1', 'severity' => 'Disaster'])['severity']);
        $this->assertTrue(ZabbixAdapter::fromPush(['event_id' => '1', 'status' => 'RESOLVED'])['resolved']);
        $this->assertNull(ZabbixAdapter::fromPush(['status' => 'problem']));

        $tree = Topology::tree([
            ['id' => 'a', 'external_id' => 'x', 'name' => 'A', 'kind' => 'switch', 'state' => 'online', 'uplink_id' => 'y'],
            ['id' => 'b', 'external_id' => 'y', 'name' => 'B', 'kind' => 'switch', 'state' => 'online', 'uplink_id' => 'x'],
        ], 12);
        $this->assertCount(1, $tree);
        $this->assertCount(1, $tree[0]['children']);
    }
}
