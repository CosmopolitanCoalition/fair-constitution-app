<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupAlerts;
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
 * Work row W-0920: a failed backup tells the owner, and a direct spoken backup question.
 *
 * A failed or missed backup raises one P2 signal to the operator of the box and to nobody else.
 * "Did the backup run" is answered from the backup status by the phrase router, with no guide open.
 *
 * Runs on the sqlite fixture connection. The backups are folders in a temporary directory.
 */
class BackupAlertsTest extends TestCase
{
    private string $root;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'users', 'backup_events', 'backup_targets', 'backup_plans'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table',
            '2026_12_03_120000_create_personal_notes_table', '2026_12_03_130000_create_assistant_conversations_and_questions',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_110000_create_assistant_refusals_table',
            '2026_12_16_120000_create_assistant_tool_switches', '2026_12_14_170000_create_backup_delivery_tables', '2027_02_02_130000_create_backup_plans',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2027_01_02_140000_create_notifier_tables', '2027_01_02_190000_notifier_join'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->root = sys_get_temp_dir().'/w0920-'.Str::random(8);
        File::ensureDirectoryExists($this->root);
        config(['backup.root' => $this->root, 'backup.people_dir' => $this->root.'/people', 'assistant.endpoint' => null, 'assistant.model' => null]);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        NotifierJoinSettings::reset();
        Cache::flush();
        Queue::fake();
        $this->travelTo(Carbon::parse('2027-01-04 12:00:00', 'UTC'));
        $this->owner = $this->person('owner@example.test', true, now()->subDays(30));
        $this->other = $this->person('other@example.test', false, now()->subDays(30));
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

