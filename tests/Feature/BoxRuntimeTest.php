<?php

namespace Tests\Feature;

use App\Console\Commands\AutoscalePumpCommand;
use App\Console\Commands\FailedJobsReportCommand;
use App\Console\Commands\SimPumpCommand;
use App\Jobs\Setup\WarmSetupRollupJob;
use App\Services\Setup\SetupProgressRollup;
use App\Support\RunsInFlight;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Box runtime health: idle pumps answer in one read and say so, the failed jobs
 * report removes nothing without an explicit flag, and the setup warm job rides
 * the long queue with one scan per kind.
 * Runs on the sqlite fixture connection with hand-made minimal tables.
 */
class BoxRuntimeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The run tables the pumps read. Only the columns the idle path touches.
        foreach (['sim_runs', 'autoscale_runs', 'geodata_runs', 'world_builds'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->string('status');
                $t->timestampsTz();
            });
        }

        Schema::dropIfExists('failed_jobs');
        Schema::create('failed_jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->text('payload');
            $t->text('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
    }

    protected function tearDown(): void
    {
        foreach (['sim_runs', 'autoscale_runs', 'geodata_runs', 'world_builds', 'failed_jobs', 'legislatures', 'legislature_districts', 'executives', 'judiciaries'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    /** Run one command and return [exit code, output text, number of database statements]. */
    private function tick(string $command): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $code = Artisan::call($command);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$code, Artisan::output(), $queries];
    }

    private function failedJob(string $class, string $failedAt): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => $class, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call']),
            'exception' => 'RuntimeException: test',
            'failed_at' => $failedAt,
        ]);
    }

    // ─── idle pumps ─────────────────────────────────────────────────────────

    public function test_the_simulation_pump_with_no_run_reads_once_says_so_and_takes_no_lock(): void
    {
        [$code, $out, $queries] = $this->tick('sim:pump');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No active simulation run', $out);
        $this->assertSame(1, $queries);

        // The idle tick returned before the pump lock, so the lock is free.
        $lock = Cache::lock(SimPumpCommand::EXEC_LOCK, 5);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_the_district_pump_with_no_run_and_no_world_build_reads_once_and_says_so(): void
    {
        $this->assertFalse(AutoscalePumpCommand::engineHasWork());

        [$code, $out, $queries] = $this->tick('autoscale:pump');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No active district run', $out);
        $this->assertSame(1, $queries);
    }

    public function test_the_district_pump_sees_a_run_or_a_world_build_as_work(): void
    {
        DB::table('autoscale_runs')->insert(['id' => (string) Str::uuid(), 'status' => 'done']);
        $this->assertFalse(AutoscalePumpCommand::engineHasWork());

        DB::table('world_builds')->insert(['id' => (string) Str::uuid(), 'status' => 'building']);
        $this->assertTrue(AutoscalePumpCommand::engineHasWork());

        DB::table('world_builds')->delete();
        DB::table('autoscale_runs')->insert(['id' => (string) Str::uuid(), 'status' => 'halted']);
        $this->assertTrue(AutoscalePumpCommand::engineHasWork());
    }

    public function test_the_map_data_pump_with_no_run_reads_once_and_says_so(): void
    {
        [$code, $out, $queries] = $this->tick('geodata:pump');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No active map data run', $out);
        $this->assertSame(1, $queries);
    }

    public function test_the_dashboard_snapshot_with_no_viewer_reads_nothing_and_says_so(): void
    {
        Cache::forget('autoscale.progress.viewer_seen');

        [$code, $out, $queries] = $this->tick('autoscale:progress-snapshot');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nobody is watching', $out);
        $this->assertSame(0, $queries);
    }

    public function test_one_kind_of_run_is_asked_in_one_read(): void
    {
        $this->assertFalse(RunsInFlight::active('sim'));
        $this->assertFalse(RunsInFlight::active('no-such-kind'));

        DB::table('sim_runs')->insert(['id' => (string) Str::uuid(), 'status' => 'completed']);
        $this->assertFalse(RunsInFlight::active('sim'));

        DB::table('sim_runs')->insert(['id' => (string) Str::uuid(), 'status' => 'halted']);
        $this->assertTrue(RunsInFlight::active('sim'));
    }

    // ─── failed jobs report ─────────────────────────────────────────────────

    public function test_the_report_counts_by_class_and_month_and_removes_nothing(): void
    {
        $this->failedJob('App\\Jobs\\OldJob', now()->subDays(100)->toDateTimeString());
        $this->failedJob('App\\Jobs\\OldJob', now()->subDays(100)->toDateTimeString());
        $this->failedJob('App\\Jobs\\NewJob', now()->subDay()->toDateTimeString());

        $this->assertSame(0, Artisan::call('jobs:failed-report'));
        $out = Artisan::output();

        $this->assertStringContainsString('App\\Jobs\\OldJob', $out);
        $this->assertStringContainsString('App\\Jobs\\NewJob', $out);
        $this->assertStringContainsString(now()->subDays(100)->format('Y-m'), $out);
        $this->assertStringContainsString('Total failed jobs: 3', $out);
        $this->assertStringContainsString('Nothing was removed', $out);
        $this->assertSame(3, DB::table('failed_jobs')->count());
    }

    public function test_an_age_alone_is_a_dry_run(): void
    {
        $this->failedJob('App\\Jobs\\OldJob', now()->subDays(100)->toDateTimeString());
        $this->failedJob('App\\Jobs\\NewJob', now()->subDay()->toDateTimeString());

        $this->assertSame(0, Artisan::call('jobs:failed-report', ['--older-than' => 30]));
        $out = Artisan::output();

        $this->assertStringContainsString('Dry run. 1 row(s)', $out);
        $this->assertSame(2, DB::table('failed_jobs')->count());
    }

    public function test_the_delete_flag_with_an_age_removes_only_the_old_rows(): void
    {
        foreach (range(1, 5) as $i) {
            $this->failedJob('App\\Jobs\\OldJob', now()->subDays(100)->toDateTimeString());
        }
        $this->failedJob('App\\Jobs\\NewJob', now()->subDay()->toDateTimeString());

        // A chunk of 2 makes the delete take three bounded steps.
        $this->assertSame(0, Artisan::call('jobs:failed-report', ['--older-than' => 30, '--delete' => true, '--chunk' => 2]));
        $out = Artisan::output();

        $this->assertStringContainsString('Removed 5 row(s)', $out);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame('App\\Jobs\\NewJob', FailedJobsReportCommand::jobClass((string) DB::table('failed_jobs')->value('payload')));
    }

    public function test_the_delete_flag_without_an_age_is_refused(): void
    {
        $this->failedJob('App\\Jobs\\OldJob', now()->subDays(100)->toDateTimeString());

        $this->assertNotSame(0, Artisan::call('jobs:failed-report', ['--delete' => true]));
        $this->assertSame(1, DB::table('failed_jobs')->count());

        $this->assertNotSame(0, Artisan::call('jobs:failed-report', ['--older-than' => 'soon', '--delete' => true]));
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_payload_that_is_not_readable_counts_as_unknown(): void
    {
        $this->assertSame('unknown', FailedJobsReportCommand::jobClass('not json'));
        $this->assertSame('unknown', FailedJobsReportCommand::jobClass('{}'));
        $this->assertSame('App\\Jobs\\A', FailedJobsReportCommand::jobClass('{"displayName":"App\\\\Jobs\\\\A"}'));
    }

    // ─── the setup warm job ─────────────────────────────────────────────────

    public function test_the_warm_job_rides_the_long_queue_inside_its_redelivery_window(): void
    {
        $job = new WarmSetupRollupJob('summary');

        $this->assertSame('long-running', $job->queue);
        $this->assertSame(1, $job->tries);
        // The long queue is read through redis-long. A job must end before that
        // connection hands it to a second worker.
        $this->assertLessThan((int) config('queue.connections.redis-long.retry_after'), $job->timeout);
        // The default connection would hand it over sooner than the job may run.
        $this->assertGreaterThan((int) config('queue.connections.redis.retry_after'), $job->timeout);
    }

    public function test_a_second_warm_of_the_same_kind_returns_without_scanning(): void
    {
        Cache::forget('setup.rollup.summary');
        $held = Cache::lock('setup.rollup.scan.summary', 30);
        $this->assertTrue($held->get());

        DB::flushQueryLog();
        DB::enableQueryLog();
        (new WarmSetupRollupJob('summary'))->handle(app(SetupProgressRollup::class));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $held->release();

        $this->assertSame(0, $queries);
        $this->assertNull(Cache::get('setup.rollup.summary'));
    }

    public function test_the_warm_job_stores_the_rollup_and_frees_its_lock(): void
    {
        foreach (['legislatures', 'legislature_districts', 'executives', 'judiciaries'] as $table) {
            Schema::dropIfExists($table);
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->timestampTz('deleted_at')->nullable();
            });
        }
        DB::table('legislatures')->insert(['id' => (string) Str::uuid()]);
        DB::table('legislatures')->insert(['id' => (string) Str::uuid(), 'deleted_at' => now()]);
        Cache::forget('setup.rollup.summary');

        (new WarmSetupRollupJob('summary'))->handle(app(SetupProgressRollup::class));

        $entry = Cache::get('setup.rollup.summary');
        $this->assertIsArray($entry);
        $this->assertSame(1, $entry['values']['legislatures']);
        $this->assertSame(0, $entry['values']['districts']);

        $lock = Cache::lock('setup.rollup.scan.summary', 5);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_a_kind_the_warm_job_does_not_know_does_nothing(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        (new WarmSetupRollupJob('no-such-kind'))->handle(app(SetupProgressRollup::class));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queries);
    }
}
