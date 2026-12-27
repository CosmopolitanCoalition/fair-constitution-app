<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupAlerts;
use App\Services\Backup\BackupDelivery;
use App\Services\Backup\BackupDrive;
use App\Services\Backup\BackupPlans;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\BackupStore;
use App\Services\Backup\FilesBackup;
use App\Services\Backup\PlacedFile;
use App\Services\Backup\PlaceWriter;
use App\Services\Backup\RestoreDrill;
use App\Services\Backup\SealedFile;
use App\Services\Backup\SpokenBackups;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rows W-0511, W-0513: the backup plan of the owner, an attached drive as the second place, old copies,
 * and the monthly restore test. The drive is a folder with the mark the drive program writes.
 * Runs on the sqlite fixture connection with throwaway folders.
 */
class BackupPlanTest extends TestCase
{
    private const DRIVE = '1234-ABCD';

    private string $tmp;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'backup_plans', 'backup_events', 'backup_targets'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->boolean('is_operator')->default(false);
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_14_170000_create_backup_delivery_tables', '2027_02_02_130000_create_backup_plans'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/bkp-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp.'/store', 0700, true);
        mkdir($this->tmp.'/view/box', 0700, true);
        file_put_contents($this->tmp.'/store/a.txt', str_repeat('hello ', 200000));
        config(['backup.root' => $this->tmp.'/backups', 'backup.people_dir' => null, 'backup.files.part_bytes' => null, 'backup.files.stores' => null, 'backup.database.plan' => null,
            'backup.drive' => ['dir' => $this->tmp.'/view', 'wish' => $this->tmp.'/wish/wish.json'], 'backup.place_max_file_bytes' => null]);
        Carbon::setTestNow('2027-02-10 12:00:00');
        $this->owner = $this->user('ann@example.test', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        (new BackupStore)->remove($this->tmp);
        parent::tearDown();
    }

    private function user(string $email, bool $operator = false, string $zone = 'UTC'): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'timezone' => $zone, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A new box asks for no backup, and PostgreSQL refuses an empty text as an id: every scheduled backup failed there (2026-12-26). */
    public function test_a_backup_nobody_asked_for_compares_no_empty_id(): void
    {
        DB::enableQueryLog();
        [$id, $asked] = app(BackupRequests::class)->starts('matrix');
        $this->assertFalse($asked);
        $this->assertSame('running', DB::table('backup_events')->where('id', $id)->value('status'));
        foreach (DB::getQueryLog() as $q) {
            if (str_contains($q['query'], '"id"')) {
                $this->assertNotContains('', array_slice($q['bindings'], -1), $q['query']);
                $this->assertStringNotContainsString('"id" != ?', $q['query']);
            }
        }
        // A run that was killed is closed by the next one.
        [$next] = app(BackupRequests::class)->starts('matrix');
        $this->assertSame('failed', DB::table('backup_events')->where('id', $id)->value('status'));
        $this->assertSame('running', DB::table('backup_events')->where('id', $next)->value('status'));
    }

    private function fileBackup(string $name): string
    {
        $dir = app(BackupStore::class)->root('files').'/'.$name;
        app(FilesBackup::class)->dump($dir, null, ['private' => $this->tmp.'/store']);

        return $dir;
    }

    /** What the drive program of the machine writes. $attached false: the drive was pulled out. */
    private function drive(bool $attached = true, string $state = 'ready'): void
    {
        $folder = app(BackupDrive::class)->folder();
        file_put_contents($this->tmp.'/view/state.json', json_encode(['at' => time(), 'drives' => $attached ? [['uuid' => self::DRIVE, 'label' => 'Big', 'format' => 'exfat', 'bytes' => 7000000000000]] : [],
            'chosen' => ['uuid' => self::DRIVE, 'folder' => $folder, 'state' => $attached ? $state : 'absent', 'free' => 5000, 'bytes' => 9000]]));
        $mark = $this->tmp.'/view/box/'.BackupDrive::MARK;
        $attached && $state === 'ready' ? file_put_contents($mark, json_encode(['uuid' => self::DRIVE, 'folder' => $folder])) : @unlink($mark);
    }

    private function chooseDrive(): void
    {
        $this->drive();
        app(BackupDelivery::class)->saveTarget((string) $this->owner->id, ['kind' => 'drive', 'destination' => self::DRIVE]);
    }

