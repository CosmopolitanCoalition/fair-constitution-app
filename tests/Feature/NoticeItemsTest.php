<?php

namespace Tests\Feature;

use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\CivicSignals;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0919: a notice opens its item, not a list.
 *
 * The phone notice of a task reminder carries the address of that task. The phone notice of a civic
 * deadline carries the address of the act the deadline belongs to. A signal of the one notifier
 * carries the address its source gives (the civic signals of W-0918 give the item). The service
 * worker keeps each address on this node (tests/js/noticeItems.test.mjs).
 *
 * Runs on the sqlite fixture connection with the smallest form of each table.
 */
class NoticeItemsTest extends TestCase
{
    private string $uid;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'users', 'clocks', 'clock_timers',
            'residency_confirmations', 'emergency_powers', 'vacancies'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('timezone')->default('UTC');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('clocks', function ($t) {
            $t->string('id')->primary();
            $t->string('name');
        });
        Schema::create('clock_timers', function ($t) {
            $t->uuid('id')->primary();
            $t->string('clock_id');
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('subject_type');
            $t->uuid('subject_id')->nullable();
            $t->timestampTz('armed_at')->nullable();
            $t->timestampTz('fires_at')->nullable();
            $t->string('state');
            $t->json('payload')->nullable();
            $t->json('override_value')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });
        foreach (['emergency_powers', 'vacancies'] as $table) {
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('legislature_id');
            });
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        NotificationSettings::reset();
        WebPushService::reset();
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        $this->uid = (string) Str::uuid();
        DB::table('users')->insert(['id' => $this->uid, 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        NotificationSettings::reset();
        WebPushService::reset();
        parent::tearDown();
    }

    private function device(?string $place = null): object
    {
        return (object) ['user_id' => $this->uid, 'clocks' => true, 'invitations' => true, 'messages' => true, 'clock_jurisdiction_id' => $place];
    }

    public function test_a_task_reminder_opens_that_task(): void
    {
        $task = (string) Str::uuid();
        DB::table('personal_tasks')->insert(['id' => $task, 'user_id' => $this->uid, 'title' => 'Call the school', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $delivery = (object) ['category' => 'reminders', 'event_key' => 'task:'.$task, 'context' => json_encode(['task_id' => $task])];
        $payload = app(AppNotificationService::class)->payload($delivery, $this->device());
        $this->assertSame('/workspace/tasks?task='.$task, $payload['url']);
        $this->assertSame('Call the school', $payload['body']);
        // The task page opens the row the address names.
        $page = (string) file_get_contents(resource_path('js/Pages/Personal/Tasks.vue'));
        $this->assertStringContainsString("itemFromAddress(usePage().url, 'task')", $page);
        $this->assertStringContainsString('data-task-in-front', $page);
    }

    public function test_a_civic_deadline_opens_the_act_it_belongs_to(): void
    {
        $place = (string) Str::uuid();
        DB::table('residency_confirmations')->insert(['user_id' => $this->uid, 'jurisdiction_id' => $place]);
        DB::table('clocks')->insert([['id' => 'CLK-01', 'name' => 'Term end'], ['id' => 'CLK-03', 'name' => 'Emergency power end'],
            ['id' => 'CLK-04', 'name' => 'Vacancy backstop'], ['id' => 'CLK-18', 'name' => 'Finalist cutoff'], ['id' => 'CLK-22', 'name' => 'Stipend']]);
        $leg = (string) Str::uuid();
        $power = (string) Str::uuid();
        $vacancy = (string) Str::uuid();
        $election = (string) Str::uuid();
        DB::table('emergency_powers')->insert(['id' => $power, 'legislature_id' => $leg]);
        DB::table('vacancies')->insert(['id' => $vacancy, 'legislature_id' => $leg]);
        $cases = [
            ['CLK-01', 'legislature', $leg, '/legislatures/'.$leg],
            ['CLK-03', 'emergency_power', $power, '/legislatures/'.$leg.'/emergency-powers'],
            ['CLK-04', 'vacancy', $vacancy, '/legislatures/'.$leg],
            ['CLK-18', 'election', $election, '/elections/'.$election],
            ['CLK-22', 'jurisdiction', $place, '/economy/stipend'],
            // A subject with no page of its own opens the clocks page on that clock.
            ['CLK-01', 'something_else', (string) Str::uuid(), '/system/clocks?clock=CLK-01'],
        ];
        foreach ($cases as [$clock, $type, $subject, $want]) {
            $timer = (string) Str::uuid();
            $fires = now()->addMinutes(30);
            DB::table('clock_timers')->insert(['id' => $timer, 'clock_id' => $clock, 'jurisdiction_id' => $place, 'subject_type' => $type, 'subject_id' => $subject,
                'armed_at' => now(), 'fires_at' => $fires, 'state' => 'armed']);
            $delivery = (object) ['category' => 'clocks', 'event_key' => 'clock:'.$timer,
                'context' => json_encode(['timer_id' => $timer, 'fires_at' => $fires->toIso8601String()])];
            $payload = app(AppNotificationService::class)->payload($delivery, $this->device($place));
            $this->assertNotNull($payload, "$clock $type");
            $this->assertSame($want, $payload['url'], "$clock $type");
        }
        $page = (string) file_get_contents(resource_path('js/Pages/System/Clocks.vue'));
        $this->assertStringContainsString("get('clock')", $page);
        $this->assertStringContainsString('data-clock-in-front', $page);
    }

    public function test_a_notifier_signal_carries_the_address_of_its_item_and_never_another_site(): void
    {
        $this->assertSame('/cases/'.($id = (string) Str::uuid()), Notifier::localPath('/cases/'.$id));
        foreach (['//evil.example.test/x', 'https://evil.example.test/', '/a/../b', '\\\\evil', ''] as $bad) {
            $this->assertNull(Notifier::localPath($bad), $bad);
        }
        // The phone payload of a signal opens its item (W-0916 and W-0918 give the item address).
        $push = (string) file_get_contents(app_path('Services/Notifier/NotifierPush.php'));
        $this->assertStringContainsString("'url' => \$open ?? '/settings/notifier',", $push);
        $civic = (string) file_get_contents(app_path('Services/Notifier/CivicSignals.php'));
        foreach (["'/elections/'.\$e->id", "'/committees/'.\$v->body_id", "'/rooms/committee/'.\$m->id", "'/cases/'.\$c->id", "'/cases/'.\$j->case_id", "'/civic/petitions/'.\$p->id"] as $item) {
            $this->assertStringContainsString($item, $civic);
        }
        $this->assertTrue(class_exists(NotifierPush::class) && class_exists(CivicSignals::class));
    }
}
