<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupDelivery;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStatus;
use App\Services\Backup\BackupStore;
use App\Services\Backup\FilesBackup;
use App\Services\Backup\MatrixBackup;
use App\Services\Backup\PeopleBackup;
use App\Services\Backup\SealedFolder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Backups beyond the people backup: the file archive, the chat database stream, and delivery of
 * a checked backup to a second place. Runs on the sqlite fixture connection with throwaway folders.
 */
class BackupDeliveryTest extends TestCase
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_140000_owned_credentials', '2026_12_14_170000_create_backup_delivery_tables'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()).'/bkd-'.getmypid().'-'.Str::random(8);
        mkdir($this->tmp.'/store/uploads/b', 0700, true);
        file_put_contents($this->tmp.'/store/uploads/a.txt', 'hello');
        file_put_contents($this->tmp.'/store/uploads/b/c.bin', str_repeat("\x00\x01", 2048));
        file_put_contents($this->tmp.'/store/.gitignore', '*');
        config(['backup.root' => $this->tmp.'/backups', 'backup.people_dir' => null, 'backup.files.part_bytes' => null, 'backup.files.stores' => null]);
    }

    protected function tearDown(): void
    {
        (new BackupStore)->remove($this->tmp);
        parent::tearDown();
    }

    private function user(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => strtok($email, '@'), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes one file backup under the given folder name and returns its folder. */
    private function makeFileBackup(string $name): string
    {
        $dir = app(BackupStore::class)->root('files').'/'.$name;
        app(FilesBackup::class)->dump($dir, null, ['private' => $this->tmp.'/store']);

        return $dir;
    }

    public function test_the_file_backup_manifest_names_every_archive_with_its_size_and_hash(): void
    {
        $store = app(BackupStore::class);
        $dir = $this->makeFileBackup('20270101T000000Z');
        $m = json_decode((string) file_get_contents("$dir/manifest.json"), true);

        $this->assertSame('files', $m['kind']);
        $this->assertNotEmpty($m['made_at']);
        $this->assertSame(['private'], $m['stores']);
        $this->assertSame(['files' => 2, 'bytes' => 5 + 4096, 'gone' => 0, 'parts' => 1], $m['totals']);
        $this->assertEqualsCanonicalizing(['files-0001.zip.sealed', 'files-0001.index.jsonl.gz.sealed', 'roster.jsonl.gz.sealed'], array_keys($m['files']));
        foreach ($m['files'] as $path => $info) {
            $this->assertSame(filesize("$dir/$path"), $info['bytes']);
            $this->assertSame(hash_file('sha256', "$dir/$path"), $info['sha256']);
        }
        $this->assertFileDoesNotExist("$dir/progress.json");
        $this->assertSame([], $store->check($dir));
        $this->assertSame($dir, $store->newest('files'));

        // The index gives each file's own hash. The archive holds the file under its store name. The skipped name is left out.
        $sealed = SealedFolder::of($m);
        $index = array_map(fn ($l) => json_decode($l, true), gzfile($sealed->clear($dir, 'files-0001.index.jsonl.gz', $this->tmp.'/open')));
        $byPath = array_column($index, null, 'p');
        $this->assertSame(hash('sha256', 'hello'), $byPath['uploads/a.txt']['sha256']);
        $this->assertSame(4096, $byPath['uploads/b/c.bin']['b']);
        $this->assertArrayNotHasKey('.gitignore', $byPath);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($sealed->clear($dir, 'files-0001.zip', $this->tmp.'/open')));
        $this->assertSame('hello', $zip->getFromName('private/uploads/a.txt'));
        $zip->close();

        // A run that stops after its first part continues and finishes with the same totals.
        config(['backup.files.part_bytes' => 1]);
        $second = $store->root('files').'/20270102T000000Z';
        $stopped = false;
        try {
            app(FilesBackup::class)->dump($second, function (string $line) use (&$stopped) {
                if (str_starts_with($line, 'part 1')) {
                    $stopped = true;
                    throw new \RuntimeException('stopped');
                }
            }, ['private' => $this->tmp.'/store']);
        } catch (\RuntimeException) {
        }
        $this->assertTrue($stopped);
        $this->assertFileDoesNotExist("$second/manifest.json");
        $this->assertFileExists("$second/progress.json");
        $resumed = app(FilesBackup::class)->dump($second, null, ['private' => $this->tmp.'/store']);
        $this->assertSame(2, $resumed['totals']['parts']);
        $this->assertSame(2, $resumed['totals']['files']);
        $this->assertArrayHasKey('files-0002.zip.sealed', $resumed['files']);
        $this->assertSame([], $store->check($second));
        // Only sealed files and the manifest are left in the folder.
        $this->assertSame([], array_values(array_filter(array_map('basename', glob("$second/*") ?: []), fn ($n) => $n !== 'manifest.json' && ! str_ends_with($n, '.sealed'))));
    }

    public function test_the_chat_database_fallback_writes_one_checked_file_per_table(): void
    {
        $this->user('ann@example.test');
        $this->user('bo@example.test');
        $store = app(BackupStore::class);
        $dir = $store->root('matrix').'/20270101T000000Z';
        $m = app(MatrixBackup::class)->dump($dir, ['main' => (string) config('database.default')], null, 'php', ['absent_db']);

        $this->assertSame('matrix', $m['kind']);
        $this->assertSame('php', $m['databases']['main']['method']);
        $this->assertSame(['absent_db'], $m['absent']);
        $this->assertSame(2, $m['files']['main/users.jsonl.gz.sealed']['rows']);
        $this->assertSame(hash_file('sha256', "$dir/main/users.jsonl.gz.sealed"), $m['files']['main/users.jsonl.gz.sealed']['sha256']);
        $this->assertSame($m['databases']['main']['files'], count($m['files']));
        $this->assertSame([], $store->check($dir));
        $emails = array_map(fn ($l) => json_decode($l, true)['email'], gzfile(SealedFolder::of($m)->clear($dir, 'main/users.jsonl.gz', $this->tmp.'/open')));
        $this->assertEqualsCanonicalizing(['ann@example.test', 'bo@example.test'], $emails);
        $this->assertGreaterThanOrEqual(100, $store->batchRows());
    }

    public function test_the_operator_sets_a_folder_target_and_the_newest_backup_arrives_there(): void
    {
        $operator = $this->user('op@example.test', true);
        $dana = $this->user('dana@example.test');
        $second = $this->tmp.'/second';
        $dir = $this->makeFileBackup('20270101T000000Z');

        $this->postJson('/node/backups/target', ['kind' => 'folder', 'destination' => $second])->assertUnauthorized();
        $this->actingAs($dana)->postJson('/node/backups/target', ['kind' => 'folder', 'destination' => $second])->assertForbidden();
        $this->actingAs($operator)->postJson('/node/backups/target', ['kind' => 'folder', 'destination' => 'relative/path'])->assertStatus(422);
        $this->actingAs($operator)->postJson('/node/backups/target', ['kind' => 'folder', 'destination' => $this->tmp.'/backups/inside'])->assertStatus(422);
        $this->actingAs($operator)->postJson('/node/backups/target', ['kind' => 'folder', 'destination' => $second])
            ->assertOk()->assertJsonPath('target.destination', $second)->assertJsonPath('target.kind', 'folder');

        $delivery = app(BackupDelivery::class);
        $this->assertSame('no_backup', $delivery->deliver('matrix')['status']);
        $this->assertSame(['status' => 'done', 'backup' => '20270101T000000Z'], $delivery->deliver('files'));
        $files = app(BackupStore::class)->files($dir);
        foreach ([...array_keys($files), 'manifest.json'] as $path) {
            $this->assertFileEquals("$dir/$path", "$second/files/20270101T000000Z/$path");
        }
        $this->assertSame([], glob("$second/files/20270101T000000Z/*.part") ?: []);
        // The same backup is not sent twice. A newer backup is sent on the next run.
        $this->assertSame('current', $delivery->deliver('files')['status']);
        $this->makeFileBackup('20270102T000000Z');
        $this->assertSame(['status' => 'done', 'backup' => '20270102T000000Z'], $delivery->deliver('files'));
        $this->assertSame(2, DB::table('backup_events')->where(['action' => 'deliver', 'kind' => 'files', 'status' => 'done'])->count());

        // Any signed-in person reads the times. Only the operator sees where the backups go.
        $seen = $this->actingAs($dana)->getJson('/node/backups/data')->assertOk()->json();
        $this->assertTrue($seen['target_set']);
        $this->assertNull($seen['target']);
        $this->assertFalse($seen['can_manage']);
        $mine = collect($this->actingAs($operator)->getJson('/node/backups/data')->assertOk()->json('kinds'))->firstWhere('kind', 'files');
        $this->assertSame('20270102T000000Z', $mine['last_backup']['name']);
        $this->assertSame('done', $mine['last_delivery']['status']);
        $this->assertSame('20270102T000000Z', $mine['last_good_delivery']['backup']);
        $this->assertSame($mine['last_delivery']['files_total'], $mine['last_delivery']['files_done']);

        $this->actingAs($dana)->deleteJson('/node/backups/target')->assertForbidden();
        $this->actingAs($operator)->deleteJson('/node/backups/target')->assertOk()->assertJsonPath('target_set', false);
        $this->assertSame('no_target', $delivery->deliver('files')['status']);
    }

    public function test_a_tampered_backup_is_not_sent_and_the_failure_is_reported(): void
    {
        $operator = $this->user('op@example.test', true);
        $second = $this->tmp.'/second';
        $dir = $this->makeFileBackup('20270101T000000Z');
        $delivery = app(BackupDelivery::class);
        $status = app(BackupStatus::class);
        $delivery->saveTarget($operator->id, ['kind' => 'folder', 'destination' => $second]);

        $good = (string) file_get_contents("$dir/files-0001.zip.sealed");
        file_put_contents("$dir/files-0001.zip.sealed", $good.'x');
        $r = $delivery->deliver('files');
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('did not pass its check', $r['detail']);
        $this->assertStringContainsString('files-0001.zip.sealed', $r['detail']);
        $this->assertDirectoryDoesNotExist("$second/files/20270101T000000Z");

        // The health page names the failed delivery. The failure text is for the operator only.
        $problems = $status->health(true);
        $this->assertCount(1, $problems);
        $this->assertSame(['files', 'delivery'], [$problems[0]['kind'], $problems[0]['what']]);
        $this->assertNotNull($problems[0]['detail']);
        $this->assertNull($status->health(false)[0]['detail']);
        // The check the operator starts from the page finds the same file.
        $this->assertSame('failed', $status->check('files')['status']);
        $this->assertCount(2, $status->health(true));

        // With the file whole again, the same delivery continues and the reports clear.
        file_put_contents("$dir/files-0001.zip.sealed", $good);
        $this->actingAs($operator)->postJson('/node/backups/check')->assertOk();
        $this->assertSame('done', $delivery->deliver('files')['status']);
        $event = DB::table('backup_events')->where(['action' => 'deliver', 'kind' => 'files'])->get();
        $this->assertCount(1, $event);
        $this->assertSame(2, (int) $event[0]->attempts);
        $this->assertFileExists("$second/files/20270101T000000Z/manifest.json");
        $this->assertSame([], array_values(array_filter($status->health(true), fn ($p) => $p['what'] === 'delivery')));
    }

    /** W-1039: what the second place holds. It cannot read a name or a word, and it does not get the key. */
    public function test_the_second_place_holds_only_sealed_files_and_a_backup_without_a_seal_is_not_sent(): void
    {
        config(['backup.seal_key' => 'a-made-up-key-of-the-household-box-01']);
        $operator = $this->user('op@example.test', true);
        file_put_contents($this->tmp.'/store/uploads/secret-plan.txt', str_repeat('The surprise party is on Friday. ', 5000));
        $second = $this->tmp.'/second';
        $store = app(BackupStore::class);
        $this->makeFileBackup('20270101T000000Z');
        app(MatrixBackup::class)->dump($store->root('matrix').'/20270101T000000Z', ['main' => (string) config('database.default')], null, 'php');
        app(PeopleBackup::class)->dump($store->root('people').'/20270101T000000Z');
        $delivery = app(BackupDelivery::class);

        // Off until the owner sets a place: nothing leaves.
        $this->artisan('backup:deliver')->expectsOutputToContain('Nothing was sent')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($second);
        $delivery->saveTarget($operator->id, ['kind' => 'folder', 'destination' => $second]);
        $this->artisan('backup:deliver')->assertSuccessful();

        $seen = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($second, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $text = (string) file_get_contents($file->getPathname());
            foreach (['surprise party', 'secret-plan', 'op@example.test', (string) config('backup.seal_key'), (string) config('app.key')] as $word) {
                $this->assertStringNotContainsString($word, $text, $file->getFilename());
                $this->assertStringNotContainsString($word, (string) @gzdecode($text), $file->getFilename());
            }
            $seen++;
        }
        $this->assertGreaterThan(8, $seen);
        // Another key opens nothing. The key of the box opens it.
        $m = $store->manifest("$second/files/20270101T000000Z");
        $this->assertStringContainsString('key does not belong', (string) SealedFolder::of($m, BackupSeal::keyFromText('the-key-of-the-cloud-box-000001'))->problem());
        $this->assertNull(SealedFolder::of($m)->problem());

        // An older backup with no seal stays here, and the owner reads why.
        $old = $store->root('files').'/20270102T000000Z';
        $store->ensure($old);
        file_put_contents("$old/files-0001.zip", 'clear');
        $store->writeManifest($old, ['kind' => 'files', 'files' => ['files-0001.zip' => ['bytes' => 5, 'sha256' => hash('sha256', 'clear')]]]);
        $r = $delivery->deliver('files');
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('has no seal', $r['detail']);
        $this->assertDirectoryDoesNotExist("$second/files/20270102T000000Z");
    }

    /** W-0511: the delivery over ssh. Two small programs stand in for ssh and rsync, so the arguments and the file list are real. */
    public function test_a_delivery_over_ssh_sends_only_the_files_the_manifest_names(): void
    {
        $operator = $this->user('op@example.test', true);
        $dir = $this->makeFileBackup('20270101T000000Z');
        file_put_contents("$dir/roster.jsonl.gz", 'a clear file a stopped run left');
        $bin = $this->tmp.'/bin';
        mkdir($bin);
        file_put_contents("$bin/ssh", "#!/bin/sh\nfor a; do last=\$a; done\necho \"\$*\" >> $this->tmp/ssh.log\nexec sh -c \"\$last\"\n");
        file_put_contents("$bin/rsync", "#!/bin/sh\nfor a; do from=\$to; to=\$a; done\nto=\${to#*:}\ncase \"\$*\" in\n*--files-from=-*) while read -r f; do cp \"\$from\$f\" \"\$to\$f\"; done;;\n*) cp \"\$from\" \"\$to\";;\nesac\n");
        chmod("$bin/ssh", 0755);
        chmod("$bin/rsync", 0755);
        $path = (string) getenv('PATH');
        putenv("PATH=$bin:$path");
        try {
            app(BackupDelivery::class)->saveTarget($operator->id, ['kind' => 'rsync', 'destination' => 'keeper@box.example.test:'.$this->tmp.'/far', 'port' => 2222]);
            $r = app(BackupDelivery::class)->deliver('files');
        } finally {
            putenv("PATH=$path");
        }
        $this->assertSame('done', $r['status'], (string) ($r['detail'] ?? ''));
        $far = $this->tmp.'/far/files/20270101T000000Z';
        $this->assertSame([], app(BackupStore::class)->check($far));
        $this->assertFileDoesNotExist("$far/roster.jsonl.gz");
        $this->assertStringContainsString('-p 2222', (string) file_get_contents($this->tmp.'/ssh.log'));
    }

    public function test_a_bucket_target_keeps_its_keys_in_the_vault_and_signs_each_upload(): void
    {
        $operator = $this->user('op@example.test', true);
        $this->makeFileBackup('20270101T000000Z');
        $this->actingAs($operator)->postJson('/node/backups/target', ['kind' => 's3', 'destination' => 'node-backups', 'endpoint' => 'https://storage.example.test'])->assertStatus(422);
        $out = $this->actingAs($operator)->postJson('/node/backups/target', ['kind' => 's3', 'destination' => 'node-backups', 'endpoint' => 'https://storage.example.test',
            'prefix' => 'box-one', 'access_key' => 'fixture-access', 'secret' => 'fixture-secret-value'])->assertOk();
        $out->assertJsonPath('target.has_secret', true);
        $this->assertStringNotContainsString('fixture-secret-value', $out->getContent());
        $row = DB::table('backup_targets')->first();
        $this->assertStringNotContainsString('fixture-secret-value', json_encode($row));
        $vault = DB::table('user_secrets')->where('id', $row->secret_id)->first();
        $this->assertSame('backup_target', $vault->provider);
        $this->assertStringNotContainsString('fixture-secret-value', (string) $vault->ciphertext);

        Http::fake(fn ($request) => $request->method() === 'HEAD' ? Http::response('', 404) : Http::response('', 200));
        $this->assertSame('done', app(BackupDelivery::class)->deliver('files')['status']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === 'https://storage.example.test/node-backups/box-one/files/20270101T000000Z/manifest.json'
            && str_starts_with((string) ($request->header('Authorization')[0] ?? ''), 'AWS4-HMAC-SHA256 Credential=fixture-access/')
            && str_contains((string) ($request->header('Authorization')[0] ?? ''), 'SignedHeaders=host;x-amz-content-sha256;x-amz-date;x-amz-meta-sha256'));
    }
}
