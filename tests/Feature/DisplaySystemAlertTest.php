<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupRequests;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Services\Notifier\NotifierJoinSettings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work row W-0555: a system event reaches the alerts of the display.
 *
 * A backup the owner asked for that ends with no problem, and a backup that fails, each show as
 * an alert in the queue the display reads (/display/shell/alerts), for the owner of the box only.
 * A backup the schedule made says nothing when it is good.
 *
 * Runs on the sqlite fixture connection. The backups are folders in a temporary directory.
 */
class DisplaySystemAlertTest extends TestCase
{
    private string $root;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'users', 'backup_events', 'backup_targets'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_02_130000_create_dock_states_table', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_14_140000_create_display_pins_table',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_14_170000_create_backup_delivery_tables',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->root = sys_get_temp_dir().'/w0555-'.Str::random(8);
        File::ensureDirectoryExists($this->root);
        config(['backup.root' => $this->root, 'backup.people_dir' => $this->root.'/people', 'assistant.endpoint' => null, 'assistant.model' => null]);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Cache::flush();
        Queue::fake();
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        $this->owner = $this->person('owner@example.test', true);
        $this->other = $this->person('other@example.test', false);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        parent::tearDown();
    }

    private function person(string $email, bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator,
            'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)]);

        return User::query()->findOrFail($id);
    }

    /** @return list<array<string, mixed>> the alerts the display of one person shows now */
    private function shown(User $u): array
    {
        return $this->actingAs($u)->withSession(['kiosk' => true, 'display' => ['device' => 'living-room']])
            ->getJson('/display/shell/alerts')->assertOk()->json('alerts');
    }

    public function test_a_finished_backup_the_owner_asked_for_shows_on_the_display(): void
    {
        $requests = app(BackupRequests::class);
        // The owner selects "Back up now": one waiting row. The backup command finds that row.
        $this->assertNull($requests->make(true));
        $request = (string) DB::table('backup_events')->where('action', 'make')->value('id');
        $event = $requests->running($request);
        $this->assertSame($request, $event);
        $requests->finished($event, '20270104T120000Z', 2048, [], true);

        $alerts = $this->shown($this->owner);
        $this->assertSame(['The backup finished'], array_column($alerts, 'title'));
        $this->assertSame('info', $alerts[0]['level']);
        $this->assertSame('banner', $alerts[0]['presentation']);
        $this->assertSame('backup', $alerts[0]['source']);
        $this->assertStringContainsString('The people backup you asked for is complete', (string) $alerts[0]['body']);
        // Nobody else reads it. The same backup reported again shows nothing more.
        $this->assertSame([], $this->shown($this->other));
        $requests->finished($event, '20270104T120000Z', 2048, [], true);
        $this->assertSame(1, DB::table('display_alerts')->count());
        // Good news wakes no phone and makes no notifier signal.
        $this->assertSame(0, DB::table('notifier_signals')->count());

        // The owner dismisses it. It leaves the queue and stays in the history.
        $this->actingAs($this->owner)->withSession(['kiosk' => true, 'display' => ['device' => 'living-room']])
            ->postJson('/display/shell/alerts/'.$alerts[0]['id'].'/dismiss')->assertOk();
        $this->assertSame([], $this->shown($this->owner));
        $history = $this->getJson('/display/shell/alerts/history')->assertOk()->json('alerts');
        $this->assertSame(['The backup finished'], array_column($history, 'title'));
        $this->assertNotNull($history[0]['dismissed_at']);
    }

    public function test_a_good_backup_of_the_schedule_shows_nothing(): void
    {
        $requests = app(BackupRequests::class);
        // No request row: the schedule started it.
        $requests->finished($requests->running(null), '20270104T110000Z', 2048, []);
        $this->assertSame([], $this->shown($this->owner));
        $this->assertSame(0, DB::table('display_alerts')->count());
    }

    public function test_a_failed_backup_shows_on_the_display_as_a_warning(): void
    {
        $requests = app(BackupRequests::class);
        $requests->finished($requests->running(null), '20270104T110000Z', 0, ['The disk is full.'], true);

        $alerts = $this->shown($this->owner);
        $this->assertSame(['A backup failed'], array_column($alerts, 'title'));
        $this->assertSame('warning', $alerts[0]['level']);
        $this->assertSame('notifier', $alerts[0]['source']);
        $this->assertStringNotContainsString('disk is full', (string) $alerts[0]['body']);
        $this->assertSame([], $this->shown($this->other));
    }

    public function test_the_backup_command_says_whether_the_owner_asked(): void
    {
        $command = (string) file_get_contents(base_path('app/Console/Commands/BackupPeopleCommand.php'));
        $this->assertStringContainsString("\$asked = \$event !== null && \$event === (string) \$this->option('request');", $command);
        $this->assertStringContainsString('$problems, $asked);', $command);
        // The two sentences a person reads are in the English catalogue.
        $catalogue = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('The backup finished', $catalogue);
        $this->assertArrayHasKey(':What you asked for is complete and passed its check.', $catalogue);
    }
}
