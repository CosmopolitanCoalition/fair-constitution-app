<?php

namespace App\Jobs;

use App\Services\Cluster\LeaderProbe;
use App\Services\SessionService;
use App\Support\HostCapacity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Operator ruling waiting-question-timer (2026-12-19, night): a waiting question that is not put
 * by its day expires. The every-minute sweep (EvaluateClocksJob) dispatches this job. It watches
 * a column (motions.expires_at) through the partial index motions_waiting_idx, the way CLK-23
 * watches chamber_votes.closes_at, and needs no armed timer row per question.
 *
 * THE ETL PARADIGM:
 *   bounded     one run marks at most HostCapacity::sweepChunk() questions.
 *   resumable   each question is its own write. A stop costs one question; an expired question
 *               leaves the due set, so the next sweep continues with the oldest due question.
 *   visible     a run that changed something logs its counts.
 */
class ExpireWaitingQuestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function handle(SessionService $sessions): void
    {
        // Write on the write-leader only, as the clock sweep does (EvaluateClocksJob).
        if (! app(LeaderProbe::class)->isPrimary()) {
            return;
        }

        $done = $sessions->expireWaitingQuestions(HostCapacity::sweepChunk());

        if ($done['expired'] + $done['dated'] > 0) {
            Log::info('ExpireWaitingQuestionsJob: waiting questions', $done);
        }
    }
}
