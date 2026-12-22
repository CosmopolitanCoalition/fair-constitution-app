<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Node\FetchBaselineJob;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineBundle;
use App\Services\Node\BaselineFetch;
use App\Services\Setup\MapAcceptanceOptions;
use App\Services\Setup\MapAcceptanceResult;
use App\Services\Setup\MapAcceptanceService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0779 - the published community data bundle.
 *
 * A box that holds the map baseline publishes it (`php artisan baseline:publish`: every file
 * checked and measured, BUNDLE.json written). A fresh box with no linked box downloads that
 * bundle from its address in pages with a byte cursor, a stopped download resumes from the bytes
 * on disk, and the host load ends with the map accepted. The step of the first start shows the
 * measured size before the download starts.
 *
 * Runs on the sqlite fixture connection. The web host of the bundle is a faked HTTP client that
 * answers byte ranges (206) from small made-up files in memory. A real download over the
 * internet, the real load program and a real map acceptance are not run here.
 */
class BaselineBundleTest extends TestCase
{
    /** The spec of the made-up baseline: the same three tables as BaselineFetchTest. */
    private const SPEC = "01\tjurisdictions\t\"id\", \"name\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n";

    /** The address of the published bundle. */
    private const URL = 'https://data.example.org/community';

    private string $dir;

    private string $specFile = '';

    /** The files of the bundle, by name. */
    private array $files = [];

    /** Every page asked for: [file name, offset]. */
    private array $asked = [];

