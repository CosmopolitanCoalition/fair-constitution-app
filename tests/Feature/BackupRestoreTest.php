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
use App\Services\Backup\DatabasePlan;
use App\Services\Backup\DatabaseRestore;
use App\Services\Backup\MatrixRestore;
use App\Services\Backup\BackupAlerts;
use App\Services\Backup\ScratchDatabase;
use App\Services\Backup\SealedFile;
use App\Services\Backup\SealedFolder;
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
        file_put_contents("$dir/files-0001.zip.sealed", file_get_contents("$dir/files-0001.zip.sealed").'x');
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
        $this->assertSame(['people', 2, 'people/users.jsonl.gz.sealed'], [$m['written']['users']['mode'], $m['written']['users']['rows'], $m['written']['users']['file']]);
        $this->assertSame(5, $m['written']['personal_tasks']['rows']);
        $this->assertSame(['full', 1, 'tables/task_projects.jsonl.gz.sealed'], [$m['written']['task_projects']['mode'], $m['written']['task_projects']['rows'], $m['written']['task_projects']['file']]);
        $this->assertArrayHasKey('sim_events', $m['left_out']);
        $this->assertArrayNotHasKey('sim_events', $m['written']);
        $this->assertSame(count($m['written']), count($m['files']));
        $this->assertStringNotContainsString('world.invalid', (string) gzdecode((string) file_get_contents(SealedFolder::of($m)->clear($dir, 'people/users.jsonl.gz', $this->tmp.'/open'))));
        $this->assertFileDoesNotExist("$dir/progress.json");
        $this->assertSame([], $store->check($dir));
        $this->assertSame($dir, $store->newest('database'));

        // The page names the backup. A changed file fails the check the command runs.
        $shown = app(BackupStatus::class)->summary(true)['database'];
        $this->assertSame(['20270101T000000Z', count($m['written']), count($m['left_out'])], [$shown['name'], $shown['tables'], $shown['left_out']]);
        $this->assertSame($store->bytes($dir), $shown['bytes']);
        $this->artisan('backup:database', ['--verify' => $dir])->assertSuccessful();
        $this->artisan('backup:database', ['--plan' => true])->assertSuccessful();
        file_put_contents("$dir/people/users.jsonl.gz.sealed", gzencode("{}\n"));
        $this->artisan('backup:database', ['--verify' => $dir])->assertFailed();
    }

    /** W-1039: the seal of one file: every size comes back, any part is read alone, and a change is refused. */
    public function test_a_sealed_file_comes_back_whole_and_a_changed_one_does_not_open(): void
    {
        $key = str_repeat('k', 32);
        $f = SealedFile::FRAME;
        foreach ([0, 1, $f - 1, $f, $f + 1, 2 * $f, 2 * $f + 77] as $size) {
            $plain = $size ? random_bytes($size) : '';
            file_put_contents($this->tmp.'/plain', $plain);
            $facts = SealedFile::seal($this->tmp.'/plain', $this->tmp.'/s', $key, 'id/one');
            $this->assertSame([filesize($this->tmp.'/s'), hash_file('sha256', $this->tmp.'/s')], [$facts['bytes'], $facts['sha256']]);
            SealedFile::open($this->tmp.'/s', $this->tmp.'/back', $key, 'id/one');
            $this->assertSame(hash('sha256', $plain), hash_file('sha256', $this->tmp.'/back'), "size $size");
        }
        $stored = (string) file_get_contents($this->tmp.'/s');
        $part = new SealedFile(fn (int $at, int $n) => substr($stored, $at, $n), strlen($stored), $key, 'id/one');
        $this->assertSame(substr($plain, $f - 10, 30), $part->read($f - 10, 30));
        $this->assertSame(substr($plain, -5), $part->read(2 * $f + 72, 500));

        $frame = $f + 32;
        $m = strlen(SealedFile::MAGIC);
        $changed = $stored;
        $changed[$m + 100] = $changed[$m + 100] ^ "\x01";
        $bad = ['changed' => [$changed, $key, 'id/one'], 'cut' => [substr($stored, 0, $m + 2 * $frame), $key, 'id/one'], 'cut inside' => [substr($stored, 0, -3), $key, 'id/one'],
            'swapped' => [substr($stored, 0, $m).substr($stored, $m + $frame, $frame).substr($stored, $m, $frame).substr($stored, $m + 2 * $frame), $key, 'id/one'],
            'another file' => [$stored, $key, 'id/two'], 'another key' => [$stored, str_repeat('x', 32), 'id/one'], 'no seal' => ['clear text', $key, 'id/one'], 'empty' => ['', $key, 'id/one']];
        foreach ($bad as $name => [$text, $with, $label]) {
            file_put_contents($this->tmp.'/s', $text);
            @unlink($this->tmp.'/back');
            try {
                SealedFile::open($this->tmp.'/s', $this->tmp.'/back', $with, $label);
                $this->fail("$name opened");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('does not open', $e->getMessage());
            }
            $this->assertFileDoesNotExist($this->tmp.'/back');
        }
    }

    /** W-1039: a fresh box with another key of its own brings the files back from the delivered copy with the kept key. */
    public function test_a_fresh_box_restores_the_files_from_the_copy_with_the_kept_key(): void
    {
        config(['backup.seal_key' => 'a-made-up-key-of-the-household-box-01']);
        $dir = app(BackupStore::class)->root('files').'/20270101T000000Z';
        app(FilesBackup::class)->dump($dir, null, ['private' => $this->tmp.'/store']);
        $copy = $this->tmp.'/copy/20270101T000000Z';
        mkdir($copy, 0700, true);
        array_map(fn ($f) => copy($f, $copy.'/'.basename($f)), glob("$dir/*") ?: []);

        mkdir($this->tmp.'/fresh/uploads', 0700, true);
        file_put_contents($this->tmp.'/fresh/uploads/a.txt', 'another file of the new box');
        config(['backup.seal_key' => 'the-other-key-of-the-fresh-box-0002', 'backup.root' => $this->tmp.'/fresh-backups', 'backup.files.stores' => 'private='.$this->tmp.'/fresh']);
        $args = ['--from' => $copy, '--into' => $this->tmp.'/scratch', '--live' => true, '--no-interaction' => true];
        $this->artisan('backup:restore-files', $args)->expectsOutputToContain('key does not belong')->assertFailed();
        $this->assertFileDoesNotExist($this->tmp.'/fresh/uploads/b/c.bin');

        file_put_contents($this->tmp.'/kept-key', 'a-made-up-key-of-the-household-box-01');
        $this->artisan('backup:restore-files', $args + ['--key-file' => $this->tmp.'/kept-key'])->expectsOutputToContain('1 files written, 0 were there already, 1 left')->assertSuccessful();
        $this->assertFileEquals($this->tmp.'/store/uploads/b/c.bin', $this->tmp.'/fresh/uploads/b/c.bin');
        $this->assertSame('another file of the new box', file_get_contents($this->tmp.'/fresh/uploads/a.txt'));
        $this->assertDirectoryDoesNotExist($this->tmp.'/scratch');
        $this->artisan('backup:restore-files', $args + ['--key-file' => $this->tmp.'/kept-key'])->expectsOutputToContain('0 files written, 1 were there already, 1 left')->assertSuccessful();
    }

    /** The Postgres server of a restore, in memory. It records what was loaded and answers with row counts. */
    private function server(array $counts): ScratchDatabase
    {
        $server = new class($counts) extends ScratchDatabase
        {
            public array $made = [];

            public array $dropped = [];

            public array $loaded = [];

            public function __construct(public array $counts) {}

            public function make(string $name, string $source, bool $fresh = false): void
            {
                $this->guard($name);
                $this->made[] = $name;
            }

            public function drop(string $name): void
            {
                $this->dropped[] = $name;
            }

            public function load(string $name, string $archive, array $options = [], ?callable $tick = null): void
            {
                $this->loaded[$name][basename($archive)] = is_dir($archive) ? (string) file_get_contents("$archive/toc.dat") : (string) file_get_contents($archive);
            }

            public function rows(string $name, string $table, string $file, int $batch): int
            {
                return $this->counts[$table] = count(gzfile($file));
            }

            public function sql(string $name, string $file, bool $strict = true): array
            {
                $this->loaded[$name][basename($file)] = (string) file_get_contents($file);

                return str_contains($file, 'post') ? ['a rule names a person that is not in the backup'] : [];
            }

            public function raiseSequences(string $name, array $tables): void {}

            public function counts(string $name, ?array $only = null): array
            {
                return $only === null ? $this->counts : array_intersect_key($this->counts, array_flip($only)) + array_fill_keys($only, 0);
            }
        };
        $this->app->instance(ScratchDatabase::class, $server);

        return $server;
    }

    /** A sealed backup folder with the given clear files. */
    private function sealed(string $kind, array $files, array $manifest): string
    {
        $store = app(BackupStore::class);
        $dir = $store->root($kind).'/20270101T000000Z';
        $state = [];
        $seal = SealedFolder::begin($state);
        $named = [];
        foreach ($files as $path => $text) {
            $store->ensure(dirname("$dir/$path"));
            file_put_contents("$dir/$path", $text);
            $named += $seal->put($dir, $path);
        }
        $store->writeManifest($dir, $seal->sign($manifest + ['kind' => $kind, 'made_at' => now()->toIso8601String(), 'files' => $named]));

        return $dir;
    }

    /** W-0511: the chat backup goes into a scratch database and every row count is compared. */
    public function test_a_chat_backup_is_restored_into_a_scratch_database_and_the_row_counts_are_compared(): void
    {
        $dir = $this->sealed('matrix', ['matrix/toc.dat' => 'the list', 'matrix/3001.dat.gz' => 'the rows'],
            ['databases' => ['matrix' => ['method' => 'pg_dump', 'table_rows' => ['events' => 7, 'rooms' => 2]]]]);
        $server = $this->server(['events' => 7, 'rooms' => 2]);
        $this->artisan('backup:restore-matrix', ['--from' => $dir, '--drop' => true])->expectsOutputToContain('Restore check passed')->assertSuccessful();
        $this->assertSame(['chat_restore_matrix'], $server->made);
        $this->assertSame(['chat_restore_matrix'], $server->dropped);
        $this->assertSame('the list', $server->loaded['chat_restore_matrix']['matrix']);
        $this->assertSame([], glob($this->tmp.'/backups/restore-work/*') ?: []);

        // One row less in the scratch database is a problem with the name of the table.
        $server->counts['events'] = 6;
        $out = app(MatrixRestore::class)->run($dir, 'chat_restore');
        $this->assertSame(['matrix.events: the backup names 7 rows and 6 came back.'], $out['problems']);
        // A name of a database of this box is refused, and a changed file is refused before anything is made.
        config(['backup.matrix.databases' => ['chat_restore_matrix']]);
        $this->artisan('backup:restore-matrix', ['--from' => $dir])->assertFailed();
        $made = count($server->made);
        file_put_contents("$dir/matrix/toc.dat.sealed", 'x', FILE_APPEND);
        $this->artisan('backup:restore-matrix', ['--from' => $dir, '--into' => 'other'])->assertFailed();
        $this->assertCount($made, $server->made);
    }

    /** W-0513: a whole-database backup goes back into a scratch database. The monthly test is recorded, and a late one is reported. */
    public function test_a_database_backup_is_restored_and_the_monthly_test_is_recorded_and_a_late_one_is_reported(): void
    {
        $line = (string) gzencode("{\"id\":1}\n{\"id\":2}\n");
        $dir = $this->sealed('database', ['schema-pre.sql' => 'CREATE', 'schema-post.sql' => 'ALTER', 'tables/things.dump' => 'dumped', 'people/users.jsonl.gz' => $line],
            ['schema' => ['schema-pre.sql', 'schema-post.sql'], 'written' => [
                'things' => ['method' => 'pg_dump', 'rows' => 4, 'file' => 'tables/things.dump.sealed'],
                'users' => ['method' => 'php', 'rows' => 2, 'file' => 'people/users.jsonl.gz.sealed']]]);
        $server = $this->server(['things' => 4]);
        $this->artisan('backup:restore-database', ['--from' => $dir])->expectsOutputToContain('2 tables, 6 rows')->assertSuccessful();
        $this->assertSame([], $server->dropped);
        $this->assertSame(['schema-pre.sql', 'things.dump', 'schema-post.sql'], array_keys($server->loaded['database_restore']));
        $this->assertSame('dumped', $server->loaded['database_restore']['things.dump']);

        $this->artisan('backup:restore-database', ['--test' => true])->assertSuccessful();
        $this->assertSame(['database_restore'], $server->dropped);
        $plan = app(DatabasePlan::class);
        $this->assertNotNull($plan->lastTest());
        $this->assertSame('done', app(BackupStatus::class)->summary(true)['database']['last_test']['status']);

        // Nothing is on the schedule and nothing is late until the owner chose the weekly dump.
        $this->assertFalse($plan->weekly());
        $this->assertArrayNotHasKey('database', app(BackupAlerts::class)->limits());
        config(['backup.database.plan' => 'weekly-dump']);
        $this->assertTrue($plan->weekly());
        $this->assertSame(192, app(BackupAlerts::class)->limits()['database']);
        $this->assertFalse($plan->testLate());
        $this->travel(36)->days();
        $this->assertTrue($plan->testLate());

        // A test that loses a row is recorded as failed with the table.
        $server->counts['things'] = 3;
        $this->artisan('backup:restore-database', ['--test' => true])->assertFailed();
        $last = app(BackupStatus::class)->summary(true)['database']['last_test'];
        $this->assertSame('failed', $last['status']);
        $this->assertStringContainsString('things: the backup names 4 rows and 3 came back', $last['detail']);
        $this->assertTrue($plan->testLate());
    }

    /** W-0511, W-0513: the hours of the schedule, and how many hourly backups a box keeps. */
    public function test_the_chat_backup_runs_each_hour_and_the_database_entries_wait_for_the_choice(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $of = fn (string $command) => $events->first(fn ($e) => str_contains((string) $e->command, $command));
        // The plan decides (BackupPlans): messages each hour at ten past, the database when the owner chose it.
        $plans = app(\App\Services\Backup\BackupPlans::class);
        $this->assertSame(['hourly', 10], [$plans->get('matrix')['every'], (int) $plans->lastTime($plans->get('matrix'))->format('i')]);
        $this->assertTrue($of('backup:matrix')->filtersPass($this->app));
        config(['backup.database.plan' => null]);
        $this->assertFalse($of('backup:database')->filtersPass($this->app));
        config(['backup.database.plan' => 'weekly-dump']);
        $this->assertTrue($of('backup:database')->filtersPass($this->app));
        // The restore test waits for a backup that can be tested.
        $this->assertFalse($of('backup:restore-test')->filtersPass($this->app));
        $dir = $this->sealed('matrix', ['matrix/toc.dat' => 'the list'], []);
        $this->assertSame(48, app(BackupStore::class)->keepHourly($dir));
    }
}
