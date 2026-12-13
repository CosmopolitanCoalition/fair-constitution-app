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
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0446. Language packages on the PHP catalogue: the operator gate, the two
 * jobs, the check report, and a round trip on a fixture language.
 *
 * Runs on the sqlite fixture connection with a minimal users table. The
 * catalogues are a fixture tree in a temporary folder, so the app's own
 * catalogues are never read or written.
 */
class LanguagePackageCatalogTest extends TestCase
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

        $this->tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/lpk-' . bin2hex(random_bytes(4));
        $this->writeJson('i18n/locales/en/auth.json', [
            'auth.log_in' => 'Log in',
            'auth.welcome' => 'Welcome back, {name}.',
            'auth.cite' => 'Art. II §2',
            'auth.locked' => 'Residency',
        ]);
        $this->writeJson('i18n/locales/es/auth.json', [
            'auth.log_in' => 'Iniciar sesión',
            'auth.locked' => 'Residencia',
        ]);
        $this->writeJson('i18n/meta/es/auth.json', [
            'auth.locked' => ['status' => 'locked'],
        ]);
        $this->writeJson('i18n/glossary/term-base.json', [
            '_schema' => [],
            'Residency' => ['translations' => ['es' => 'Residencia']],
        ]);
        $this->writeJson('lang/en.json', [
            'Log in' => 'Log in',
            'The :attribute field is required.' => 'The :attribute field is required.',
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

    /** Write one JSON file under the fixture folder, in the catalogue format. */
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

    /** One hash per file under the catalogue folders. Two equal maps mean nothing was written. */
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

    /** Place a translated package in a run's import folder, as an unpacked upload. */
    private function stagePackage(string $run, array $ui, array $php): void
    {
        $this->writeJson('store/' . $run . '/import/ui/auth.json', $ui);
        $this->writeJson('store/' . $run . '/import/php/es.json', $php);
        $this->store()->writeRun($run, ['kind' => 'import', 'locale' => 'es', 'status' => 'queued']);
    }

    /** A package with one changed line, one new line, two token faults, one unknown key, one English line. */
    private function stageMixedPackage(string $run): void
    {
        $this->stagePackage($run, [
            'auth.log_in' => 'Entrar',
            'auth.welcome' => 'Bienvenido de nuevo.',
            'auth.cite' => 'Art. II §2',
            'auth.nope' => 'Nada',
        ], [
            'Log in' => 'Iniciar sesión',
            'The :attribute field is required.' => 'El campo es obligatorio.',
        ]);
    }

    private function auditThatExpects(int $times): AuditService
    {
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->times($times)->andReturn(new AuditEntry());

        return $audit;
    }

    private function dryRunJob(string $run): void
    {
        (new ImportLanguagePackageJob($run, false, 'op-1', 'es'))
            ->handle($this->store(), $this->auditThatExpects(0), $this->catalog());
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

    public function test_every_handler_refuses_a_person_who_is_not_the_operator(): void
    {
        Queue::fake();
        $this->app->instance(LanguagePackageService::class, $this->store());
        $this->store()->writeRun('run-a', ['kind' => 'import', 'locale' => 'es', 'status' => 'dry_run_ready']);
        $member = $this->person('mia@example.test', false);

        $this->postJson('/system/translations/packages/export', ['locale' => 'es'])->assertUnauthorized();

        $this->actingAs($member);
        $this->getJson('/system/translations/packages')->assertForbidden();
        $this->postJson('/system/translations/packages/export', ['locale' => 'es'])->assertForbidden();
        $this->post('/system/translations/packages/import', [
            'locale' => 'es',
            'package' => UploadedFile::fake()->create('auth.json', 1, 'application/json'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/confirm')->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/retry')->assertForbidden();
        $this->postJson('/system/translations/packages/run-a/discard')->assertForbidden();
        $this->getJson('/system/translations/packages/run-a/es/download')->assertForbidden();
        $this->postJson('/system/translations/languages/request', ['locale' => 'Welsh'])->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertSame('dry_run_ready', $this->store()->readRun('run-a')['status'], 'a refused request changes nothing');
        $this->assertSame([], $this->store()->listRequests());
    }

    public function test_the_operator_queues_an_export_and_confirms_only_a_checked_import(): void
    {
        Queue::fake();
        $this->app->instance(LanguagePackageService::class, $this->store());
        $this->actingAs($this->person('olga@example.test', true));

        $run = $this->postJson('/system/translations/packages/export', ['locale' => 'es'])->assertOk()->json('run');
        Queue::assertPushed(ExportLanguagePackageJob::class, fn ($job) => $job->run === $run && $job->locale === 'es');

        // A run that has no check report cannot be confirmed.
        $this->store()->writeRun('run-b', ['kind' => 'import', 'locale' => 'es', 'status' => 'queued']);
        $this->postJson('/system/translations/packages/run-b/confirm')->assertStatus(409);
        $this->postJson('/system/translations/packages/' . $run . '/confirm')->assertStatus(409);
        Queue::assertNotPushed(ImportLanguagePackageJob::class);

        $this->store()->writeRun('run-b', ['status' => 'dry_run_ready']);
        $this->postJson('/system/translations/packages/run-b/confirm')->assertOk()->assertJson(['status' => 'confirm_queued']);
        Queue::assertPushed(ImportLanguagePackageJob::class, fn ($job) => $job->run === 'run-b' && $job->confirm === true && $job->locale === 'es');

        // The request for a new language is recorded and listed.
        $this->postJson('/system/translations/languages/request', ['locale' => 'Welsh', 'note' => 'asked at the desk'])->assertOk();
        $this->assertSame('Welsh', $this->getJson('/system/translations/packages')->assertOk()->json('requests.0.locale'));
    }

    // ── the export job ───────────────────────────────────────────────────────

    public function test_the_export_job_writes_the_package_tree_with_progress(): void
    {
        $store = $this->store();
        (new ExportLanguagePackageJob('run-x', 'es'))->handle($store, $this->catalog());

        $record = $store->readRun('run-x');
        $this->assertSame('ready', $record['status']);
        $this->assertSame(['done' => 2, 'total' => 2, 'label' => 'lang'], $record['progress']);
        $this->assertSame(3, $record['files'], 'two catalogue files and the README');
        $this->assertSame(6, $record['summary']['strings']);
        $this->assertSame(2, $record['summary']['translated']);
        $this->assertSame(1, $record['summary']['verbatim'], 'the citation is copied, not translated');
        $this->assertSame(3, $record['summary']['to_translate']);

        // Every file is complete: every English key, in the English order.
        $ui = $this->readJson('store/run-x/export/es/ui/auth.json');
        $this->assertSame(['auth.log_in', 'auth.welcome', 'auth.cite', 'auth.locked'], array_keys($ui));
        $this->assertSame('Iniciar sesión', $ui['auth.log_in']);
        $this->assertSame('Welcome back, {name}.', $ui['auth.welcome']);
        $this->assertSame(['Log in', 'The :attribute field is required.'], array_keys($this->readJson('store/run-x/export/es/php/es.json')));

        $readme = (string) file_get_contents($this->tmp . '/store/run-x/export/es/README.txt');
        $this->assertStringContainsString('CGA language package: Spanish (es)', $readme);
        $this->assertStringContainsString('Residency -> Residencia', $readme);
        $this->assertFileExists($store->packageZipPath('run-x', 'es'));

        // The English master is the same door and the same layout.
        (new ExportLanguagePackageJob('run-en', 'en'))->handle($store, $this->catalog());
        $this->assertSame('ready', $store->readRun('run-en')['status']);
        $this->assertSame($this->readJson('i18n/locales/en/auth.json'), $this->readJson('store/run-en/export/en/ui/auth.json'));
        $this->assertSame($this->readJson('lang/en.json'), $this->readJson('store/run-en/export/en/php/en.json'));
    }

    // ── the check (dry run) ──────────────────────────────────────────────────

    public function test_a_dry_run_reports_and_writes_nothing(): void
    {
        $this->stageMixedPackage('run-d');
        $before = $this->catalogueState();

        $this->dryRunJob('run-d');

        $this->assertSame($before, $this->catalogueState(), 'the check writes no catalogue file and no status file');
        $this->assertFileDoesNotExist($this->tmp . '/lang/es.json');

        $record = $this->store()->readRun('run-d');
        $this->assertSame('dry_run_ready', $record['status']);
        $report = $record['report'];
        $this->assertTrue($report['dry_run']);
        $this->assertSame(2, $report['files']);
        $this->assertSame(1, $report['added'], 'the server line Log in is new for Spanish');
        $this->assertSame(1, $report['changed'], 'auth.log_in replaces the held translation');
        $this->assertSame(2, $report['accepted']);
        $this->assertSame(1, $report['unchanged'], 'the citation is still English');
        $this->assertSame(1, $report['missing'], 'auth.locked is not in the package');
        $this->assertSame('auth.locked', $report['missing_keys'][0]['key']);
        $this->assertSame(2, $report['placeholder_count']);
        $this->assertSame(1, $report['unknown_count']);
        $this->assertSame('auth.nope', $report['unknown'][0]['key']);
        $this->assertSame(3, $report['rejected']);
        $this->assertSame(0, $report['written']);
    }

    public function test_a_write_job_that_the_operator_did_not_confirm_writes_nothing(): void
    {
        $this->stageMixedPackage('run-n');
        $this->dryRunJob('run-n');
        $before = $this->catalogueState();

        // The run is checked but not confirmed: the write job stops at once.
        (new ImportLanguagePackageJob('run-n', true, 'op-1', 'es'))
            ->handle($this->store(), $this->auditThatExpects(0), $this->catalog());

        $this->assertSame($before, $this->catalogueState());
        $this->assertSame('dry_run_ready', $this->store()->readRun('run-n')['status']);
    }

    // ── the write ────────────────────────────────────────────────────────────

    public function test_a_placeholder_fault_blocks_that_key_only_and_the_write_is_audited_once(): void
    {
        $this->stageMixedPackage('run-w');
        $this->dryRunJob('run-w');
        $this->store()->writeRun('run-w', ['status' => 'confirm_queued']);

        (new ImportLanguagePackageJob('run-w', true, 'op-1', 'es'))
            ->handle($this->store(), $this->auditThatExpects(1), $this->catalog());

        $record = $this->store()->readRun('run-w');
        $this->assertSame('imported', $record['status']);
        $this->assertSame(2, $record['report']['written']);
        $this->assertSame('coverage refresh skipped', $record['coverage_refresh']);

        // The fault is named with what English has and what the package has.
        $faults = collect($record['report']['placeholders'])->keyBy('key');
        $this->assertSame(['{name}'], $faults['auth.welcome']['expected']);
        $this->assertSame([], $faults['auth.welcome']['found']);
        $this->assertSame([':attribute'], $faults['The :attribute field is required.']['expected']);

        // The faulty keys are left out. The good keys in the same files are written.
        $es = $this->readJson('i18n/locales/es/auth.json');
        $this->assertSame('Entrar', $es['auth.log_in']);
        $this->assertArrayNotHasKey('auth.welcome', $es);
        $this->assertArrayNotHasKey('auth.nope', $es);
        $this->assertSame('Residencia', $es['auth.locked'], 'a key the package does not carry stays as it was');
        $this->assertSame(['auth.log_in', 'auth.locked'], array_keys($es), 'the English key order is kept');
        $this->assertSame(['Log in' => 'Iniciar sesión'], $this->readJson('lang/es.json'));

        $meta = $this->readJson('i18n/meta/es/auth.json');
        $this->assertSame('locked', $meta['auth.locked']['status']);
        $this->assertSame('machine', $meta['auth.log_in']['status']);
        $this->assertSame('ai-first-pass', $meta['auth.log_in']['provider']);
    }

    public function test_a_locked_string_is_never_replaced(): void
    {
        $report = $this->catalog()->import($this->stageOne(['auth.locked' => 'Domicilio']), 'es', false);

        $this->assertSame(0, $report['accepted']);
        $this->assertSame(1, $report['rejected']);
        $this->assertStringContainsString('locked', $report['rejections'][0]['reason']);
        $this->assertSame('Residencia', $this->readJson('i18n/locales/es/auth.json')['auth.locked']);
    }

    /** One ui file in a folder of its own. Returns the folder. */
    private function stageOne(array $ui): string
    {
        $this->writeJson('one/ui/auth.json', $ui);

        return $this->tmp . '/one';
    }

    public function test_english_is_never_imported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->catalog()->import($this->stageOne(['auth.log_in' => 'Log on']), 'en', true);
    }

    // ── the round trip ───────────────────────────────────────────────────────

    public function test_a_round_trip_gives_the_same_catalogue(): void
    {
        $catalog = $this->catalog();

        // Export Spanish and import the package unchanged: nothing moves.
        $before = $this->catalogueState();
        $catalog->export('es', $this->tmp . '/out');
        $report = $catalog->import($this->tmp . '/out/es', 'es', false);
        $this->assertSame($before, $this->catalogueState(), 'an unchanged package changes no file');
        $this->assertSame(0, $report['accepted']);
        $this->assertSame(0, $report['rejected']);
        $this->assertSame(2, $report['same'], 'the two held translations are already in the app');
        $this->assertSame(4, $report['unchanged']);
        $this->assertSame(0, $report['missing']);

        // Export the English master, translate it, import it as Polish, export Polish:
        // the second package is the translated package.
        $catalog->export('en', $this->tmp . '/master');
        $ui = [
            'auth.log_in' => 'Zaloguj się',
            'auth.welcome' => 'Witaj ponownie, {name}.',
            'auth.cite' => 'Art. II §2',
            'auth.locked' => 'Miejsce zamieszkania',
        ];
        $php = [
            'Log in' => 'Zaloguj się',
            'The :attribute field is required.' => 'Pole :attribute jest wymagane.',
        ];
        $this->writeJson('master/en/ui/auth.json', $ui);
        $this->writeJson('master/en/php/en.json', $php);

        $report = $catalog->import($this->tmp . '/master/en', 'pl', false);
        $this->assertSame(5, $report['added']);
        $this->assertSame(1, $report['unchanged']);
        $this->assertSame(0, $report['rejected']);
        $this->assertSame(5, $report['written']);

        $catalog->export('pl', $this->tmp . '/out');
        $this->assertSame($ui, $this->readJson('out/pl/ui/auth.json'));
        $this->assertSame($php, $this->readJson('out/pl/php/pl.json'));

        // A second import of the same package writes nothing more.
        $state = $this->catalogueState();
        $again = $catalog->import($this->tmp . '/out/pl', 'pl', false);
        $this->assertSame(0, $again['written']);
        $this->assertSame(5, $again['same']);
        $this->assertSame($state, $this->catalogueState());
    }
}
