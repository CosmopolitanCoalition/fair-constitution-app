<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Leak tests (W-0609): notifications.
 *
 * The reminder of a private task goes to the devices of its owner and to no other device. The
 * waiting list of notifications holds ids only. A waiting row that is moved to another person's
 * device builds no notification.
 *
 * The sender is replaced by one that records what it was given, so no test reaches a push service.
 */
class LeakTestNotificationsTest extends LeakTestWorld
{
    /** The stand-in sender. It records every send. */
    private WebPushService $sender;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'device_pairings', 'social_memberships', 'social_spaces', 'jurisdictions'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->makeUsersTable();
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
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials',
            '2026_12_17_120000_create_device_pairings', '2026_09_21_100000_create_web_push_tables',
            '2026_12_19_120000_phone_app_notifications',
        ]);
        NotificationSettings::reset();
        WebPushService::reset();
        $this->quietMiddleware();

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

    /** The person turns notifications on for one device. Returns the device id and its address. */
    private function phoneOf(User $u): array
    {
        $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $browser = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/'.Str::uuid(), 'keys' => ['p256dh' => $b64("\x04".random_bytes(64)), 'auth' => $b64(random_bytes(16))]];
        $id = (string) $this->actingAs($u)->postJson('/app-notifications/subscriptions', $browser)->assertOk()->json('id');

        return ['id' => $id, 'endpoint' => $browser['endpoint']];
    }

    public function test_the_reminder_of_a_private_task_reaches_its_owner_only(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $annPhone = $this->phoneOf($ann);
        $boPhone = $this->phoneOf($bo);
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        // Ann's private task became due two minutes ago.
        $items = $this->plant($ann, ['task'], ['remind_at' => now()->subMinutes(2)]);
        $task = $items['task'];

        $outbox = app(AppNotificationService::class);
        $outbox->prepareTaskReminders();

        // The waiting list holds the id of the task. It holds no title and no word, and no row for Bo's device.
        $waiting = DB::table('web_push_deliveries')->get();
        $this->assertCount(1, $waiting);
        $this->assertSame($annPhone['id'], (string) $waiting[0]->subscription_id);
        $this->assertNoLeak($items, $waiting->all(), 'the waiting list of notifications');

        // A waiting row moved to Bo's device builds nothing: the task is not his.
        $boDevice = DB::table('web_push_subscriptions')->where('id', $boPhone['id'])->first();
        $this->assertNotNull($boDevice);
        $this->assertNull($outbox->payload($waiting[0], $boDevice), 'A reminder of another person\'s task builds no notification.');

        $outbox->deliverBatch($this->sender);

        // One notification left the node. It went to Ann's phone, with the title of her task.
        $this->assertCount(1, $this->sender->sent);
        $this->assertSame($annPhone['endpoint'], $this->sender->sent[0]['endpoint']);
        $this->assertShown($task, $this->sender->sent[0]['payload'], 'the reminder on her own phone');
        foreach ($this->sender->sent as $sent) {
            if ($sent['endpoint'] !== $annPhone['endpoint']) {
                $this->assertNoLeak($items, $sent['payload'], 'a notification on another person\'s device');
            }
        }
        $this->assertNotContains($boPhone['endpoint'], array_column($this->sender->sent, 'endpoint'));

        // What Bo reads about notifications holds nothing of it.
        $this->assertNoLeak($items, $this->actingAs($bo)->getJson('/settings/notifications/data')->assertOk(), 'the notification settings of Bo');

        // A notification made for Bo by another part of the application carries a fixed sentence and a page, no content.
        $outbox->toPerson((string) $bo->id, 'messages', 'leak-test-message', ['path' => '/civic/rooms']);
        $toBo = array_values(array_filter($this->sender->sent, fn ($s) => $s['endpoint'] === $boPhone['endpoint']));
        $this->assertCount(1, $toBo);
        $this->assertNoLeak($items, $toBo[0]['payload'], 'a message notification on Bo\'s phone');
    }
}
