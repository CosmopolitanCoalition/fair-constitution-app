<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use App\Services\Assistant\VoiceCommands;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\Steps\AccountsStep;
use App\Services\Integrations\ConnectGuides;
use App\Services\Integrations\ConnectionChoices;
use App\Services\Integrations\ConnectionList;
use App\Services\Integrations\PhoneSteps;
use App\Services\Integrations\SpokenConnections;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use App\Services\Notifier\NotifierPush;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Work row W-1108: the one list of connections, the answers now, later and no, the reminder with a
 * link, and the step a phone opens by a code on the screen.
 *
 * Runs on the sqlite fixture connection with a minimal users table. No provider is reached, and no key
 * is in this file.
 */
class ConnectionListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'org_staff_grants', 'org_memberships', 'organizations', 'jurisdictions', 'users'] as $table) {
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables', '2026_09_13_190000_org_staff_grants',
            '2026_12_30_100000_create_org_accounts', '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join',
            '2027_02_02_100000_create_connection_choices',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Cache::flush();
        Queue::fake();
        Http::preventStrayRequests();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // A Monday at noon, so every word for "later" names a known moment.
        $this->travelTo(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Riverside Choir', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $id, 'user_id' => $agent->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function connect(User $u, string $service): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $service, 'config' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A service with a sign-in at the provider, with that sign-in done: a stored token stands behind it. */
    private function signedInAt(User $u, string $service): void
    {
        DB::table('user_integrations')->where('user_id', $u->id)->where('provider', $service)->delete();
        $this->connect($u, $service);
        $token = (string) Str::uuid();
        DB::table('user_secrets')->insert(['id' => $token, 'user_id' => $u->id, 'provider' => $service, 'name' => $service.' sign-in', 'kind' => 'oauth', 'ciphertext' => 'sealed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_integrations')->where('user_id', $u->id)->where('provider', $service)->update(['config' => json_encode(['_token_id' => $token])]);
    }

    /** @return list<array<string, mixed>> every item of a list, of all its groups */
    private static function items(array $list): array
    {
        return array_merge([], ...array_column($list['groups'], 'items'));
    }

    private static function item(array $list, string $id): ?array
    {
        return collect(self::items($list))->firstWhere('id', $id);
    }

    // ── The one list ─────────────────────────────────────────────────────────────────────────

    public function test_every_guide_is_in_the_list_one_time_with_an_owner_a_group_and_a_page(): void
    {
        $guides = ConnectGuides::ids();
        $this->assertGreaterThanOrEqual(60, count($guides), 'The guides of the box.');
        $ids = ConnectionList::ids();
        $this->assertSame([], array_values(array_diff($guides, $ids)), 'Every guide file is a connection of the list.');
        $this->assertSame(count($ids), count(array_unique($ids)), 'No connection is in the list two times.');

        $routes = app('router')->getRoutes();
        $org = (string) Str::uuid();
        foreach (ConnectionList::all() as $c) {
            $this->assertContains($c['group'], ConnectionList::GROUPS, $c['id']);
            $this->assertNotSame('', $c['name'], $c['id']);
            $this->assertNotSame('', $c['does'], $c['id'].' says what it does.');
            $this->assertNotEmpty($c['owners'], $c['id']);
            $this->assertSame([], array_diff($c['owners'], ConnectionList::OWNERS), $c['id']);
            foreach ($c['owners'] as $type) {
                $href = ConnectionList::href($c['id'], $type, $org);
                $this->assertNotNull($href, $c['id'].' for '.$type);
                $this->assertSame('GET', $routes->match(Request::create($href, 'GET'))->methods()[0], $href.' is a page of this box.');
            }
            foreach (array_diff(ConnectionList::OWNERS, $c['owners']) as $type) {
                $this->assertNull(ConnectionList::href($c['id'], $type, $org), $c['id'].' has no page for '.$type);
            }
        }
        // A person, a household and an organization each have connections of their own.
        $by = fn (string $type) => array_column(array_filter(ConnectionList::all(), fn ($c) => in_array($type, $c['owners'], true)), 'id');
        $this->assertContains('mail_imap', $by('user'));
        $this->assertContains('hue', $by('user'));
        $this->assertEqualsCanonicalizing(['btcpay', 'coinbase', 'kraken', 'mollie', 'paypal', 'simplefin', 'stripe'], $by('household'));
        $this->assertContains('enablebanking', $by('user')); // W-1117: only a person connects it
        $this->assertNotContains('enablebanking', $by('organization'));
        $this->assertContains('mastodon_token', $by('organization'));
        $this->assertNotContains('mastodon_token', $by('user'));
    }

    public function test_the_first_start_offers_every_connection_of_a_person_in_calm_groups(): void
    {
        $ann = $this->person('ann@example.test', true);
        $data = (new AccountsStep)->data(new FirstStartContext('owner', $ann));

        $this->assertTrue($data['signed_in']);
        $offered = array_column(self::items($data['list']), 'id');
        $mine = array_column(array_filter(ConnectionList::all(), fn ($c) => in_array('user', $c['owners'], true)), 'id');
        $this->assertEqualsCanonicalizing($mine, $offered, 'The first start names every connection a person can make.');
        $this->assertGreaterThan(50, count($offered), 'More than the 14 of the older step.');
        $this->assertSame(count($offered), $data['list']['counts']['open']);
        foreach ($data['list']['groups'] as $g) {
            $this->assertContains($g['id'], ConnectionList::GROUPS);
            $first = array_filter($g['items'], fn ($i) => $i['first']);
            $this->assertLessThanOrEqual(ConnectionList::CALM, count($first), 'The group '.$g['id'].' shows a few connections first.');
            foreach ($g['items'] as $i) {
                $this->assertSame('open', $i['state']);
                $this->assertStringContainsString('from=first-start', $i['href'], 'The guide of '.$i['id'].' has the way back.');
            }
        }
        $this->assertLessThanOrEqual(ConnectionList::CALM * count(ConnectionList::GROUPS), count(array_filter(self::items($data['list']), fn ($i) => $i['first'])), 'Not sixty at once.');
        $this->assertSame(ConnectionChoices::WHENS, $data['whens']);

        // Before a person exists nothing is offered, and nothing fails.
        $this->assertNull((new AccountsStep)->data(new FirstStartContext('box', null))['list']);

        // A person who is not the owner of the box is not offered the services of the box itself.
        $bob = $this->person('bob@example.test');
        $bobs = array_column(self::items((new AccountsStep)->data(new FirstStartContext('person', $bob))['list']), 'id');
        $this->assertNotContains('zabbix', $bobs);
        $this->assertContains('zabbix', $offered);
    }

    public function test_the_words_for_later_name_the_right_moment_in_the_time_zone_of_the_person(): void
    {
        $monday = CarbonImmutable::parse('2027-02-01 12:00:00', 'UTC');
        $at = fn (string $when, ?string $date = null, ?CarbonImmutable $now = null, string $tz = 'UTC') => ConnectionChoices::whenAt($when, $date, $tz, $now ?? $monday)?->format('Y-m-d H:i');
        $this->assertSame('2027-02-01 19:00', $at('tonight'));
        $this->assertSame('2027-02-01 23:15', $at('tonight', null, $monday->setTime(21, 15)), 'Late in the evening it is two hours from now.');
        $this->assertSame('2027-02-02 09:00', $at('tomorrow'));
        $this->assertSame('2027-02-06 10:00', $at('weekend'), 'The next Saturday.');
        $this->assertSame('2027-02-07 10:00', $at('weekend', null, CarbonImmutable::parse('2027-02-06 15:00:00', 'UTC')), 'On a Saturday afternoon it is Sunday.');
        $this->assertSame('2027-02-08 09:00', $at('week'));
        $this->assertSame('2027-03-14 09:00', $at('date', '2027-03-14'));
        $this->assertSame('2027-02-01 13:00', $at('date', '2027-02-01'), 'Today is one hour from now.');
        $this->assertNull($at('date', '2027-01-31'), 'A day that is over.');
        $this->assertNull($at('date', '2027-02-30'), 'No such day.');
        $this->assertNull($at('date', null));
        $this->assertNull($at('soon'));
        // 12:00 UTC is 21:00 in Tokyo: "tomorrow" is the next day there, at nine in the morning there.
        $this->assertSame('2027-02-02 09:00', $at('tomorrow', null, null, 'Asia/Tokyo'));
        $this->assertSame('2027-02-02 00:00', ConnectionChoices::whenAt('tomorrow', null, 'Asia/Tokyo', $monday)->utc()->format('Y-m-d H:i'));
    }

    // ── Later, no, and the answer taken back ─────────────────────────────────────────────────

    public function test_later_makes_one_task_with_the_reminder_and_the_link_and_a_new_time_moves_it(): void
    {
        $ann = $this->person('ann@example.test');
        $r = $this->actingAs($ann)->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'tomorrow'])->assertOk()->json();

        $this->assertStringContainsString('Telegram', $r['message']);
        $item = self::item($r['list'], 'telegram');
        $this->assertSame('later', $item['state']);
        $this->assertTrue($item['first'], 'An answered connection stays in sight.');
        $this->assertSame('2027-02-02T09:00:00+00:00', $item['remind_at']);
        $tasks = DB::table('personal_tasks')->where('user_id', $ann->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame('open', $tasks[0]->status);
        $this->assertSame('2027-02-02 09:00:00', Carbon::parse($tasks[0]->remind_at)->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('Telegram', $tasks[0]->title);
        $this->assertStringContainsString('/connections/services/telegram/setup', (string) $tasks[0]->notes, 'The task carries the link of the guide.');

        // A new time moves the same task: one reminder for one connection.
        $this->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'date', 'date' => '2027-02-20'])->assertOk();
        $tasks = DB::table('personal_tasks')->where('user_id', $ann->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame('2027-02-20 09:00', Carbon::parse($tasks[0]->remind_at)->format('Y-m-d H:i'));
        $this->assertSame(1, DB::table('connection_choices')->where('user_id', $ann->id)->count());

        // A day that is over, a word that is no time and a service that is no connection are refused.
        $this->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'date', 'date' => '2026-01-01'])->assertStatus(422);
        $this->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'soon'])->assertStatus(422);
        $this->putJson('/connections/offer/telegram', ['choice' => 'later'])->assertStatus(422);
        $this->putJson('/connections/offer/shoes', ['choice' => 'no'])->assertStatus(422);
    }

    public function test_no_ends_the_reminder_and_the_answer_can_be_taken_back(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/offer/hue', ['choice' => 'later', 'when' => 'tonight'])->assertOk();
        $list = $this->putJson('/connections/offer/hue', ['choice' => 'no'])->assertOk()->json('list');

        $this->assertSame('no', self::item($list, 'hue')['state']);
        $this->assertNull(self::item($list, 'hue')['remind_at']);
        $this->assertSame(1, $list['counts']['no']);
        $task = DB::table('personal_tasks')->where('user_id', $ann->id)->first();
        $this->assertSame('cancelled', $task->status);
        $this->assertNull($task->remind_at, 'No reminder comes for a connection the person refused.');

        $list = $this->putJson('/connections/offer/hue', ['choice' => 'clear'])->assertOk()->json('list');
        $this->assertSame('open', self::item($list, 'hue')['state']);
        $this->assertSame(0, DB::table('connection_choices')->count());

        // Later again opens the same task again.
        $this->putJson('/connections/offer/hue', ['choice' => 'later', 'when' => 'week'])->assertOk();
        $this->assertSame(1, DB::table('personal_tasks')->where('user_id', $ann->id)->count());
        $this->assertSame('open', DB::table('personal_tasks')->where('user_id', $ann->id)->value('status'));
    }

    public function test_the_reminder_comes_at_the_time_on_the_screen_by_voice_and_on_the_phone_and_opens_the_guide(): void
    {
        $ann = $this->person('ann@example.test');
        $device = (string) Str::uuid();
        DB::table('web_push_subscriptions')->insert([
            'id' => $device, 'user_id' => $ann->id, 'endpoint_hash' => hash('sha256', $device), 'session_hash' => hash('sha256', 's'.$device),
            'subscription' => Crypt::encryptString(json_encode(['endpoint' => 'https://push.example.test/send/'.$device, 'keys' => ['p256dh' => 'x', 'auth' => 'y']])),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($ann)->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'tonight'])->assertOk();

        // Before the time nothing is told.
        app(AppNotificationService::class)->prepareTaskReminders();
        $this->assertSame(0, DB::table('notifier_signals')->count());

        $this->travelTo(Carbon::parse('2027-02-01 19:01:00', 'UTC'));
        app(AppNotificationService::class)->prepareTaskReminders();
        app(AppNotificationService::class)->prepareTaskReminders();
        $signals = DB::table('notifier_signals')->where('source', 'tasks')->get();
        $this->assertCount(1, $signals, 'The reminder is raised one time.');
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertStringContainsString('Telegram', $signals[0]->title, 'The room says the title, so the title names the connection.');
        $this->assertSame('/connections/services/telegram/setup', Notifier::routeOf($signals[0])['open'], 'The notice opens the guide.');
        $channels = DB::table('notifier_deliveries')->where('user_id', $ann->id)->where('signal_id', $signals[0]->id)->pluck('decision', 'channel')->all();
        foreach (['screen', 'speech', 'push'] as $channel) {
            $this->assertArrayHasKey($channel, $channels, 'The reminder goes to '.$channel.'.');
        }
        // The room loop takes the spoken line one time.
        $spoken = app(Notifier::class)->unspoken((string) $ann->id);
        $this->assertCount(1, $spoken);
        $this->assertStringContainsString('Telegram', $spoken[0]['said']);
        // The phone opens the guide, not the task list.
        $out = DB::table('web_push_deliveries')->where('subscription_id', $device)->orderByDesc('id')->first();
        $this->assertNotNull($out);
        $words = app(NotifierPush::class)->payload($out, DB::table('web_push_subscriptions')->find($device), json_decode($out->context, true));
        $this->assertSame('/connections/services/telegram/setup', $words['url']);
    }

    public function test_a_connection_that_is_made_closes_its_answer_and_its_reminder(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'tonight'])->assertOk();
        $this->putJson('/connections/offer/hue', ['choice' => 'later', 'when' => 'tonight'])->assertOk();
        $this->connect($ann, 'telegram');

        // The reminder of a connection that is made is not told; the other one is.
        $this->travelTo(Carbon::parse('2027-02-01 19:01:00', 'UTC'));
        app(AppNotificationService::class)->prepareTaskReminders();
        $titles = DB::table('notifier_signals')->where('source', 'tasks')->pluck('title')->all();
        $this->assertCount(1, $titles);
        $this->assertStringContainsString('Hue', $titles[0]);

        $list = $this->getJson('/connections/offer/data')->assertOk()->json('list');
        $this->assertSame('connected', self::item($list, 'telegram')['state']);
        $this->assertSame(1, $list['counts']['connected']);
        $this->assertSame(1, $list['counts']['later']);
        $this->assertSame(['hue'], DB::table('connection_choices')->pluck('service')->all());
        $done = DB::table('personal_tasks')->where('external_id', ConnectionChoices::mark('user', (string) $ann->id, 'telegram'))->first();
        $this->assertSame('done', $done->status);
    }

    // ── The place in Settings, and the owners ────────────────────────────────────────────────

    public function test_the_settings_page_shows_what_is_connected_put_off_and_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->signedInAt($ann, 'google');
        $this->actingAs($ann)->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'tomorrow'])->assertOk();
        $this->putJson('/connections/offer/hue', ['choice' => 'no'])->assertOk();

        $this->get('/connections/offer')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Personal/ConnectionOffer')
            ->where('list.owner.type', 'user')->where('list.counts.connected', 1)->where('list.counts.later', 1)->where('list.counts.no', 1)
            ->where('whens', ConnectionChoices::WHENS)->where('ready', true)->has('owners', 1));
        $list = $this->getJson('/connections/offer/data')->json('list');
        $this->assertSame('connected', self::item($list, 'google')['state']);
        $this->assertSame('later', self::item($list, 'telegram')['state']);
        $this->assertSame('no', self::item($list, 'hue')['state']);
        foreach (['google', 'telegram', 'hue'] as $id) {
            $this->assertTrue(self::item($list, $id)['first'], $id.' is answered, so it shows at once.');
        }
        // No answer of a page holds a key or a setting of a connection.
        $this->assertStringNotContainsString('secret', json_encode($list));
        $this->get('/connections/offer')->assertOk();
        auth()->logout();
        $this->get('/connections/offer')->assertRedirect();
    }

    public function test_an_officer_gets_the_list_of_the_organization_and_another_person_does_not(): void
    {
        $ann = $this->person('ann@example.test');
        $bob = $this->person('bob@example.test');
        $org = $this->organization($ann);

        $view = $this->actingAs($ann)->getJson('/connections/offer/data?owner=organization&id='.$org)->assertOk()->json();
        $this->assertContains(['type' => 'organization', 'id' => $org, 'label' => 'Riverside Choir'], $view['owners']);
        $this->assertSame('organization', $view['list']['owner']['type']);
        $ids = array_column(self::items($view['list']), 'id');
        $this->assertContains('mastodon_token', $ids);
        $this->assertContains('facebook', $ids);
        $this->assertNotContains('hue', $ids, 'A device of a home is not a connection of an organization.');
        $this->assertStringContainsString('owner=organization&id='.$org, self::item($view['list'], 'facebook')['href']);

        $this->putJson('/connections/offer/facebook', ['choice' => 'later', 'when' => 'week', 'owner' => 'organization', 'id' => $org])->assertOk();
        $task = DB::table('personal_tasks')->where('user_id', $ann->id)->first();
        $this->assertStringContainsString('owner=organization', (string) $task->notes);
        // The answer for the organization is not the answer for the person.
        $this->assertSame('open', self::item($this->getJson('/connections/offer/data')->json('list'), 'facebook')['state']);

        // Another person gets the own list, and cannot answer or open a phone step for the organization.
        $this->assertSame('user', $this->actingAs($bob)->getJson('/connections/offer/data?owner=organization&id='.$org)->assertOk()->json('list.owner.type'));
        $this->putJson('/connections/offer/facebook', ['choice' => 'no', 'owner' => 'organization', 'id' => $org])->assertStatus(422);
        $this->postJson('/connections/phone', ['service' => 'facebook', 'owner' => 'organization', 'id' => $org])->assertStatus(403);
        $this->assertSame(1, DB::table('connection_choices')->count());
    }

    // ── The step on a phone ──────────────────────────────────────────────────────────────────

    public function test_a_code_on_the_screen_opens_the_same_step_on_a_phone_one_time_and_the_screen_goes_on(): void
    {
        $ann = $this->person('ann@example.test');
        $step = $this->actingAs($ann)->postJson('/connections/phone', ['service' => 'telegram'])->assertOk()->json();

        $this->assertMatchesRegularExpression('#/phone-step/[A-Za-z0-9]{48}$#', $step['url']);
        $this->assertSame(PhoneSteps::LINK_MINUTES * 60, $step['expires_in']);
        $link = Str::afterLast($step['url'], '/');
        $row = DB::table('connection_phone_steps')->first();
        $this->assertSame(hash('sha256', $link), $row->link_hash);
        $this->assertStringNotContainsString($link, json_encode($row), 'Only the hash of the link is kept.');
        $this->assertSame(['opened' => false, 'connected' => false, 'expired' => false], $this->getJson('/connections/phone/'.$step['id'])->assertOk()->json());

        // The phone is another browser with no session.
        auth()->logout();
        $this->flushSession();
        $this->post('/phone-step/'.$link)->assertRedirect('/connections/services/telegram/setup');
        $this->assertAuthenticatedAs($ann);
        $kept = session(PhoneSteps::SESSION);
        $this->assertSame('telegram', $kept['service']);
        $this->assertArrayNotHasKey('link', $kept);
        $this->assertStringNotContainsString($link, json_encode($kept));

        // The link works one time.
        auth()->logout();
        $this->flushSession();
        foreach (['get', 'post'] as $method) {
            $this->{$method}('/phone-step/'.$link)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/PhoneStep')->where('state', 'used'));
            $this->assertGuest();
        }

        // The screen learns that the phone opened the step, and goes on when the connection is saved.
        $this->actingAs($ann);
        $this->assertTrue($this->getJson('/connections/phone/'.$step['id'])->json('opened'));
        $this->connect($ann, 'telegram');
        $this->assertSame(['opened' => true, 'connected' => true, 'expired' => false], $this->getJson('/connections/phone/'.$step['id'])->json());

        // Another person cannot read the step.
        $this->actingAs($this->person('bob@example.test'))->getJson('/connections/phone/'.$step['id'])->assertStatus(404);
    }

    public function test_a_link_that_is_too_old_or_taken_away_does_not_sign_in(): void
    {
        $ann = $this->person('ann@example.test');
        $old = Str::afterLast($this->actingAs($ann)->postJson('/connections/phone', ['service' => 'hue'])->json('url'), '/');
        $taken = $this->postJson('/connections/phone', ['service' => 'telegram'])->json();
        $this->deleteJson('/connections/phone/'.$taken['id'])->assertOk();
        // A second code for the same step ends the first one.
        $first = Str::afterLast($this->postJson('/connections/phone', ['service' => 'sonos'])->json('url'), '/');
        $this->postJson('/connections/phone', ['service' => 'sonos'])->assertOk();
        auth()->logout();
        $this->flushSession();

        foreach ([Str::afterLast($taken['url'], '/'), $first, Str::random(48)] as $link) {
            $this->get('/phone-step/'.$link)->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'used'));
            $this->post('/phone-step/'.$link)->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'used'));
            $this->assertGuest();
        }
        $this->travel(PhoneSteps::LINK_MINUTES + 1)->minutes();
        $this->get('/phone-step/'.$old)->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'used'));
        $this->post('/phone-step/'.$old)->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'used'));
        $this->assertGuest();
        $this->get('/phone-step/not-a-link')->assertStatus(404);
    }

    public function test_the_phone_reaches_the_guide_of_its_one_connection_and_nothing_else(): void
    {
        $ann = $this->person('ann@example.test');
        $link = Str::afterLast($this->actingAs($ann)->postJson('/connections/phone', ['service' => 'telegram'])->json('url'), '/');
        auth()->logout();
        $this->flushSession();
        $this->post('/phone-step/'.$link)->assertRedirect();
        $step = session(PhoneSteps::SESSION);

        $allows = fn (string $method, string $uri) => PhoneSteps::allows(Request::create($uri, $method), $step);
        foreach ([['GET', '/connections/services/telegram/setup'], ['PUT', '/connections/services/telegram'], ['POST', '/connections/services/telegram/setup/check'],
            ['GET', '/connections/services/telegram/setup/choices'], ['POST', '/connections/services/telegram/test'], ['GET', '/connections/services/telegram/oauth/start'], ['GET', '/phone-step'], ['POST', '/phone-step/leave'], ['GET', '/help/setup/telegram']] as [$method, $uri]) {
            $this->assertTrue($allows($method, $uri), "$method $uri belongs to the step.");
        }
        foreach ([['GET', '/connections/services/hue/setup'], ['DELETE', '/connections/services/telegram'], ['POST', '/connections/services/telegram/run/send'],
            ['POST', '/connections/services/telegram/start'], ['POST', '/connections/services/telegram/stop'], ['GET', '/connections/services/home_assistant/entities'], ['POST', '/connections/secrets/'.Str::uuid().'/reveal'], ['GET', '/connections/security'],
            ['GET', '/connections'], ['GET', '/keys'], ['GET', '/workspace'], ['POST', '/connections/phone'], ['PUT', '/connections/offer/hue'],
            ['GET', '/connections/services/telegram/setup?owner=organization&id='.Str::uuid()]] as [$method, $uri]) {
            $this->assertFalse($allows($method, $uri), "$method $uri is outside the step.");
        }

        // The requests themselves: a page outside the step goes back to the step, a call outside it is refused.
        $this->get('/connections/security')->assertRedirect('/phone-step');
        $this->get('/workspace')->assertRedirect('/phone-step');
        $this->deleteJson('/connections/services/telegram')->assertStatus(403);
        $this->postJson('/connections/phone', ['service' => 'hue'])->assertStatus(403);
        $this->get('/connections/security', ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', '/phone-step');
        $this->get('/phone-step')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/PhoneStep')->where('state', 'open')
            ->where('name', 'Telegram bot')->where('guide', '/connections/services/telegram/setup'));
        $this->assertAuthenticatedAs($ann);

        // When the time of the step is over the phone is signed out.
        $this->travel(PhoneSteps::SESSION_MINUTES + 1)->minutes();
        $this->get('/connections/services/telegram/setup')->assertRedirect('/phone-step/over');
        $this->assertGuest();
        $this->get('/phone-step/over')->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'over'));
    }

    public function test_the_phone_leaves_its_step_and_is_signed_out(): void
    {
        $ann = $this->person('ann@example.test');
        $step = $this->actingAs($ann)->postJson('/connections/phone', ['service' => 'mail_imap'])->json();
        auth()->logout();
        $this->flushSession();
        $this->post('/phone-step/'.Str::afterLast($step['url'], '/'))->assertRedirect('/connections/setup/mail_imap');
        $this->assertTrue(PhoneSteps::allows(Request::create('/connections/setup/mail_imap', 'PUT'), session(PhoneSteps::SESSION)));

        $this->post('/phone-step/leave')->assertRedirect('/phone-step/over?left=1');
        $this->assertGuest();
        $this->assertNull(session(PhoneSteps::SESSION));
        $this->assertNotNull(DB::table('connection_phone_steps')->where('id', $step['id'])->value('closed_at'));
        $this->get('/phone-step/over?left=1')->assertOk()->assertInertia(fn (Assert $page) => $page->where('state', 'left'));
    }

    public function test_a_link_says_who_signs_in_before_it_signs_in_and_a_reader_ahead_does_not_use_it_up(): void
    {
        $ann = $this->person('ann@example.test');
        $bob = $this->person('bob@example.test');
        $link = Str::afterLast($this->actingAs($ann)->postJson('/connections/phone', ['service' => 'telegram'])->json('url'), '/');
        $this->flushSession();

        // Bob opens the link on his phone, two times. He stays signed in as himself until he goes on.
        $this->actingAs($bob);
        foreach ([1, 2] as $ignored) {
            $this->get('/phone-step/'.$link)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/PhoneStep')->where('state', 'ask')
                ->where('person', 'Ann')->where('name', 'Telegram bot')->where('go', '/phone-step/'.$link));
            $this->assertAuthenticatedAs($bob);
            $this->assertNull(session(PhoneSteps::SESSION));
        }
        $this->assertNull(DB::table('connection_phone_steps')->value('opened_at'));
        $this->post('/phone-step/'.$link)->assertRedirect('/connections/services/telegram/setup');
        $this->assertAuthenticatedAs($ann);
    }

    public function test_the_end_of_a_step_keeps_the_person_signed_in_on_the_other_devices(): void
    {
        $ann = $this->person('ann@example.test');
        DB::table('users')->where('id', $ann->id)->update(['remember_token' => 'kept-on-the-screen']);
        $open = function () use ($ann) {
            $link = Str::afterLast($this->actingAs($ann->fresh())->postJson('/connections/phone', ['service' => 'telegram'])->json('url'), '/');
            auth()->guard('web')->logoutCurrentDevice();
            $this->flushSession();
            $this->post('/phone-step/'.$link)->assertRedirect();
        };
        $open();
        $this->post('/phone-step/leave')->assertRedirect('/phone-step/over?left=1');
        $this->assertGuest();
        $this->assertSame('kept-on-the-screen', DB::table('users')->where('id', $ann->id)->value('remember_token'), 'Leaving the step ends the phone only.');
        $open();
        $this->travel(PhoneSteps::SESSION_MINUTES + 1)->minutes();
        $this->get('/connections/services/telegram/setup')->assertRedirect('/phone-step/over');
        $this->assertGuest();
        $this->assertSame('kept-on-the-screen', DB::table('users')->where('id', $ann->id)->value('remember_token'), 'The end of the time ends the phone only.');
    }

    public function test_the_screen_offers_a_new_code_when_the_phone_left_or_ran_out_of_time(): void
    {
        $ann = $this->person('ann@example.test');
        $steps = app(PhoneSteps::class);
        $open = function (string $service) use ($ann, $steps) {
            $step = $steps->start($ann, 'user', (string) $ann->id, $service);
            $this->assertNotNull($steps->enter(Str::afterLast($step['url'], '/')));

            return $step['id'];
        };
        $left = $open('telegram');
        $this->assertFalse($steps->state($ann, $left)['expired']);
        $steps->close($left, (string) $ann->id);
        $this->assertTrue($steps->state($ann, $left)['expired'], 'The phone left with no connection.');
        $slow = $open('hue');
        $this->travel(PhoneSteps::LINK_MINUTES + 1)->minutes();
        $this->assertFalse($steps->state($ann, $slow)['expired'], 'A phone at work has the time of its session.');
        $this->travel(PhoneSteps::SESSION_MINUTES)->minutes();
        $this->assertTrue($steps->state($ann, $slow)['expired']);
    }

    public function test_a_service_with_a_sign_in_is_connected_when_the_sign_in_is_done(): void
    {
        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->putJson('/connections/offer/google', ['choice' => 'later', 'when' => 'tomorrow'])->assertOk();
        $step = $this->postJson('/connections/phone', ['service' => 'google'])->assertOk()->json();
        $this->assertNotNull(app(PhoneSteps::class)->enter(Str::afterLast($step['url'], '/')));

        // The values are saved, the sign-in at the provider is still to come: the phone goes on and the reminder stays.
        $this->connect($ann, 'google');
        $this->assertSame(['opened' => true, 'connected' => false, 'expired' => false], $this->getJson('/connections/phone/'.$step['id'])->json());
        $this->assertSame('later', self::item($this->getJson('/connections/offer/data')->json('list'), 'google')['state']);
        $this->signedInAt($ann, 'google');
        $this->assertTrue($this->getJson('/connections/phone/'.$step['id'])->json('connected'));
        $this->assertSame('connected', self::item($this->getJson('/connections/offer/data')->json('list'), 'google')['state']);

        // The same for an organization.
        $org = $this->organization($ann);
        $row = ['id' => (string) Str::uuid(), 'organization_id' => $org, 'provider' => 'facebook', 'name' => 'Page', 'config' => '{}', 'credential_id' => (string) Str::uuid(), 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('org_accounts')->insert($row);
        $this->assertSame([], app(ConnectionList::class)->connected('organization', $org));
        DB::table('org_accounts')->update(['connected_at' => now()]);
        $this->assertSame(['facebook'], app(ConnectionList::class)->connected('organization', $org));
    }

    public function test_a_step_for_an_organization_or_for_payments_stays_with_its_own_account(): void
    {
        $org = (string) Str::uuid();
        $ids = [];
        foreach (['facebook', 'youtube'] as $service) {
            $ids[$service] = (string) Str::uuid();
            DB::table('org_accounts')->insert(['id' => $ids[$service], 'organization_id' => $org, 'provider' => $service, 'name' => $service, 'config' => '{}', 'credential_id' => (string) Str::uuid(), 'created_by' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $step = ['id' => 'x', 'service' => 'facebook', 'owner_type' => 'organization', 'owner_id' => $org, 'until' => 0];
        $allows = fn (string $method, string $uri, array $body = [], ?array $of = null) => PhoneSteps::allows(Request::create($uri, $method, $body), $of ?? $step);
        $this->assertTrue($allows('POST', "/organizations/$org/accounts", ['service' => 'facebook']));
        $this->assertFalse($allows('POST', "/organizations/$org/accounts", ['service' => 'youtube']));
        foreach ([['PATCH', ''], ['GET', '/connect'], ['POST', '/check'], ['GET', '/choices']] as [$method, $end]) {
            $this->assertTrue($allows($method, "/organizations/$org/accounts/".$ids['facebook'].$end), $method.$end);
            $this->assertFalse($allows($method, "/organizations/$org/accounts/".$ids['youtube'].$end), $method.$end.' of another account');
        }
        $this->assertFalse($allows('DELETE', "/organizations/$org/accounts/".$ids['facebook']));

        $home = (string) Str::uuid();
        $pay = ['service' => 'stripe', 'owner_type' => 'household', 'owner_id' => $home] + $step;
        $this->assertTrue($allows('PUT', '/connections/payments/accounts/stripe', ['owner_type' => 'household', 'owner_id' => $home], $pay));
        $this->assertFalse($allows('PUT', '/connections/payments/accounts/stripe', ['owner_type' => 'user', 'owner_id' => $home], $pay));
        $this->assertFalse($allows('PUT', '/connections/payments/accounts/paypal', ['owner_type' => 'household', 'owner_id' => $home], $pay));
    }

    // ── A list that is quick, and answers that stay true ─────────────────────────────────────

    public function test_the_list_is_built_one_time_and_reads_each_right_one_time(): void
    {
        $ann = $this->person('ann@example.test');
        $org = $this->organization($ann);
        $list = app(ConnectionList::class);
        $list->offered($ann, 'organization', $org);
        DB::enableQueryLog();
        $start = hrtime(true);
        $got = $list->offered($ann, 'organization', $org);
        $seconds = (hrtime(true) - $start) / 1e9;
        $asked = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertGreaterThan(5, count(self::items($got)));
        $this->assertLessThan(40, $asked, 'The rights are not read again for each connection.');
        $this->assertLessThan(1.0, $seconds, 'The list is not built again for each connection.');
        $this->assertSame(ConnectionList::find('hue')['name'], ConnectionList::nameOf('hue'));
    }

    public function test_a_connection_whose_reminder_is_over_is_offered_again(): void
    {
        $ann = $this->person('ann@example.test');
        $state = fn (string $id) => self::item($this->getJson('/connections/offer/data')->json('list'), $id)['state'];
        $this->actingAs($ann)->putJson('/connections/offer/telegram', ['choice' => 'later', 'when' => 'tonight'])->assertOk();
        $this->putJson('/connections/offer/hue', ['choice' => 'later', 'when' => 'week'])->assertOk();
        $this->assertSame('later', $state('telegram'));
        $this->travelTo(Carbon::parse('2027-02-01 19:31:00', 'UTC'));
        $this->assertSame('open', $state('telegram'), 'The page does not name a reminder that is over.');
        $this->assertSame('later', $state('hue'));
        // The person removed the task of the reminder: no reminder comes, so the page promises none.
        DB::table('personal_tasks')->where('external_id', 'like', '%:hue')->update(['deleted_at' => now()]);
        $this->assertSame('open', $state('hue'));
    }

    // ── By voice and by the assistant ────────────────────────────────────────────────────────

    public function test_the_same_acts_by_words_spoken_or_typed(): void
    {
        $ann = $this->person('ann@example.test');
        $this->signedInAt($ann, 'google');
        $say = fn (string $words) => app(SpokenConnections::class)->handle((string) $ann->id, $words);

        $this->assertStringContainsString('Telegram', (string) $say('Remind me tomorrow to connect Telegram'));
        $choice = DB::table('connection_choices')->where('service', 'telegram')->first();
        $this->assertSame('later', $choice->choice);
        $this->assertSame('2027-02-02 09:00', Carbon::parse($choice->remind_at)->format('Y-m-d H:i'));
        $this->assertNotNull($say('remind me to set up my hue bridge at the weekend'));
        $this->assertSame('weekend', DB::table('connection_choices')->where('service', 'hue')->value('when_word'));
        $this->assertNotNull($say('Please do not offer Sonos again'));
        $this->assertSame('no', DB::table('connection_choices')->where('service', 'sonos')->value('choice'));

        $list = (string) $say('What is connected?');
        $this->assertStringContainsString('Google', $list);
        $this->assertStringContainsString('Telegram', $list);
        $this->assertStringContainsString('Sonos', $list);

        $this->assertNotNull($say('offer Sonos again'));
        $this->assertSame(0, DB::table('connection_choices')->where('service', 'sonos')->count());

        // Words for something else go on to the next command.
        // "Show ... again" with no answer to take back is for something else, for example a page.
        foreach (['show me the media again', 'remind me tomorrow to connect the garden hose', 'remind me to call Ann tomorrow', 'do not offer my shoes again', 'connect my facebook page', 'what is the weather'] as $words) {
            $this->assertNull($say($words), $words);
        }
        $this->assertSame(2, DB::table('connection_choices')->count());

        // The spoken commands take the words before the tasks do, and "connect Telegram" still opens the guide.
        $voice = app(VoiceCommands::class);
        $this->assertNotNull($voice->handle((string) $ann->id, 'remind me next week to connect Roku'));
        $this->assertSame('connections', $voice->by);
        $this->assertSame('week', DB::table('connection_choices')->where('service', 'roku')->value('when_word'));
        $voice->handle((string) $ann->id, 'connect my facebook page');
        $this->assertSame('connect', $voice->by);
    }

    public function test_the_assistant_has_one_tool_for_the_list(): void
    {
        $tool = ToolCatalog::find('cnl_connections');
        $this->assertNotNull($tool);
        $this->assertSame('W', $tool['class']);
        $this->assertTrue(AssistantTools::has('cnl_connections'));
        $this->assertNotEmpty(ToolCatalog::phrases('cnl_connections'));

        $ann = $this->person('ann@example.test');
        $spoken = app(SpokenConnections::class);
        $this->assertStringContainsString('Nothing is connected yet', $spoken->tool((string) $ann->id, ['text' => 'What is connected?'])['text']);
        $spoken->tool((string) $ann->id, ['action' => 'later', 'service' => 'Telegram bot', 'when' => 'date', 'date' => '2027-02-10']);
        $this->assertSame('2027-02-10 09:00', Carbon::parse(DB::table('connection_choices')->where('service', 'telegram')->value('remind_at'))->format('Y-m-d H:i'));
        $spoken->tool((string) $ann->id, ['action' => 'no', 'service' => 'telegram']);
        $this->assertSame('no', DB::table('connection_choices')->where('service', 'telegram')->value('choice'));
        $this->assertSame(0, DB::table('connection_choices')->where('service', '!=', 'telegram')->count());
        $this->assertStringContainsString('which connection', $spoken->tool((string) $ann->id, ['action' => 'no', 'service' => 'my shoes'])['text']);
        // A person who is not the owner of the box cannot put a service of the box off.
        $this->assertStringNotContainsString('remind', $spoken->tool((string) $ann->id, ['action' => 'later', 'service' => 'zabbix', 'when' => 'tomorrow'])['text']);
        $this->assertSame(0, DB::table('connection_choices')->where('service', 'zabbix')->count());
    }
}