    public function test_the_owner_sets_a_plan_and_the_scheduler_follows_it(): void
    {
        $plans = app(BackupPlans::class);
        // With no choice: people and messages each hour, files each night, the whole database not at all.
        $this->assertSame(['hourly', 'hourly', 'daily', false], [$plans->get('people')['every'], $plans->get('matrix')['every'], $plans->get('files')['every'], $plans->get('database')['enabled']]);
        $this->assertFalse($plans->due('database'));
        $this->assertTrue($plans->due('files'), 'no backup is there yet');

        $this->actingAs($this->owner);
        $r = $this->postJson('/node/backups/plan', ['kind' => 'database', 'enabled' => true, 'every' => 'weekly', 'hour' => 3, 'weekday' => 0, 'keep' => 2, 'keep_days' => 60])->assertOk();
        $this->assertSame(['weekly', 3, 2, 60, true], [$r->json('plans.kinds.3.every'), $r->json('plans.kinds.3.hour'), $r->json('plans.kinds.3.keep'), $r->json('plans.kinds.3.keep_days'), $r->json('plans.kinds.3.enabled')]);
        $this->assertStringStartsWith('2027-02-14T03:20', (string) $r->json('plans.kinds.3.next'));
        $this->assertFalse($plans->due('database'), 'a plan made on Wednesday starts on Sunday, not at once');
        $this->assertSame(2, $plans->keepHere('database'));
        $this->assertSame(192, app(BackupAlerts::class)->limits()['database']);

        Carbon::setTestNow('2027-02-14 03:19:00');
        $this->assertFalse($plans->startsNow('database'));
        Carbon::setTestNow('2027-02-14 03:21:00');
        $this->assertTrue($plans->startsNow('database'));
        $this->assertTrue($plans->startsNow('database'), 'asking changes nothing: the clock asks more than once for each start');
        $plans->tried('database');
        $this->assertFalse($plans->startsNow('database'), 'a run that ends with no backup is not started again each minute');
        Carbon::setTestNow('2027-02-14 04:30:00');
        $this->assertTrue($plans->startsNow('database'));

        // Back up now starts at once, whatever the plan says.
        $this->postJson('/node/backups/plan', ['kind' => 'database', 'enabled' => false])->assertOk()->assertJsonPath('plans.kinds.3.next', null);
        $this->assertFalse($plans->startsNow('database'));
        $this->assertNull($plans->word('database'));
        $this->assertSame(['people' => 'hourly', 'files' => 'dailyAt 02:40'], \App\Http\Controllers\Personal\SettingsController::backupTimes());
        $this->postJson('/node/backups/make', ['kind' => 'database'])->assertOk()->assertJsonPath('plans.kinds.3.run.status', 'waiting');
        $this->assertTrue($plans->startsNow('database'));
        // The clock starts the command. A command that stops before its first step is not started again each minute,
        // and the run still knows that the owner asked for it.
        $plans->tried('database');
        $this->assertFalse($plans->startsNow('database'));
        [$id, $asked] = app(BackupRequests::class)->starts('database');
        $this->assertTrue($asked);
        $this->assertFalse($plans->startsNow('database'));
        $this->getJson('/node/backups/data')->assertJsonPath('plans.kinds.3.run.status', 'running');
        app(BackupRequests::class)->finished($id, '20270214T043000Z', 5, [], false, 'database');
        $this->getJson('/node/backups/data')->assertJsonPath('plans.kinds.3.run.status', 'done');

        // The people backup cannot be turned off, and only the owner sets a plan.
        $this->postJson('/node/backups/plan', ['kind' => 'people', 'enabled' => false, 'every' => 'daily'])->assertOk()->assertJsonPath('plans.kinds.0.enabled', true)->assertJsonPath('plans.kinds.0.every', 'daily');
        $this->actingAs($this->user('bo@example.test'));
        foreach (['plan' => ['kind' => 'files', 'every' => 'daily'], 'test' => [], 'drive/rest' => ['rest' => true]] as $path => $d) {
            $this->postJson('/node/backups/'.$path, $d)->assertForbidden();
        }
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('drive', null);
    }

