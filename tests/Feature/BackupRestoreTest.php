<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Services\Backup\BackupStatus;
use App\Services\Backup\BackupStore;
use App\Services\Backup\DatabaseBackup;
use App\Services\Backup\FilesBackup;
use App\Services\Backup\FilesRestoreCheck;
use App\Services\Backup\PeopleBackup;
use App\Services\Backup\PeopleRestore;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Restore of the people backup and of the file archive, and the whole-database backup. Runs on the
 * sqlite fixture connection with throwaway folders. On sqlite the scratch place is a table prefix.
 */
class BackupRestoreTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('users');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_14_170000_create_backup_delivery_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/bkr-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp.'/store/uploads/b', 0700, true);
        file_put_contents($this->tmp.'/store/uploads/a.txt', 'hello');
        file_put_contents($this->tmp.'/store/uploads/b/c.bin', str_repeat("\x00\x01", 2048));
        config(['backup.root' => $this->tmp.'/backups', 'backup.people_dir' => $this->tmp.'/backups/people', 'backup.batch_rows' => 2,
            'backup.files.part_bytes' => null, 'backup.files.stores' => 'private='.$this->tmp.'/store']);
    }

    protected function tearDown(): void
    {
        (new BackupStore)->remove($this->tmp);
        parent::tearDown();
    }

    private function person(string $email, int $tasks): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < $tasks; $i++) {
            DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'title' => "task $i of $email", 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** Two real people with five tasks, one simulated person with four, and a people backup of them. */
    private function peopleBackup(): string
    {
        $this->person('ann@example.test', 3);
        $this->person('bo@example.test', 2);
        $this->person('sim-000001@world.invalid', 4);
        $dir = app(BackupStore::class)->root('people').'/20270101T000000Z';
        app(PeopleBackup::class)->dump($dir);

        return $dir;
    }

    public function test_a_people_backup_comes_back_into_a_scratch_place_with_the_same_row_counts(): void
    {
        $dir = $this->peopleBackup();
        $restore = app(PeopleRestore::class);

        // A run that stops after its first batch continues and loads no row twice.
        $stopped = false;
        try {
            $restore->toScratch($dir, 'scratch_one', false, function (string $line) use (&$stopped) {
                if (str_starts_with($line, 'personal_tasks')) {
                    $stopped = true;
                    throw new \RuntimeException('stopped');
                }
            });
        } catch (\RuntimeException) {
        }
        $this->assertTrue($stopped);
        $this->assertSame(2, DB::table('scratch_one__personal_tasks')->count());

        $out = $restore->toScratch($dir, 'scratch_one');
        $this->assertSame([], $out['problems']);
        $this->assertSame(['want' => 2, 'read' => 2, 'loaded' => 2], $out['tables']['users']);
        $this->assertSame(['want' => 5, 'read' => 5, 'loaded' => 5], $out['tables']['personal_tasks']);
        $this->assertSame(5, DB::table('scratch_one__personal_tasks')->count());
        $this->assertEqualsCanonicalizing(
            DB::table('personal_tasks')->whereIn('user_id', DB::table('scratch_one__users')->pluck('id'))->pluck('title')->all(),
            DB::table('scratch_one__personal_tasks')->pluck('title')->all());
        $this->assertSame(0, DB::table('scratch_one__users')->where('email', 'like', '%.invalid')->count());
        // The live tables are as they were.
        $this->assertSame(3, DB::table('users')->count());
        $this->assertSame(9, DB::table('personal_tasks')->count());

        // A second run finds the work done. A name that holds other tables is refused. A bad name is refused.
        $this->assertSame(5, $restore->toScratch($dir, 'scratch_one')['tables']['personal_tasks']['loaded']);
        DB::statement('CREATE TABLE other__thing (id integer)');
        try {
            $restore->toScratch($dir, 'other');
            $this->fail('A name in use was taken as a scratch place.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Pick another name', $e->getMessage());
        }
        foreach (['public', 'Bad-Name', 'pg_temp'] as $name) {
            try {
                $restore->toScratch($dir, $name);
                $this->fail("The scratch name $name was accepted.");
            } catch (\InvalidArgumentException) {
            }
        }

        // The command does the same and removes the scratch place on request.
        $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'scratch_two', '--drop' => true])->assertSuccessful();
        $this->assertSame([], $restore->scratchTables('scratch_two'));
        $restore->dropScratch('scratch_one');
        $this->assertFalse(Schema::hasTable('scratch_one__personal_tasks'));
        $this->assertTrue(Schema::hasTable('other__thing'));
    }

    public function test_a_restore_refuses_to_write_over_live_rows_without_an_explicit_flag(): void
    {
        $dir = $this->peopleBackup();
        $restore = app(PeopleRestore::class);
        $ann = (string) DB::table('users')->where('email', 'ann@example.test')->value('id');

        $out = $restore->toLive($dir);
        $this->assertTrue($out['refused']);
        $this->assertSame(2, $out['present']['users']);
        $this->assertSame(5, $out['present']['personal_tasks']);
        $this->assertSame([], $out['tables']);
        $this->artisan('backup:restore-people', ['--from' => $dir, '--live' => true])->assertFailed();
        $this->assertSame(9, DB::table('personal_tasks')->count());

        // Ann loses her tasks and Bo's first task gets a new title. The mode `missing` brings back the
        // absent rows only. The mode `overwrite` also sets the changed row back.
        DB::table('personal_tasks')->where('user_id', $ann)->delete();
        DB::table('personal_tasks')->where('title', 'task 0 of bo@example.test')->update(['title' => 'changed']);
        $this->assertTrue($restore->toLive($dir)['refused']);
        $out = $restore->toLive($dir, 'missing');
        $this->assertFalse($out['refused']);
        $this->assertSame([], $out['problems']);
        $this->assertSame(['want' => 5, 'read' => 5, 'written' => 3, 'kept' => 2], $out['tables']['personal_tasks']);
        $this->assertSame(['want' => 2, 'read' => 2, 'written' => 0, 'kept' => 2], $out['tables']['users']);
        $this->assertSame(3, DB::table('personal_tasks')->where('user_id', $ann)->count());
        $this->assertSame(1, DB::table('personal_tasks')->where('title', 'changed')->count());

        $this->artisan('backup:restore-people', ['--from' => $dir, '--live' => true, '--overwrite' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('personal_tasks')->where('title', 'changed')->count());
        $this->assertSame(9, DB::table('personal_tasks')->count());
        $this->assertSame(3, DB::table('users')->count());

        // With the rows gone, the plain restore writes them.
        DB::table('personal_tasks')->where('user_id', $ann)->delete();
        DB::table('personal_tasks')->where('title', 'like', '%bo@example.test')->delete();
        DB::table('users')->where('email', 'not like', '%.invalid')->delete();
        $out = $restore->toLive($dir);
        $this->assertFalse($out['refused']);
        $this->assertSame([], $out['problems']);
        $this->assertSame(5, $out['tables']['personal_tasks']['written']);
        $this->assertSame(3, DB::table('users')->count());
        $this->assertSame(9, DB::table('personal_tasks')->count());
        $this->assertSame([], glob($this->tmp.'/backups/restore-state/*') ?: []);
    }

    public function test_a_tampered_backup_file_is_refused_before_any_row_is_written(): void
    {
        $dir = $this->peopleBackup();
        $restore = app(PeopleRestore::class);
        DB::table('personal_tasks')->delete();
        file_put_contents("$dir/personal_tasks.jsonl.gz", gzencode(json_encode(['id' => (string) Str::uuid(), 'title' => 'forged'])."\n"));

        $out = $restore->toScratch($dir, 'scratch_one');
        $this->assertCount(1, $out['problems']);
        $this->assertStringContainsString('personal_tasks.jsonl.gz', $out['problems'][0]);
        $this->assertSame([], $out['tables']);
        $this->assertSame([], $restore->scratchTables('scratch_one'));

        $out = $restore->toLive($dir, 'overwrite');
        $this->assertCount(1, $out['problems']);
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->artisan('backup:restore-people', ['--from' => $dir, '--into' => 'scratch_one'])->assertFailed();
        $this->artisan('backup:restore-people', ['--from' => $dir, '--live' => true, '--missing-only' => true])->assertFailed();
        $this->assertSame(0, DB::table('personal_tasks')->count());
        $this->assertSame(['No people backup in this folder.'], $restore->verify($this->tmp.'/none'));
    }

    public function test_the_backups_page_reports_the_bytes_the_backup_folder_holds(): void
    {
        $dir = $this->peopleBackup();
        $onDisk = 0;
        foreach (glob("$dir/*") ?: [] as $file) {
            $onDisk += filesize($file);
        }
        $this->assertGreaterThan(0, $onDisk);
        $this->assertSame($onDisk, app(BackupStore::class)->bytes($dir));
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true);
        $this->assertSame(filesize("$dir/users.jsonl.gz"), $manifest['tables']['users']['bytes']);
        $this->assertSame([], app(BackupStore::class)->check($dir));

        $summary = app(BackupStatus::class)->summary(true);
        $people = collect($summary['kinds'])->firstWhere('kind', 'people');
        $this->assertSame('20270101T000000Z', $people['last_backup']['name']);
        $this->assertSame($onDisk, $people['last_backup']['bytes']);
        $this->assertNull($summary['database']);
    }

    public function test_a_file_backup_comes_back_whole_into_a_scratch_folder(): void
    {
        $dir = app(BackupStore::class)->root('files').'/20270101T000000Z';
        app(FilesBackup::class)->dump($dir, null, ['private' => $this->tmp.'/store']);
        $check = app(FilesRestoreCheck::class);

        $out = $check->run($dir, $this->tmp.'/scratch');
        $this->assertSame([], $out['problems']);
        $this->assertSame([1, 2, 5 + 4096], [$out['parts'], $out['files'], $out['bytes']]);
        $this->assertDirectoryDoesNotExist($this->tmp.'/scratch');

        $this->artisan('backup:restore-files', ['--from' => $dir, '--into' => $this->tmp.'/kept', '--keep' => true])->assertSuccessful();
        $this->assertFileEquals($this->tmp.'/store/uploads/a.txt', $this->tmp.'/kept/private/uploads/a.txt');
        $this->assertFileEquals($this->tmp.'/store/uploads/b/c.bin', $this->tmp.'/kept/private/uploads/b/c.bin');
        // The live folder, the backup folder and a folder that holds other files are never the scratch folder.
        foreach ([$this->tmp.'/store/inside', $this->tmp.'/backups/inside', $this->tmp.'/kept'] as $into) {
            try {
                $check->run($dir, $into);
                $this->fail("The folder $into was taken as a scratch folder.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('scratch folder', $e->getMessage());
            }
        }
        $this->assertFileExists($this->tmp.'/store/uploads/a.txt');

        // A changed archive fails the hash check and nothing is taken out.
        file_put_contents("$dir/files-0001.zip", file_get_contents("$dir/files-0001.zip").'x');
        $out = $check->run($dir, $this->tmp.'/scratch');
        $this->assertNotSame([], $out['problems']);
        $this->assertSame(0, $out['files']);
        $this->assertDirectoryDoesNotExist($this->tmp.'/scratch');
        $this->artisan('backup:restore-files', ['--from' => $dir, '--into' => $this->tmp.'/scratch'])->assertFailed();
    }

    public function test_the_database_backup_writes_small_tables_whole_and_large_tables_for_real_people_only(): void
    {
        $this->person('ann@example.test', 3);
        $this->person('bo@example.test', 2);
        for ($i = 1; $i <= 4; $i++) {
            $this->person("sim-00000$i@world.invalid", 1);
        }
        Schema::create('sim_events', function ($t) {
            $t->increments('id');
            $t->string('note');
        });
        for ($i = 0; $i < 6; $i++) {
            DB::table('sim_events')->insert(['note' => "event $i"]);
        }
        DB::table('task_projects')->insert(['id' => (string) Str::uuid(), 'user_id' => DB::table('users')->where('email', 'ann@example.test')->value('id'),
            'name' => 'House', 'created_at' => now(), 'updated_at' => now()]);
        config(['backup.database.mass_rows' => 5, 'backup.database.mass_bytes' => PHP_INT_MAX, 'backup.database.skip' => ['backup_events']]);
        $store = app(BackupStore::class);
        $database = app(DatabaseBackup::class);
        $this->assertSame(['a', 'b', 'c'], $database->fromBothEnds(['c' => 3, 'a' => 5, 'b' => 1]));

        $dir = $store->root('database').'/20270101T000000Z';
        $plan = $database->plan($dir);
        $this->assertSame(5, $plan['mass_rows']);
        $this->assertSame(['people', 6], [$plan['tables']['users']['mode'], $plan['tables']['users']['rows']]);
        $this->assertSame('people', $plan['tables']['personal_tasks']['mode']);
        $this->assertSame('left_out', $plan['tables']['sim_events']['mode']);
        $this->assertSame('left_out', $plan['tables']['backup_events']['mode']);
        $this->assertSame('full', $plan['tables']['task_projects']['mode']);
        $this->assertSame('full', $database->plan($dir, ['sim_events'])['tables']['sim_events']['mode']);
        $this->assertSame('left_out', $database->plan($dir, [], ['task_projects'])['tables']['task_projects']['mode']);

        // A run that stops after its first table continues and finishes.
        $stopped = false;
        try {
            $database->dump($dir, $plan, function () use (&$stopped) {
                $stopped = true;
                throw new \RuntimeException('stopped');
            }, 'php');
        } catch (\RuntimeException) {
        }
        $this->assertTrue($stopped);
        $this->assertFileExists("$dir/progress.json");
        $this->assertFileDoesNotExist("$dir/manifest.json");
        $this->assertCount(1, $store->readProgress($dir)['tables']);
        $m = $database->dump($dir, $plan, null, 'php');

        $this->assertSame('database', $m['kind']);
        $this->assertSame('not included', $m['schema']);
        $this->assertSame(['people', 2, 'people/users.jsonl.gz'], [$m['written']['users']['mode'], $m['written']['users']['rows'], $m['written']['users']['file']]);
        $this->assertSame(5, $m['written']['personal_tasks']['rows']);
        $this->assertSame(['full', 1, 'tables/task_projects.jsonl.gz'], [$m['written']['task_projects']['mode'], $m['written']['task_projects']['rows'], $m['written']['task_projects']['file']]);
        $this->assertArrayHasKey('sim_events', $m['left_out']);
        $this->assertArrayNotHasKey('sim_events', $m['written']);
        $this->assertSame(count($m['written']), count($m['files']));
        $this->assertStringNotContainsString('world.invalid', (string) gzdecode((string) file_get_contents("$dir/people/users.jsonl.gz")));
        $this->assertFileDoesNotExist("$dir/progress.json");
        $this->assertSame([], $store->check($dir));
        $this->assertSame($dir, $store->newest('database'));

        // The page names the backup. A changed file fails the check the command runs.
        $shown = app(BackupStatus::class)->summary(true)['database'];
        $this->assertSame(['20270101T000000Z', count($m['written']), count($m['left_out'])], [$shown['name'], $shown['tables'], $shown['left_out']]);
        $this->assertSame($store->bytes($dir), $shown['bytes']);
        $this->artisan('backup:database', ['--verify' => $dir])->assertSuccessful();
        $this->artisan('backup:database', ['--plan' => true])->assertSuccessful();
        file_put_contents("$dir/people/users.jsonl.gz", gzencode("{}\n"));
        $this->artisan('backup:database', ['--verify' => $dir])->assertFailed();
    }
}
