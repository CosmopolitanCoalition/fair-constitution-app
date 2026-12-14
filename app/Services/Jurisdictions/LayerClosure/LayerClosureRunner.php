<?php

namespace App\Services\Jurisdictions\LayerClosure;

use App\Domain\Engine\ConstitutionalEngine;
use Illuminate\Support\Facades\DB;

/**
 * Lane middle-layer (W-0710): drives a closing forward, one batch at a time.
 *
 * Each batch is one system filing of F-LEG-046 through the ConstitutionalEngine, so each batch
 * commits with its own audit entry. advance() stops after a number of batches or seconds, or when
 * only steps that wait for a person are left. Calling it again resumes from the step cursors.
 */
class LayerClosureRunner
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly LayerClosures $closures,
    ) {}

    /**
     * @param  callable(array): void|null  $onBatch  called with each batch result (progress lines)
     * @return array{status: string, batches: int}
     */
    public function advance(string $closureId, ?int $maxBatches = null, ?float $maxSeconds = null, ?callable $onBatch = null): array
    {
        $closure = $this->closures->find($closureId);
        if ($closure === null) {
            return ['status' => 'missing', 'batches' => 0];
        }

        $started = microtime(true);
        $batches = 0;
        while (true) {
            $step = DB::table('layer_closure_steps')->where('closure_id', $closureId)
                ->whereIn('state', [LayerClosures::STATE_PENDING, LayerClosures::STATE_RUNNING])
                ->orderBy('position')->first();
            if ($step === null) {
                break;
            }
            if ($maxBatches !== null && $batches >= $maxBatches) {
                break;
            }
            if ($maxSeconds !== null && $batches > 0 && (microtime(true) - $started) >= $maxSeconds) {
                break;
            }

            $result = $this->engine->file('F-LEG-046', null, [
                'closure_id' => $closureId,
                'step_key' => (string) $step->step_key,
                'jurisdiction_id' => (string) $closure->intermediary_jurisdiction_id,
            ]);
            $batches++;
            if ($onBatch !== null) {
                $onBatch($result->recorded + ['elapsed' => microtime(true) - $started]);
            }
        }

        return ['status' => $this->closures->settle($closureId), 'batches' => $batches];
    }

    /** True when the closing has a step the job can still run. */
    public function hasWork(string $closureId): bool
    {
        return DB::table('layer_closure_steps')->where('closure_id', $closureId)
            ->whereIn('state', [LayerClosures::STATE_PENDING, LayerClosures::STATE_RUNNING])->exists();
    }
}
