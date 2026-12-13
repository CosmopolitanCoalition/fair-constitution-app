<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jobs:failed-report: what is in the failed jobs table, and a careful way to
 * empty the old part of it.
 *
 * The table grows without a limit. A box that ran large engine runs months ago
 * still holds every failure of those runs. This command counts the rows by job
 * class and by month so a person can see what is there. It removes nothing
 * unless both an age and the --delete flag are given.
 *
 *   php artisan jobs:failed-report                          # the table, by class and month
 *   php artisan jobs:failed-report --older-than=60          # what a delete of rows over 60 days old would remove
 *   php artisan jobs:failed-report --older-than=60 --delete # remove those rows
 *
 * The read walks the table by id in bounded pages, so memory stays flat on a
 * table of any size. The delete removes one bounded page per statement and
 * commits each one, so a stop midway keeps what was already removed.
 */
class FailedJobsReportCommand extends Command
{
    protected $signature = 'jobs:failed-report
        {--older-than= : Age in days. Rows that failed before this many days ago are the ones a delete removes}
        {--delete : Remove the rows older than --older-than. Without this flag nothing is removed}
        {--chunk=500 : Rows read or removed per step}';

    protected $description = 'Count failed jobs by class and month. Removes old rows only with --older-than and --delete.';

    public function handle(): int
    {
        $table = (string) config('queue.failed.table', 'failed_jobs');
        $db = DB::connection(config('queue.failed.database'));

        if (! Schema::connection($db->getName())->hasTable($table)) {
            $this->line('There is no failed jobs table on this box. Nothing to report.');

            return self::SUCCESS;
        }

        $days = $this->option('older-than');
        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1)) {
            $this->error('--older-than must be a whole number of days, 1 or more.');

            return self::INVALID;
        }
        if ($this->option('delete') && $days === null) {
            $this->error('--delete needs --older-than. Give the age in days. Nothing was removed.');

            return self::INVALID;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $cutoff = $days !== null ? Carbon::now()->subDays((int) $days) : null;

        [$counts, $total, $old] = $this->count($db, $table, $chunk, $cutoff);

        if ($total === 0) {
            $this->line('The failed jobs table is empty.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($counts as $class => $months) {
            ksort($months);
            foreach ($months as $month => $n) {
                $rows[] = [$class, $month, $n];
            }
        }
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $this->table(['Job class', 'Month', 'Failed'], $rows);
        $this->line("Total failed jobs: {$total}");

        if ($cutoff === null) {
            $this->line('Nothing was removed. To see what a cleanup would remove, add --older-than=DAYS.');

            return self::SUCCESS;
        }

        $stamp = $cutoff->toDateTimeString();
        if (! $this->option('delete')) {
            $this->line("Dry run. {$old} row(s) failed before {$stamp} and would be removed. Add --delete to remove them.");

            return self::SUCCESS;
        }

        $removed = $this->remove($db, $table, $chunk, $stamp);
        $this->line("Removed {$removed} row(s) that failed before {$stamp}. ".($total - $removed).' row(s) remain.');

        return self::SUCCESS;
    }

    /**
     * Walk the table by id and count per class and month.
     *
     * @return array{0: array<string, array<string, int>>, 1: int, 2: int} counts, total rows, rows older than the cutoff
     */
    private function count($db, string $table, int $chunk, ?Carbon $cutoff): array
    {
        $counts = [];
        $total = 0;
        $old = 0;
        $after = 0;
        $cutoffText = $cutoff?->toDateTimeString();

        while (true) {
            $page = $db->table($table)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', 'payload', 'failed_at']);
            if ($page->isEmpty()) {
                break;
            }
            foreach ($page as $row) {
                $after = (int) $row->id;
                $failedAt = (string) $row->failed_at;
                $class = self::jobClass((string) $row->payload);
                $month = substr($failedAt, 0, 7) ?: 'unknown';
                $counts[$class][$month] = ($counts[$class][$month] ?? 0) + 1;
                $total++;
                // Both sides are "Y-m-d H:i:s" text in UTC, so text order is time order.
                if ($cutoffText !== null && substr($failedAt, 0, 19) < $cutoffText) {
                    $old++;
                }
            }
        }

        return [$counts, $total, $old];
    }

    /** Remove rows older than the cutoff, one bounded page of ids per statement. */
    private function remove($db, string $table, int $chunk, string $cutoff): int
    {
        $removed = 0;
        while (true) {
            $ids = $db->table($table)
                ->where('failed_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id')
                ->all();
            if ($ids === []) {
                break;
            }
            $removed += $db->table($table)->whereIn('id', $ids)->delete();
            $this->line("  removed {$removed} so far");
        }

        return $removed;
    }

    /** The job class a failed row names. The queue stores it as displayName in the payload. */
    public static function jobClass(string $payload): string
    {
        $data = json_decode($payload, true);
        if (! is_array($data)) {
            return 'unknown';
        }
        $name = $data['displayName'] ?? ($data['data']['commandName'] ?? ($data['job'] ?? null));

        return is_string($name) && $name !== '' ? $name : 'unknown';
    }
}
