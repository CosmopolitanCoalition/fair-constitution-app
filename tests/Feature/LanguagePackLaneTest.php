<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\I18n\ExportLanguagePackageJob;
use App\Jobs\I18n\ImportLanguagePackageJob;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\I18n\LanguagePackageCatalog;
use App\Services\I18n\LanguagePackageService;
use App\Services\I18n\LanguagePackageUploadGuard;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0446, lane language-pack. The strict upload check, the signed download
 * link that ends, the per-file check report, the markup rule, the audit entry
 * of each export and each confirmed import, the empty package of a requested
 * language, and a round trip through real zip files.
 *
 * Runs on the sqlite fixture connection with a minimal users table. The
 * catalogues are a fixture tree in a temporary folder; the app's own
 * catalogues are never read or written. The jobs use the PHP catalogue, so
 * no Python script runs: the fixture tree stands in for the scripts.
 */
class LanguagePackLaneTest extends TestCase
{
    private string $tmp;

    private const REGISTRY = [
        'en' => ['name' => 'English', 'endonym' => 'English', 'dir' => 'ltr', 'script' => 'Latn', 'target' => true],
        'es' => ['name' => 'Spanish', 'endonym' => 'Español', 'dir' => 'ltr', 'script' => 'Latn', 'target' => true],
        'pl' => ['name' => 'Polish', 'endonym' => 'Polski', 'dir' => 'ltr', 'script' => 'Latn', 'target' => true],
    ];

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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/lpk-lane-' . bin2hex(random_bytes(4));
        $this->writeJson('i18n/locales/en/auth.json', [
            'auth.log_in' => 'Log in',
            'auth.welcome' => 'Welcome back, {name}.',
            'auth.help' => 'Read the <strong>rules</strong> first.',
        ]);
        $this->writeJson('i18n/locales/es/auth.json', [
            'auth.log_in' => 'Iniciar sesión',
        ]);
        $this->writeJson('lang/en.json', [
            'Log in' => 'Log in',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmp);
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function catalog(): LanguagePackageCatalog
    {
        return new LanguagePackageCatalog($this->tmp . '/i18n', $this->tmp . '/lang', self::REGISTRY);
    }

    private function store(): LanguagePackageService
    {
        return new LanguagePackageService($this->tmp . '/store', self::REGISTRY);
    }

    private function writeJson(string $rel, array $data): void
    {
        $path = $this->tmp . '/' . $rel;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function readJson(string $rel): array
    {
        return json_decode((string) file_get_contents($this->tmp . '/' . $rel), true);
    }

    /** One hash per catalogue file. Two equal maps mean nothing was written. */
    private function catalogueState(): array
    {
        $state = [];
        foreach (['i18n', 'lang'] as $root) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tmp . '/' . $root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $state[str_replace('\\', '/', $file->getPathname())] = md5_file($file->getPathname());
                }
            }
        }
        ksort($state);