    public function test_the_times_of_a_plan_follow_the_time_zone_of_the_owner(): void
    {
        $plans = app(BackupPlans::class);
        $rome = $this->user('cy@example.test', true, 'Europe/Rome');
        $plans->save('files', ['enabled' => true, 'every' => 'daily', 'hour' => 2], (string) $rome->id);
        $this->assertSame('2027-02-10 01:40', $plans->lastTime($plans->get('files'))->utc()->format('Y-m-d H:i'));
        $of = fn (array $p) => $plans->lastTime($p + ['kind' => 'files', 'timezone' => 'UTC', 'weekday' => 0, 'hour' => 13])->format('Y-m-d H:i');
        $this->assertSame('2027-02-10 11:40', $of(['every' => 'hourly']));
        $this->assertSame('2027-02-10 07:40', $of(['every' => 'six_hours']));
        $this->assertSame('2027-02-09 13:40', $of(['every' => 'daily']));
        $this->assertSame('2027-02-07 13:40', $of(['every' => 'weekly']));
        $this->assertSame('2027-02-01 13:40', $of(['every' => 'monthly']));
        $this->assertSame('2027-02-03 13:40', $of(['every' => 'weekly', 'weekday' => 3]));
    }

    public function test_a_backup_goes_to_one_folder_of_the_drive_and_an_absent_drive_is_refused_in_words(): void
    {
        $delivery = app(BackupDelivery::class);
        $this->actingAs($this->owner);
        // With no drive program the choice is refused, and the page says so.
        $this->postJson('/node/backups/target', ['kind' => 'drive', 'destination' => self::DRIVE])->assertStatus(422);
        $this->getJson('/node/backups/data')->assertJsonPath('drive.helper', 'missing');
        $this->drive();
        $this->postJson('/node/backups/target', ['kind' => 'drive', 'destination' => 'ffff-0000'])->assertStatus(422);
        $r = $this->postJson('/node/backups/target', ['kind' => 'drive', 'destination' => self::DRIVE])->assertOk();
        $this->assertSame(['Big', self::DRIVE, 'ready'], [$r->json('target.label'), $r->json('drive.drives.0.uuid'), $r->json('drive.chosen.state')]);
        $wish = json_decode((string) file_get_contents($this->tmp.'/wish/wish.json'), true);
        $this->assertSame([self::DRIVE, false], [$wish['uuid'], $wish['rest']]);
        $this->assertMatchesRegularExpression('/^statecraft-backups-[a-z0-9]{3,16}$/', $wish['folder']);

        $dir = $this->fileBackup('20270210T110000Z');
        $this->assertSame('done', $delivery->deliver('files')['status']);
        $there = $this->tmp.'/view/box/files/20270210T110000Z';
        $this->assertSame([], app(BackupStore::class)->check($there));
        $this->assertFileEquals("$dir/manifest.json", "$there/manifest.json");

        // It is pulled out: nothing is written, not even an empty folder, and the reason is in words.
        $this->drive(false);
        app(BackupStore::class)->remove($this->tmp.'/view/box/files');
        $this->fileBackup('20270210T113000Z');
        $out = $delivery->deliver('files');
        $this->assertSame('absent', $out['status']);
        $this->assertStringContainsString('not attached', $out['detail']);
        $this->assertDirectoryDoesNotExist($this->tmp.'/view/box/files');
        $this->assertSame('failed', DB::table('backup_events')->where('backup', '20270210T113000Z')->value('status'));
        $this->artisan('backup:deliver', ['--kind' => ['files']])->assertFailed();

        // It comes back: the same backup goes there.
        $this->drive();
        $this->assertSame('done', $delivery->deliver('files')['status']);

        // Another drive in its place, or a mark of another box, is not taken for it.
        file_put_contents($this->tmp.'/view/box/'.BackupDrive::MARK, json_encode(['uuid' => 'eeee-9999', 'folder' => app(BackupDrive::class)->folder()]));
        $this->assertNull($delivery->readable());

        // The owner lets it go, uses it again, and removes it.
        $this->drive();
        $this->postJson('/node/backups/drive/rest', ['rest' => true])->assertOk()->assertJsonPath('drive.resting', true);
        $this->assertNull($delivery->readable(), 'no new copy starts while the owner waits to unplug it');
        $this->postJson('/node/backups/drive/rest', ['rest' => false])->assertOk();
        $this->assertNotNull($delivery->readable());
        $this->deleteJson('/node/backups/target')->assertOk();
        $this->assertSame(['uuid' => null], json_decode((string) file_get_contents($this->tmp.'/wish/wish.json'), true));
    }

