<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The phone app (W-0548): a device subscribes and unsubscribes, a notification goes only to the
 * devices of the person it is for, quiet hours hold what is not urgent, a call rings at once, the
 * private push key is sealed and never returned, and sign-out or removing a device ends its
 * notifications. Runs on the sqlite fixture connection with a minimal users table. The sender is
 * replaced by one that records what it was given, so no test reaches a push service.
 */
class PhoneAppTest extends TestCase
{
    /** The stand-in sender. It records every send. */
    private WebPushService $sender;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'device_pairings', 'social_memberships', 'social_spaces', 'jurisdictions', 'users'] as $table) {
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
        // The smallest form of three tables the notification code reads.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->string('title');
        });
        Schema::create('social_memberships', function ($t) {
            $t->uuid('space_id');
            $t->uuid('user_id');
            $t->uuid('block_user_id')->nullable();
            $t->timestampTz('deleted_at')->nullable();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials',
            '2026_12_17_120000_create_device_pairings', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->sender = new class extends WebPushService
        {
            /** @var list<array{endpoint: string, payload: array}> */
            public array $sent = [];

            public function send(array $subscription, array $payload): string
            {
                $this->sent[] = ['endpoint' => (string) ($subscription['endpoint'] ?? ''), 'payload' => $payload];

                return 'accepted';
            }
        };
        $this->app->instance(WebPushService::class, $this->sender);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** What a browser sends when it subscribes: an address at a known push service and two keys of the right form. */
    private function browser(): array
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.Str::uuid(), 'keys' => ['p256dh' => $b64("\x04".random_bytes(64)), 'auth' => $b64(random_bytes(16))]];
    }

    /** The person turns notifications on for one device. Returns the device id and its address. */
    private function subscribeAs(User $u): array
    {
        $browser = $this->browser();
        $id = (string) $this->actingAs($u)->postJson('/app-notifications/subscriptions', $browser)->assertOk()->json('id');

        return ['id' => $id, 'endpoint' => $browser['endpoint']];
    }

    private function outbox(): AppNotificationService
    {
        return app(AppNotificationService::class);
    }

    /** A private room with these members. Returns the room id. */
    private function roomOf(User ...$members): string
    {
        $space = (string) Str::uuid();
        DB::table('social_spaces')->insert(['id' => $space, 'title' => 'Family']);
        foreach ($members as $m) {
            DB::table('social_memberships')->insert(['space_id' => $space, 'user_id' => $m->id]);
        }

        return $space;
    }

    public function test_a_device_subscribes_is_listed_without_its_address_and_unsubscribes(): void
    {
        $this->postJson('/app-notifications/subscriptions', $this->browser())->assertStatus(401);
        $this->getJson('/settings/notifications/data')->assertStatus(401);

        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14; Pixel) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36');
        $device = $this->subscribeAs($ann);

        $row = DB::table('web_push_subscriptions')->find($device['id']);
        $this->assertSame([(string) $ann->id, 'Android phone', null], [$row->user_id, $row->device_name, $row->device_pairing_id]);
        // The address and the browser keys are stored sealed.
        $this->assertStringNotContainsString('fcm.googleapis.com', $row->subscription);

        $list = $this->actingAs($ann)->getJson('/settings/notifications/data')->assertOk()
            ->assertJsonCount(1, 'devices')->assertJsonPath('devices.0.id', $device['id'])->assertJsonPath('devices.0.name', 'Android phone');
        $this->assertStringNotContainsString($device['endpoint'], $list->getContent());
        $this->actingAs($ann)->get('/settings/notifications')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/Notifications')->has('devices', 1)->has('settings')->has('push_key'));
        // The Interfaces page lists the same device.
        $this->actingAs($ann)->getJson('/settings/interfaces/list')->assertOk()->assertJsonPath('notify_devices.0.id', $device['id']);

        // Another person does not see it and cannot remove it.
        $this->actingAs($bo)->getJson('/settings/notifications/data')->assertOk()->assertJsonCount(0, 'devices');
        $this->actingAs($bo)->deleteJson('/settings/notifications/devices/'.$device['id'])->assertStatus(404);
        $this->assertTrue(DB::table('web_push_subscriptions')->where('id', $device['id'])->exists());

        // The person removes it. Nothing is sent to it after that.
        $this->actingAs($ann)->deleteJson('/settings/notifications/devices/'.$device['id'])->assertOk()->assertJsonCount(0, 'devices');
        $this->assertFalse(DB::table('web_push_subscriptions')->where('id', $device['id'])->exists());
        $this->assertSame(0, $this->outbox()->toPerson((string) $ann->id, 'messages', 'after-removal', ['path' => '/civic/rooms']));
        $this->assertSame([], $this->sender->sent);
    }

    public function test_a_notification_goes_only_to_the_devices_of_the_person_it_is_for(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $phone = $this->subscribeAs($ann);
        $tablet = $this->subscribeAs($ann);
        $other = $this->subscribeAs($bo);

        $this->assertSame(2, $this->outbox()->toPerson((string) $ann->id, 'messages', 'message-1', ['path' => '/civic/rooms']));

        $reached = array_column($this->sender->sent, 'endpoint');
        sort($reached);
        $expected = [$phone['endpoint'], $tablet['endpoint']];
        sort($expected);
        $this->assertSame($expected, $reached);
        $this->assertNotContains($other['endpoint'], $reached);
        $this->assertSame('/civic/rooms', $this->sender->sent[0]['payload']['url']);
        // A path that leaves this box is replaced by a page of this box.
        $this->outbox()->toPerson((string) $ann->id, 'messages', 'message-2', ['path' => '//elsewhere.example/x']);
        $this->assertSame('/civic/rooms', end($this->sender->sent)['payload']['url']);
        // The same event is not sent twice.
        $before = count($this->sender->sent);
        $this->outbox()->toPerson((string) $ann->id, 'messages', 'message-1', ['path' => '/civic/rooms']);
        $this->assertCount($before, $this->sender->sent);
        // No outbox row belongs to the other person's device.
        $this->assertSame(0, DB::table('web_push_deliveries')->where('subscription_id', $other['id'])->count());
    }

    public function test_quiet_hours_hold_a_message_and_let_a_call_through(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $space = $this->roomOf($ann, $bo);
        $phone = $this->subscribeAs($bo);

        $this->actingAs($bo)->putJson('/settings/notifications', ['messages' => true, 'calls' => true, 'reminders' => true, 'quiet_on' => true, 'quiet_from' => '22:00', 'quiet_until' => '07:00'])
            ->assertOk()->assertJsonPath('settings.quiet_on', true)->assertJsonPath('settings.quiet_until', '07:00');

        $this->travelTo(Carbon::parse('2026-12-20 23:00:00', 'UTC'));
        $this->outbox()->toPerson((string) $bo->id, 'messages', 'late-message', ['path' => '/civic/rooms']);
        $this->assertSame([], $this->sender->sent, 'a message waits during quiet hours');
        $held = DB::table('web_push_deliveries')->where('subscription_id', $phone['id'])->first();
        $this->assertSame('2026-12-21 07:00:00', Carbon::parse($held->available_at)->utc()->format('Y-m-d H:i:s'));

        // A call is urgent. It rings during quiet hours and opens the room.
        $this->outbox()->incomingCall((string) $ann->id, $space);
        $this->assertCount(1, $this->sender->sent);
        $call = $this->sender->sent[0]['payload'];
        $this->assertSame(['call', true, '/civic/rooms/'.$space.'?call=1'], [$call['kind'], $call['urgent'], $call['url']]);
        $this->assertStringContainsString('Family', $call['body']);

        // Quiet hours end. The held message is sent.
        $this->travelTo(Carbon::parse('2026-12-21 07:01:00', 'UTC'));
        $this->outbox()->deliverBatch($this->sender);
        $this->assertCount(2, $this->sender->sent);
        $this->assertSame('/civic/rooms', $this->sender->sent[1]['payload']['url']);

        // The window is read in the person's own time zone, and a daytime window does not wrap.
        $this->assertNull(NotificationSettings::quietEnd(Carbon::parse('2026-12-20 12:00:00', 'UTC'), '22:00', '07:00', 'UTC'));
        $this->assertSame('2026-12-20 06:00:00', NotificationSettings::quietEnd(Carbon::parse('2026-12-20 05:30:00', 'UTC'), '22:00', '07:00', 'Europe/Warsaw')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-20 14:00:00', NotificationSettings::quietEnd(Carbon::parse('2026-12-20 13:10:00', 'UTC'), '13:00', '14:00', 'UTC')->format('Y-m-d H:i:s'));
        $this->assertNull(NotificationSettings::quietEnd(Carbon::parse('2026-12-20 14:00:00', 'UTC'), '13:00', '14:00', 'UTC'));
    }

    public function test_a_person_switches_a_kind_off_and_bad_choices_are_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $space = $this->roomOf($ann, $bo);
        $this->subscribeAs($bo);

        $choices = ['messages' => true, 'calls' => false, 'reminders' => true, 'quiet_on' => false, 'quiet_from' => '22:00', 'quiet_until' => '07:00'];
        // The subscribe helper signed a person in. A guest request needs the guard cleared first.
        $this->app['auth']->forgetGuards();
        $this->putJson('/settings/notifications', $choices)->assertStatus(401);
        $this->actingAs($bo)->putJson('/settings/notifications', ['quiet_from' => '25:00'] + $choices)->assertStatus(422);
        $this->actingAs($bo)->putJson('/settings/notifications', ['quiet_on' => true, 'quiet_from' => '08:00', 'quiet_until' => '08:00'] + $choices)->assertStatus(422);
        $this->actingAs($bo)->putJson('/settings/notifications', $choices)->assertOk()->assertJsonPath('settings.calls', false);
        // Another person keeps the defaults.
        $this->actingAs($ann)->getJson('/settings/notifications/data')->assertOk()->assertJsonPath('settings.calls', true);

        $this->outbox()->incomingCall((string) $ann->id, $space);
        $this->assertSame([], $this->sender->sent, 'calls are switched off');
        $this->outbox()->toPerson((string) $bo->id, 'messages', 'still-on', ['path' => '/civic/rooms']);
        $this->assertCount(1, $this->sender->sent);
    }

    public function test_only_a_member_rings_a_room_and_a_room_rings_once_a_minute(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $space = $this->roomOf($ann, $bo);
        $annPhone = $this->subscribeAs($ann);
        $boPhone = $this->subscribeAs($bo);
        $this->subscribeAs($cy);

        // The subscribe helper signed a person in. A guest request needs the guard cleared first.
        $this->app['auth']->forgetGuards();
        $this->postJson('/app-notifications/ring', ['space' => $space])->assertStatus(401);
        $this->actingAs($cy)->postJson('/app-notifications/ring', ['space' => $space])->assertStatus(403);
        $this->assertSame([], $this->sender->sent);

        $this->actingAs($ann)->postJson('/app-notifications/ring', ['space' => $space])->assertOk()->assertJsonPath('rang', true);
        // The caller's own phone and the outsider's phone stay silent.
        $this->assertSame([$boPhone['endpoint']], array_column($this->sender->sent, 'endpoint'));
        $this->assertNotSame($annPhone['endpoint'], $this->sender->sent[0]['endpoint']);
        $this->assertSame('Incoming call', $this->sender->sent[0]['payload']['title']);

        $this->actingAs($ann)->postJson('/app-notifications/ring', ['space' => $space])->assertOk()->assertJsonPath('rang', false);
        $this->assertCount(1, $this->sender->sent);
    }

    public function test_the_badge_counts_what_arrived_since_the_app_was_opened(): void
    {
        $ann = $this->person('ann@example.test');
        $this->subscribeAs($ann);
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));

        $this->outbox()->toPerson((string) $ann->id, 'messages', 'one', ['path' => '/civic/rooms']);
        $this->outbox()->toPerson((string) $ann->id, 'messages', 'two', ['path' => '/civic/rooms']);
        $this->assertSame([1, 2], array_map(fn ($s) => $s['payload']['badge'], $this->sender->sent));
        $this->actingAs($ann)->getJson('/settings/notifications/data')->assertOk()->assertJsonPath('badge', 2);

        $this->travelTo(Carbon::parse('2026-12-20 10:05:00', 'UTC'));
        $this->postJson('/app-notifications/seen')->assertOk()->assertJsonPath('badge', 0);
        $this->getJson('/settings/notifications/data')->assertOk()->assertJsonPath('badge', 0);

        $this->travelTo(Carbon::parse('2026-12-20 10:10:00', 'UTC'));
        $this->outbox()->toPerson((string) $ann->id, 'messages', 'three', ['path' => '/civic/rooms']);
        $this->assertSame(1, end($this->sender->sent)['payload']['badge']);
    }

    public function test_a_task_reminder_is_sent_once_and_only_for_an_open_task(): void
    {
        $ann = $this->person('ann@example.test');
        $phone = $this->subscribeAs($ann);
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $task = fn (string $title, string $status, Carbon $at) => DB::table('personal_tasks')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $ann->id, 'title' => $title, 'status' => $status, 'remind_at' => $at, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $task('Call the school', 'open', now()->subMinutes(2));
        $task('Already done', 'done', now()->subMinutes(2));
        $task('Later today', 'open', now()->addHours(3));
        $task('Long ago', 'open', now()->subDays(2));

        $this->outbox()->prepareTaskReminders();
        $this->outbox()->prepareTaskReminders();
        $this->outbox()->deliverBatch($this->sender);

        $this->assertCount(1, $this->sender->sent);
        $this->assertSame([$phone['endpoint'], 'Call the school', '/workspace/tasks?task='.DB::table('personal_tasks')->where('title', 'Call the school')->value('id')], [$this->sender->sent[0]['endpoint'], $this->sender->sent[0]['payload']['body'], $this->sender->sent[0]['payload']['url']]);
    }

    public function test_the_private_push_key_is_sealed_in_the_vault_and_never_returned(): void
    {
        $ann = $this->person('ann@example.test');
        $this->subscribeAs($ann);
        // The real key code runs here: the stand-in only replaces the sending.
        $keys = $this->sender->keys();
        $this->assertNotSame('', $keys['privateKey']);
        $this->assertSame($keys, $this->sender->keys(), 'the key pair is made once');

        $row = DB::table('web_push_keys')->first();
        $this->assertSame('', $row->private_key);
        $this->assertStringStartsWith('v2.', $row->sealed_key);
        $this->assertStringNotContainsString($keys['privateKey'], json_encode($row));
        $this->assertSame(1, DB::table('credential_owner_keys')->where('owner_type', 'node')->count());

        // Every answer a person can ask for holds the public key only.
        foreach (['/settings/notifications/data', '/settings/interfaces/list'] as $path) {
            $this->assertStringNotContainsString($keys['privateKey'], $this->actingAs($ann)->getJson($path)->assertOk()->getContent());
        }
        $this->actingAs($ann)->getJson('/settings/notifications/data')->assertJsonPath('push_key', $keys['publicKey']);
        $saved = $this->actingAs($ann)->putJson('/settings/notifications', ['messages' => true, 'calls' => true, 'reminders' => true, 'quiet_on' => false, 'quiet_from' => '22:00', 'quiet_until' => '07:00'])->assertOk();
        $this->assertStringNotContainsString($keys['privateKey'], $saved->getContent());

        // A key stored by the first scheme moves into the vault the first time it is read.
        DB::table('web_push_keys')->delete();
        DB::table('web_push_keys')->insert(['id' => 1, 'public_key' => 'old-public', 'private_key' => Crypt::encryptString('old-private')]);
        $this->assertSame(['old-public', 'old-private'], [$this->sender->keys()['publicKey'], $this->sender->keys()['privateKey']]);
        $moved = DB::table('web_push_keys')->first();
        $this->assertSame('', $moved->private_key);
        $this->assertStringStartsWith('v2.', $moved->sealed_key);
        $this->assertSame('old-private', $this->sender->keys()['privateKey']);
    }

    public function test_signing_out_removes_the_subscription_of_that_device_only(): void
    {
        $ann = $this->person('ann@example.test');
        $here = $this->subscribeAs($ann);
        // The same request names the session that subscribed, as a browser's cookie does.
        $session = $this->app['session']->getId();
        // A second device of the same person, signed in elsewhere.
        $elsewhere = (array) DB::table('web_push_subscriptions')->find($here['id']);
        $elsewhere['id'] = (string) Str::uuid();
        $elsewhere['endpoint_hash'] = hash('sha256', 'another-device');
        $elsewhere['session_hash'] = hash('sha256', 'another-session');
        DB::table('web_push_subscriptions')->insert($elsewhere);

        $this->withCookie(config('session.cookie'), $session);
        $this->post('/logout')->assertRedirect('/');

        $this->assertFalse(DB::table('web_push_subscriptions')->where('id', $here['id'])->exists());
        $this->assertTrue(DB::table('web_push_subscriptions')->where('id', $elsewhere['id'])->exists());
    }

    public function test_removing_a_paired_device_removes_its_subscription(): void
    {
        $ann = $this->person('ann@example.test');
        $keyId = (string) Str::uuid();
        $pairing = (string) Str::uuid();
        DB::table('device_pairings')->insert([
            'id' => $pairing, 'user_id' => $ann->id, 'name' => 'Hall tablet', 'kind' => 'phone', 'code_hash' => hash('sha256', 'c'), 'poll_hash' => hash('sha256', 'p'),
            'status' => 'paired', 'allowed' => 'display', 'api_key_id' => $keyId, 'expires_at' => now()->addMinutes(10), 'approved_at' => now(), 'paired_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // The paired device's own key opened this session, so its subscription belongs to the pairing.
        $paired = $this->withSession(['kiosk_key' => $keyId])->subscribeAs($ann);
        $row = DB::table('web_push_subscriptions')->find($paired['id']);
        $this->assertSame([$pairing, 'Hall tablet'], [$row->device_pairing_id, $row->device_name]);
        $this->flushSession();
        $own = $this->subscribeAs($ann);
        $this->assertNull(DB::table('web_push_subscriptions')->where('id', $own['id'])->value('device_pairing_id'));

        $this->actingAs($ann)->deleteJson('/settings/interfaces/devices/'.$pairing)->assertOk()->assertJsonCount(1, 'notify_devices');

        $this->assertFalse(DB::table('web_push_subscriptions')->where('id', $paired['id'])->exists());
        $this->assertTrue(DB::table('web_push_subscriptions')->where('id', $own['id'])->exists());
    }

    public function test_text_shared_from_another_app_opens_the_share_page_and_writes_nothing(): void
    {
        $this->get('/share-in?text=hello')->assertRedirect();

        $ann = $this->person('ann@example.test');
        $this->actingAs($ann)->get('/share-in?title=Recipe&text=Two+eggs&url=https%3A%2F%2Fexample.test%2Fr')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/ShareIn')
                ->where('shared.title', 'Recipe')->where('shared.text', 'Two eggs')->where('shared.url', 'https://example.test/r'));
        // Opening the page writes nothing. The person's tasks, the outbox and the settings stay empty.
        $this->assertSame([0, 0, 0], [DB::table('personal_tasks')->count(), DB::table('web_push_deliveries')->count(), DB::table('notification_settings')->count()]);
    }
}