    /** The answer of the host to a range: 206 (ranges) or 200 (the whole file). */
    private int $rangeStatus = 206;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->timestampTz('map_accepted_at')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id')->nullable();
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->default(0);
            $t->bigInteger('peer_head_seq')->default(0);
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->integer('adm_level')->default(1);
            $t->uuid('parent_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['join_link_events', 'peer_links', 'join_requests', 'map_source_requests', 'baseline_fetches'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_120000_create_map_source_requests', '2027_01_09_120000_create_baseline_fetches', '2027_01_23_200000_baseline_fetches_source_url'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'New box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->dir = sys_get_temp_dir().'/mps-fetch-'.Str::random(8);
        // Small pages, so one file is many pages. One step runs to the end in the test.
        // The reference spec of the test names the three tables of the made-up nodes. It lives
        // outside the baseline folder, which the tests empty between runs.
        $this->specFile = $this->dir.'-reference_spec.tsv';
        file_put_contents($this->specFile, self::SPEC);
        config(['cga.baseline.dir' => $this->dir, 'cga.baseline.page_bytes' => 64 * 1024, 'cga.baseline.step_seconds' => 600,
            'cga.map_sources.roots' => [$this->dir.'/no-roots'], 'cga.baseline.reference_spec' => $this->specFile,
            'cga.baseline.free_reserve_bytes' => 0, 'cga.baseline.bundle_url' => self::URL, 'cga.baseline.bundle_manifest_sha256' => null]);
        Cache::flush();
        // Lane core loads routes/setup_v2/*.php from routes/web.php. Until then the test loads this lane's file.
        if (! Route::has('settings.map-sources.baseline.start')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/mapserve.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
        if ($this->specFile !== '') {
            @unlink($this->specFile);
        }
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        foreach (is_dir($dir) ? scandir($dir) : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function manifest(): string
    {
        $lines = ['# map baseline, made 2026-12-15T00:00:00Z, source code 0123456789abcdef0123456789abcdef01234567, snapshot 00000003-0000001B-1', '# order, table, rows, stored bytes, sha256'];
        foreach ($this->files as $name => $bytes) {
            [$order, $rest] = explode('_', $name, 2);
            $lines[] = implode("\t", [$order, str_replace('.copy.zst', '', $rest), '3', strlen($bytes), hash('sha256', $bytes)]);
        }

        return implode("\n", $lines)."\n";
    }

    /** Writes the made-up baseline into a folder, the way export_baseline.sh leaves it. */
    private function writeBaseline(string $dir): void
    {
        @mkdir($dir, 0775, true);
        foreach ($this->files as $name => $bytes) {
            file_put_contents($dir.'/'.$name, $bytes);
        }
        file_put_contents($dir.'/'.BaselineFiles::MANIFEST, $this->manifest());
        file_put_contents($dir.'/'.BaselineFiles::SPEC, self::SPEC);
    }

    private function makeFiles(): void
    {
        $this->files = ['01_jurisdictions.copy.zst' => random_bytes(200 * 1024 + 17), '02_legislatures.copy.zst' => random_bytes(70 * 1024), '03_legislature_districts.copy.zst' => random_bytes(900)];
    }

    /** The bundle as `baseline:publish` writes it on the box that publishes it. */
    private function bundleJson(): string
    {
        return json_encode(['protocol' => BaselineBundle::PROTOCOL, 'version' => 1, 'manifest_sha256' => hash('sha256', $this->manifest()),
            'spec_sha256' => hash('sha256', self::SPEC), 'commit' => '0123456789abcdef0123456789abcdef01234567',
            'files' => count($this->files), 'bytes' => array_sum(array_map('strlen', $this->files)), 'published_at' => '2026-12-20T00:00:00+00:00']);
    }

    /** The web host of the bundle: plain files, byte ranges. */
    private function serveBundle(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            $url = $request->url();
            if (! str_starts_with($url, self::URL.'/')) {
                return Http::response('', 404);
            }
            $name = rawurldecode(substr($url, strlen(self::URL) + 1));
            if ($name === BaselineBundle::DESCRIPTOR) {
                return Http::response($this->bundleJson());
            }
            if ($name === BaselineFiles::MANIFEST) {
                return Http::response($this->manifest());
            }
            if ($name === BaselineFiles::SPEC) {
                return Http::response(self::SPEC);
            }
            if (! isset($this->files[$name])) {
                return Http::response('', 404);
            }
            $bytes = $this->files[$name];
            if ($this->rangeStatus === 200) {
                return Http::response($bytes, 200, ['Content-Length' => (string) strlen($bytes)]);
            }
            preg_match('/^bytes=(\d+)-(\d+)$/', (string) $request->header('Range')[0], $m);
            $from = (int) $m[1];
            $to = min((int) $m[2], strlen($bytes) - 1);
            $this->asked[] = [$name, $from];

            return Http::response(substr($bytes, $from, $to - $from + 1), 206, ['Content-Range' => "bytes $from-$to/".strlen($bytes)]);
        });
    }

    private function runSteps(string $id): array
    {
        $fetch = app(BaselineFetch::class);
        for ($i = 0; $i < 50 && $fetch->step($id); $i++) {
        }

        return $fetch->find($id);
    }

    private function offsetsOf(string $file): array
    {
        return array_values(array_map(fn ($a) => $a[1], array_filter($this->asked, fn ($a) => $a[0] === $file)));
    }

    public function test_publish_checks_and_measures_every_file_and_writes_the_bundle(): void
    {
        $this->makeFiles();
        // No baseline on this box: nothing is written.
        $this->artisan('baseline:publish')->assertExitCode(1);
        $this->assertFileDoesNotExist(BaselineFiles::outDir().'/'.BaselineBundle::DESCRIPTOR);

        $this->writeBaseline(BaselineFiles::outDir());
        $bytes = array_sum(array_map('strlen', $this->files));
        $this->artisan('baseline:publish')->assertExitCode(0);
        $bundle = json_decode((string) file_get_contents(BaselineFiles::outDir().'/'.BaselineBundle::DESCRIPTOR), true);
        $this->assertSame(BaselineBundle::PROTOCOL, $bundle['protocol']);
        $this->assertSame(3, $bundle['files']);
        $this->assertSame($bytes, $bundle['bytes']);
        $this->assertSame(hash('sha256', $this->manifest()), $bundle['manifest_sha256']);
        $this->assertSame('0123456789abcdef0123456789abcdef01234567', $bundle['commit']);

        // A file that differs from its manifest line, at the same size, is refused and named.
        $name = '02_legislatures.copy.zst';
        $bad = $this->files[$name];
        $bad[0] = chr(ord($bad[0]) ^ 0xFF);
        file_put_contents(BaselineFiles::outDir().'/'.$name, $bad);
        $result = app(BaselineBundle::class)->publish();
        $this->assertFalse($result['ok']);
        $this->assertSame('checksum', $result['reason']);
        $this->assertSame($name, $result['file']);
    }

    public function test_the_step_shows_the_measured_size_of_the_published_bundle(): void
    {
        $this->makeFiles();
        $this->serveBundle();
        $bytes = array_sum(array_map('strlen', $this->files));
        $described = app(BaselineBundle::class)->describe();
        $this->assertSame(['url' => self::URL, 'bytes' => $bytes, 'files' => 3, 'manifest_sha256' => hash('sha256', $this->manifest()),
            'commit' => '0123456789abcdef0123456789abcdef01234567'], $described);

        // The step of the first start reads the size before any download starts.
        $step = new \App\Services\Setup\Steps\S4_1;
        $shape = (new \ReflectionMethod($step, 'shape'))->invoke($step, [], null, null, null, [], null, [], false, $described);
        $this->assertSame($bytes, $shape['download_bytes']);
        $this->assertFalse($shape['sizes_are_samples']);
        // With no published bundle, no size is made up.
        $shape = (new \ReflectionMethod($step, 'shape'))->invoke($step, [], null, null, null, [], null, [], false, null);
        $this->assertNull($shape['download_bytes']);

        // A pin that differs from the bundle refuses it.
        Cache::flush();
        config(['cga.baseline.bundle_manifest_sha256' => str_repeat('0', 64)]);
        $this->assertNull(app(BaselineBundle::class)->describe());
        // An address that is not https is never used.
        config(['cga.baseline.bundle_manifest_sha256' => null, 'cga.baseline.bundle_url' => 'http://data.example.org/community']);
        $this->assertFalse(BaselineBundle::configured());
    }

    public function test_a_fresh_box_with_no_linked_box_downloads_the_bundle_in_pages(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $this->makeFiles();
        $this->serveBundle();
        $this->assertSame(0, DB::table('federation_peers')->count());
        $this->assertSame(0, DB::table('peer_links')->count());

        // The operator starts it with no node named, the same as the download card of the step.
        $start = $this->actingAs($op)->postJson('/settings/map-sources/baseline/start', [])->assertOk()
            ->assertJsonPath('fetch.state', 'listed')->assertJsonPath('fetch.files_total', 3)
            ->assertJsonPath('fetch.source_node', null)->assertJsonPath('fetch.source_url', self::URL);
        $id = $start->json('fetch.id');
        Queue::assertPushed(FetchBaselineJob::class, fn ($job) => $job->fetchId === $id);

        $row = $this->runSteps($id);
        $this->assertSame('fetched', $row['state']);
        $this->assertSame(array_sum(array_map('strlen', $this->files)), $row['bytes_done']);
        foreach ($this->files as $name => $bytes) {
            $this->assertSame($bytes, file_get_contents(BaselineFiles::outDir().'/'.$name));
        }
        $this->assertSame($this->manifest(), file_get_contents(BaselineFiles::outDir().'/'.BaselineFiles::MANIFEST));
        // The spec the load reads is this box's own.
        $this->assertSame(self::SPEC, file_get_contents(BaselineFiles::outDir().'/'.BaselineFiles::SPEC));
        // Chunks: the big file came in pages of 64 KB, in order.
        $this->assertSame([0, 65536, 131072, 196608], $this->offsetsOf('01_jurisdictions.copy.zst'));
        // Every page asked for a byte range of at most one page.
        Http::assertNotSent(fn (OutgoingRequest $r) => str_ends_with($r->url(), '.copy.zst')
            && (preg_match('/^bytes=(\d+)-(\d+)$/', (string) ($r->header('Range')[0] ?? ''), $m) !== 1 || (int) $m[2] - (int) $m[1] + 1 > 64 * 1024));
    }

    public function test_a_stopped_download_resumes_from_the_bytes_on_disk(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $this->makeFiles();
        $this->serveBundle();
        $name = '01_jurisdictions.copy.zst';
        $size = strlen($this->files[$name]);
        $fetch = app(BaselineFetch::class);

        // A kill at any byte: the next step asks from that byte.
        foreach ([1, 65535, 65536, 150001, $size - 1] as $k) {
            $this->removeDir($this->dir);
            DB::table('baseline_fetches')->delete();
            $this->asked = [];
            $id = $fetch->start($op, '')['fetch']['id'];
            file_put_contents(BaselineFiles::incomingDir().'/'.$name.'.part', substr($this->files[$name], 0, $k));
            $this->assertSame('fetched', $this->runSteps($id)['state'], "kill at $k");
            $this->assertSame($k, $this->offsetsOf($name)[0], "kill at $k");
            $this->assertSame($this->files[$name], file_get_contents(BaselineFiles::outDir().'/'.$name), "kill at $k");
        }

        // A stop, then a new start: the files already here are not asked for again.
        $this->removeDir($this->dir);
        DB::table('baseline_fetches')->delete();
        $this->asked = [];
        $first = $fetch->start($op, '')['fetch']['id'];
        file_put_contents(BaselineFiles::incomingDir().'/'.$name, $this->files[$name]);
        file_put_contents(BaselineFiles::incomingDir().'/02_legislatures.copy.zst.part', substr($this->files['02_legislatures.copy.zst'], 0, 1000));
        $fetch->stop($op);
        $this->assertSame('stopped', $fetch->find($first)['error']);
        $second = $fetch->start($op, '')['fetch'];
        $this->assertSame(self::URL, $second['source_url']);
        $this->assertSame(1, $second['files_done']);
        $this->assertSame($size + 1000, $second['bytes_done']);
        $this->assertSame('fetched', $this->runSteps($second['id'])['state']);
        $this->assertSame([], $this->offsetsOf($name));
        $this->assertSame([1000, 1000 + 65536], $this->offsetsOf('02_legislatures.copy.zst'));
    }

    public function test_a_download_whose_worker_was_killed_goes_on_by_itself(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $this->makeFiles();
        $this->serveBundle();
        $fetch = app(BaselineFetch::class);
        $this->assertFalse($fetch->wake(), 'With no download there is nothing to wake.');
        $id = $fetch->start($op, '')['fetch']['id'];
        $name = '01_jurisdictions.copy.zst';
        file_put_contents(BaselineFiles::incomingDir().'/'.$name.'.part', substr($this->files[$name], 0, 65536));
        Queue::assertPushed(FetchBaselineJob::class, 1);

        // The download just wrote its progress: its worker lives and is left alone.
        $this->assertFalse($fetch->wake());
        $this->travel(20)->minutes();
        // A step that checks a long file writes no progress, but it holds the lock.
        $lock = BaselineFetch::writeLock();
        $this->assertFalse($fetch->wake());
        BaselineFetch::releaseLock($lock);
        Queue::assertPushed(FetchBaselineJob::class, 1);

        // The worker is gone: one new step is sent, once, and it goes on from the bytes on disk.
        $this->assertTrue($fetch->wake());
        $this->assertFalse($fetch->wake());
        Queue::assertPushed(FetchBaselineJob::class, 2);
        // The lost message comes back from the queue later. It does not end the download.
        (new FetchBaselineJob($id))->failed(new \Illuminate\Queue\MaxAttemptsExceededException('lost'));
        $this->assertSame('listed', $fetch->find($id)['state']);
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $this->assertSame(65536, $this->offsetsOf($name)[0]);
        $this->travel(20)->minutes();
        $this->assertFalse($fetch->wake(), 'A finished download is not woken.');

        // Any other failure of a step still ends the run.
        DB::table('baseline_fetches')->where('id', $id)->update(['state' => 'fetching']);
        (new FetchBaselineJob($id))->failed(new \RuntimeException('x'));
        $this->assertSame('step_failed', $fetch->find($id)['error']);
        $this->assertSame(1, collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => $e->description === 'baseline-fetch-wake')->count());
    }