    public function test_a_large_file_goes_in_pieces_goes_on_after_a_stop_and_is_split_where_the_disk_needs_it(): void
    {
        $writer = app(PlaceWriter::class);
        $from = $this->tmp.'/large.bin';
        file_put_contents($from, random_bytes(1024) . str_repeat('x', 3 * $writer->pieceBytes()));
        $sha = hash_file('sha256', $from);
        $to = $this->tmp.'/place/large.bin';
        $seen = [];
        try {
            $writer->put($from, $to, $sha, function (int $at) use (&$seen) {
                $seen[] = $at;
                if (count($seen) === 3) {
                    throw new \RuntimeException('unplugged');
                }
            });
            $this->fail('it stops');
        } catch (\RuntimeException $e) {
            $this->assertSame('unplugged', $e->getMessage());
        }
        $this->assertFileDoesNotExist($to);
        $again = [];
        $writer->put($from, $to, $sha, function (int $at) use (&$again) {
            $again[] = $at;
        });
        $this->assertGreaterThan($writer->pieceBytes(), $again[0], 'the second run goes on, it does not start at the first piece');
        $this->assertSame($sha, hash_file('sha256', $to));
        $this->assertFileDoesNotExist("$to.part");

        // A disk that takes no file over this size gets parts. A reader sees one file.
        config(['backup.place_max_file_bytes' => 1000000]);
        $writer->put($from, $to, $sha);
        $this->assertFileDoesNotExist($to);
        $this->assertGreaterThan(1, count(PlacedFile::parts($to)));
        $this->assertTrue($writer->has($to, (int) filesize($from), $sha));
        $key = random_bytes(32);
        $sealed = $this->tmp.'/one.sealed';
        $made = SealedFile::seal($from, $sealed, $key, 'one');
        $writer->put($sealed, $this->tmp.'/place/one.sealed', $made['sha256']);
        SealedFile::open($this->tmp.'/place/one.sealed', $this->tmp.'/opened', $key, 'one');
        $this->assertSame($sha, hash_file('sha256', $this->tmp.'/opened'));

        // A changed part is seen.
        file_put_contents(PlacedFile::part($to, 1), 'y', FILE_APPEND);
        $this->assertFalse($writer->has($to, (int) filesize($from), $sha));
    }

    public function test_old_copies_leave_the_second_place_and_nothing_else_does(): void
    {
        $this->chooseDrive();
        $box = $this->tmp.'/view/box';
        $old = ['20270101T010000Z', '20270201T010000Z', '20270201T230000Z', '20270209T230000Z', '20270210T010000Z'];
        foreach ([...$old, 'my-own-notes'] as $name) {
            mkdir("$box/files/$name", 0700, true);
            file_put_contents("$box/files/$name/manifest.json", '{}');
        }
        file_put_contents("$box/readme.txt", 'mine');
        app(BackupPlans::class)->save('files', ['keep_days' => 20], (string) $this->owner->id);
        $this->fileBackup('20270210T110000Z');
        $this->assertSame('done', app(BackupDelivery::class)->deliver('files')['status']);
        $left = array_values(array_diff(scandir("$box/files"), ['.', '..']));
        // The day of 1 January is too old. Of 1 February the last one stays. The last two days stay whole.
        $this->assertSame(['20270201T230000Z', '20270209T230000Z', '20270210T010000Z', '20270210T110000Z', 'my-own-notes'], $left);
        $this->assertFileExists("$box/readme.txt");
        // 0 keeps every copy, and the newest copy stays whatever its age is.
        $plans = app(BackupPlans::class);
        $this->assertSame([], $plans->outdated($old, 0));
        $this->assertSame(['20200101T000000Z'], $plans->outdated(['20200101T000000Z', '20200601T000000Z'], 5));
        $this->assertSame([90, 0], [$plans->keepDays('people', 'drive'), $plans->keepDays('people', 'rsync')]);
    }

