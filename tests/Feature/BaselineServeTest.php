<?php

namespace Tests\Feature;

use App\Services\Federation\BaselineFiles;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Node\MapSources;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0794 (lane mapserve) - a node serves its map baseline files to a linked node: a signed list,
 * and one byte range of one file of the manifest. A name outside the manifest is refused.
 *
 * Runs on the sqlite fixture connection. The baseline is a temp folder with small made-up
 * .copy.zst files. The asking node is a key pair, the same pattern as MapSourcesTest.
 */
class BaselineServeTest extends TestCase
{
    private string $dir;

    /** @var array<string, string> the content of each served file, by name */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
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
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Holder', 'federation_enabled' => true,
            'setup_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->dir = sys_get_temp_dir().'/mps-serve-'.Str::random(8);
        config(['cga.baseline.dir' => $this->dir, 'cga.baseline.page_bytes' => null]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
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

    /** A small baseline in the served folder: two files, the spec, and the manifest. */
    private function baseline(): string
    {
        $out = $this->dir.'/out';
        @mkdir($out, 0775, true);
        $this->files = ['01_jurisdictions.copy.zst' => random_bytes(3000), '02_legislatures.copy.zst' => random_bytes(1500)];
        $lines = ["# map baseline, made 2026-12-15T00:00:00Z, source code 0123456789abcdef0123456789abcdef01234567, snapshot 00000003-0000001B-1", '# order, table, rows, stored bytes, sha256'];
        foreach ($this->files as $name => $bytes) {
            file_put_contents("$out/$name", $bytes);
            [$order, $rest] = explode('_', $name, 2);
            $lines[] = implode("\t", [$order, str_replace('.copy.zst', '', $rest), '7', strlen($bytes), hash('sha256', $bytes)]);
        }
        file_put_contents("$out/baseline_spec.tsv", "01\tjurisdictions\t\"id\"\tSELECT 1\n02\tlegislatures\t\"id\"\tSELECT 1\n");
        $manifest = implode("\n", $lines)."\n";
        file_put_contents("$out/MANIFEST.tsv", $manifest);

        return $manifest;
    }

    /** A trusted node of this box, with its signing key. */
    private function peer(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['server_id' => (string) Str::uuid(), 'url' => 'https://oak.example.test', 'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => 'Oak', 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function fromNode(array $node, string $target): TestResponse
    {
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('GET', $target, $at, ''), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('GET', $target, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    public function test_the_list_is_signed_and_names_the_manifest_its_sha_and_the_commit(): void
    {
        $manifest = $this->baseline();
        $oak = $this->peer();

        $answer = $this->fromNode($oak, '/api/federation/baseline/list')->assertOk()->json();
        $identity = app(InstanceIdentityService::class);
        $this->assertTrue(InstanceIdentityService::verify($identity->publicKey(), $answer['payload'], $answer['signature']));
        $doc = json_decode($answer['payload'], true);
        $this->assertSame($manifest, $doc['manifest']);
        $this->assertSame(hash('sha256', $manifest), $doc['manifest_sha256']);
        $this->assertSame('0123456789abcdef0123456789abcdef01234567', $doc['commit']);
        $this->assertStringContainsString('jurisdictions', $doc['spec']);
        $this->assertSame($identity->serverId(), $doc['server_id']);

        // A request that is not signed by a trusted node gets nothing.
        $this->getJson('/api/federation/baseline/list')->assertStatus(401);
    }

    public function test_a_byte_range_of_a_manifest_file_is_served(): void
    {
        $this->baseline();
        $oak = $this->peer();

        $page = $this->fromNode($oak, '/api/federation/baseline/file?name=01_jurisdictions.copy.zst&offset=100&len=500')->assertOk();
        $this->assertSame(substr($this->files['01_jurisdictions.copy.zst'], 100, 500), $page->getContent());
        $page->assertHeader('X-Baseline-Total-Bytes', '3000');
        $page->assertHeader('X-Baseline-Sha256', hash('sha256', $this->files['01_jurisdictions.copy.zst']));

        // The last page is short; an offset past the end gives no bytes.
        $tail = $this->fromNode($oak, '/api/federation/baseline/file?name=02_legislatures.copy.zst&offset=1400&len=500')->assertOk();
        $this->assertSame(substr($this->files['02_legislatures.copy.zst'], 1400), $tail->getContent());
        $this->assertSame('', $this->fromNode($oak, '/api/federation/baseline/file?name=02_legislatures.copy.zst&offset=9999&len=10')->assertOk()->getContent());
    }

    public function test_a_name_outside_the_manifest_is_refused(): void
    {
        $this->baseline();
        file_put_contents($this->dir.'/out/03_users.copy.zst', 'not in the manifest');
        file_put_contents($this->dir.'/secret.txt', 'never served');
        $oak = $this->peer();

        foreach (['03_users.copy.zst', 'MANIFEST.tsv', 'baseline_spec.tsv', '../secret.txt', '..%2Fsecret.txt', '01_jurisdictions.copy.zst.part', '/etc/passwd', ''] as $name) {
            $this->fromNode($oak, '/api/federation/baseline/file?name='.rawurlencode($name).'&offset=0&len=10')->assertNotFound();
        }
        // An offset or a length that is not a whole number is refused.
        $this->fromNode($oak, '/api/federation/baseline/file?name=01_jurisdictions.copy.zst&offset=-5&len=10')->assertStatus(422);
        $this->fromNode($oak, '/api/federation/baseline/file?name=01_jurisdictions.copy.zst&offset=0&len=1e9')->assertStatus(422);
        $this->assertNull(app(BaselineFiles::class)->readRange('03_users.copy.zst', 0, 10));
    }

    public function test_no_complete_baseline_means_nothing_is_listed(): void
    {
        $oak = $this->peer();
        $this->fromNode($oak, '/api/federation/baseline/list')->assertNotFound();

        // A manifest whose file is missing or short is not offered.
        $this->baseline();
        file_put_contents($this->dir.'/out/02_legislatures.copy.zst', 'short');
        $this->assertFalse(app(BaselineFiles::class)->available());
        $this->fromNode($oak, '/api/federation/baseline/list')->assertNotFound();
    }

    public function test_the_page_size_is_derived_and_can_be_set(): void
    {
        $page = BaselineFiles::pageBytes();
        $this->assertGreaterThanOrEqual(BaselineFiles::MIN_PAGE, $page);
        $this->assertLessThanOrEqual(BaselineFiles::MAX_PAGE, $page);

        config(['cga.baseline.page_bytes' => 100 * 1024]);
        $this->assertSame(100 * 1024, BaselineFiles::pageBytes());

        // The server never gives more than its own page, whatever is asked.
        config(['cga.baseline.page_bytes' => 64 * 1024]);
        $this->baseline();
        $this->files['01_jurisdictions.copy.zst'] = random_bytes(200 * 1024);
        file_put_contents($this->dir.'/out/01_jurisdictions.copy.zst', $this->files['01_jurisdictions.copy.zst']);
        $range = app(BaselineFiles::class)->readRange('01_jurisdictions.copy.zst', 0, 10 * 1024 * 1024);
        $this->assertSame(64 * 1024, strlen($range['bytes']));
    }

    public function test_the_map_data_answer_says_the_node_holds_the_files_and_names_other_holders(): void
    {
        $manifest = $this->baseline();
        $other = (string) Str::uuid();
        Cache::put('mapserve:baseline-holders', [$other => ['server_id' => $other, 'url' => 'https://fir.example.test']], 600);

        $answer = app(MapSources::class)->serve();
        $this->assertTrue($answer['baseline_files']);
        $this->assertSame(hash('sha256', $manifest), $answer['manifest_sha256']);
        $this->assertSame('0123456789abcdef0123456789abcdef01234567', $answer['commit']);
        $this->assertSame([['server_id' => $other, 'url' => 'https://fir.example.test']], $answer['serve_from']);
        $this->assertLessThan(65536, strlen((string) json_encode($answer)));

        // The answer from another node keeps only valid fields.
        $clean = MapSources::cleanAnswer(['baseline_files' => 'yes', 'manifest_sha256' => 'x', 'commit' => 'nope!',
            'serve_from' => [['server_id' => 'bad', 'url' => 'https://a.test'], ['server_id' => $other, 'url' => 'javascript:alert(1)'],
                ['server_id' => $other, 'url' => 'https://ok.test']] + array_fill(3, 20, ['server_id' => $other, 'url' => 'https://many.test'])]);
        $this->assertFalse($clean['baseline_files']);
        $this->assertNull($clean['manifest_sha256']);
        $this->assertNull($clean['commit']);
        $this->assertSame(['server_id' => $other, 'url' => 'https://ok.test'], $clean['serve_from'][0]);
        $this->assertCount(MapSources::MAX_SERVE_FROM, $clean['serve_from']);
    }
}