    public function test_a_wrong_file_or_list_is_refused(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $this->makeFiles();
        $this->serveBundle();
        $fetch = app(BaselineFetch::class);

        // A manifest that differs from the pin: nothing is listed, nothing is fetched.
        config(['cga.baseline.bundle_manifest_sha256' => str_repeat('1', 64)]);
        $result = $fetch->start($op, '');
        $this->assertFalse($result['ok']);
        $this->assertSame('bundle_failed', $result['reason']);
        $this->assertSame([], $this->asked);
        config(['cga.baseline.bundle_manifest_sha256' => hash('sha256', $this->manifest())]);

        // A host that changes a file after the list: the file is fetched again once, then the run fails and names it.
        $id = $fetch->start($op, '')['fetch']['id'];
        $this->files['03_legislature_districts.copy.zst'] = random_bytes(900);
        $row = $this->runSteps($id);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('bad_checksum', $row['error']);
        $this->assertSame('03_legislature_districts.copy.zst', $row['error_file']);

        // A host that ignores ranges: a file larger than one page is refused, nothing past the page is kept.
        $this->removeDir($this->dir);
        DB::table('baseline_fetches')->delete();
        $this->makeFiles();
        config(['cga.baseline.bundle_manifest_sha256' => null]);
        $this->rangeStatus = 200;
        $id = $fetch->start($op, '')['fetch']['id'];
        $row = $this->runSteps($id);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('page_invalid', $row['error']);
        $this->assertSame('01_jurisdictions.copy.zst', $row['error_file']);
    }

