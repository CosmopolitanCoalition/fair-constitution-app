<?php

namespace App\Console\Commands;

use App\Services\RecordTranslation\RecordTranslationSweep;
use Illuminate\Console\Command;

/**
 * Lane record-translation (W-0705). records:translate fills the translation memory of public
 * records through the node's engine. The scheduler runs it every few minutes (routes/console.php).
 *
 * Each batch prints one line: the batch number, the segments filled, the segments that failed,
 * the segments still waiting, the time used and the time still needed. A stop costs at most one
 * batch. The next run goes on with the oldest segments still waiting.
 */
class RecordTranslationSweepCommand extends Command
{
    protected $signature = 'records:translate {--batches= : Stop after this many batches} {--seconds= : Stop after this many seconds}';

    protected $description = 'Translate pending segments of public records into the languages of this node, in bounded batches.';

    public function handle(RecordTranslationSweep $sweep): int
    {
        if ($this->option('seconds') !== null && (int) $this->option('seconds') > 0) {
            config(['record_translation.seconds' => (int) $this->option('seconds')]);
        }
        $batches = $this->option('batches') !== null && (int) $this->option('batches') > 0 ? (int) $this->option('batches') : null;
        $this->line(sprintf('Batch size %d. Time limit %d s.', $sweep->batchSize(), $sweep->budgetSeconds()));

        $result = $sweep->sweep(function (array $p) {
            $this->line(sprintf(
                'Batch %d: %d filled, %d failed, %s waiting, %d s used, %s',
                $p['batch'], $p['filled'], $p['failed'], ($p['left_capped'] ? 'more than ' : '').$p['left'], $p['elapsed'],
                $p['eta'] === null ? 'time still needed not known yet.' : 'about '.$p['eta'].' s still needed.'
            ));
        }, $batches);

        $this->line(sprintf('%s Filled %d, failed %d, waiting %d.', $result['note'], $result['filled'], $result['failed'], $result['left']));

        return self::SUCCESS;
    }
}
