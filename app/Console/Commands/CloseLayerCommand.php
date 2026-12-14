<?php

namespace App\Console\Commands;

use App\Services\Jurisdictions\LayerClosure\LayerClosureRunner;
use App\Services\Jurisdictions\LayerClosure\LayerClosures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * jurisdictions:close-layer — lane middle-layer (W-0710).
 *
 * Runs or resumes the closing of a dissolved middle layer in the foreground, one batch at a time,
 * with a line per batch: the step, its count, the elapsed time and an estimate of the time left.
 * With no argument it resumes every closing that still has work. Each batch commits on its own, so
 * stopping the command loses one batch at most. Steps that wait for a person are not run here.
 */
class CloseLayerCommand extends Command
{
    protected $signature = 'jurisdictions:close-layer
        {process? : the disintermediation process id (all unfinished closings when absent)}
        {--batches=0 : stop after this many batches (0 = until done)}';

    protected $description = 'Run or resume the closing of a dissolved middle layer, with progress';

    public function handle(LayerClosureRunner $runner, LayerClosures $closures): int
    {
        if (! LayerClosures::ready()) {
            $this->error('The closing tables are absent. Run the migrations first.');

            return self::FAILURE;
        }

        $process = $this->argument('process');
        if ($process !== null && ! Str::isUuid((string) $process)) {
            $this->error('The process id is not a valid id.');

            return self::FAILURE;
        }
        $ids = $process !== null
            ? array_filter([$closures->forProcess((string) $process)?->id])
            : DB::table('layer_closures')->where('status', LayerClosures::STATUS_RUNNING)->orderBy('created_at')->pluck('id')->all();

        if ($ids === []) {
            $this->info('No closing has work left.');

            return self::SUCCESS;
        }

        $limit = max(0, (int) $this->option('batches'));
        foreach ($ids as $id) {
            $this->line("Closing {$id}");
            $result = $runner->advance((string) $id, $limit > 0 ? $limit : null, null, function (array $r): void {
                $eta = $r['done'] > 0 && $r['total'] > $r['done']
                    ? sprintf('%.1fs left', $r['elapsed'] / max(1, $r['done']) * ($r['total'] - $r['done']))
                    : '-';
                $this->line(sprintf('  %-48s %6d / %-6d %-8s %7.1fs  %s', $r['step'], $r['done'], $r['total'], $r['state'], $r['elapsed'], $eta));
            });
            $this->line(sprintf('  %d batches. The closing is %s.', $result['batches'], $result['status']));
        }

        return self::SUCCESS;
    }
}