        return $state;
    }

    /** Build a zip in the temporary folder from name => bytes. Returns its path. */
    private function makeZip(string $file, array $entries): string
    {
        $path = $this->tmp . '/zips/' . $file;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();

        return $path;
    }

    /** A test upload of a file on disk, under the name the browser would send. */
    private function upload(string $path, string $name): UploadedFile
    {
        $copy = $this->tmp . '/uploads/' . bin2hex(random_bytes(4)) . '-' . $name;
        if (! is_dir(dirname($copy))) {
            mkdir(dirname($copy), 0775, true);
        }
        copy($path, $copy);

        return new UploadedFile($copy, $name, 'application/zip', null, true);
    }

    private function postPackage(string $locale, UploadedFile $file)
    {
        return $this->post('/system/translations/packages/import', [
            'locale' => $locale,
            'package' => $file,
        ], ['Accept' => 'application/json']);
    }

    /** The names inside a zip, sorted. */
    private function zipNames(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);

        return $names;
    }

    private function zipJson(string $path, string $name): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $bytes = $zip->getFromName($name);
        $zip->close();

        return json_decode((string) $bytes, true);
    }

    private function auditThatExpects(int $times, ?string $event = null): AuditService
    {
        $audit = \Mockery::mock(AuditService::class);
        $expect = $audit->shouldReceive('append')->times($times);
        if ($event !== null) {
            $expect->withArgs(function (...$args) use ($event): bool {
                $payload = $args[2] ?? [];

                return ($args[1] ?? null) === $event && is_array($payload);
            });
        }
        $expect->andReturn(new AuditEntry());

        return $audit;
    }

    private function dryRunJob(string $runId, string $locale): void
    {
        (new ImportLanguagePackageJob($runId, false, 'op-1', $locale))
            ->handle($this->store(), $this->auditThatExpects(0), $this->catalog());
    }

    private function confirmedJob(string $runId, string $locale, AuditService $audit): void
    {
        $this->store()->writeRun($runId, ['status' => 'confirm_queued']);
        (new ImportLanguagePackageJob($runId, true, 'op-1', $locale))
            ->handle($this->store(), $audit, $this->catalog());
    }

    private function person(string $email, bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert([
            'id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email,
            'password' => Hash::make('pw'), 'is_operator' => $operator,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) ? $this->removeTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    // ── the operator gate ────────────────────────────────────────────────────

    public function test_a_person_who_is_not_the_operator_gets_403_on_every_action(): void
    {
        Queue::fake();
        $this->app->instance(LanguagePackageService::class, $this->store());
        $this->store()->writeRun('run-a', ['kind' => 'export', 'locale' => 'es', 'status' => 'ready']);
        $member = $this->person('member@example.test', false);
        $signed = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'system.translations.packages.download', now()->addMinutes(5), ['run' => 'run-a', 'locale' => 'es'], false,
        );

        $this->actingAs($member);
        $this->getJson('/system/translations/packages')->assertForbidden();
        $this->postJson('/system/translations/packages/export', ['locale' => 'es'])->assertForbidden();
        $this->postPackage('es', UploadedFile::fake()->create('auth.json', 1, 'application/json'))->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/confirm')->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/retry')->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/discard')->assertForbidden();
        $this->getJson('/system/translations/packages/run-a/es/download')->assertForbidden();
        $this->get($signed)->assertForbidden();
        $this->postJson('/system/translations/languages/request', ['code' => 'kw', 'name' => 'Cornish'])->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertSame([], $this->store()->listRequests());
        $this->assertSame('ready', $this->store()->readRun('run-a')['status']);
    }

    // ── export ───────────────────────────────────────────────────────────────

    public function test_the_export_job_makes_a_zip_with_the_expected_members_and_one_audit_entry(): void
    {
        $store = $this->store();
        (new ExportLanguagePackageJob('run-x', 'es', 'op-1'))
            ->handle($store, $this->catalog(), $this->auditThatExpects(1, 'language_package.exported'));

        $record = $store->readRun('run-x');
        $this->assertSame('ready', $record['status']);
        $zip = $store->packageZipPath('run-x', 'es');
        $this->assertSame(['README.txt', 'php/es.json', 'ui/auth.json'], $this->zipNames($zip));

        // The English text of every key, with the translation the language holds.
        $ui = $this->zipJson($zip, 'ui/auth.json');
        $this->assertSame(['auth.log_in', 'auth.welcome', 'auth.help'], array_keys($ui));
        $this->assertSame('Iniciar sesión', $ui['auth.log_in']);
        $this->assertSame('Welcome back, {name}.', $ui['auth.welcome']);
    }

    public function test_the_download_link_is_signed_operator_only_and_ends(): void
    {
        $store = $this->store();
        $this->app->instance(LanguagePackageService::class, $store);
        (new ExportLanguagePackageJob('run-x', 'es'))->handle($store, $this->catalog());
        $this->actingAs($this->person('operator@example.test', true));

        $status = $this->getJson('/system/translations/packages')->assertOk();
        $this->assertIsBool($status->json('host.python'), 'the card is told whether Python is on the box');
        $this->assertSame(LanguagePackageUploadGuard::MAX_FILES, $status->json('bounds.files'));
        $url = (string) $status->json('runs.0.download_url');
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringStartsWith('/system/translations/packages/run-x/es/download', $url);

        // The plain address, without a signature, opens nothing.
        $this->get('/system/translations/packages/run-x/es/download')->assertForbidden();
        $this->get($url)->assertOk()->assertDownload('es-package.zip');

        // The link ends.
        $this->travel(16)->minutes();
        $this->get($url)->assertForbidden();
    }

    // ── the strict upload check ──────────────────────────────────────────────

    public function test_an_import_with_a_path_that_leaves_the_folder_is_refused(): void
    {
        Queue::fake();
        $this->app->instance(LanguagePackageService::class, $this->store());
        $this->actingAs($this->person('operator@example.test', true));

        $zip = $this->makeZip('evil.zip', [
            'ui/auth.json' => '{"auth.log_in":"Entrar"}',
            '../evil.json' => '{}',
        ]);
        $res = $this->postPackage('es', $this->upload($zip, 'es-package.zip'))->assertStatus(422);
        $this->assertStringContainsString('leaves the package folder', (string) $res->json('error'));

        $zip = $this->makeZip('other.zip', [
            'ui/auth.json' => '{"auth.log_in":"Entrar"}',
            'ui/run.php' => '<?php echo 1;',
        ]);
        $this->postPackage('es', $this->upload($zip, 'es-package.zip'))->assertStatus(422);

        Queue::assertNothingPushed();
        $this->assertSame([], $this->store()->listRuns(), 'a refused upload keeps no run and no file');

        // The job checks again: a zip placed in a run by other means is refused before one byte is unpacked.
        $store = $this->store();
        $store->ensureDir($store->importDir('run-e'));
        copy($this->makeZip('evil2.zip', ['ui/../../escape.json' => '{}']), $store->importDir('run-e') . '/package.zip');
        $store->writeRun('run-e', ['kind' => 'import', 'locale' => 'es', 'status' => 'queued']);
        $this->dryRunJob('run-e', 'es');

        $record = $store->readRun('run-e');
        $this->assertSame('failed', $record['status']);
        $this->assertStringContainsString('leaves the package folder', $record['error']);
        $this->assertDirectoryDoesNotExist($store->importDir('run-e') . '/unpacked');
        $this->assertFileDoesNotExist($this->tmp . '/store/escape.json');
    }

    public function test_a_zip_over_the_bounds_is_refused(): void
    {
        Queue::fake();
        $this->app->instance(LanguagePackageService::class, $this->store());
        $this->actingAs($this->person('operator@example.test', true));

        // Too many files.
        $this->app->instance(LanguagePackageUploadGuard::class, new LanguagePackageUploadGuard(maxFiles: 2));
        $zip = $this->makeZip('many.zip', [
            'README.txt' => 'x',
            'ui/auth.json' => '{}',
            'php/es.json' => '{}',
        ]);
        $res = $this->postPackage('es', $this->upload($zip, 'es-package.zip'))->assertStatus(422);
        $this->assertStringContainsString('more files', (string) $res->json('error'));

        // Unpacks to too much.
        $this->app->instance(LanguagePackageUploadGuard::class, new LanguagePackageUploadGuard(maxUnpackedBytes: 1024));
        $zip = $this->makeZip('big.zip', ['ui/auth.json' => json_encode(['auth.log_in' => str_repeat('a', 4096)])]);
        $res = $this->postPackage('es', $this->upload($zip, 'es-package.zip'))->assertStatus(422);
        $this->assertStringContainsString('size bound', (string) $res->json('error'));

        Queue::assertNothingPushed();

        // Within the bounds, the same shape is accepted and queued.
        $this->app->instance(LanguagePackageUploadGuard::class, new LanguagePackageUploadGuard());
        $zip = $this->makeZip('ok.zip', ['es/ui/auth.json' => '{"auth.log_in":"Entrar"}', 'es/README.txt' => 'x']);
        $this->postPackage('es', $this->upload($zip, 'es-package.zip'))->assertOk();
        Queue::assertPushed(ImportLanguagePackageJob::class, 1);
    }

    // ── the dry run ──────────────────────────────────────────────────────────

    public function test_a_dry_run_reports_adds_changes_and_refusals_per_file_and_writes_nothing(): void
    {
        $store = $this->store();
        $this->writeJson('store/run-d/import/ui/auth.json', [
            'auth.log_in' => 'Entrar',
            'auth.welcome' => 'Bienvenido de nuevo.',
            'auth.help' => 'Lee las <strong>reglas</strong> primero.<script>alert(1)</script>',
            'auth.nope' => 'Nada',
        ]);
        $this->writeJson('store/run-d/import/php/es.json', ['Log in' => 'Iniciar sesión']);
        $store->writeRun('run-d', ['kind' => 'import', 'locale' => 'es', 'status' => 'queued']);
        $before = $this->catalogueState();

        $this->dryRunJob('run-d', 'es');

        $this->assertSame($before, $this->catalogueState(), 'the dry run writes no catalogue file');
        $record = $store->readRun('run-d');
        $this->assertSame('dry_run_ready', $record['status']);
        $report = $record['report'];
        $this->assertSame(1, $report['added']);
        $this->assertSame(1, $report['changed']);
        $this->assertSame(3, $report['rejected']);
        $this->assertSame(0, $report['written']);

        $reasons = collect($report['rejections'])->pluck('reason', 'key')->all();
        $this->assertSame('placeholder mismatch', $reasons['auth.welcome']);
        $this->assertSame('markup added', $reasons['auth.help']);
        $this->assertSame('key not in the English namespace', $reasons['auth.nope']);

        $perFile = collect($report['per_file'])->keyBy('namespace');
        $this->assertSame(['added' => 0, 'changed' => 1, 'rejected' => 3], [
            'added' => $perFile['auth']['added'], 'changed' => $perFile['auth']['changed'], 'rejected' => $perFile['auth']['rejected'],
        ]);
        $this->assertSame(1, $perFile['lang']['added']);
        $this->assertSame(0, $perFile['lang']['rejected']);
    }

    public function test_markup_kept_from_the_english_text_is_accepted(): void
    {
        $catalog = $this->catalog();
        $this->assertFalse($catalog->addsMarkup('Read the <strong>rules</strong> first.', 'Lee las <strong>reglas</strong> primero.'));
        $this->assertTrue($catalog->addsMarkup('Log in', 'Entrar <img src=x onerror=alert(1)>'));
        $this->assertTrue($catalog->addsMarkup('Log in', '<a href="javascript:alert(1)">Entrar</a>'));
        $this->assertTrue($catalog->addsMarkup('Log in', 'javascript:alert(1)'));
        $this->assertFalse($catalog->addsMarkup('Use a < b and c > d.', 'Usa a < b y c > d.'));
    }

    // ── the write ────────────────────────────────────────────────────────────

    public function test_a_confirmed_import_writes_and_records_one_audit_entry_without_file_content(): void
    {
        $store = $this->store();
        $this->writeJson('store/run-w/import/ui/auth.json', ['auth.log_in' => 'Entrar']);
        $store->writeRun('run-w', ['kind' => 'import', 'locale' => 'es', 'status' => 'queued']);
        $this->dryRunJob('run-w', 'es');

        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->once()->withArgs(function (...$args): bool {
            $payload = $args[2] ?? [];

            return ($args[1] ?? null) === 'language_package.imported'
                && ($payload['written'] ?? null) === 1
                && ! str_contains((string) json_encode($payload, JSON_UNESCAPED_UNICODE), 'Entrar');
        })->andReturn(new AuditEntry());

        $this->confirmedJob('run-w', 'es', $audit);

        $this->assertSame('imported', $store->readRun('run-w')['status']);
        $this->assertSame('Entrar', $this->readJson('i18n/locales/es/auth.json')['auth.log_in']);
    }

    // ── the round trip ───────────────────────────────────────────────────────

    public function test_a_round_trip_through_zip_files_gives_the_same_strings_back(): void
    {
        Queue::fake();
        $store = $this->store();
        $this->app->instance(LanguagePackageService::class, $store);
        $this->actingAs($this->person('operator@example.test', true));

        // The English master leaves as a zip.
        (new ExportLanguagePackageJob('run-m', 'en'))->handle($store, $this->catalog());
        $master = $store->packageZipPath('run-m', 'en');
        $this->assertSame(['README.txt', 'php/en.json', 'ui/auth.json'], $this->zipNames($master));

        // A translator returns it in Polish, in the same layout, under a top folder.
        $ui = [
            'auth.log_in' => 'Zaloguj się',
            'auth.welcome' => 'Witaj ponownie, {name}.',
            'auth.help' => 'Najpierw przeczytaj <strong>zasady</strong>.',
        ];
        $php = ['Log in' => 'Zaloguj się'];
        $translated = $this->makeZip('pl.zip', [
            'pl/README.txt' => 'returned',
            'pl/ui/auth.json' => json_encode($ui, JSON_UNESCAPED_UNICODE),
            'pl/php/en.json' => json_encode($php, JSON_UNESCAPED_UNICODE),
        ]);

        $runId = (string) $this->postPackage('pl', $this->upload($translated, 'pl-package.zip'))->assertOk()->json('run');
        $this->dryRunJob($runId, 'pl');
        $this->assertSame(4, $store->readRun($runId)['report']['added']);
        $this->postJson('/system/translations/packages/' . $runId . '/confirm')->assertOk();
        $this->confirmedJob($runId, 'pl', $this->auditThatExpects(1, 'language_package.imported'));
        $this->assertSame('imported', $store->readRun($runId)['status']);

        // Polish leaves again: the same strings come back.
        (new ExportLanguagePackageJob('run-p', 'pl'))->handle($store, $this->catalog());
        $out = $store->packageZipPath('run-p', 'pl');
        $this->assertSame($ui, $this->zipJson($out, 'ui/auth.json'));
        $this->assertSame($php, $this->zipJson($out, 'php/pl.json'));

        // The same package imported again changes no file.
        $state = $this->catalogueState();
        $again = (string) $this->postPackage('pl', $this->upload($out, 'pl-package.zip'))->assertOk()->json('run');
        $this->dryRunJob($again, 'pl');
        $this->assertSame(4, $store->readRun($again)['report']['same']);
        $this->assertSame(0, $store->readRun($again)['report']['accepted']);
        $this->assertSame($state, $this->catalogueState());
    }

    // ── add a language ───────────────────────────────────────────────────────

    public function test_adding_a_language_records_its_code_and_name_and_makes_its_empty_package(): void
    {
        Queue::fake();
        $store = $this->store();
        $this->app->instance(LanguagePackageService::class, $store);
        $this->actingAs($this->person('operator@example.test', true));

        // A code of the wrong form, and a language already in the list, are refused.
        $this->postJson('/system/translations/languages/request', ['code' => 'Cornish; rm', 'name' => 'Cornish'])->assertStatus(422);
        $this->postJson('/system/translations/languages/request', ['code' => 'es', 'name' => 'Spanish'])->assertStatus(422);
        Queue::assertNothingPushed();

        $res = $this->postJson('/system/translations/languages/request', ['code' => 'kw', 'name' => 'Cornish', 'note' => 'asked by a reader'])->assertOk();
        $this->assertSame('kw', $res->json('requests.0.code'));
        $this->assertSame('Cornish', $res->json('requests.0.name'));
        $runId = (string) $res->json('run');
        Queue::assertPushed(ExportLanguagePackageJob::class, fn ($job) => $job->run === $runId
            && $job->locale === 'kw' && $job->requested === true && $job->languageName === 'Cornish');

        (new ExportLanguagePackageJob($runId, 'kw', 'op-1', true, 'Cornish'))
            ->handle($store, $this->catalog(), $this->auditThatExpects(1, 'language_package.exported'));

        $this->assertSame('ready', $store->readRun($runId)['status']);
        $zip = $store->packageZipPath($runId, 'kw');
        $this->assertSame(['README.txt', 'php/kw.json', 'ui/auth.json'], $this->zipNames($zip));
        $this->assertSame($this->readJson('i18n/locales/en/auth.json'), $this->zipJson($zip, 'ui/auth.json'), 'an empty package carries the English of every key');

        $z = new \ZipArchive();
        $z->open($zip);
        $this->assertStringContainsString('CGA language package: Cornish (kw)', (string) $z->getFromName('README.txt'));
        $z->close();

        // A code nobody asked for is never exported through the request door.
        $this->expectException(\InvalidArgumentException::class);
        (new ExportLanguagePackageJob('run-q', 'gv', null, true, 'Manx'))->handle($store, $this->catalog());
    }

    public function test_the_script_argument_lists_take_only_a_strict_language_code(): void
    {
        $store = $this->store();
        $this->assertSame(['--locale', 'es', '--dry-run'], array_slice($store->importCommand('/x', true, 'es'), -3));

        $this->expectException(\InvalidArgumentException::class);
        $store->importCommand('/x', true, 'es --out /etc');
    }
}