    public function test_the_downloaded_bundle_is_loaded_and_the_map_accepted(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $this->makeFiles();
        $this->serveBundle();
        $id = app(BaselineFetch::class)->start($op, '')['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);

        // The host load (scripts/baseline/load_baseline.sh through baseline:host) claims the run,
        // and its report accepts the map through the one acceptance path.
        $sha = hash('sha256', $this->manifest());
        $accept = \Mockery::mock(MapAcceptanceService::class);
        $accept->shouldReceive('accept')->once()->withArgs(fn (MapAcceptanceOptions $o) => $o->mode === 'manual')
            ->andReturnUsing(function () {
                DB::table('instance_settings')->update(['map_accepted_at' => now()]);

                return new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED);
            });
        $this->app->instance(MapAcceptanceService::class, $accept);
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->once()->withArgs(fn ($module, $event, $payload) => $event === 'baseline.loaded' && $payload['manifest_sha256'] === $sha)
            ->andReturn(new AuditEntry);
        $this->app->instance(AuditService::class, $audit);

        $this->artisan('baseline:host', ['step' => 'claim'])->expectsOutput(json_encode(['id' => $id, 'action' => 'baseline_load']))->assertExitCode(0);
        // The claim makes the marks folder and the log, owned by the account that owns the code: the host step runs as it.
        foreach ([BaselineFiles::loadDir(), $this->dir.'/load.log'] as $path) {
            $this->assertFileExists($path);
            $this->assertSame(fileowner(base_path('artisan')), fileowner($path));
        }
        $this->artisan('baseline:host', ['step' => 'report', 'id' => $id, '--message' => 'Loaded.'])->assertExitCode(0);
        $this->assertSame('loaded', app(BaselineFetch::class)->find($id)['state']);
        $this->assertNotNull(DB::table('instance_settings')->value('map_accepted_at'));
    }

    public function test_the_command_downloads_the_bundle_with_no_node_named(): void
    {
        $this->makeFiles();
        $this->serveBundle();
        $this->artisan('baseline:fetch')->assertExitCode(0);
        $this->assertSame('fetched', app(BaselineFetch::class)->state()['state']);
        $this->assertSame(self::URL, app(BaselineFetch::class)->state()['source_url']);

        // No published bundle and no node: the command asks for a node.
        DB::table('baseline_fetches')->delete();
        $this->removeDir($this->dir);
        config(['cga.baseline.bundle_url' => null]);
        $this->artisan('baseline:fetch')->assertExitCode(1);
    }
}
