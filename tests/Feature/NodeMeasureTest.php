<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\Node\MeasureSelfJob;
use App\Models\User;
use App\Services\Node\Measure\MeasureReader;
use App\Services\Node\NodeMeasure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0514 - `node:measure` stores what each service of the node uses and reports the need of each kit.
 * Every read from the box is a fixed answer here, so the test needs no Linux host, no PostgreSQL and no Redis.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class NodeMeasureTest extends TestCase
{
    private const MIB = 1048576;

    private NodeMeasureFakeReader $reader;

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
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('node_measure_samples');
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households', '2026_12_17_160000_create_node_measure_samples'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        config(['node_measure.host_file' => '/fake/host.tsv', 'node_measure.service' => null, 'node_measure.process_factor' => 3, 'node_measure.process_slack' => 20, 'node_measure.keep_days' => 60]);
        $this->reader = new NodeMeasureFakeReader;
        $this->app->instance(MeasureReader::class, $this->reader);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** One stored sample of a service at a moment in the past. */
    private function sample(string $service, int $processes, int $minutesAgo, string $source = 'cgroup'): void
    {
        DB::table('node_measure_samples')->insert([
            'id' => (string) Str::uuid(), 'service' => $service, 'source' => $source,
            'memory_bytes' => 64 * self::MIB, 'memory_kind' => 'measured', 'processes' => $processes,
            'sampled_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    /** A box with the app container, a database with two databases, two Redis servers and a host file. */
    private function fullBox(): void
    {
        $this->reader->files += [
            '/proc/1/cmdline' => "php-fpm: master process (/usr/local/etc/php-fpm.conf)\0",
            '/sys/fs/cgroup/memory.current' => (300 * self::MIB)."\n",
            '/sys/fs/cgroup/memory.stat' => "anon 1\ninactive_file ".(100 * self::MIB)."\nactive_file 5\n",
            '/sys/fs/cgroup/memory.max' => "max\n",
            '/sys/fs/cgroup/pids.current' => "14\n",
            '/fake/host.tsv' => "nginx\t20MiB / 256MiB\t5\npostgres\t900MiB / 5GiB\t30\nmatrix\t300MiB / 1GiB\t40\nnot a name!\t1MiB / 2MiB\t1\n",
        ];
        $this->reader->written = now()->getTimestamp();
        $this->reader->databases = ['fair_constitution' => 3000 * self::MIB, 'matrix' => 1000 * self::MIB];
        $this->reader->redis = [
            'cache' => ['Memory' => ['used_memory_rss' => 50 * self::MIB, 'maxmemory' => 2048 * self::MIB], 'Clients' => ['connected_clients' => 7]],
            'default' => ['used_memory_rss' => 10 * self::MIB, 'maxmemory' => 0, 'connected_clients' => 3],
        ];
    }

    public function test_the_command_stores_a_sample_of_every_service_it_can_read(): void
    {
        Bus::fake();
        $this->fullBox();

        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, $this->artisan('node:measure'));
        $out = Artisan::output();

        // Every step shows its place in the run and its time.
        $this->assertStringContainsString('[1/9] This container.', $out);
        $this->assertStringContainsString('Database fair_constitution.', $out);
        $this->assertStringContainsString('s so far)', $out);
        Bus::assertDispatched(MeasureSelfJob::class);

        $app = DB::table('node_measure_samples')->where('service', 'app')->first();
        $this->assertSame('cgroup', $app->source);
        // The file cache the kernel can give back is taken off: 300 less 100.
        $this->assertSame(200 * self::MIB, (int) $app->memory_bytes);
        $this->assertNull($app->memory_limit_bytes);
        $this->assertSame(14, (int) $app->processes);

        $db = DB::table('node_measure_samples')->where('service', 'postgres')->where('source', 'database')->first();
        $this->assertSame(4000 * self::MIB, (int) $db->disk_bytes);
        $this->assertSame('configured', $db->memory_kind);
        $this->assertSame(9, (int) $db->processes);

        $this->assertSame(50 * self::MIB, (int) DB::table('node_measure_samples')->where('service', 'redis')->value('memory_bytes'));
        $this->assertSame(10 * self::MIB, (int) DB::table('node_measure_samples')->where('service', 'redis_queue')->value('memory_bytes'));
        // The host file adds the containers the app cannot see. A line that is no service name is left out.
        $this->assertSame(3, DB::table('node_measure_samples')->where('source', 'host')->count());
        $this->assertSame(5, (int) DB::table('node_measure_samples')->where('service', 'nginx')->value('processes'));
    }

    public function test_the_report_states_the_need_of_each_kit_next_to_the_host(): void
    {
        Bus::fake();
        $this->fullBox();
        $measure = app(NodeMeasure::class);
        foreach ($measure->plan() as $step) {
            $step['run']();
        }

        $report = app(NodeMeasure::class)->report();
        $this->assertSame(8000000 * 1024, $report['host']['memory_bytes']);
        $kits = collect($report['kits'])->keyBy('id');
        $this->assertSame(['individual', 'household', 'organization', 'community'], $kits->keys()->all());

        // Individual: nginx 20, app 200, database 900 (the measured number wins over the configured share), Redis 50 and 10.
        $this->assertSame(1180 * self::MIB, $kits['individual']['memory_bytes']);
        $this->assertSame(['scheduler', 'horizon'], $kits['individual']['not_measured']);
        $this->assertSame(4000 * self::MIB, $kits['individual']['disk_bytes']);
        $this->assertTrue($kits['individual']['fits']);
        $this->assertFalse($kits['individual']['has_configured']);
        $this->assertSame($kits['individual']['memory_bytes'], $kits['household']['memory_bytes']);

        // Community adds the chat server, which the host file measured. The others it adds are not measured.
        $this->assertSame(300 * self::MIB, $kits['community']['memory_bytes'] - $kits['individual']['memory_bytes']);
        $this->assertContains('livekit', $kits['community']['not_measured']);
        $this->assertContains('etl', $kits['community']['not_measured']);

        $services = collect($report['services'])->keyBy('id');
        $this->assertSame('measured', $services['postgres']['memory_kind']);
        $this->assertSame(30, $services['postgres']['processes']);
        $this->assertSame(4000 * self::MIB, $services['postgres']['disk_bytes']);
        $this->assertSame(2048 * self::MIB, $services['redis']['memory_limit_bytes']);
        $this->assertSame([], $report['warnings']);
        // With no mount table the application folder is still reported as one disk.
        $this->assertSame([['uses' => ['app'], 'total' => 100 * 1024 * self::MIB, 'free' => 40 * 1024 * self::MIB, 'pct' => 60.0]], $report['host']['disks']);
    }

    public function test_without_a_measured_database_number_the_configured_share_is_used_and_marked(): void
    {
        Bus::fake();
        $this->fullBox();
        unset($this->reader->files['/fake/host.tsv']);
        foreach (app(NodeMeasure::class)->plan() as $step) {
            $step['run']();
        }

        $report = app(NodeMeasure::class)->report();
        $kit = collect($report['kits'])->firstWhere('id', 'individual');
        $this->assertTrue($kit['has_configured']);
        // app 200, database share 128, Redis 50 and 10.
        $this->assertSame(388 * self::MIB, $kit['memory_bytes']);
        $this->assertSame(['nginx', 'scheduler', 'horizon'], $kit['not_measured']);
    }

    public function test_the_host_file_is_stored_once(): void
    {
        $this->fullBox();
        $measure = app(NodeMeasure::class);

        $this->assertSame('3 containers stored from the file.', $measure->takeHostFile());
        $this->assertSame('The file was stored before. Nothing new.', $measure->takeHostFile());
        $this->assertSame(3, DB::table('node_measure_samples')->count());

        unset($this->reader->files['/fake/host.tsv']);
        $this->assertStringStartsWith('No file.', $measure->takeHostFile());
    }

    public function test_a_container_names_itself_from_its_main_program_and_older_hosts_are_read(): void
    {
        // An older host keeps one folder per kind of number.
        $this->reader->files = [
            '/proc/meminfo' => "MemTotal:        4000000 kB\n",
            '/proc/1/cmdline' => "php\0artisan\0schedule:work\0",
            '/sys/fs/cgroup/memory/memory.usage_in_bytes' => (90 * self::MIB)."\n",
            '/sys/fs/cgroup/memory/memory.stat' => "cache 1\ninactive_file 7\ntotal_inactive_file ".(10 * self::MIB)."\n",
            '/sys/fs/cgroup/memory/memory.limit_in_bytes' => "9223372036854771712\n",
            '/sys/fs/cgroup/pids/pids.current' => "9104\n",
        ];
        $row = app(NodeMeasure::class)->sampleSelf();
        $this->assertSame('scheduler', $row['service']);
        $this->assertSame(80 * self::MIB, $row['memory_bytes']);
        // A limit above the memory of the host means no limit.
        $this->assertNull($row['memory_limit_bytes']);
        $this->assertSame(9104, $row['processes']);
        // The clock's command since 2026-12-16, with the small init of Docker as process 1.
        $this->reader->files['/proc/1/cmdline'] = "/sbin/docker-init\0--\0/usr/local/bin/fc-entrypoint.sh\0php\0artisan\0clock:work\0";
        $this->assertSame('scheduler', app(NodeMeasure::class)->serviceName());

        $this->reader->files['/proc/1/cmdline'] = "php\0artisan\0horizon\0";
        (new MeasureSelfJob)->handle(app(NodeMeasure::class));
        $this->assertSame(1, DB::table('node_measure_samples')->where('service', 'horizon')->count());

        // With no cgroup file the process entries of /proc are counted.
        $this->reader->files = ['/proc/1/cmdline' => "php-fpm\0"];
        $this->reader->entries = 21;
        $row = app(NodeMeasure::class)->sampleSelf();
        $this->assertSame('app', $row['service']);
        $this->assertNull($row['memory_bytes']);
        $this->assertSame(21, $row['processes']);
    }

    public function test_a_process_count_far_above_the_earlier_samples_is_flagged(): void
    {
        // The scheduler held about twelve processes in its first samples. Now it holds nine thousand.
        foreach ([11, 12, 12, 13, 14] as $i => $n) {
            $this->sample('scheduler', $n, 600 - $i * 60);
        }
        $this->sample('scheduler', 9000, 1);
        // A small service that grows by a few processes is not flagged.
        foreach ([2, 2, 2] as $i => $n) {
            $this->sample('nginx', $n, 600 - $i * 60, 'host');
        }
        $this->sample('nginx', 7, 1, 'host');
        // Two earlier samples are too few to compare with.
        $this->sample('horizon', 10, 120);
        $this->sample('horizon', 10, 60);
        $this->sample('horizon', 900, 1);

        $report = app(NodeMeasure::class)->report();
        $this->assertSame([['service' => 'scheduler', 'processes' => 9000, 'before' => 12]], $report['warnings']);

        $this->withoutMockingConsoleOutput();
        $this->assertSame(0, $this->artisan('node:measure', ['--self' => true]));
        $this->assertStringContainsString('scheduler holds 9000 processes', Artisan::output());
    }

    public function test_old_samples_are_removed_at_the_end_of_a_run(): void
    {
        Bus::fake();
        $this->sample('app', 5, 61 * 24 * 60);
        $this->sample('app', 5, 59 * 24 * 60);
        foreach (app(NodeMeasure::class)->plan() as $step) {
            $step['run']();
        }

        $this->assertSame(0, DB::table('node_measure_samples')->where('sampled_at', '<', now()->subDays(60))->count());
        $this->assertSame(1, DB::table('node_measure_samples')->where('sampled_at', '<', now()->subDays(58))->count());
    }

    public function test_the_page_data_needs_a_sign_in_and_shows_the_last_measurement(): void
    {
        $this->getJson('/node/health/measure')->assertUnauthorized();

        $dana = $this->person('dana@example.test');
        $this->actingAs($dana)->getJson('/node/health/measure')->assertOk()->assertExactJson(['measure' => null]);

        $this->fullBox();
        app(NodeMeasure::class)->sampleSelf();
        $this->getJson('/node/health/measure')->assertOk()
            ->assertJsonCount(4, 'measure.kits')
            ->assertJsonPath('measure.services.0.id', 'app')
            ->assertJsonPath('measure.services.0.processes', 14)
            ->assertJsonStructure(['measure' => ['measured_at', 'host' => ['memory_bytes', 'disks'], 'services', 'kits', 'warnings']]);
    }

    public function test_sizes_from_the_host_file_are_read_in_both_unit_families(): void
    {
        $this->assertSame(512 * self::MIB, NodeMeasure::bytes('512MiB'));
        $this->assertSame(1500000000, NodeMeasure::bytes(' 1.5GB '));
        $this->assertSame(0, NodeMeasure::bytes('0B'));
        $this->assertNull(NodeMeasure::bytes('--'));
    }
}

/** Fixed answers in place of the box: files, disks, the database and Redis. */
class NodeMeasureFakeReader extends MeasureReader
{
    /** @var array<string, string> */
    public array $files = ['/proc/meminfo' => "MemTotal:        8000000 kB\nMemAvailable:    4000000 kB\n"];

    public ?int $written = null;

    public ?int $entries = null;

    /** @var array<string, int> */
    public array $databases = [];

    /** @var array<string, array<string, mixed>> */
    public array $redis = [];

    /** @var list<string> */
    public array $mountLines = [];

    public function file(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function modified(string $path): ?int
    {
        return isset($this->files[$path]) ? $this->written : null;
    }

    public function processEntries(): ?int
    {
        return $this->entries;
    }

    public function disk(string $path): ?array
    {
        return ['total' => 100 * 1024 * 1048576, 'free' => 40 * 1024 * 1048576];
    }

    public function mounts(): array
    {
        return $this->mountLines;
    }

    public function databaseIsPostgres(): bool
    {
        return $this->databases !== [];
    }

    public function databaseNames(): array
    {
        return array_keys($this->databases);
    }

    public function databaseBytes(string $name): ?int
    {
        return $this->databases[$name] ?? null;
    }

    public function databaseSharedBytes(): ?int
    {
        return 128 * 1048576;
    }

    public function databaseProcesses(): ?int
    {
        return 9;
    }

    public function redisHost(string $connection): string
    {
        return ['cache' => 'redis', 'default' => 'redis_queue'][$connection] ?? '';
    }

    public function redisInfo(string $connection): ?array
    {
        $info = $this->redis[$connection] ?? null;
        if ($info === null) {
            return null;
        }
        // The same flattening as the real reader, so both answer shapes of the client libraries are covered.
        $flat = [];
        foreach ($info as $key => $value) {
            if (is_array($value)) {
                foreach ($value as $inner => $innerValue) {
                    $flat[strtolower((string) $inner)] = $innerValue;
                }
            } else {
                $flat[strtolower((string) $key)] = $value;
            }
        }

        return $flat;
    }
}
