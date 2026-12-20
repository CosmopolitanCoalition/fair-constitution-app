<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\VoiceCommands;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Watches\Watches;
use App\Services\Watches\WatchWords;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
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
 * Lane watches (W-0737): voice watches. "Tell me if WAN latency tops 80 ms" makes a watch on the
 * measure of the person's own monitoring service. "List my watches" names it. A reading above the
 * value raises one signal through the notifier and ends the watch. "Every time" keeps it and arms it
 * again. "Cancel that watch" removes it. A source the person did not open to the assistant is
 * refused. Unclear words get one plain question. A source that went away says so once.
 * Runs on the sqlite fixture connection with a minimal users table. The monitoring service and Home
 * Assistant are faked with Http::fake. No outside service is reached.
 */
class VoiceWatchesTest extends TestCase
{
    /** The items the fake monitoring service holds, by item id. */
    private array $items = [];

    /** The states the fake Home Assistant holds, by entity id. */
    private array $states = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'person_watches', 'jurisdictions', 'users'] as $table) {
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
        foreach (['2026_09_14_120000_user_media_prefs', '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_120000_create_device_pairings',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2026_12_27_110000_create_person_timers', '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
            '2027_01_02_150000_create_person_watches'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Watches::reset();
        Cache::flush();
        Queue::fake();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));

        // The fake monitoring service answers item.get by search and by item id. The fake Home Assistant answers its state reads.
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'zabbix.example.test')) {
                $params = $request->data()['params'] ?? [];
                if (isset($params['itemids'])) {
                    return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => array_values(array_intersect_key($this->items, array_flip($params['itemids'])))]);
                }
                $want = strtolower((string) ($params['search']['name'] ?? ''));

                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => array_values(array_filter($this->items, fn ($i) => str_contains(strtolower($i['name']), $want)))]);
            }
            if (str_contains($url, 'ha.example.test')) {
                if (str_ends_with($url, '/api/states')) {
                    return Http::response(array_values($this->states));
                }
                $id = rawurldecode(substr($url, strrpos($url, '/') + 1));

                return isset($this->states[$id]) ? Http::response($this->states[$id]) : Http::response(['message' => 'Entity not found.'], 404);
            }

            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Watches::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One connection of the person to an outside service. $uses limits the named uses, as the connection page saves them. */
    private function connect(User $u, string $provider, string $baseUrl, ?array $uses = null): void
    {
        $config = ['base_url' => $baseUrl] + ($uses !== null ? ['_uses' => $uses] : []);
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $provider,
            'config' => json_encode($config), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The WAN latency item of the fake monitoring service, read in seconds as Zabbix keeps it. */
    private function latency(string $seconds): void
    {
        $this->items['10101'] = ['itemid' => '10101', 'name' => 'WAN latency', 'lastvalue' => $seconds, 'units' => 's', 'value_type' => '0', 'hosts' => [['name' => 'Gateway']]];
    }

    private function say(User $u, string $words): ?string
    {
        return app(VoiceCommands::class)->handle((string) $u->id, $words, 'UTC');
    }

    private function poll(int $seconds = 61): void
    {
        $this->travel($seconds)->seconds();
        app(Watches::class)->pollDue();
    }

    private function watch(User $u): ?object
    {
        return DB::table('person_watches')->where('user_id', $u->id)->orderByDesc('created_at')->first();
    }

    /** @return list<object> the signals the watches raised to the person */
    private function signals(User $u): array
    {
        return DB::table('notifier_signals')->where('source', 'watch')->where('audience_id', $u->id)->orderBy('created_at')->get()->all();
    }

    public function test_a_spoken_threshold_makes_a_watch_on_the_monitoring_measure_that_fires_once_and_ends(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');

        $said = $this->say($ann, 'Tell me if WAN latency tops 80 ms');
        $this->assertStringContainsString('Watch set.', (string) $said);
        $this->assertStringContainsString('WAN latency: I tell you if it goes above 80 ms.', (string) $said);
        $this->assertStringContainsString('It reads 42 ms now.', (string) $said);
        $w = $this->watch($ann);
        $this->assertSame('monitor', $w->source_kind);
        $this->assertSame('zabbix', $w->source_provider);
        $this->assertSame('10101', $w->source_ref);
        $this->assertSame('above', $w->condition);
        $this->assertEquals(80.0, (float) $w->threshold);
        $this->assertSame('active', $w->status);

        // The list names it in one sentence.
        $this->assertSame('You have one watch. WAN latency: I tell you if it goes above 80 ms.', $this->say($ann, 'list my watches'));

        // A reading under the value raises nothing.
        $this->latency('0.050');
        $this->poll();
        $this->assertSame([], $this->signals($ann));
        $this->assertSame('active', $this->watch($ann)->status);

        // A reading above the value raises one signal through the notifier and ends the watch.
        $this->latency('0.095');
        $this->poll();
        $signals = $this->signals($ann);
        $this->assertCount(1, $signals);
        $this->assertSame('WAN latency is above 80 ms', $signals[0]->title);
        $this->assertSame('It reads 95 ms.', $signals[0]->body);
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertSame('done', $this->watch($ann)->status);

        // An ended watch is not read again.
        $this->poll();
        $this->assertCount(1, $this->signals($ann));
        $this->assertSame('You have no watches.', $this->say($ann, 'list my watches'));
    }

    public function test_every_time_keeps_the_watch_and_arms_it_again_and_cancel_by_name_removes_it(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.020');

        $this->assertStringContainsString('every time', (string) $this->say($ann, 'tell me if WAN latency goes above 80 ms every time'));
        $this->assertTrue((bool) $this->watch($ann)->every_time);

        $this->latency('0.120');
        $this->poll();
        $this->assertCount(1, $this->signals($ann));
        $this->assertSame('active', $this->watch($ann)->status);

        // Still above: no second signal until it falls back under the value.
        $this->poll();
        $this->assertCount(1, $this->signals($ann));
        $this->latency('0.030');
        $this->poll();
        $this->latency('0.150');
        $this->poll();
        $this->assertCount(2, $this->signals($ann));
        $this->assertSame(2, (int) $this->watch($ann)->fired_count);

        $this->assertSame('The WAN latency watch is cancelled.', $this->say($ann, 'cancel the WAN latency watch'));
        $this->assertSame('cancelled', $this->watch($ann)->status);
        $this->latency('0.010');
        $this->poll();
        $this->latency('0.200');
        $this->poll();
        $this->assertCount(2, $this->signals($ann));
    }

    public function test_cancel_that_watch_removes_the_watch_just_made(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');

        $this->say($ann, 'tell me if WAN latency tops 80 ms');
        $this->assertSame('The WAN latency watch is cancelled.', $this->say($ann, 'cancel that watch'));
        $this->assertSame('cancelled', $this->watch($ann)->status);
        $this->assertSame('You have no watches.', $this->say($ann, 'list my watches'));

        // A cancelled watch raises nothing.
        $this->latency('0.300');
        $this->poll();
        $this->assertSame([], $this->signals($ann));
    }

    /** Wave V, W-0737: the four sentences of the done-when in one walk, by voice only. */
    public function test_the_whole_walk_by_voice_make_list_hear_it_and_cancel(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');

        // "Tell me if WAN latency tops 80 ms": a watch is created.
        $this->assertStringContainsString('Watch set.', (string) $this->say($ann, 'tell me if WAN latency tops 80 ms every time'));
        $this->assertSame('active', $this->watch($ann)->status);

        // "List my watches" names it.
        $this->assertStringContainsString('WAN latency', (string) $this->say($ann, 'list my watches'));

        // Exceed the limit: the assistant says so. The room voice loop takes the line once and speaks it.
        $this->assertSame([], app(Notifier::class)->unspoken((string) $ann->id));
        $this->latency('0.095');
        $this->poll();
        $spoken = app(Notifier::class)->unspoken((string) $ann->id);
        $this->assertSame(['WAN latency is above 80 ms'], array_column($spoken, 'said'));
        $this->assertSame([], app(Notifier::class)->unspoken((string) $ann->id), 'the line is spoken once');

        // "Cancel that watch" removes it.
        $this->assertSame('The WAN latency watch is cancelled.', $this->say($ann, 'cancel that watch'));
        $this->assertSame('cancelled', $this->watch($ann)->status);
        $this->assertSame('You have no watches.', $this->say($ann, 'list my watches'));
        $this->latency('0.010');
        $this->poll();
        $this->latency('0.300');
        $this->poll();
        $this->assertSame([], app(Notifier::class)->unspoken((string) $ann->id));
    }

    public function test_a_source_the_person_did_not_open_to_the_assistant_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        // The connection allows the person's own pages only.
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix', ['connect']);
        $this->latency('0.042');

        $said = (string) $this->say($ann, 'tell me if WAN latency tops 80 ms');
        $this->assertStringContainsString('may not use Zabbix monitoring', $said);
        $this->assertNull($this->watch($ann));
        Http::assertNothingSent();

        // A person who switched the watches tool off is refused too.
        $bea = $this->person('bea@example.test');
        $this->connect($bea, 'zabbix', 'http://zabbix.example.test/zabbix');
        app(ToolCatalog::class)->setPerson((string) $bea->id, 'tool', 'wch_watches', false);
        $this->assertStringContainsString('may not use your watches', (string) $this->say($bea, 'tell me if WAN latency tops 80 ms'));
        $this->assertNull($this->watch($bea));
    }

    public function test_an_unclear_phrase_gets_one_plain_question_and_the_answer_makes_the_watch(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');

        $this->assertSame(WatchWords::QUESTION, $this->say($ann, 'tell me when something happens'));
        $this->assertNull($this->watch($ann));
        $this->assertSame(WatchWords::QUESTION, $this->say($ann, 'tell me when'));

        // The answer to the question is read as the watch.
        $this->assertStringContainsString('Watch set.', (string) $this->say($ann, 'WAN latency goes above 80 ms'));
        $this->assertSame('above', $this->watch($ann)->condition);

        // Words that are not about a watch go on to the other commands.
        $this->assertNull(app(\App\Services\Watches\SpokenWatches::class)->handle((string) $ann->id, 'what is the weather', 'UTC'));
    }

    public function test_a_watch_whose_source_went_away_says_so_once_and_ends(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');
        $this->say($ann, 'tell me if WAN latency tops 80 ms');

        unset($this->items['10101']);
        $this->poll();
        $signals = $this->signals($ann);
        $this->assertCount(1, $signals);
        $this->assertSame('The WAN latency watch ended', $signals[0]->title);
        $this->assertSame('gone', $this->watch($ann)->status);
        $this->poll();
        $this->assertCount(1, $this->signals($ann));
    }

    public function test_a_door_sensor_through_home_assistant_and_a_state_event(): void
    {
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'home_assistant', 'http://ha.example.test:8123');
        $this->states['binary_sensor.front_door'] = ['entity_id' => 'binary_sensor.front_door', 'state' => 'off', 'attributes' => ['friendly_name' => 'Front door']];

        $this->assertStringContainsString('Front door: I tell you when it is open.', (string) $this->say($ann, 'let me know when the front door opens'));
        $w = $this->watch($ann);
        $this->assertSame('device', $w->source_kind);
        $this->assertSame('binary_sensor.front_door', $w->source_ref);

        // Another person's event on an entity with the same id checks nothing of Ann's.
        $bea = $this->person('bea@example.test');
        $this->assertSame(0, app(Watches::class)->observe((string) $bea->id, 'device', 'binary_sensor.front_door', 'on'));
        $this->assertSame([], $this->signals($ann));

        // A state event handed in by code that receives one is checked at once, with no poll.
        app(Watches::class)->observe((string) $ann->id, 'device', 'binary_sensor.front_door', 'on');
        $signals = $this->signals($ann);
        $this->assertCount(1, $signals);
        $this->assertSame('Front door is open', $signals[0]->title);
        $this->assertSame('done', $this->watch($ann)->status);
    }

    public function test_the_watches_page_lists_makes_and_cancels(): void
    {
        $ann = $this->person('ann@example.test');
        $bea = $this->person('bea@example.test');
        $this->connect($ann, 'zabbix', 'http://zabbix.example.test/zabbix');
        $this->latency('0.042');

        $made = $this->actingAs($ann)->postJson('/settings/watches', ['text' => 'Tell me if WAN latency tops 80 ms'])->assertOk();
        $this->assertStringContainsString('Watch set.', (string) $made->json('said'));
        $made->assertJsonPath('active.0.said', 'WAN latency: I tell you if it goes above 80 ms.');
        $id = (string) $made->json('active.0.id');

        // Another person neither sees nor cancels it.
        $this->actingAs($bea)->getJson('/settings/watches/data')->assertOk()->assertJsonPath('active', []);
        $this->actingAs($bea)->deleteJson('/settings/watches/'.$id)->assertOk();
        $this->assertSame('active', $this->watch($ann)->status);

        $this->actingAs($ann)->deleteJson('/settings/watches/'.$id)->assertOk()->assertJsonPath('active', [])->assertJsonPath('ended.0.status', 'cancelled');
    }

    public function test_the_words_read_a_hold_an_end_time_a_timer_and_an_event(): void
    {
        $hold = WatchWords::parse('tell me if the garage door stays open for 10 minutes', 'UTC');
        $this->assertSame(['garage door', 'device', 'becomes', 600], [$hold['subject'], $hold['kind'], $hold['condition'], $hold['hold_seconds']]);

        $until = WatchWords::parse('tell me if the temperature drops below 5 degrees until 8 pm', 'UTC');
        $this->assertSame(['temperature', 'below', 5.0, 'degrees'], [$until['subject'], $until['condition'], $until['threshold'], $until['unit']]);
        $this->assertNotNull($until['ends_at']);

        $timer = WatchWords::parse('tell me when the eggs timer ends', 'UTC');
        $this->assertSame(['eggs', 'timer', 'ends'], [$timer['subject'], $timer['kind'], $timer['condition']]);

        $event = WatchWords::parse('tell me 10 minutes before my dentist appointment starts', 'UTC');
        $this->assertSame(['dentist appointment', 'calendar', 'starts', 600], [$event['subject'], $event['kind'], $event['condition'], $event['lead_seconds']]);

        $urgent = WatchWords::parse('tell me urgently when the package comes', 'UTC');
        $this->assertSame([1, 'package', 'becomes'], [$urgent['priority'], $urgent['subject'], $urgent['condition']]);

        $this->assertNull(WatchWords::parse('set a ten minute timer', 'UTC'));

        // The voice loop drops punctuation: "0.5" arrives as "0 5", "1,500" as "1 500", and a minus sign is a word.
        $this->assertSame(['value' => 0.5, 'unit' => 's'], WatchWords::number('0 5 seconds'));
        $this->assertSame(['value' => 1500.0, 'unit' => 'ms'], WatchWords::number('1 500 ms'));
        $this->assertSame(['value' => -5.0, 'unit' => 'degrees'], WatchWords::number('minus 5 degrees'));
    }
}
