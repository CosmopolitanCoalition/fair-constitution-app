<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Node\FetchBaselineJob;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineFetch;
use App\Services\Node\BaselineLoad;
use App\Services\Node\MapSources;
use App\Services\Node\RemoteRead;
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
 * W-0794 (lane mapserve) - a fresh box fetches the map baseline files from a linked node, checks
 * each file against the signed manifest, and hands them to the host load.
 *
 * Runs on the sqlite fixture connection. The other nodes are key pairs and a faked HTTP client
 * that serves small made-up .copy.zst files from memory. A real fetch between two machines and
 * the real load are not run here.
 */
class BaselineFetchTest extends TestCase
{
    /** The spec of the made-up baseline: the same three tables as the files of a node. */
    private const SPEC = "01\tjurisdictions\t\"id\", \"name\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n";

    /** The made-up nodes of the test, by server id. */
    private array $nodes = [];

    /** Every file page asked for: [node name, file name, offset]. */
    private array $asked = [];

    private string $dir;

    private string $specFile = '';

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
        foreach (['2026_12_17_150000_instance_settings_tree_name', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_120000_create_map_source_requests', '2027_01_09_120000_create_baseline_fetches'] as $m) {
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
            'cga.baseline.free_reserve_bytes' => 0]);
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

    /**
     * A node. `files` = true gives it a baseline; `trusted` = false leaves it unknown to this box.
     * `serve_from` lists the nodes it names as holders.
     */
    private function node(string $name, bool $files = true, bool $trusted = true): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
            'files' => [], 'serve_from' => [], 'corrupt' => [], 'spec' => self::SPEC, 'oversize' => [],
        ];
        if ($files) {
            $node['files'] = ['01_jurisdictions.copy.zst' => random_bytes(200 * 1024 + 17), '02_legislatures.copy.zst' => random_bytes(70 * 1024), '03_legislature_districts.copy.zst' => random_bytes(900)];
        }
        if ($trusted) {
            DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
                'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
                'metadata' => json_encode(['reach' => ['name' => Str::slug($name).'.earth', 'datastores' => ['community_record'], 'addresses' => []]]),
                'created_at' => now(), 'updated_at' => now()]);
        }

        return $this->nodes[$node['server_id']] = $node;
    }

    private function link(User $by, array $node): void
    {
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(),
            'direction' => 'outgoing', 'kind' => 'community', 'target_label' => $node['name'], 'requester_user_id' => $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['members']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function manifest(array $node): string
    {
        $lines = ['# map baseline, made 2026-12-15T00:00:00Z, source code 0123456789abcdef0123456789abcdef01234567, snapshot 00000003-0000001B-1', '# order, table, rows, stored bytes, sha256'];
        foreach ($node['files'] as $name => $bytes) {
            [$order, $rest] = explode('_', $name, 2);
            $lines[] = implode("\t", [$order, str_replace('.copy.zst', '', $rest), '3', strlen($bytes), hash('sha256', $bytes)]);
        }

        return implode("\n", $lines)."\n";
    }

    private function sign(array $node, string $payload): string
    {
        return sodium_bin2base64(sodium_crypto_sign_detached($payload, $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    /** Every made-up node answers the map data read, the baseline list and file pages. */
    private function serveNodes(): void
    {
        Http::fake(function (OutgoingRequest $request) {
            foreach ($this->nodes as $id => $node) {
                if (! str_starts_with($request->url(), $node['url'].'/')) {
                    continue;
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $path = (string) parse_url($request->url(), PHP_URL_PATH);
                if ($path === RemoteRead::PATH) {
                    $payload = json_encode([
                        'protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $id,
                        'what' => $query['what'] ?? '', 'id' => null, 'nonce' => $query['nonce'] ?? '', 'issued_at' => now()->timestamp,
                        'data' => ['node' => $node['name'], 'loaded' => $node['files'] !== [], 'accepted' => true, 'places_estimate' => 10,
                            'baseline_files' => $node['files'] !== [], 'manifest_sha256' => $node['files'] !== [] ? hash('sha256', $this->manifest($node)) : null,
                            'commit' => null, 'serve_from' => $node['serve_from']],
                    ], JSON_UNESCAPED_SLASHES);

                    return Http::response(['protocol' => RemoteRead::PROTOCOL, 'version' => RemoteRead::VERSION, 'server_id' => $id, 'payload' => $payload, 'signature' => $this->sign($node, $payload)]);
                }
                if ($path === BaselineFetch::LIST_PATH && $node['files'] !== []) {
                    $manifest = $this->manifest($node);
                    $payload = json_encode(['protocol' => 'cga-baseline-list', 'version' => 1, 'server_id' => $id, 'issued_at' => now()->timestamp,
                        'manifest' => $manifest, 'manifest_sha256' => hash('sha256', $manifest), 'spec' => $node['spec'],
                        'commit' => '0123456789abcdef0123456789abcdef01234567'], JSON_UNESCAPED_SLASHES);

                    return Http::response(['payload' => $payload, 'signature' => $this->sign($node, $payload), 'server_id' => $id]);
                }
                if ($path === BaselineFetch::FILE_PATH && isset($node['files'][$query['name'] ?? ''])) {
                    $name = $query['name'];
                    $this->asked[] = [$node['name'], $name, (int) $query['offset']];
                    $bytes = substr($node['files'][$name], (int) $query['offset'], min((int) $query['len'], 64 * 1024));
                    if (($this->nodes[$id]['oversize'][$name] ?? false) === true) {
                        // A node that sends more than it was asked for.
                        $bytes .= str_repeat('x', (int) $query['len'] + 1);
                    }
                    if (($this->nodes[$id]['corrupt'][$name] ?? 0) > 0 && (int) $query['offset'] === 0) {
                        $this->nodes[$id]['corrupt'][$name]--;
                        $bytes[0] = chr(ord($bytes[0]) ^ 0xFF);
                    }

                    return Http::response($bytes, 200, ['X-Baseline-Total-Bytes' => (string) strlen($node['files'][$name])]);
                }

                return Http::response(['state' => 'refused'], 404);
            }

            return Http::response('', 404);
        });
    }

    /** Runs the steps of a fetch until it stops asking for another. */
    private function runSteps(string $id): array
    {
        $fetch = app(BaselineFetch::class);
        for ($i = 0; $i < 50 && $fetch->step($id); $i++) {
        }

        return $fetch->find($id);
    }

    private function offsetsOf(string $file): array
    {
        return array_values(array_map(fn ($a) => $a[2], array_filter($this->asked, fn ($a) => $a[1] === $file)));
    }

    public function test_the_operator_fetches_checks_and_hands_the_files_to_the_load(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->link($ann, $oak);
        $this->serveNodes();

        // A person who is not the operator cannot start or stop it.
        $this->actingAs($ann)->postJson('/settings/map-sources/baseline/start', ['server_id' => $oak['server_id']])->assertForbidden();
        $this->actingAs($ann)->postJson('/settings/map-sources/baseline/stop')->assertForbidden();
        Queue::assertNothingPushed();

        $start = $this->actingAs($op)->postJson('/settings/map-sources/baseline/start', ['server_id' => $oak['server_id']])->assertOk()
            ->assertJsonPath('fetch.state', 'listed')->assertJsonPath('fetch.files_total', 3)->assertJsonPath('fetch.source_node.name', 'Oak');
        $id = $start->json('fetch.id');
        Queue::assertPushed(FetchBaselineJob::class, fn ($job) => $job->fetchId === $id);
        $this->postJson('/settings/map-sources/baseline/start', ['server_id' => $oak['server_id']])->assertStatus(409)->assertJsonPath('reason', 'busy');

        $row = $this->runSteps($id);
        $this->assertSame('fetched', $row['state']);
        $this->assertSame(3, $row['files_done']);
        $this->assertSame(array_sum(array_map('strlen', $oak['files'])), $row['bytes_done']);
        // Every file is in the served folder, at the bytes of the other node, with the manifest last.
        foreach ($oak['files'] as $name => $bytes) {
            $this->assertSame($bytes, file_get_contents(BaselineFiles::outDir().'/'.$name));
        }
        $this->assertSame($this->manifest($oak), file_get_contents(BaselineFiles::outDir().'/MANIFEST.tsv'));
        // The spec the load reads is this box's own reference spec.
        $this->assertSame(self::SPEC, file_get_contents(BaselineFiles::outDir().'/baseline_spec.tsv'));
        $this->assertTrue(app(BaselineFiles::class)->available());
        // The big file came in pages of 64 KB, in order.
        $this->assertSame([0, 65536, 131072, 196608], $this->offsetsOf('01_jurisdictions.copy.zst'));

        $this->getJson('/settings/map-sources/data')->assertOk()->assertJsonPath('baseline.state', 'fetched')
            ->assertJsonPath('baseline.files_done', 3)->assertJsonPath('baseline.source_node.server_id', $oak['server_id']);
        // Every request to the other node was a signed GET.
        Http::assertNotSent(fn (OutgoingRequest $r) => $r->method() !== 'GET' || ! $r->hasHeader('X-Federation-Signature'));
    }

    public function test_a_file_resumes_after_a_kill_at_any_byte(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $name = '01_jurisdictions.copy.zst';
        $size = strlen($oak['files'][$name]);

        foreach ([1, 4096, 65535, 65536, 65537, 150001, $size - 1, $size] as $k) {
            $this->removeDir($this->dir);
            DB::table('baseline_fetches')->delete();
            $this->asked = [];
            $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
            // The worker was killed after $k bytes of the first file reached the disk.
            file_put_contents(BaselineFiles::incomingDir().'/'.$name.'.part', substr($oak['files'][$name], 0, $k));

            $row = $this->runSteps($id);
            $this->assertSame('fetched', $row['state'], "kill at $k");
            $offsets = $this->offsetsOf($name);
            $this->assertSame($k < $size ? $k : null, $offsets[0] ?? null, "kill at $k: the first page starts at the cursor");
            $this->assertSame($oak['files'][$name], file_get_contents(BaselineFiles::outDir().'/'.$name), "kill at $k");
        }

        // A stopped run, started again, goes on from the files already here.
        $this->removeDir($this->dir);
        DB::table('baseline_fetches')->delete();
        $this->asked = [];
        $fetch = app(BaselineFetch::class);
        $first = $fetch->start($op, $oak['server_id'])['fetch']['id'];
        file_put_contents(BaselineFiles::incomingDir().'/'.$name, $oak['files'][$name]);
        file_put_contents(BaselineFiles::incomingDir().'/02_legislatures.copy.zst.part', substr($oak['files']['02_legislatures.copy.zst'], 0, 1000));
        $fetch->stop($op);
        $this->assertSame('failed', $fetch->find($first)['state']);
        $this->assertSame('stopped', $fetch->find($first)['error']);
        $second = $fetch->start($op, $oak['server_id'])['fetch'];
        $this->assertSame(1, $second['files_done']);
        $this->assertSame(strlen($oak['files'][$name]) + 1000, $second['bytes_done']);
        $this->assertSame('fetched', $this->runSteps($second['id'])['state']);
        $this->assertSame([], $this->offsetsOf($name));
        $this->assertSame([1000, 1000 + 65536], $this->offsetsOf('02_legislatures.copy.zst'));
    }

    public function test_a_bad_sha256_is_fetched_again_once_then_fails_the_file(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $name = '02_legislatures.copy.zst';

        // Wrong once: the file is deleted, fetched again, and the run ends well.
        $this->nodes[$oak['server_id']]['corrupt'][$name] = 1;
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $this->assertSame($oak['files'][$name], file_get_contents(BaselineFiles::outDir().'/'.$name));
        $this->assertSame([$name], json_decode((string) DB::table('baseline_fetches')->where('id', $id)->value('retried'), true));
        $this->assertSame([0, 65536, 0, 65536], $this->offsetsOf($name));

        // Wrong twice: the run fails and names the file. The wrong file is not kept.
        $this->removeDir($this->dir);
        DB::table('baseline_fetches')->delete();
        $this->nodes[$oak['server_id']]['corrupt'][$name] = 2;
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        $row = $this->runSteps($id);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('bad_checksum', $row['error']);
        $this->assertSame($name, $row['error_file']);
        $this->assertFileDoesNotExist(BaselineFiles::incomingDir().'/'.$name);
        $this->assertFileDoesNotExist(BaselineFiles::incomingDir().'/'.$name.'.part');
        $this->assertFalse(app(BaselineFiles::class)->available());
        $this->actingAs($op)->getJson('/settings/map-sources/data')->assertOk()
            ->assertJsonPath('baseline.state', 'failed')->assertJsonPath('baseline.error_file', $name);
    }

    public function test_a_spec_that_differs_from_this_repository_is_refused_before_any_file(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $hostile = [
            // SQL in the column list.
            "01\tjurisdictions\t\"id\") FROM PROGRAM 'touch /tmp/x'; --\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n",
            // A table the reference spec does not name, with plain names.
            "01\tusers\t\"id\", \"password\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n",
            // A column the reference spec does not name.
            "01\tjurisdictions\t\"id\", \"is_operator\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n03\tlegislature_districts\t\"id\"\tSELECT 3\n",
            // A missing line: the manifest names a table the spec does not.
            "01\tjurisdictions\t\"id\", \"name\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 2\n",
        ];
        foreach ($hostile as $k => $spec) {
            DB::table('baseline_fetches')->delete();
            $this->nodes[$oak['server_id']]['spec'] = $spec;
            $result = app(BaselineFetch::class)->start($op, $oak['server_id']);
            $this->assertFalse($result['ok'], "spec $k");
            $this->assertSame('list_failed', $result['reason'], "spec $k");
            $this->assertFileDoesNotExist(BaselineFiles::incomingDir().'/baseline_spec.tsv', "spec $k");
            $this->assertFileDoesNotExist(BaselineFiles::outDir().'/baseline_spec.tsv', "spec $k");
        }
        $this->assertSame([], $this->asked);
        Queue::assertNothingPushed();

        // The same spec with other export queries is the same spec: the load does not use them.
        DB::table('baseline_fetches')->delete();
        $this->nodes[$oak['server_id']]['spec'] = str_replace('SELECT', 'SELECT /* other */', self::SPEC);
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $this->assertSame(self::SPEC, file_get_contents(BaselineFiles::outDir().'/baseline_spec.tsv'));

        // The spec of this repository is a valid reference spec.
        $this->assertNotNull(BaselineFiles::specLines((string) file_get_contents(base_path('scripts/baseline/baseline_spec.tsv'))));
    }

    public function test_the_fetch_bounds_what_the_other_node_sends(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $name = '02_legislatures.copy.zst';

        // The files do not fit on the disk with the reserve left free: nothing is asked for.
        config(['cga.baseline.free_reserve_bytes' => PHP_INT_MAX >> 2]);
        $result = app(BaselineFetch::class)->start($op, $oak['server_id']);
        $this->assertFalse($result['ok']);
        $this->assertSame('no_space', $result['reason']);
        $this->assertSame('failed', $result['fetch']['state']);
        $this->assertSame('no_space', $result['fetch']['error']);
        $this->assertSame([], $this->asked);
        Queue::assertNothingPushed();
        $this->actingAs($op)->postJson('/settings/map-sources/baseline/start', ['server_id' => $oak['server_id']])
            ->assertStatus(422)->assertJsonPath('reason', 'no_space');

        // A run whose disk fills while it runs stops at the next step.
        config(['cga.baseline.free_reserve_bytes' => 0]);
        DB::table('baseline_fetches')->delete();
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        config(['cga.baseline.free_reserve_bytes' => PHP_INT_MAX >> 2]);
        $this->assertFalse(app(BaselineFetch::class)->step($id));
        $this->assertSame('no_space', app(BaselineFetch::class)->find($id)['error']);
        $this->assertSame([], $this->asked);

        // A page larger than asked for fails the run. Nothing of it reaches the disk.
        config(['cga.baseline.free_reserve_bytes' => 0]);
        $this->removeDir($this->dir.'/incoming');
        DB::table('baseline_fetches')->delete();
        $this->nodes[$oak['server_id']]['oversize'][$name] = true;
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        $row = $this->runSteps($id);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('page_invalid', $row['error']);
        $this->assertSame($name, $row['error_file']);
        $this->assertFileDoesNotExist(BaselineFiles::incomingDir().'/'.$name.'.part');
        $this->assertSame([0], $this->offsetsOf($name));

        // A partial file larger than the list is deleted and fetched again once, then the run
        // fails. It does not start the same file again without end.
        $this->nodes[$oak['server_id']]['oversize'][$name] = false;
        $this->removeDir($this->dir.'/incoming');
        DB::table('baseline_fetches')->delete();
        $this->asked = [];
        $fetch = app(BaselineFetch::class);
        $id = $fetch->start($op, $oak['server_id'])['fetch']['id'];
        file_put_contents(BaselineFiles::incomingDir().'/'.$name.'.part', str_repeat('y', strlen($oak['files'][$name]) + 5));
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $this->assertSame([$name], json_decode((string) DB::table('baseline_fetches')->where('id', $id)->value('retried'), true));
        $this->removeDir($this->dir.'/incoming');
        $this->removeDir($this->dir.'/out');
        DB::table('baseline_fetches')->delete();
        $id = $fetch->start($op, $oak['server_id'])['fetch']['id'];
        DB::table('baseline_fetches')->where('id', $id)->update(['retried' => json_encode([$name])]);
        file_put_contents(BaselineFiles::incomingDir().'/'.$name.'.part', str_repeat('y', strlen($oak['files'][$name]) + 5));
        $row = $this->runSteps($id);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('page_invalid', $row['error']);
    }

    public function test_a_referral_to_a_node_this_box_is_not_linked_to_is_not_fetched(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $hub = $this->node('Hub', false);
        // Far holds the files. This box does not know it.
        $far = $this->node('Far', true, false);
        $this->nodes[$hub['server_id']]['serve_from'] = [['server_id' => $far['server_id'], 'url' => $far['url']]];
        $this->link($op, $hub);
        $this->serveNodes();

        $answer = $this->actingAs($op)->postJson('/settings/map-sources/baseline/start', ['server_id' => $hub['server_id']])->assertStatus(409)
            ->assertJsonPath('reason', 'link_first')->assertJsonPath('fetch.state', 'failed')->assertJsonPath('fetch.error', 'link_first');
        $this->assertSame([['server_id' => $far['server_id'], 'url' => $far['url']]], $answer->json('fetch.link_first'));
        Http::assertNotSent(fn (OutgoingRequest $r) => str_starts_with($r->url(), $far['url']));
        Queue::assertNothingPushed();
        $this->assertSame([], $this->asked);

        // The same node, known and trusted but not linked: still not fetched from.
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $far['server_id'], 'name' => 'Far', 'url' => $far['url'],
            'public_key' => $far['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
        $this->postJson('/settings/map-sources/baseline/start', ['server_id' => $hub['server_id']])->assertStatus(409)->assertJsonPath('reason', 'link_first');
        Http::assertNotSent(fn (OutgoingRequest $r) => str_starts_with($r->url(), $far['url']));

        // Once this box is linked to it, the fetch comes from that node.
        $this->link($op, $far);
        Cache::flush();
        $start = $this->postJson('/settings/map-sources/baseline/start', ['server_id' => $hub['server_id']])->assertOk()
            ->assertJsonPath('fetch.source_node.server_id', $far['server_id']);
        $this->assertSame('fetched', $this->runSteps($start->json('fetch.id'))['state']);
        $this->assertNotEmpty($this->asked);
        $this->assertSame(['Far'], array_values(array_unique(array_column($this->asked, 0))));

        // A node that is not linked at all is refused before it is asked.
        $this->postJson('/settings/map-sources/baseline/stop');
        $this->removeDir($this->dir);
        $this->postJson('/settings/map-sources/baseline/start', ['server_id' => (string) Str::uuid()])->assertStatus(422)->assertJsonPath('reason', 'not_linked');
    }

    public function test_stop_works_in_every_state(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->actingAs($op);

        // No run at all, and no table at all.
        $this->postJson('/settings/map-sources/baseline/stop')->assertOk()->assertJsonPath('ok', true);
        foreach (['listed', 'fetching', 'fetched', 'loading', 'loaded', 'failed'] as $state) {
            DB::table('baseline_fetches')->delete();
            $id = (string) Str::uuid();
            DB::table('baseline_fetches')->insert(['id' => $id, 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => $state,
                'files_total' => 3, 'created_at' => now(), 'updated_at' => now()]);
            $this->actingAs($ann)->postJson('/settings/map-sources/baseline/stop')->assertForbidden();
            $this->actingAs($op)->postJson('/settings/map-sources/baseline/stop')->assertOk()->assertJsonPath('ok', true);
            $after = DB::table('baseline_fetches')->where('id', $id)->first();
            if (in_array($state, BaselineFetch::RUNNING, true)) {
                $this->assertSame('failed', $after->state, $state);
                $this->assertSame('stopped', $after->error, $state);
            } else {
                $this->assertSame($state, $after->state, $state);
            }
            // A host load of this run ends its program.
            $this->assertTrue(app(BaselineLoad::class)->shouldStop($id), $state);
            // A second stop still works.
            $this->postJson('/settings/map-sources/baseline/stop')->assertOk();
        }
        Schema::drop('baseline_fetches');
        $this->postJson('/settings/map-sources/baseline/stop')->assertOk()->assertJsonPath('ok', true);
        $this->artisan('baseline:fetch', ['--stop' => true])->assertExitCode(0);
    }

    public function test_the_host_load_is_claimed_followed_and_closed_with_acceptance_and_one_audit_entry(): void
    {
        $sha = str_repeat('ab', 32);
        $id = (string) Str::uuid();
        DB::table('baseline_fetches')->insert(['id' => $id, 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => 'fetched',
            'manifest_sha256' => $sha, 'files_total' => 3, 'files_done' => 3, 'bytes_total' => 300, 'bytes_done' => 300, 'created_at' => now(), 'updated_at' => now()]);
        $accept = \Mockery::mock(MapAcceptanceService::class);
        $accept->shouldReceive('accept')->once()->withArgs(fn (MapAcceptanceOptions $o) => $o->mode === 'manual' && ! $o->gateOnVerifier && $o->acknowledgeOpenFlags)
            ->andReturn(new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED));
        $this->app->instance(MapAcceptanceService::class, $accept);
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->once()->withArgs(fn ($module, $event, $payload) => $event === 'baseline.loaded' && $payload['manifest_sha256'] === $sha)
            ->andReturn(new AuditEntry);
        $this->app->instance(AuditService::class, $audit);

        $this->artisan('baseline:host', ['step' => 'claim'])->expectsOutput(json_encode(['id' => $id, 'action' => 'baseline_load']))->assertExitCode(0);
        $this->artisan('baseline:host', ['step' => 'claim'])->expectsOutput('{}')->assertExitCode(0);
        $this->artisan('baseline:host', ['step' => 'status', 'id' => $id])->expectsOutput('{"stop":false}')->assertExitCode(0);

        // While it loads, the page reads the marks of the load program.
        @mkdir(BaselineFiles::loadDir(), 0775, true);
        touch(BaselineFiles::loadDir().'/jurisdictions.loaded');
        touch(BaselineFiles::loadDir().'/legislatures.loaded');
        touch(BaselineFiles::loadDir().'/jurisdictions.indexed');
        $state = app(BaselineFetch::class)->state();
        $this->assertSame('loading', $state['state']);
        $this->assertSame(['tables_total' => 3, 'loaded' => 2, 'indexed' => 1], $state['load']);

        $this->artisan('baseline:host', ['step' => 'report', 'id' => $id, '--message' => 'Loaded.'])->assertExitCode(0);
        $this->assertSame('loaded', app(BaselineFetch::class)->find($id)['state']);
        // A second report changes nothing: acceptance and the audit entry happen once.
        $this->artisan('baseline:host', ['step' => 'report', 'id' => $id, '--message' => 'Loaded.'])->assertExitCode(0);

        // A load that refused a changed file fails the run and names the file.
        $other = (string) Str::uuid();
        DB::table('baseline_fetches')->insert(['id' => $other, 'state' => 'loading', 'files_total' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('baseline:host', ['step' => 'report', 'id' => $other, '--failed' => true, '--message' => 'exit 5: FATAL sha256 mismatch: 02_legislatures.copy.zst (manifest x, file y)'])->assertExitCode(0);
        $row = app(BaselineFetch::class)->find($other);
        $this->assertSame('failed', $row['state']);
        $this->assertSame('load_checksum', $row['error']);
        $this->assertSame('02_legislatures.copy.zst', $row['error_file']);
        $this->artisan('baseline:host', ['step' => 'status', 'id' => 'not-an-id'])->assertExitCode(1);
    }

    /** W-0813: a box installed from a USB stick holds the files and no run. The command hands them to the load with no node and no network. */
    public function test_the_files_a_usb_installer_put_on_the_box_are_handed_to_the_load_with_no_node(): void
    {
        Http::fake(fn () => throw new \RuntimeException('The first start of a box from a stick asks no other computer.'));
        // No file and no node: the command names what it needs.
        $this->artisan('baseline:fetch')->assertExitCode(1);
        $this->artisan('baseline:fetch', ['--state' => true])
            ->expectsOutput(json_encode(['state' => 'absent', 'error' => null, 'error_file' => null, 'manifest_sha256' => null]))->assertExitCode(0);

        // The stick put the files, the manifest and the spec in the baseline folder.
        $stick = $this->node('Stick', true, false);
        @mkdir(BaselineFiles::outDir(), 0775, true);
        foreach ($stick['files'] as $name => $bytes) {
            file_put_contents(BaselineFiles::outDir().'/'.$name, $bytes);
        }
        file_put_contents(BaselineFiles::outDir().'/baseline_spec.tsv', self::SPEC);
        file_put_contents(BaselineFiles::outDir().'/MANIFEST.tsv', $this->manifest($stick));
        $sha = hash('sha256', $this->manifest($stick));

        $this->artisan('baseline:fetch')->assertExitCode(0);
        $run = app(BaselineFetch::class)->running();
        $this->assertSame(['fetched', $sha, 3, null], [$run['state'], $run['manifest_sha256'], $run['files_total'], $run['source_node']]);
        $this->artisan('baseline:fetch', ['--state' => true])
            ->expectsOutput(json_encode(['state' => 'fetched', 'error' => null, 'error_file' => null, 'manifest_sha256' => $sha]))->assertExitCode(0);

        // The host step loads them: the map is accepted and one audit entry names the manifest.
        $accept = \Mockery::mock(MapAcceptanceService::class);
        $accept->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED));
        $this->app->instance(MapAcceptanceService::class, $accept);
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->once()->withArgs(fn ($module, $event, $payload) => $event === 'baseline.loaded' && $payload['manifest_sha256'] === $sha)
            ->andReturn(new AuditEntry);
        $this->app->instance(AuditService::class, $audit);
        $this->artisan('baseline:host', ['step' => 'claim'])->expectsOutput(json_encode(['id' => $run['id'], 'action' => 'baseline_load']))->assertExitCode(0);
        $this->artisan('baseline:fetch', ['--state' => true])
            ->expectsOutput(json_encode(['state' => 'loading', 'error' => null, 'error_file' => null, 'manifest_sha256' => $sha]))->assertExitCode(0);
        $this->artisan('baseline:host', ['step' => 'report', 'id' => $run['id'], '--message' => 'Loaded.'])->assertExitCode(0);
        $this->artisan('baseline:fetch', ['--state' => true])
            ->expectsOutput(json_encode(['state' => 'loaded', 'error' => null, 'error_file' => null, 'manifest_sha256' => $sha]))->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_the_eta_comes_from_the_measured_rate(): void
    {
        $id = (string) Str::uuid();
        DB::table('baseline_fetches')->insert(['id' => $id, 'state' => 'fetching', 'files_total' => 3, 'files_done' => 1,
            'bytes_total' => 3000, 'bytes_done' => 1500, 'rate_bytes_from' => 500, 'rate_started_at' => now()->subSeconds(10), 'started_at' => now()->subSeconds(10),
            'created_at' => now(), 'updated_at' => now()]);
        // 1000 bytes in 10 seconds: 1500 bytes left take 15 seconds.
        $this->assertSame(15, app(BaselineFetch::class)->state()['eta_seconds']);
        // No bytes moved yet: no ETA is made up.
        DB::table('baseline_fetches')->update(['bytes_done' => 500]);
        $this->assertNull(app(BaselineFetch::class)->state()['eta_seconds']);
        // No run: the state is absent.
        DB::table('baseline_fetches')->delete();
        $this->assertSame('absent', app(BaselineFetch::class)->state()['state']);
    }

    public function test_the_command_fetches_from_a_linked_node_and_refuses_a_box_with_a_map(): void
    {
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $elm = $this->node('Elm');
        $this->link($op, $oak);
        $this->serveNodes();

        // Elm is trusted but this box has no link to it.
        $this->artisan('baseline:fetch', ['server_id' => $elm['server_id']])->assertExitCode(1);
        $this->artisan('baseline:fetch', ['server_id' => $oak['server_id']])->assertExitCode(0);
        $this->assertSame('fetched', app(BaselineFetch::class)->state()['state']);
        $this->assertTrue(app(BaselineFiles::class)->available());

        // The files are here and the load did not run: a new start goes straight to the load.
        DB::table('baseline_fetches')->update(['state' => 'failed', 'error' => 'load_failed']);
        $again = app(BaselineFetch::class)->start($op, $oak['server_id']);
        $this->assertTrue($again['ok']);
        $this->assertSame('fetched', $again['fetch']['state']);

        // A box that holds a map is never fetched into.
        DB::table('baseline_fetches')->update(['state' => 'loaded']);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Country', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('already_here', app(BaselineFetch::class)->start($op, $oak['server_id'])['reason']);
        $this->assertTrue(app(MapSources::class)->loaded());
    }

    public function test_a_stopped_or_failed_load_starts_again_after_its_first_tables_hold_rows(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $fetch = app(BaselineFetch::class);
        $load = app(BaselineLoad::class);
        $id = $fetch->start($op, $oak['server_id'])['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $this->assertFalse($fetch->loadResumable());

        // The host step claims the load. Table 01 (jurisdictions) is in, so the box holds a country row.
        $this->assertSame($id, $load->claim()['id']);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Country', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(app(MapSources::class)->loaded());
        // While it loads, a start is refused as busy, and the page offers no new start.
        $this->assertSame('busy', $fetch->start($op, '')['reason']);
        $this->assertFalse($fetch->state()['resumable']);

        // 1. The operator stops the load. A new start goes on from the files here. No node is asked.
        $fetch->stop($op);
        $this->assertTrue($fetch->state()['resumable']);
        $this->asked = [];
        $again = $this->actingAs($op)->postJson('/settings/map-sources/baseline/start', [])->assertOk()
            ->assertJsonPath('fetch.state', 'fetched')->assertJsonPath('fetch.source_node.server_id', $oak['server_id'])
            ->assertJsonPath('fetch.source_node.name', 'Oak');
        $this->assertSame([], $this->asked);

        // 2. The load fails (exit 4, an index failure, a count mismatch). The command starts it again, with no node named.
        $second = $again->json('fetch.id');
        $this->assertSame($second, $load->claim()['id']);
        $this->assertNull($load->report($second, false, 'exit 4: LOAD NOT CLEAN'));
        $this->assertSame('load_failed', $fetch->find($second)['error']);
        $this->artisan('baseline:fetch')->assertExitCode(0);
        $third = $fetch->running();
        $this->assertSame('fetched', $third['state']);

        // 3. A stop before the host step claims the run keeps the load resumable.
        $fetch->stop($op);
        $this->assertTrue($fetch->loadResumable());

        // 4. A run left in `loading` after the host step restarted is never claimed again. Stop, then start.
        $fourth = $fetch->start($op, '')['fetch']['id'];
        $this->assertSame($fourth, $load->claim()['id']);
        $this->assertNull($load->claim());
        $this->assertSame('busy', $fetch->start($op, '')['reason']);
        $fetch->stop($op);
        $fifth = $fetch->start($op, '');
        $this->assertTrue($fifth['ok']);
        $this->assertSame($fifth['fetch']['id'], $load->claim()['id']);

        // 5. Once a run of these files is loaded, the box holds its map: no new start.
        $accept = \Mockery::mock(MapAcceptanceService::class);
        $accept->shouldReceive('accept')->andReturn(new MapAcceptanceResult(MapAcceptanceResult::ACCEPTED));
        $this->app->instance(MapAcceptanceService::class, $accept);
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->andReturn(new AuditEntry);
        $this->app->instance(AuditService::class, $audit);
        $this->assertNull($load->report($fifth['fetch']['id'], true, 'Loaded.'));
        $this->assertSame('already_here', $fetch->start($op, '')['reason']);
        $this->assertFalse($fetch->state()['resumable']);
        $this->artisan('baseline:fetch')->assertExitCode(1);
    }

    // ── Wave V7 ──────────────────────────────────────────────────────────────────────────

    public function test_only_one_step_writes_into_the_baseline_folder(): void
    {
        Queue::fake();
        config(['cga.baseline.lock_wait_seconds' => 0]);
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $fetch = app(BaselineFetch::class);
        $first = $fetch->start($op, $oak['server_id'])['fetch']['id'];

        // A step of an earlier run still writes its page: it holds the lock of the folder.
        $held = BaselineFetch::writeLock();
        $this->assertNotNull($held);
        $this->asked = [];
        $this->assertTrue($fetch->step($first), 'the step comes back later');
        $this->assertSame([], $this->asked, 'a second step asked for a page while another step writes');
        $this->assertSame([], glob(BaselineFiles::incomingDir().'/*.part') ?: []);
        $this->assertSame('listed', $fetch->find($first)['state']);

        // Stop is an escape hatch: it never waits for the lock.
        $this->assertTrue($fetch->stop($op)['ok']);
        $this->assertSame('failed', $fetch->find($first)['state']);
        $this->assertFalse($fetch->step($first), 'a stopped run does not come back');

        // A quick start while the earlier step still writes is refused, and it makes no run.
        $again = $fetch->start($op, $oak['server_id']);
        $this->assertFalse($again['ok']);
        $this->assertSame('busy', $again['reason']);
        $this->assertSame(1, DB::table('baseline_fetches')->count());
        Queue::assertPushed(FetchBaselineJob::class, 1);
        $this->assertSame([], glob(BaselineFiles::incomingDir().'/*.part') ?: []);

        // The earlier step ended. The start works, and the files arrive whole.
        BaselineFetch::releaseLock($held);
        $second = $fetch->start($op, $oak['server_id']);
        $this->assertTrue($second['ok']);
        $this->assertSame('fetched', $this->runSteps($second['fetch']['id'])['state']);
        foreach ($oak['files'] as $name => $bytes) {
            $this->assertSame($bytes, file_get_contents(BaselineFiles::outDir().'/'.$name));
        }
        // The lock is free again after every step and every start.
        $free = BaselineFetch::writeLock();
        $this->assertNotNull($free);
        BaselineFetch::releaseLock($free);
    }

    public function test_a_load_whose_map_is_not_accepted_is_not_marked_loaded(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $fetch = app(BaselineFetch::class);
        $load = app(BaselineLoad::class);
        $audits = [];
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->andReturnUsing(function ($module, $event, $payload) use (&$audits) {
            $audits[] = $payload;

            return new AuditEntry;
        });
        $this->app->instance(AuditService::class, $audit);
        $answer = function (string|\Throwable $with): void {
            $accept = \Mockery::mock(MapAcceptanceService::class);
            $with instanceof \Throwable
                ? $accept->shouldReceive('accept')->once()->andThrow($with)
                : $accept->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult($with));
            $this->app->instance(MapAcceptanceService::class, $accept);
        };

        $id = $fetch->start($op, $oak['server_id'])['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        $cases = [
            [MapAcceptanceResult::MISSING_INSTANCE, 'not_accepted', 'missing_instance'],
            [MapAcceptanceResult::REQUIRES_ACKNOWLEDGMENT, 'not_accepted', 'requires_acknowledgment'],
            [new \RuntimeException('no database'), 'accept_failed', 'error'],
        ];
        foreach ($cases as [$with, $error, $outcome]) {
            $this->assertSame($id, $load->claim()['id']);
            $answer($with);
            $this->assertNull($load->report($id, true, 'Loaded.'));
            $row = $fetch->find($id);
            $this->assertSame('failed', $row['state'], $outcome.': the run reads loaded although the map was not accepted');
            $this->assertSame($error, $row['error'], $outcome);
            $last = end($audits);
            $this->assertFalse($last['accepted']);
            $this->assertSame($outcome, $last['acceptance']);
            // The tables hold their rows. A new start goes on from them and accepts again.
            $this->assertTrue($fetch->state()['resumable'], $outcome);
            $next = $fetch->start($op, '');
            $this->assertTrue($next['ok'], $outcome);
            $this->assertSame('fetched', $next['fetch']['state']);
            $id = $next['fetch']['id'];
        }

        // The acceptance says accepted: the run is loaded, with no error.
        $this->assertSame($id, $load->claim()['id']);
        $answer(MapAcceptanceResult::ALREADY_ACCEPTED);
        $this->assertNull($load->report($id, true, 'Loaded.'));
        $row = $fetch->find($id);
        $this->assertSame('loaded', $row['state']);
        $this->assertNull($row['error']);
        $this->assertTrue(end($audits)['accepted']);
        $this->assertCount(4, $audits);
    }

    public function test_a_load_beside_a_map_that_is_accepted_already_is_marked_loaded(): void
    {
        // The acceptance answers 'a build runs' or 'a halted build goes on' only when the map is
        // accepted already. The run is loaded then. It is not a failure, and the page does not
        // say that the box did not accept the map.
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $fetch = app(BaselineFetch::class);
        $load = app(BaselineLoad::class);
        $audits = [];
        $audit = \Mockery::mock(AuditService::class);
        $audit->shouldReceive('append')->andReturnUsing(function ($module, $event, $payload) use (&$audits) {
            $audits[] = $payload;

            return new AuditEntry;
        });
        $this->app->instance(AuditService::class, $audit);

        foreach ([MapAcceptanceResult::ALREADY_LIVE, MapAcceptanceResult::RESUMED, MapAcceptanceResult::ACCEPTED] as $outcome) {
            DB::table(BaselineFetch::TABLE)->delete();
            $id = $fetch->start($op, $oak['server_id'])['fetch']['id'];
            $this->assertSame('fetched', $this->runSteps($id)['state'], $outcome);
            $this->assertSame($id, $load->claim()['id']);
            $accept = \Mockery::mock(MapAcceptanceService::class);
            $accept->shouldReceive('accept')->once()->andReturn(new MapAcceptanceResult($outcome));
            $this->app->instance(MapAcceptanceService::class, $accept);
            $this->assertNull($load->report($id, true, 'Loaded.'));
            $row = $fetch->find($id);
            $this->assertSame('loaded', $row['state'], $outcome.': a run beside an accepted map reads failed');
            $this->assertNull($row['error'], $outcome);
            $last = end($audits);
            $this->assertTrue($last['accepted'], $outcome);
            $this->assertSame($outcome, $last['acceptance']);
        }
        $this->assertSame(
            [MapAcceptanceResult::ACCEPTED, MapAcceptanceResult::ALREADY_ACCEPTED, MapAcceptanceResult::ALREADY_LIVE, MapAcceptanceResult::RESUMED],
            MapAcceptanceResult::MAP_IS_ACCEPTED,
        );
    }

    public function test_a_run_left_in_loading_is_handed_out_again_when_the_host_step_follows_no_load(): void
    {
        $id = (string) Str::uuid();
        DB::table('baseline_fetches')->insert(['id' => $id, 'server_id' => (string) Str::uuid(), 'node_name' => 'Oak', 'state' => 'fetched',
            'manifest_sha256' => str_repeat('cd', 32), 'files_total' => 3, 'files_done' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $load = app(BaselineLoad::class);
        $this->assertSame(['id' => $id, 'action' => 'baseline_load'], $load->claim(true));
        $this->assertSame('loading', app(BaselineFetch::class)->find($id)['state']);

        // A host step that follows its load asks with no word: the run is not handed out twice.
        $this->assertNull($load->claim());
        $this->artisan('baseline:host', ['step' => 'claim'])->expectsOutput('{}')->assertExitCode(0);

        // The host step started again and follows no load. The run is handed out again at once:
        // the word of the host step decides, and no waiting time is part of the rule.
        DB::table('baseline_fetches')->where('id', $id)->update(['load_claimed_at' => now()->subHour()]);
        $again = $load->claim(true);
        $this->assertSame(['id' => $id, 'action' => 'baseline_load', 'reclaimed' => true], $again);
        $row = DB::table('baseline_fetches')->where('id', $id)->first();
        $this->assertSame('loading', $row->state);
        $this->assertTrue(now()->subMinute()->lt(\Illuminate\Support\Carbon::parse($row->load_claimed_at)));
        $this->artisan('baseline:host', ['step' => 'claim', '--no-load' => true])
            ->expectsOutput(json_encode(['id' => $id, 'action' => 'baseline_load', 'reclaimed' => true]))->assertExitCode(0);
        $this->assertFalse($load->shouldStop($id));

        // A run left in loading comes before a run that waits.
        $waiting = (string) Str::uuid();
        DB::table('baseline_fetches')->insert(['id' => $waiting, 'state' => 'fetched', 'files_total' => 3, 'created_at' => now()->addSecond(), 'updated_at' => now()]);
        $this->assertSame($id, $load->claim(true)['id']);

        // The operator stopped the run: it is not handed out again. The run that waits is.
        DB::table('baseline_fetches')->where('id', $id)->update(['state' => 'failed', 'error' => 'stopped']);
        $this->assertSame(['id' => $waiting, 'action' => 'baseline_load'], $load->claim(true));
    }

    public function test_a_box_that_holds_a_map_from_elsewhere_is_never_loaded_into(): void
    {
        Queue::fake();
        $op = $this->person('op@example.test', true);
        $oak = $this->node('Oak');
        $this->link($op, $oak);
        $this->serveNodes();
        $id = app(BaselineFetch::class)->start($op, $oak['server_id'])['fetch']['id'];
        $this->assertSame('fetched', $this->runSteps($id)['state']);
        // The files are here, but no load of them was ever claimed, and the box holds a map.
        app(BaselineFetch::class)->stop($op);
        DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Country', 'adm_level' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(app(BaselineFetch::class)->loadResumable());
        $this->assertSame('already_here', app(BaselineFetch::class)->start($op, '')['reason']);
        $this->assertSame('already_here', app(BaselineFetch::class)->start($op, $oak['server_id'])['reason']);
    }

    public function test_the_baseline_folder_setting_takes_only_one_folder_under_storage_app(): void
    {
        $read = function (?string $value): string {
            $old = $_SERVER['CGA_BASELINE_DIR'] ?? null;
            $oldEnv = $_ENV['CGA_BASELINE_DIR'] ?? null;
            if ($value === null) {
                unset($_SERVER['CGA_BASELINE_DIR'], $_ENV['CGA_BASELINE_DIR']);
            } else {
                $_SERVER['CGA_BASELINE_DIR'] = $_ENV['CGA_BASELINE_DIR'] = $value;
            }
            try {
                return (require base_path('config/cga/baseline.php'))['dir'];
            } finally {
                unset($_SERVER['CGA_BASELINE_DIR'], $_ENV['CGA_BASELINE_DIR']);
                if ($old !== null) {
                    $_SERVER['CGA_BASELINE_DIR'] = $old;
                }
                if ($oldEnv !== null) {
                    $_ENV['CGA_BASELINE_DIR'] = $oldEnv;
                }
            }
        };
        // The same rule as scripts/ops/bundle_supervisor.py baseline_folder().
        foreach (['/etc', '/srv/wos/baseline', 'C:/baseline', '../x', 'storage/app/../../etc', 'storage/app/a b', 'storage/app/x;rm', 'storage/app/a/b', 'baseline'] as $bad) {
            $this->assertSame('storage/app/baseline', $read($bad), $bad);
        }
        $this->assertSame('storage/app/map-baseline', $read('storage/app/map-baseline'));
        $this->assertSame('storage/app/map-baseline', $read('storage/app/map-baseline/'));
        $this->assertSame('storage/app/baseline', $read(null));
    }
}
