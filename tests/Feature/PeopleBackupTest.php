<?php

namespace Tests\Feature;

use App\Services\Backup\BackupSeal;
use App\Services\Backup\PeopleBackup;
use App\Services\Household\Households;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** One rule separates real people from simulated people. The backup and the household backfill follow it. */
class PeopleBackupTest extends TestCase
{
    private string $dir;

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
            $t->string('timezone')->default('UTC');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->dir = sys_get_temp_dir().'/people-backup-'.Str::random(8);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*/*') ?: []);
        array_map('rmdir', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function person(string $email, int $tasks): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < $tasks; $i++) {
            DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'title' => "t$i", 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /** The lines of one sealed table file of the backup in folder a. */
    private function opened(array $manifest, string $table): string
    {
        $lines = BackupSeal::lines($this->dir."/a/$table.jsonl.gz", (string) BackupSeal::configuredKey(), BackupSeal::label($manifest['seal']['backup_id'], $table));

        return implode("\n", iterator_to_array($lines, false));
    }

    public function test_the_backup_holds_real_people_only_and_a_damaged_file_fails_the_check(): void
    {
        $ann = $this->person('Ann@Example.test', 3);
        $this->person('bo@example.test', 2);
        $sim = $this->person('sim-000001@world.invalid', 4);
        $this->assertSame($ann, RealPeople::byEmail('ann@example.TEST')?->id);
        $this->assertNull(RealPeople::byEmail('sim-000001@world.invalid'));
        $seen = [];
        $this->assertSame(2, RealPeople::chunks(1, function ($rows) use (&$seen) { $seen[] = $rows->count(); }));
        $this->assertSame([1, 1], $seen);

        $backup = app(PeopleBackup::class);
        $m = $backup->dump($this->dir.'/a');
        $this->assertSame(2, $m['people']);
        $this->assertSame(5, $m['tables']['personal_tasks']['rows']);
        // The files are sealed (lane sec-rest, W-0660). They are read back with the backup key of this box.
        $this->assertStringNotContainsString($sim, $this->opened($m, 'personal_tasks'));
        $this->assertStringNotContainsString('world.invalid', $this->opened($m, 'users'));
        $this->assertStringContainsString('t0', $this->opened($m, 'personal_tasks'));
        $this->assertSame([], $backup->verify($this->dir.'/a'));

        file_put_contents($this->dir.'/a/personal_tasks.jsonl.gz', gzencode("{}\n"));
        $this->assertSame(['personal_tasks: file does not match its hash.'], $backup->verify($this->dir.'/a'));
        $this->assertSame(['No manifest in this folder.'], $backup->verify($this->dir.'/none'));

        $backup->dump($this->dir.'/b');
        $this->assertSame(1, $backup->prune($this->dir, 1));
        $this->assertDirectoryDoesNotExist($this->dir.'/a');
        $this->assertFileExists($this->dir.'/b/manifest.json');
    }

    public function test_the_backfill_gives_each_real_person_one_household(): void
    {
        $this->person('ann@example.test', 0);
        $this->person('bo@example.test', 0);
        $this->person('sim-000002@world.invalid', 0);
        $this->artisan('households:backfill', ['--chunk' => 1])->assertSuccessful();
        $this->artisan('households:backfill')->assertSuccessful();
        $this->assertSame(2, DB::table('households')->count());
        $this->assertSame(2, DB::table('household_members')->where('role', 'head')->where('status', 'active')->count());
        $this->assertSame('That person is already a member.', app(Households::class)->invite(
            (string) DB::table('users')->where('email', 'ann@example.test')->value('id'), (string) DB::table('households')->where('name', 'ann household')->value('id'), 'ANN@example.test', 'adult', null));
    }
}
