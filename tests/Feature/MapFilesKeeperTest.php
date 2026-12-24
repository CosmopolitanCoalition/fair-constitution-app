<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Node\FetchBaselineJob;
use App\Jobs\Node\KeepMapFilesJob;
use App\Jobs\Node\PublishBaselineJob;
use App\Models\User;
use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineBundle;
use App\Services\Node\BaselineFetch;
use App\Services\Node\BaselineLoad;
use App\Services\Node\MapBundleSettings;
use App\Services\Node\MapBundleShare;
use App\Services\Node\MapFilesKeeper;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0779, W-0793 - the map data and communities files between boxes: the owner offers them to every
 * box, a stopped download goes on, and a box that lacks them gets them in the background from any
 * box that has them, checked against a list it trusts.
 *
 * Runs on the sqlite fixture connection. The other boxes are a faked HTTP client that asks this
 * application's own public address with the folder of that box, so the answers are the real ones.
 * nginx, a real download over the internet and the real load program are not run here.
 */
class MapFilesKeeperTest extends TestCase
{
    private const SPEC = "01\tjurisdictions\t\"id\", \"name\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n";

    /** The public box this software starts from, in the test. */
    private const DOOR = 'https://door.example.org';

    private const OTHER = 'https://other.example.org';

    private string $dir;

    private string $specFile = '';

    /** The files of the baseline, by name. */
    private array $files = [];

    /** Every request to another box: [host, name, first byte]. */
    private array $asked = [];

    /** The boxes that answer: host => the folder of the box. A host that is not here is down. */
    private array $boxes = [];

