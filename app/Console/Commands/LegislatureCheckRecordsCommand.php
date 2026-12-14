<?php

namespace App\Console\Commands;

use App\Services\Legislature\RecordCompleteness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * W-0692 (lane minutes-rooms): the wider pass of the record check.
 *
 * Checks every closed session of one legislature, or of every legislature with --all, and
 * lists each governance act that has no published record. Read-only. Sessions are read in
 * bounded pages by id. Each session's audit range is read in bounded chunks (RecordCompleteness).
 * --after=<session id> resumes after the last session a stopped run printed. Exit code 1 when
 * any act has no record, so the result is evidence and not a claim.
 */
class LegislatureCheckRecordsCommand extends Command
{
    protected $signature = 'legislature:check-records
        {--legislature= : Check the sessions of this legislature}
        {--all : Check the sessions of every legislature}
        {--after= : Resume after this session id}
        {--max-rows=50000 : The most audit entries read for one session}
        {--page=200 : Sessions read per page}';

    protected $description = 'Read-only: list governance acts of closed legislature sessions that have no published record';

    public function handle(RecordCompleteness $check): int
    {
        $legislatureId = $this->option('legislature');
        if (! $legislatureId && ! $this->option('all')) {
            $this->error('Give --legislature=<id> or --all.');

            return self::INVALID;
        }
        $maxRows = max(100, (int) $this->option('max-rows'));
        $page = max(1, min(1000, (int) $this->option('page')));
        $after = $this->option('after') ?: null;

        // A total is read only for one legislature, where the (legislature_id, status) index answers it.
        $total = $legislatureId
            ? DB::table('legislature_sessions')->where('legislature_id', $legislatureId)->where('status', 'adjourned')->whereNull('deleted_at')->count()
            : null;

        $started = microtime(true);
        $done = 0;
        $missingTotal = 0;
        $truncated = 0;

        while (true) {
            $query = DB::table('legislature_sessions')->where('status', 'adjourned')->whereNull('deleted_at')
                ->orderBy('id')->limit($page);
            if ($legislatureId) {
                $query->where('legislature_id', $legislatureId);
            }
            if ($after !== null) {
                $query->where('id', '>', $after);
            }
            $ids = $query->pluck('id')->map(fn ($id) => (string) $id)->all();
            if ($ids === []) {
                break;
            }
            foreach ($ids as $sessionId) {
                $result = $check->forSession($sessionId, $maxRows);
                $done++;
                $after = $sessionId;
                $missingTotal += count($result['missing']);
                if ($result['truncated']) {
                    $truncated++;
                }
                $elapsed = microtime(true) - $started;
                $eta = $total ? (int) round(($elapsed / $done) * max(0, $total - $done)) : null;
                $this->line(sprintf(
                    '[%s] session %s: %d acts, %d without a record%s. Elapsed %ds%s.',
                    $total ? $done.'/'.$total : (string) $done,
                    $sessionId,
                    $result['acts'],
                    count($result['missing']),
                    $result['truncated'] ? ', stopped early at seq '.$result['next_seq'].' (raise --max-rows)' : '',
                    (int) $elapsed,
                    $eta !== null ? ', about '.$eta.'s left' : '',
                ));
                foreach ($result['missing'] as $miss) {
                    $this->line(sprintf('    no record: %s %s (audit seq %d, %s)', $miss['form'], $miss['name'], $miss['seq'], $miss['at'] ?? 'time unknown'));
                }
            }
            if (count($ids) < $page) {
                break;
            }
        }

        $this->info(sprintf('Checked %d sessions. %d acts without a record. %d sessions read only in part.', $done, $missingTotal, $truncated));

        return $missingTotal === 0 && $truncated === 0 ? self::SUCCESS : self::FAILURE;
    }
}