    public function test_the_monthly_test_reads_the_copy_on_the_drive_and_a_late_copy_is_reported(): void
    {
        $this->chooseDrive();
        $drill = app(RestoreDrill::class);
        $this->fileBackup('20270210T110000Z');
        app(BackupDelivery::class)->deliver('files');
        $this->assertSame([], $drill->due(), 'by day no test starts by itself');
        Carbon::setTestNow('2027-02-11 02:30:00');
        $this->assertSame(['files'], $drill->due());
        $this->artisan('backup:restore-test')->expectsOutputToContain('from the second place')->expectsOutputToContain('came back whole')->assertSuccessful();
        $this->assertSame([], $drill->due());
        $this->assertSame([], glob($this->tmp.'/backups/restore-work/*') ?: []);
        $this->actingAs($this->owner);
        $this->getJson('/node/backups/data')->assertJsonPath('plans.kinds.2.test.status', 'done');
        // The next month it is due again, and the owner can ask for it before.
        $this->postJson('/node/backups/test', ['kind' => 'files'])->assertOk()->assertJsonPath('plans.kinds.2.test_waits', true);
        $this->assertSame(['files'], $drill->due());

        // The copy on the drive is damaged: the test fails and names the file. The copy on the box is whole.
        $file = glob($this->tmp.'/view/box/files/20270210T110000Z/*.sealed')[0];
        file_put_contents($file, 'x', FILE_APPEND);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('backup:restore-test'));
        $last = $this->getJson('/node/backups/data')->json('plans.kinds.2.test');
        $this->assertSame('failed', $last['status']);
        $this->assertStringContainsString(basename($file), $last['detail']);

        // The drive is there but no copy came for two days: that kind is late. A new backup on the box does not hide it.
        $this->assertSame([], app(BackupAlerts::class)->lateCopies());
        Carbon::setTestNow('2027-02-13 02:30:00');
        $this->fileBackup('20270213T020000Z');
        $this->assertSame(['files'], array_keys(app(BackupAlerts::class)->lateCopies()));
        Carbon::setTestNow('2027-03-20 12:00:00');
        $this->assertSame(['files'], $drill->late());
    }

    public function test_a_box_with_no_second_place_is_told_when_no_restore_test_passed(): void
    {
        $drill = app(RestoreDrill::class);
        $this->fileBackup('20270210T110000Z');
        [$id] = app(BackupRequests::class)->starts('files');
        app(BackupRequests::class)->finished($id, '20270210T110000Z', 5, [], false, 'files');
        $this->assertSame([], $drill->late());
        Carbon::setTestNow('2027-03-20 12:00:00');
        $this->assertSame(['files'], $drill->late(), 'backups for 38 days and no passed test');
        DB::table('backup_events')->insert(['id' => (string) Str::uuid(), 'action' => 'restore', 'kind' => 'files', 'backup' => '20270210T110000Z', 'status' => 'done',
            'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], $drill->late());
    }

    public function test_a_plan_saved_before_a_drive_is_chosen_leaves_the_days_of_the_drive_open(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/node/backups/plan', ['kind' => 'files', 'enabled' => true, 'every' => 'daily', 'hour' => 2, 'weekday' => 0, 'keep' => null])->assertOk();
        $this->assertSame(BackupPlans::DRIVE_DAYS, app(BackupPlans::class)->keepDays('files', 'drive'));
    }

    public function test_the_acts_are_spoken_and_only_the_owner_is_heard(): void
    {
        foreach ([
            'back up the whole database every week' => ['act' => 'plan', 'what' => 'database', 'how_often' => 'weekly'],
            'back up the messages every six hours please' => ['act' => 'plan', 'what' => 'matrix', 'how_often' => 'six_hours'],
            'turn off the database backup' => ['act' => 'plan', 'what' => 'database', 'how_often' => 'off'],
            'back up the whole database' => ['act' => 'back_up', 'what' => 'database'],
            'test the backup' => ['act' => 'test', 'what' => 'all'],
            'get the backup drive ready to unplug' => ['act' => 'unplug'],
            'use the backup drive again' => ['act' => 'use_drive'],
        ] as $said => $card) {
            $this->assertSame($card, SpokenBackups::prepared(['text' => $said]), $said);
        }
        $tool = app(SpokenBackups::class);
        $id = (string) $this->owner->id;
        $this->assertSame('The plan is saved.', $tool->run($id, ['act' => 'plan', 'what' => 'database', 'how_often' => 'monthly'])['text']);
        $this->assertSame('monthly', app(BackupPlans::class)->get('database')['every']);
        $this->assertStringContainsString('no attached drive', (string) $tool->missing($id, ['act' => 'unplug']));
        $this->chooseDrive();
        $tool->run($id, ['act' => 'unplug']);
        $this->assertTrue(app(BackupDrive::class)->resting());
        $bo = (string) $this->user('bo@example.test')->id;
        $this->assertStringContainsString('Only the owner', $tool->run($bo, ['act' => 'plan', 'what' => 'database', 'how_often' => 'off'])['text']);
        $this->assertTrue(app(BackupPlans::class)->get('database')['enabled']);
    }
}
