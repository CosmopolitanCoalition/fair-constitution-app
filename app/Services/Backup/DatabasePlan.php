<?php

namespace App\Services\Backup;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Whether the whole database is copied on a schedule (W-0513), and the record of its restore tests.
 * Off until the owner turns it on, on the Backups page (BackupPlans) or with BACKUP_DATABASE_PLAN.
 * Then the dump runs on its plan, goes to the backup target with the other kinds, and is restored
 * whole into a scratch database each month (RestoreDrill).
 */
class DatabasePlan
{
    public const WEEKLY_DUMP = 'weekly-dump';

    /** True when the whole database is on a schedule. */
    public function weekly(): bool
    {
        return app(BackupPlans::class)->get('database')['enabled'];
    }

    public function testDays(): int
    {
        return max(1, (int) config('backup.database.test_days', 35));
    }

    /** The time of the last restore test that passed. */
    public function lastTest(): ?Carbon
    {
        $at = Schema::hasTable('backup_events')
            ? DB::table('backup_events')->where(['action' => 'restore', 'kind' => 'database', 'status' => 'done'])->orderByDesc('started_at')->value('finished_at') : null;

        return $at ? Carbon::parse($at) : null;
    }

    /** True when a backup is there for longer than the limit and no restore test passed in that time. */
    public function testLate(): bool
    {
        $limit = now()->subDays($this->testDays());
        $last = $this->lastTest();
        if ($last !== null) {
            return $last->lt($limit) && ! app(BackupPlans::class)->since('database')?->gt($limit);
        }
        $first = Schema::hasTable('backup_events')
            ? DB::table('backup_events')->where(['action' => 'deliver', 'kind' => 'database', 'status' => 'done'])->min('finished_at') : null;

        return $first !== null && Carbon::parse($first)->lt($limit) && ! app(BackupPlans::class)->since('database')?->gt($limit);
    }

    /**
     * Records one restore test. A test that failed tells the owner.
     *
     * @param  list<string>  $problems
     */
    public function record(string $backup, array $problems, int $tables): void
    {
        if (Schema::hasTable('backup_events')) {
            DB::table('backup_events')->insert(['id' => (string) Str::uuid(), 'action' => 'restore', 'kind' => 'database', 'backup' => mb_substr($backup, 0, 40),
                'status' => $problems ? 'failed' : 'done', 'files_total' => $tables, 'files_done' => $tables,
                'detail' => $problems ? mb_substr(implode(' ', array_slice($problems, 0, 5)), 0, 1000) : null,
                'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $problems && BackupAlerts::report('restore', 'database', $backup);
    }
}