    private function person(string $email, bool $operator, Carbon $since): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator,
            'created_at' => $since, 'updated_at' => $since]);

        return User::query()->findOrFail($id);
    }

    /** A complete backup folder of a kind, made at a time. */
    private function backup(string $kind, Carbon $at): string
    {
        $dir = ($kind === 'people' ? $this->root.'/people' : $this->root.'/'.$kind).'/'.$at->utc()->format('Ymd\THis\Z');
        File::ensureDirectoryExists($dir);
        file_put_contents("$dir/manifest.json", json_encode(['made_at' => $at->toIso8601String(), 'files' => []]));

        return basename($dir);
    }

    /** @return list<object> the backup signals and who each reached */
    private function signals(): array
    {
        return DB::table('notifier_signals')->where('source', 'backup')->orderBy('created_at')->get()->map(function ($s) {
            $s->people = DB::table('notifier_deliveries')->where('signal_id', $s->id)->distinct()->pluck('user_id')->map(fn ($v) => (string) $v)->all();

            return $s;
        })->all();
    }

    public function test_a_failed_backup_raises_one_signal_to_the_operator_only(): void
    {
        $requests = app(BackupRequests::class);
        $event = $requests->running(null);
        $requests->finished($event, '20270104T110000Z', 0, ['The disk is full.']);
        // The same failure reported again sends nothing more.
        BackupAlerts::report('make', 'people', '20270104T110000Z');

        $signals = $this->signals();
        $this->assertCount(1, $signals);
        $this->assertSame(2, (int) $signals[0]->priority);
        $this->assertSame([(string) $this->owner->id], $signals[0]->people);
        $this->assertSame('A backup failed', $signals[0]->title);
        $this->assertStringContainsString('The people backup did not finish.', (string) $signals[0]->body);
        $this->assertStringNotContainsString('disk is full', (string) $signals[0]->body, 'The failure text stays on the Backups page.');
        $this->assertSame(BackupAlerts::OPEN, json_decode((string) $signals[0]->route, true)['open']);

        // A failed check and a failed copy are each one more signal.
        BackupAlerts::report('check', 'files', '20270104T024000Z');
        BackupAlerts::report('deliver', 'people', '20270104T110000Z');
        $this->assertCount(3, $this->signals());

        // Every backup step that can fail calls the alert.
        foreach (['app/Services/Backup/BackupRequests.php' => "BackupAlerts::report('make', 'people', \$backup)",
            'app/Services/Backup/BackupStatus.php' => "BackupAlerts::report('check', \$kind, basename(\$dir))",
            'app/Services/Backup/BackupDelivery.php' => "BackupAlerts::report('deliver', \$kind, \$backup)",
            'app/Console/Commands/BackupMatrixCommand.php' => "BackupAlerts::report('make', 'matrix', basename(\$dir))",
            'app/Console/Commands/BackupFilesCommand.php' => "BackupAlerts::report('check', 'files', basename(\$dir))"] as $file => $call) {
            $this->assertStringContainsString($call, (string) file_get_contents(base_path($file)), $file);
        }
    }

    public function test_a_missed_backup_raises_one_signal_and_a_fresh_one_raises_none(): void
    {
        // Fresh people backup: nothing. No messages or files backup: that box has none of them to back up.
        $this->backup('people', now()->subMinutes(40));
        $this->assertSame([], app(BackupAlerts::class)->missed());

        // The people backup stopped five hours ago: one signal, once.
        $this->travel(5)->hours();
        $this->assertSame(['people'], app(BackupAlerts::class)->missed());
        $this->assertSame([], app(BackupAlerts::class)->missed());
        $signals = $this->signals();
        $this->assertCount(1, $signals);
        $this->assertSame('A backup did not run', $signals[0]->title);
        $this->assertSame([(string) $this->owner->id], $signals[0]->people);

        // A nightly files backup two days old is missed too.
        $this->backup('files', now()->subDays(2));
        // The people backup was already reported, so only the files backup is new.
        $this->assertSame(['files'], app(BackupAlerts::class)->missed());
        $this->assertCount(2, $this->signals());

        // The scheduler runs the check each hour.
        $this->assertStringContainsString("app(\\App\\Services\\Backup\\BackupAlerts::class)->missed())->hourlyAt(45)", (string) file_get_contents(base_path('routes/console.php')));
    }

    public function test_a_box_with_no_people_backup_at_all_raises_one_signal(): void
    {
        $this->assertSame(['people'], app(BackupAlerts::class)->missed());
        $this->assertStringContainsString('There is no people backup yet.', (string) $this->signals()[0]->body);
    }

    public function test_a_new_plan_gives_no_notice_before_its_time_and_an_absent_drive_gives_one_a_day(): void
    {
        $this->backup('people', now()->subMinutes(20));
        $this->backup('database', now()->subDays(60));
        app(\App\Services\Backup\BackupPlans::class)->save('database', ['enabled' => true, 'every' => 'daily'], (string) $this->owner->id);
        $this->assertSame([], app(BackupAlerts::class)->missed());
        $this->travel(27)->hours();
        $this->assertContains('database', app(BackupAlerts::class)->missed());

        $before = count($this->signals());
        $this->assertNotNull(app(BackupAlerts::class)->driveAbsent('The backup drive is not attached.'));
        $this->assertNull(app(BackupAlerts::class)->driveAbsent('The backup drive is not attached.'));
        $this->assertCount($before + 1, $this->signals());
        $this->travel(1)->days();
        $this->assertNotNull(app(BackupAlerts::class)->driveAbsent('The backup drive is not attached.'));
    }

    public function test_did_the_backup_run_is_answered_by_voice_with_no_guide_open(): void
    {
        $this->backup('people', now()->subMinutes(20));
        $reply = $this->actingAs($this->owner)->postJson('/node/assistant/chat', ['message' => 'Did the backup run?', 'channel' => 'spoken'])->assertOk()->json();
        $this->assertSame('bkp_status', $reply['tool']);
        $this->assertStringContainsString('The people backup is from 2027-01-04.', (string) $reply['text']);
        $this->assertNull($reply['denied'] ?? null);
        // No guide was opened: the answer came from the tool, not from a guide run.
        $this->assertFalse(Schema::hasTable('flow_runs') && DB::table('flow_runs')->exists());

        // A failed backup is the first thing said.
        $requests = app(BackupRequests::class);
        $requests->finished($requests->running(null), '20270104T115000Z', 0, ['The disk is full.']);
        $reply = $this->actingAs($this->owner)->postJson('/node/assistant/chat', ['message' => 'did the backups run', 'channel' => 'spoken'])->assertOk()->json();
        $this->assertStringStartsWith('The last backup failed on 2027-01-04.', (string) $reply['text']);

        // Another person hears that only the owner makes and checks backups.
        $reply = $this->actingAs($this->other)->postJson('/node/assistant/chat', ['message' => 'Did the backup run?', 'channel' => 'spoken'])->assertOk()->json();
        $this->assertSame('Only the owner of this box makes and checks backups. Your own things are in them.', $reply['text']);
    }
}
