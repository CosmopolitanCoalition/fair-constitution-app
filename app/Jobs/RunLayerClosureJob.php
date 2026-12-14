<?php

namespace App\Jobs;

use App\Services\Jurisdictions\LayerClosure\LayerClosureRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Lane middle-layer (W-0710): runs the closing of a dissolved middle layer for a short slice of
 * time, then queues itself again while work is left. Each batch commits on its own, so a stopped
 * worker loses one batch at most, and the next run resumes from the step cursors. Steps that wait
 * for a person (the justices' venue orders) are not run here.
 *
 * The slice length is CGA_LAYER_CLOSE_SLICE seconds (default 20), so one job never holds a worker long.
 */
class RunLayerClosureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $closureId) {}

    public function handle(LayerClosureRunner $runner): void
    {
        // config/cga.php reads CGA_LAYER_CLOSE_SLICE, so the value also holds under a cached config.
        $slice = (float) config('cga.layer_closure.slice_seconds', 20);
        $result = $runner->advance($this->closureId, null, $slice > 0 ? $slice : 20.0, function (array $r): void {
            Log::info(sprintf('layer closing %s: %s %d/%d (%s)', $r['closure_id'], $r['step'], $r['done'], $r['total'], $r['state']));
        });

        if ($result['status'] === 'running' && $runner->hasWork($this->closureId)) {
            self::dispatch($this->closureId);
        }
    }
}