    /** Hosts that answer "busy" to this many file requests first. */
    private array $busyFor = [];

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
            $t->string('setup_mode')->nullable();
            $t->text('first_run')->nullable();
            $t->timestampTz('community_setup_completed_at')->nullable();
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
        foreach (['2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_120000_create_map_source_requests', '2027_01_09_120000_create_baseline_fetches', '2027_01_23_200000_baseline_fetches_source_url',
            '2027_02_02_110000_create_map_bundle_settings'] as $m) {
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
            'cga.baseline.free_reserve_bytes' => 0, 'cga.baseline.bundle_url' => null, 'cga.baseline.map_data' => null,
            'cga.federation_bootstrap_urls' => [self::DOOR], 'cga.federation_self_url' => 'https://own.example.org', 'cga.baseline.bundle_manifest_sha256' => null]);
        Cache::flush();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, ...$this->boxes, $this->dir.'-'.md5(self::DOOR), $this->dir.'-'.md5(self::OTHER)] as $dir) {
            $this->removeDir($dir);
        }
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


    /** A box that offers its files, and the network that reaches it through this application's own routes. */
    private function publicBox(string $host): string
    {
        $dir = $this->dir.'-'.md5($host);
        $this->writeBaseline($dir.'/out');
        $this->at($dir, fn () => app(BaselineBundle::class)->publish());
        $this->boxes[$host] = $dir;

        return $dir;
    }

    private function at(string $dir, \Closure $fn): mixed
    {
        $own = config('cga.baseline.dir');
        config(['cga.baseline.dir' => $dir]);
        try {
            return $fn();
        } finally {
            config(['cga.baseline.dir' => $own]);
        }
    }

    private function network(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            $parts = parse_url($request->url());
            $host = $parts['scheme'].'://'.$parts['host'];
            $name = basename($parts['path']);
            $range = $request->header('Range')[0] ?? null;
            $this->asked[] = [$host, $name, $range === null ? null : (int) substr($range, 6)];
            if (! isset($this->boxes[$host])) {
                return Http::response('', 502);
            }
            if ($range !== null && ($this->busyFor[$host] ?? 0) > 0) {
                $this->busyFor[$host]--;

                return Http::response('', 429, ['Retry-After' => '7']);
            }
            // The other box answers with its own folder and its own switch.
            $shares = MapBundleSettings::row();
            $answer = $this->at($this->boxes[$host], function () use ($parts, $range, $shares) {
                MapBundleSettings::save(['share_public' => true, 'publish_state' => null]);
                $r = $this->call('GET', $parts['path'], [], [], [], $range === null ? [] : ['HTTP_RANGE' => $range]);
                MapBundleSettings::save(['share_public' => (bool) ($shares->share_public ?? false), 'publish_state' => $shares->publish_state ?? null]);

                return $r;
            });

            return Http::response($answer->getContent(), $answer->getStatusCode(), array_filter(['Content-Range' => $answer->headers->get('Content-Range')]));
        });
    }

    private function runSteps(string $id): array
    {
        $fetch = app(BaselineFetch::class);
        for ($i = 0; $i < 50 && $fetch->step($id); $i++) {
        }

        return $fetch->find($id);
    }

    private function latest(): object
    {
        return DB::table('baseline_fetches')->orderByDesc('rowid')->first();
    }

    /** A map that came another way: the box has a country row. */
    private function loadAMap(): void
    {
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Sample country', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ── the files for other boxes ─────────────────────────────────────────────────────────

    public function test_the_owner_offers_the_files_after_a_check_and_any_box_downloads_them_in_parts(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->writeBaseline($this->dir.'/out');
        $ann = $this->person('ann@example.test', true);
        $first = '01_jurisdictions.copy.zst';

        // Closed until the owner opens it, also to the owner.
        $this->get('/map-bundle/'.BaselineBundle::DESCRIPTOR)->assertNotFound();

        $this->actingAs($ann)->putJson('/node/map-data', ['share' => true])->assertOk()
            ->assertJsonPath('share.on', true)->assertJsonPath('share.open', false)->assertJsonPath('share.check.state', 'queued')->assertJsonPath('share.check.total', 3);
        Queue::assertPushed(PublishBaselineJob::class, 1);
        $this->get('/map-bundle/'.$first)->assertNotFound();

        app(MapBundleShare::class)->run((string) MapBundleSettings::row()->publish_token);
        $this->getJson('/node/map-data/data')->assertOk()->assertJsonPath('share.open', true)->assertJsonPath('share.check.done', 3)
            ->assertJsonPath('share.published.bytes', array_sum(array_map('strlen', $this->files)));

        // A box with no account here downloads, gets no cookie, and can go on from any byte.
        auth()->logout();
        $doc = $this->get('/map-bundle/'.BaselineBundle::DESCRIPTOR)->assertOk();
        $this->assertSame(hash('sha256', $this->manifest()), $doc->json('manifest_sha256'));
        $this->assertSame([], $doc->headers->getCookies());
        $part = $this->get('/map-bundle/'.$first, ['Range' => 'bytes=1000-1999'])->assertStatus(206)->assertHeader('Content-Range', 'bytes 1000-1999/'.strlen($this->files[$first]));
        $this->assertSame(substr($this->files[$first], 1000, 1000), $part->getContent());
        $tail = $this->get('/map-bundle/'.$first, ['Range' => 'bytes=-17'])->assertStatus(206);
        $this->assertSame(substr($this->files[$first], -17), $tail->getContent());
        $this->get('/map-bundle/'.$first, ['Range' => 'bytes=99999999-'])->assertStatus(416);

        // Only the names of the list answer, whatever else sits in the folder.
        file_put_contents($this->dir.'/out/04_users.copy.zst', 'x');
        file_put_contents($this->dir.'/out/load.log', 'x');
        foreach (['04_users.copy.zst', 'load.log', '..%2Fload.log', '..'] as $name) {
            $this->assertContains($this->get('/map-bundle/'.$name)->getStatusCode(), [404, 302], $name);
        }
        $this->post('/map-bundle/'.$first)->assertStatus(405);

        // Closed again at once.
        $this->actingAs($ann)->putJson('/node/map-data', ['share' => false])->assertOk();
        $this->get('/map-bundle/'.$first)->assertNotFound();
    }

    public function test_the_web_server_sends_the_bytes_with_a_speed_limit_when_it_can(): void
    {
        $this->makeFiles();
        $this->writeBaseline($this->dir.'/out');
        app(BaselineBundle::class)->publish();
        MapBundleSettings::save(['share_public' => true]);
        // The folder of a real box: under storage/app, where nginx has its inside location.
        $real = 'mbd-test-'.strtolower(Str::random(8));
        rename($this->dir, storage_path('app/'.$real));
        try {
            config(['cga.baseline.dir' => 'storage/app/'.$real, 'cga.baseline.public_rate_bytes' => 1048576]);
            $this->call('GET', '/map-bundle/02_legislatures.copy.zst', [], [], [], ['CGA_MAP_BUNDLE_ACCEL' => '1'])->assertOk()
                ->assertHeader('X-Accel-Redirect', '/_map_bundle/'.$real.'/out/02_legislatures.copy.zst')->assertHeader('X-Accel-Limit-Rate', '1048576');
            // A visitor cannot ask for that form with a header.
            $this->assertNull($this->get('/map-bundle/02_legislatures.copy.zst', ['CGA_MAP_BUNDLE_ACCEL' => '1', 'Range' => 'bytes=0-9'])->headers->get('X-Accel-Redirect'));
        } finally {
            rename(storage_path('app/'.$real), $this->dir);
        }
        $nginx = (string) file_get_contents(base_path('docker/nginx/default.conf'));
        $this->assertMatchesRegularExpression('#location /_map_bundle/ \{\s+internal;\s+alias /var/www/html/storage/app/;#', $nginx);
        $this->assertStringContainsString('CGA_MAP_BUNDLE_ACCEL 1;', $nginx);
    }

    public function test_without_the_web_server_no_request_holds_a_worker_for_a_whole_large_file(): void
    {
        $this->makeFiles();
        $this->writeBaseline($this->dir.'/out');
        app(BaselineBundle::class)->publish();
        MapBundleSettings::save(['share_public' => true]);
        // One page is 64 KiB here. The first file is larger, the third is smaller.
        $large = $this->get('/map-bundle/01_jurisdictions.copy.zst')->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-65535/'.strlen($this->files['01_jurisdictions.copy.zst']));
        $this->assertNotInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $large->baseResponse);
        $this->assertSame(substr($this->files['01_jurisdictions.copy.zst'], 0, 65536), $large->getContent());
        $open = $this->get('/map-bundle/01_jurisdictions.copy.zst', ['Range' => 'bytes=65536-'])->assertStatus(206);
        $this->assertSame(65536, strlen($open->getContent()));
        $small = $this->get('/map-bundle/03_legislature_districts.copy.zst')->assertStatus(200);
        $this->assertSame($this->files['03_legislature_districts.copy.zst'], $small->getContent());
    }

    public function test_all_downloads_together_stay_under_the_budget_of_a_minute(): void
    {
        $this->makeFiles();
        $this->writeBaseline($this->dir.'/out');
        app(BaselineBundle::class)->publish();
        MapBundleSettings::save(['share_public' => true]);
        config(['cga.baseline.public_total_bytes' => 100]); // 6000 bytes a minute
        // Each request comes from another box: one address has its own, smaller budget (the test below).
        $ask = fn (int $box) => $this->call('GET', '/map-bundle/01_jurisdictions.copy.zst', [], [], [], ['HTTP_RANGE' => 'bytes=0-4999', 'REMOTE_ADDR' => '198.51.100.'.$box]);
        $ask(1)->assertStatus(206);
        $ask(2)->assertStatus(206);
        $busy = $ask(3)->assertStatus(429);
        $this->assertGreaterThan(0, (int) $busy->headers->get('Retry-After'));
        $this->travel(61)->seconds();
        $ask(3)->assertStatus(206);
    }

    public function test_a_damaged_file_closes_the_offer_and_only_that_file_is_downloaded_again(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->writeBaseline($this->dir.'/out');
        $this->loadAMap();
        app(BaselineBundle::class)->publish();
        MapBundleSettings::save(['share_public' => true, 'auto_fetch' => true]);
        $bad = '02_legislatures.copy.zst';
        file_put_contents($this->dir.'/out/'.$bad, str_repeat('x', strlen($this->files[$bad])));
        touch($this->dir.'/out/'.$bad, time() - 60);

        app(MapBundleShare::class)->check();
        app(MapBundleShare::class)->run((string) MapBundleSettings::row()->publish_token);
        $this->assertSame(['failed', 'checksum', $bad], array_values((array) DB::table('map_bundle_settings')->first(['publish_state', 'publish_error', 'publish_file'])));
        $this->assertFalse(app(MapBundleShare::class)->open());

        $this->network();
        $keeper = app(MapFilesKeeper::class);
        $this->assertSame('files', $keeper->tick());
        Queue::assertPushed(KeepMapFilesJob::class);
        $this->assertNull($keeper->look());
        $end = $this->runSteps((string) $this->latest()->id);

        // Nothing is loaded: the map of this box is there already.
        $this->assertSame(BaselineFetch::KEPT, $end['state']);
        $this->assertSame($this->files[$bad], file_get_contents($this->dir.'/out/'.$bad));
        $this->assertSame([$bad], array_values(array_unique(array_column(array_filter($this->asked, fn ($a) => $a[2] !== null), 1))));
        $this->assertSame([], glob($this->dir.'/incoming/*.zst*'));
        $this->assertNull(app(BaselineLoad::class)->claim());

        // The files are whole again, so the box checks them and then offers them again.
        $this->assertSame('whole', $keeper->tick());
        $this->assertSame('queued', MapBundleSettings::row()->publish_state, 'the check starts by itself');
        app(MapBundleShare::class)->run((string) MapBundleSettings::row()->publish_token);
        $this->assertTrue(app(MapBundleShare::class)->open());
    }

    // ── the background fetch ──────────────────────────────────────────────────────────────

    public function test_a_box_whose_installer_holds_the_data_gets_it_with_no_link_and_loads_it(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        $keeper = app(MapFilesKeeper::class);

        // An older box, and a light install that left the data out, start nothing by themselves.
        $this->assertSame('off', $keeper->tick());
        config(['cga.baseline.map_data' => 'leave_out']);
        $this->assertSame('off', $keeper->tick());
        Queue::assertNothingPushed();

        config(['cga.baseline.map_data' => 'hold']);
        $this->assertSame('files', $keeper->tick());
        Queue::assertPushed(KeepMapFilesJob::class, 1);
        $this->assertSame([], $this->asked, 'the scheduler asks no other box');
        $this->assertNull($keeper->look());
        $run = $this->latest();
        $this->assertSame([self::DOOR.'/map-bundle', null], [$run->source_url, $run->requested_by]);
        Queue::assertPushed(FetchBaselineJob::class, 1);
        $this->assertSame('running', $keeper->tick());
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps((string) $run->id)['state']);
        foreach ($this->files as $name => $bytes) {
            $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $this->dir.'/out/'.$name));
        }
        $this->assertSame((string) $run->id, app(BaselineLoad::class)->claim()['id'], 'the host step loads it');
    }

    public function test_during_the_first_setup_the_files_come_and_the_load_waits_for_the_owner(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        config(['cga.baseline.map_data' => 'hold']);
        DB::table('instance_settings')->update(['setup_completed_at' => null]);
        $keeper = app(MapFilesKeeper::class);
        $this->assertNull($keeper->look());
        $run = (string) $this->latest()->id;
        $this->assertTrue(app(BaselineFetch::class)->find($run)['files_only']);
        $this->assertSame(BaselineFetch::KEPT, $this->runSteps($run)['state']);
        $this->assertNull(app(BaselineLoad::class)->claim());
        $this->assertSame('whole', $keeper->tick());

        // The setup is done. The files are here, so the load starts with no other box asked.
        DB::table('instance_settings')->update(['setup_completed_at' => now()]);
        $this->asked = [];
        $this->assertSame('load', $keeper->tick());
        $this->assertNull($keeper->look());
        $this->assertSame([], $this->asked);
        $this->assertSame(BaselineFetch::FETCHED, $this->latest()->state);
    }

    public function test_the_owner_who_asks_for_the_data_turns_a_running_files_run_into_a_load(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        $fetch = app(BaselineFetch::class);
        $this->assertTrue($fetch->start(null, '', true, self::DOOR.'/map-bundle', null, true)['ok']);
        $run = (string) $this->latest()->id;
        $this->assertTrue($fetch->start($this->person('ann@example.test', true), '')['ok']);
        $this->assertSame(1, DB::table('baseline_fetches')->count());
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps($run)['state']);
    }

    public function test_a_source_that_stops_waits_its_turn_and_the_next_box_goes_on_from_the_same_byte(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->publicBox(self::OTHER);
        $this->network();
        config(['cga.baseline.map_data' => 'hold', 'cga.baseline.step_seconds' => 1]);
        // The other box is known by its address only. No trust, no link.
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => 'Other', 'url' => self::OTHER, 'status' => 'discovered', 'created_at' => now(), 'updated_at' => now()]);
        $keeper = app(MapFilesKeeper::class);
        // The box trusts this list: it is the pin of the address the owner saved.
        MapBundleSettings::save(['bundle_url' => self::DOOR.'/map-bundle', 'manifest_sha256' => hash('sha256', $this->manifest())]);

        $this->assertNull($keeper->look());
        $first = (string) $this->latest()->id;
        // Two pages arrive, then the box is gone.
        $door = $this->boxes[self::DOOR];
        $pages = 0;
        DB::listen(function ($q) use (&$pages) {
            if (str_contains($q->sql, 'cursor_bytes') && ++$pages === 2) {
                unset($this->boxes[self::DOOR]);
            }
        });
        $this->assertSame('page_refused', $this->runSteps($first)['error']);
        $here = filesize($this->dir.'/incoming/01_jurisdictions.copy.zst.part');
        $this->assertGreaterThan(0, $here);

        $this->asked = [];
        $this->assertNull($keeper->look());
        $this->assertSame(self::OTHER.'/map-bundle', $this->latest()->source_url);
        $this->assertTrue(MapBundleSettings::waiting('address:'.self::DOOR.'/map-bundle'));
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps((string) $this->latest()->id)['state']);
        $pagesAsked = array_values(array_filter($this->asked, fn ($a) => $a[2] !== null));
        $this->assertSame([self::OTHER, '01_jurisdictions.copy.zst', $here], $pagesAsked[0]);
        $this->assertNotEmpty($door);
    }

    public function test_an_unknown_box_is_never_the_source_of_the_list(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::OTHER);
        $this->network();
        config(['cga.baseline.map_data' => 'hold']);
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => 'Other', 'url' => self::OTHER, 'status' => 'discovered', 'created_at' => now(), 'updated_at' => now()]);
        // No source this box trusts answers: the other box is not even asked.
        $this->assertSame('no_source', app(MapFilesKeeper::class)->look());
        $this->assertSame([], array_filter($this->asked, fn ($a) => $a[0] === self::OTHER));
        $this->assertSame(0, DB::table('baseline_fetches')->count(), 'a search that finds nothing leaves no failed run');

        // The trusted list is another one: the files of the other box are refused.
        MapBundleSettings::save(['sources' => null, 'bundle_url' => self::DOOR.'/map-bundle', 'manifest_sha256' => str_repeat('a', 64)]);
        $this->assertSame('no_source', app(MapFilesKeeper::class)->look());
        $this->assertSame(0, DB::table('baseline_fetches')->count());
    }

    public function test_a_box_that_a_linked_box_named_is_a_source_to_the_end_of_the_run(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::OTHER);
        $this->network();
        config(['cga.baseline.map_data' => 'hold', 'cga.federation_bootstrap_urls' => []]);
        // A linked box holds no files itself. Its signed answer names a public box that does, with
        // the sha256 of the list. This box has no row for that public box.
        $sources = \Mockery::mock(\App\Services\Node\MapSources::class)->makePartial();
        $sources->shouldReceive('linkedToBox')->andReturn([[
            'server_id' => (string) Str::uuid(), 'name' => 'Linked', 'state' => 'holds', 'baseline_files' => false, 'manifest_sha256' => null,
            'serve_from' => [['server_id' => (string) Str::uuid(), 'url' => self::OTHER, 'manifest_sha256' => hash('sha256', $this->manifest()), 'public_bundle' => true]],
        ]]);
        $this->app->instance(\App\Services\Node\MapSources::class, $sources);
        $this->assertSame(0, DB::table('federation_peers')->count());

        $this->assertNull(app(MapFilesKeeper::class)->look());
        $run = $this->latest();
        $this->assertSame(self::OTHER.'/map-bundle', $run->source_url);
        $done = $this->runSteps((string) $run->id);
        $this->assertSame([BaselineFetch::FETCHED, null], [$done['state'], $done['error']], 'the run was not ended as "the address changed"');
        // An address nobody checked stays unknown.
        $this->assertFalse(app(MapFilesKeeper::class)->knows('https://stranger.example.org/map-bundle'));
    }

    public function test_one_address_cannot_use_up_the_minute_of_every_other_box(): void
    {
        $this->makeFiles();
        $this->writeBaseline($this->dir.'/out');
        app(BaselineBundle::class)->publish();
        MapBundleSettings::save(['share_public' => true]);
        config(['cga.baseline.public_total_bytes' => 400, 'cga.baseline.public_rate_bytes' => 65536]); // 24000 bytes a minute for all
        $ask = fn (string $from) => $this->call('GET', '/map-bundle/01_jurisdictions.copy.zst', [], [], [], ['HTTP_RANGE' => 'bytes=0-5999', 'REMOTE_ADDR' => $from]);
        // One address takes half of the minute, and no more.
        $ask('198.51.100.7')->assertStatus(206);
        $ask('198.51.100.7')->assertStatus(206);
        $ask('198.51.100.7')->assertStatus(429);
        // Another box still downloads in the same minute.
        $ask('198.51.100.8')->assertStatus(206);
        $ask('198.51.100.8')->assertStatus(206);
        $ask('198.51.100.8')->assertStatus(429);
        // Now the minute of all is used up.
        $ask('198.51.100.9')->assertStatus(429);
    }

    public function test_the_page_does_not_ask_a_silent_address_again_at_every_read(): void
    {
        $this->makeFiles();
        $this->network();
        MapBundleSettings::save(['bundle_url' => self::DOOR.'/map-bundle']);
        $owner = $this->person('owner@example.org', true);
        $this->actingAs($owner)->getJson('/node/map-data/data')->assertOk()->assertJsonPath('choices.found', null);
        $this->actingAs($owner)->getJson('/node/map-data/data')->assertOk();
        $this->actingAs($owner)->getJson('/node/map-data/data')->assertOk();
        $this->assertCount(1, $this->asked, 'three reads of the card, one question to the silent host');
        // The search of the box itself and the save of the owner always ask.
        $this->assertNull(app(BaselineBundle::class)->describe(null, null, true));
        $this->assertCount(2, $this->asked);
        // When the host answers, the page shows the size again after the wait.
        $this->publicBox(self::DOOR);
        $this->travel(121)->seconds();
        $this->actingAs($owner)->getJson('/node/map-data/data')->assertJsonPath('choices.found.files', count($this->files));
    }

    public function test_a_busy_source_is_waited_for_and_the_run_goes_on(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        $this->busyFor[self::DOOR] = 1;
        $fetch = app(BaselineFetch::class);
        $fetch->start(null, '', true, self::DOOR.'/map-bundle');
        $run = (string) $this->latest()->id;
        (new FetchBaselineJob($run))->handle($fetch);
        $this->assertSame(BaselineFetch::FETCHING, $fetch->find($run)['state']);
        Queue::assertPushed(FetchBaselineJob::class, fn ($job) => $job->delay === 7);
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps($run)['state']);
    }

    public function test_a_stop_holds_until_the_owner_asks_again(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        $ann = $this->person('ann@example.test', true);
        config(['cga.baseline.map_data' => 'hold']);
        $keeper = app(MapFilesKeeper::class);
        $this->assertNull($keeper->look());
        $this->actingAs($ann)->postJson('/node/map-data/stop')->assertOk()->assertJsonPath('why', 'stopped');
        $this->travel(2)->days();
        $this->assertSame('stopped', $keeper->tick());
        $this->assertSame('stopped', $keeper->look());

        $this->postJson('/node/map-data/get')->assertOk()->assertJsonPath('why', 'files');
        Queue::assertPushed(KeepMapFilesJob::class, 1);
        $this->assertNull($keeper->look());
        $this->postJson('/node/map-data/get')->assertStatus(422)->assertJsonPath('message', 'The files are already on their way.');
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps((string) $this->latest()->id)['state']);
    }

    public function test_a_light_box_that_left_the_data_out_gets_it_when_the_owner_asks(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        config(['cga.baseline.map_data' => 'leave_out', 'light_install.profile' => 'light']);
        $keeper = app(MapFilesKeeper::class);
        $this->assertSame('off', $keeper->tick());
        $this->assertNull($keeper->ask(true));
        $this->assertNull($keeper->look());
        $this->assertSame(BaselineFetch::FETCHED, $this->runSteps((string) $this->latest()->id)['state']);
    }

    public function test_a_box_with_a_map_keeps_the_files_only_when_the_owner_wants_it(): void
    {
        Queue::fake();
        $this->makeFiles();
        $this->publicBox(self::DOOR);
        $this->network();
        $this->loadAMap();
        config(['cga.baseline.map_data' => 'hold']);
        $keeper = app(MapFilesKeeper::class);
        $this->assertSame('whole', $keeper->tick());
        $this->actingAs($this->person('ann@example.test', true))->putJson('/node/map-data', ['keep_files' => true])->assertOk();
        $this->assertSame('files', $keeper->tick());
        $this->assertNull($keeper->look());
        $this->assertSame(BaselineFetch::KEPT, $this->runSteps((string) $this->latest()->id)['state']);
        $this->assertSame(array_sum(array_map('strlen', $this->files)), app(BaselineFiles::class)->summary()['bytes']);
    }

    // ── the page ──────────────────────────────────────────────────────────────────────────

    public function test_the_address_is_a_field_of_the_page_and_wins_over_the_settings_file(): void
    {
        $this->makeFiles();
        $this->publicBox(self::OTHER);
        $this->network();
        config(['cga.baseline.bundle_url' => 'https://file.example.org/data', 'cga.baseline.bundle_manifest_sha256' => str_repeat('b', 64)]);
        $this->assertSame('https://file.example.org/data', BaselineBundle::url());
        $this->actingAs($this->person('ann@example.test', true));
        $this->getJson('/node/map-data/data')->assertJsonPath('choices.file_url', 'https://file.example.org/data')->assertJsonPath('choices.url', '');

        $this->putJson('/node/map-data', ['url' => 'http://other.example.org'])->assertStatus(422)->assertJsonValidationErrors('url');
        $this->putJson('/node/map-data', ['url' => 'https://name:word@other.example.org/x'])->assertStatus(422);
        $this->putJson('/node/map-data', ['url' => self::OTHER.'/map-bundle', 'sha256' => 'short'])->assertStatus(422)->assertJsonValidationErrors('sha256');
        $this->putJson('/node/map-data', ['url' => self::OTHER.'/map-bundle/BUNDLE.json', 'sha256' => ''])->assertOk()->assertJsonPath('answers', true)
            ->assertJsonPath('choices.found.bytes', array_sum(array_map('strlen', $this->files)));
        $this->assertSame(self::OTHER.'/map-bundle', BaselineBundle::url());
        $this->assertNull(BaselineBundle::pin(), 'the number of the settings file belongs to its own address');

        $this->putJson('/node/map-data', ['url' => ''])->assertOk()->assertJsonPath('answers', null);
        $this->assertSame('https://file.example.org/data', BaselineBundle::url());
        $this->assertSame(str_repeat('b', 64), BaselineBundle::pin());
    }

    public function test_only_the_owner_changes_something_and_everyone_reads_the_state(): void
    {
        Queue::fake();
        $this->getJson('/node/map-data/data')->assertUnauthorized();
        $this->actingAs($this->person('bo@example.test'));
        $this->getJson('/node/map-data/data')->assertOk()->assertJsonPath('can', false)->assertJsonPath('choices', null);
        foreach ([['PUT', '', ['share' => true]], ['POST', '/check', []], ['POST', '/get', []], ['POST', '/stop', []]] as [$method, $path, $body]) {
            $this->json($method, '/node/map-data'.$path, $body)->assertForbidden();
        }
        Queue::assertNothingPushed();
        $this->assertNull(MapBundleSettings::row());
    }

    public function test_the_guide_is_offered_to_the_owner_of_a_box_with_no_map(): void
    {
        $def = app(\App\Services\Flows\FlowRegistry::class)->get('map-data');
        $this->assertSame([['kind' => 'empty', 'value' => 'map-data', 'reason' => 'md_offer_empty']], \App\Services\Flows\Offers\OfferRules::of($def), 'the rule of the guide is one the offers know');
        $owner = $this->person('owner@example.org', true);
        $other = $this->person('other@example.org');
        $this->assertTrue(app(\App\Services\Flows\Offers\OfferFacts::class)->isEmpty((string) $owner->id, 'map-data'));
        $this->assertFalse(app(\App\Services\Flows\Offers\OfferFacts::class)->isEmpty((string) $other->id, 'map-data'), 'only the owner gets the files');
        $this->loadAMap();
        $this->app->forgetInstance(\App\Services\Flows\Offers\OfferFacts::class);
        $this->assertFalse($this->app->make(\App\Services\Flows\Offers\OfferFacts::class)->isEmpty((string) $owner->id, 'map-data'), 'a box with a map needs no offer');
    }

    public function test_the_words_of_the_assistant_and_the_scheduler_line(): void
    {
        Queue::fake();
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $tools = app(\App\Services\Node\MapDataTools::class);
        $this->assertStringContainsString('does not hold the map', $tools->run((string) $bo->id, 'mbd_status')['text']);
        $this->assertSame('Only the owner of this box can change this.', $tools->run((string) $bo->id, 'mbd_get')['text']);
        $this->assertStringContainsString('looks for a box', $tools->run((string) $ann->id, 'mbd_get')['text']);
        Queue::assertPushed(KeepMapFilesJob::class, 1);
        $this->assertSame('No download of the map data runs now.', $tools->run((string) $ann->id, 'mbd_stop')['text']);
        $this->assertStringContainsString("->name('map-files-keeper')->everyFiveMinutes()", (string) file_get_contents(base_path('routes/console.php')));
    }
}
