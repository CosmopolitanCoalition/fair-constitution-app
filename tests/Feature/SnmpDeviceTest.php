<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\Network\NetworkTools;
use App\Services\Assistant\VoiceCommands;
use App\Services\Monitoring\MonitorPoller;
use App\Services\Monitoring\MonitorSources;
use App\Services\Monitoring\SnmpClient;
use App\Services\Monitoring\SnmpDevice;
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
 * Work row W-0849: the box watches one network device by SNMP and controls one smart device by
 * itself, with no Zabbix and no Home Assistant, and a connection to a Home Assistant elsewhere works.
 *
 * The network device is a second process that speaks SNMP on a real UDP port (tests/Support/snmp_agent.php).
 */
class SnmpDeviceTest extends TestCase
{
    private const WORD = 'test-read-word';

    private const PORTS = '1.3.6.1.2.1.2.2.1.';

    private string $state;

    private $agent;

    private int $port = 0;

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
        $this->state = tempnam(sys_get_temp_dir(), 'snmp');
        $this->agent = proc_open([PHP_BINARY, base_path('tests/Support/snmp_agent.php'), $this->state], [1 => ['pipe', 'w']], $pipes);
        $this->port = (int) fgets($pipes[1]);
        config(['monitoring.snmp_timeout' => 0.3, 'monitoring.snmp_tries' => 2]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        MonitorSources::reset();
        NetworkTools::reset();
        proc_terminate($this->agent);
        @unlink($this->state);
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** What the device answers with. Null: it is silent. */
    private function device(?array $change = []): void
    {
        $values = ['1.3.6.1.2.1.1.1.0' => 'RouterOS test', '1.3.6.1.2.1.1.5.0' => 'Hall router', '1.3.6.1.2.1.1.7.0' => 78, '1.3.6.1.2.1.4.1.0' => 1];
        foreach ([1 => ['lo', 24, 1, 1], 2 => ['wan', 6, 1, 1], 3 => ['lan1', 6, 1, 1], 10 => ['lan2', 6, 2, 2]] as $n => [$name, $type, $wanted, $up]) {
            $values += [self::PORTS."2.$n" => $name, self::PORTS."3.$n" => $type, self::PORTS."6.$n" => 'hex:0200000000'.sprintf('%02x', $n), self::PORTS."7.$n" => $wanted, self::PORTS."8.$n" => $up];
        }
        file_put_contents($this->state, $change === null ? '' : json_encode(['community' => self::WORD, 'values' => array_replace($values, $change)]));
    }

    private function watch(User $u, string $word = self::WORD): object
    {
        $this->actingAs($u)->postJson('/connections/secrets', ['name' => 'Router word', 'provider' => 'snmp', 'value' => $word])->assertCreated();
        $this->putJson('/connections/services/snmp', ['config' => ['host' => '127.0.0.1', 'port' => (string) $this->port],
            'secret_id' => DB::table('user_secrets')->where('name', 'Router word')->value('id')])->assertNoContent();

        return app(MonitorSources::class)->ensure(DB::table('user_integrations')->where('user_id', $u->id)->where('provider', 'snmp')->first());
    }

    private function hears(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    private function states(): array
    {
        return DB::table('monitor_devices')->orderBy('external_id')->pluck('state', 'name')->all();
    }

    // ── The tests ────────────────────────────────────────────────────────────────────────────

    public function test_the_box_watches_a_device_by_snmp_with_no_zabbix(): void
    {
        Http::fake();
        $this->device();
        $ann = $this->person('ann@example.test');
        $source = $this->watch($ann);
        $this->postJson('/connections/services/snmp/test')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('message', 'Connected. The device is named Hall router.');

        // The scheduler pass reads it. The loopback and the port that is turned off are left out.
        $this->assertSame(1, app(MonitorPoller::class)->pass());
        $this->assertSame(['Hall router' => 'online', 'wan on Hall router' => 'online', 'lan1 on Hall router' => 'online'], $this->states());
        $this->assertSame('gateway', DB::table('monitor_devices')->where('external_id', SnmpDevice::SELF)->value('kind'));
        $this->assertSame('02:00:00:00:00:02', DB::table('monitor_devices')->where('name', 'wan on Hall router')->value('mac'));
        $this->get('/machines')->assertOk()->assertInertia(fn (Assert $p) => $p->where('sources.0.kind', 'snmp')->where('sources.0.last_status', 'ok')
            ->where('sources.0.tree.0.name', 'Hall router')->has('sources.0.tree.0.children', 2)->where('sources.0.wan', null)
            ->where('sources.0.priorities', ['device_offline' => 2, 'port_down' => 0])->where('setup.snmp', '/connections/services/snmp/setup'));
        $this->assertSame('The watched device Hall router is online.', $this->hears($ann, 'Which devices are offline?'));

        // The device stops. One signal, and its ports are not known.
        $this->device(null);
        $this->assertNull(app(MonitorPoller::class)->poll($source));
        $this->assertNull(app(MonitorPoller::class)->poll($source));
        $this->assertSame(['Hall router' => 'offline', 'wan on Hall router' => 'unknown', 'lan1 on Hall router' => 'unknown'], $this->states());
        $signals = DB::table('notifier_signals')->where('source', 'monitoring')->get();
        $this->assertSame(['The gateway Hall router is offline'], $signals->pluck('title')->all());
        $this->assertSame('The device Hall router is offline.', $this->hears($ann, 'What problems are open'));

        // It comes back.
        $this->device();
        $this->assertNull(app(MonitorPoller::class)->poll($source));
        $this->assertSame('online', $this->states()['Hall router']);
        $this->assertSame(2, DB::table('notifier_signals')->where('source', 'monitoring')->count());
        Http::assertNothingSent();
    }

    public function test_a_port_that_loses_its_link_is_told_when_the_owner_asks_for_it(): void
    {
        $this->device();
        $ann = $this->person('ann@example.test');
        $source = $this->watch($ann);
        $poll = fn () => $this->assertNull(app(MonitorPoller::class)->poll(DB::table('monitor_sources')->find($source->id)));
        $poll();
        $this->device([self::PORTS.'8.3' => 2]);
        $poll();
        $this->assertSame('offline', $this->states()['lan1 on Hall router']);
        $this->assertSame(0, DB::table('notifier_signals')->count());

        $this->putJson("/machines/{$source->id}/priorities", ['priorities' => ['port_down' => 1]])->assertOk();
        $this->device([self::PORTS.'8.2' => 2]);
        $poll();
        $this->assertSame(['The port wan on Hall router is offline'], DB::table('notifier_signals')->where('priority', 1)->pluck('title')->all());
    }

    public function test_a_wrong_word_and_a_bad_address_are_said_in_plain_words(): void
    {
        $this->device();
        $ann = $this->person('ann@example.test');
        $source = $this->watch($ann, 'not-the-word');
        $this->assertSame(SnmpDevice::silent(), app(MonitorPoller::class)->poll($source));
        $this->assertSame([], $this->states());
        $out = $this->postJson('/connections/services/snmp/test')->assertOk()->assertJsonPath('ok', false);
        $this->assertStringNotContainsString('not-the-word', $out->getContent());
        foreach (['169.254.169.254', '0.0.0.0', 'a b', 'host/path', ''] as $bad) {
            $this->assertSame('The address is not allowed.', SnmpDevice::client(['host' => $bad], 'x'), $bad);
        }
        $this->assertSame('The address is not allowed.', SnmpDevice::client(['host' => '192.168.1.1', 'port' => '70000'], 'x'));
    }

    /** The bytes of the message are the ones the standard fixes (net-snmp writes the same). */
    public function test_the_message_format(): void
    {
        $this->assertSame('06082b06010201010500', bin2hex(SnmpClient::oid('1.3.6.1.2.1.1.5.0')));
        $this->assertSame('06072b060104018f65', bin2hex(SnmpClient::oid('1.3.6.1.4.1.2021')));
        $this->assertSame(['020100', '02017f', '02020080', '0201ff', '02047fffffff'], array_map(fn ($n) => bin2hex(SnmpClient::int($n)), [0, 127, 128, -1, 0x7FFFFFFF]));
        $this->assertSame('048180', substr(bin2hex(SnmpClient::tlv(4, str_repeat('a', 128))), 0, 6));
    }

    public function test_the_box_controls_a_smart_device_with_no_home_assistant(): void
    {
        Http::fake(['http://192.168.50.9/*' => Http::response(['was_on' => false]), '*' => Http::response([], 500)]);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/services/shelly', ['config' => ['host' => '192.168.50.9'], 'label' => 'Lamp'])->assertNoContent();
        $this->assertSame('', $this->hears($ann, 'Turn on the lamp'));
        $this->assertSame('', $this->hears($ann, 'Turn off the lamp'));
        $this->assertSame(['http://192.168.50.9/rpc/Switch.Set?id=0&on=true', 'http://192.168.50.9/rpc/Switch.Set?id=0&on=false'],
            Http::recorded()->map(fn ($pair) => $pair[0]->url())->all());
    }

    public function test_a_connection_to_a_home_assistant_elsewhere_still_works(): void
    {
        Http::fake(['https://ha.example.test/api/states' => Http::response([['entity_id' => 'light.porch', 'state' => 'off', 'attributes' => ['friendly_name' => 'Porch light']]]),
            'https://ha.example.test/api/services/*' => Http::response([]), 'https://ha.example.test/api/' => Http::response(['message' => 'API running.'])]);
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->postJson('/connections/secrets', ['name' => 'HA', 'provider' => 'home_assistant', 'value' => 'test-ha-token'])->assertCreated();
        $this->putJson('/connections/services/home_assistant', ['config' => ['base_url' => 'https://ha.example.test'], 'secret_id' => DB::table('user_secrets')->where('name', 'HA')->value('id')])->assertNoContent();
        $this->postJson('/connections/services/home_assistant/test')->assertOk()->assertJsonPath('ok', true);
        $this->hears($ann, 'Turn on the porch light');
        Http::assertSent(fn (OutRequest $r) => str_starts_with($r->url(), 'https://ha.example.test/api/services/') && $r['entity_id'] === 'light.porch' && $r->hasHeader('Authorization', 'Bearer test-ha-token'));
    }
}
