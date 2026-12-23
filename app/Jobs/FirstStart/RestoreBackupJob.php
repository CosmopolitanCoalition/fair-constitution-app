<?php

namespace App\Jobs\FirstStart;

use App\Services\Backup\PeopleRestore;
use App\Services\FirstStart\RestoreRuns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Lane start-point (S3): brings a people backup back into the live tables, for the first start.
 *
 * The restore is PeopleRestore::toLive, unchanged: every file is checked against the signed
 * manifest first, rows are read and written in bounded batches, each batch is saved with its
 * progress line, and a stopped run continues at the next batch (its state folder is named by the
 * backup, its date and the mode). This job adds the visible state: after each batch RestoreRuns
 * holds the table, the rows done and the rows in all, with the time taken and the time left.
 *
 * The payload is encrypted on the queue (ShouldBeEncrypted): it may carry the backup key the
 * person gave. The key is never written to the state.
 *
 * It runs on the long-running queue, whose workers set no time limit. A run that a worker loses is
 * tried again and continues where it stopped.
 */
class RestoreBackupJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 0;

    /** Seconds between two writes of the visible state. */
    private const TELL_EVERY = 0.5;

    public function __construct(
        public readonly string $token,
        public readonly string $dir,
        public readonly string $mode,
        public readonly ?string $key = null,
    ) {
        $this->onQueue('long-running');
    }

    public function handle(PeopleRestore $restore, RestoreRuns $runs): void
    {
        $runs->update($this->token, ['state' => 'running', 'attempt' => $this->attempts()]);
        $lines = [];
        $last = 0.0;
        $tell = function (string $line) use ($runs, &$lines, &$last) {
            if (! preg_match('/^([a-z0-9_]+): (\d+) of (\d+) rows, (.*)$/', $line, $m)) {
                return;
            }
            $lines[$m[1]] = (int) $m[2];
            if (microtime(true) - $last < self::TELL_EVERY) {
                return;
            }
            $last = microtime(true);
            $runs->update($this->token, ['table' => $m[1], 'rows_done' => array_sum($lines), 'line' => $m[4]]);
        };
        try {
            $out = $restore->useKey($this->key)->toLive($this->dir, $this->mode, $tell);
        } catch (QueryException $e) {
            // The full text of a database error holds the rows of the batch. Only the database's own message is kept.
            $runs->update($this->token, ['state' => 'failed', 'problems' => [mb_substr((string) ($e->getPrevious()?->getMessage() ?? $e->getMessage()), 0, 300)], 'ended_at' => now()->toIso8601String()]);

            return;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $runs->update($this->token, ['state' => 'failed', 'problems' => [mb_substr($e->getMessage(), 0, 300)], 'ended_at' => now()->toIso8601String()]);

            return;
        }
        $tables = [];
        foreach ($out['tables'] as $table => $t) {
            $tables[] = ['table' => $table] + $t;
        }
        $state = $out['refused'] ? 'refused' : ($out['problems'] ? 'failed' : 'done');
        $runs->update($this->token, [
            'state' => $state, 'tables' => $tables, 'problems' => $out['problems'], 'skipped' => $out['skipped'],
            'present' => $out['present'], 'rows_done' => array_sum(array_column($tables, 'read')) ?: array_sum($lines),
            'table' => null, 'line' => null, 'ended_at' => now()->toIso8601String(),
        ]);
        // Lane S7: a restore on a new box ends the box run of the first start. The box has its people
        // again; each of them signs in with the earlier account (Restore.vue sends the browser there).
        if ($state === 'done' && $this->mode === 'new') {
            rescue(fn () => app(\App\Services\FirstStart\FirstStart::class)->restoredBox(), null, false);
        }
    }

    public function failed(\Throwable $e): void
    {
        app(RestoreRuns::class)->update($this->token, ['state' => 'failed', 'problems' => [__('The restore stopped. Start it again: it continues where it stopped.')], 'ended_at' => now()->toIso8601String()]);
    }
}
