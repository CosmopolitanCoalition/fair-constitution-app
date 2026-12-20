<?php

namespace App\Jobs\Clocks;

use App\Models\ChamberVote;
use App\Services\ChamberVoteService;
use App\Services\Cluster\LeaderProbe;
use App\Support\HostCapacity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * CLK-23, Floor Vote Closing (operator ruling floor-vote-closing, 2026-12-19).
 *
 * Ruling vote-closing-committee-board (2026-12-19, night): a vote of a committee and of a board
 * closes here too, by the same rule. Its closing time is the opening time plus the amendable
 * setting body_vote_hours. A motion of an organization or a household closes in the same sweep
 * (BodyProceedings::closeDueMotions).
 *
 * A floor vote closes at its closing time (chamber_votes.closes_at, set when the vote opens:
 * the Speaker's time, or the opening time plus the amendable setting floor_vote_hours). This job
 * closes every open vote whose closing time has passed. The outcome is the rule of
 * ChamberVoteService::close: quorum and the yes votes needed are of ALL serving members.
 *
 * It watches a column, not a timer row, the way CLK-17 watches petition signatures: the
 * every-minute sweep (EvaluateClocksJob) dispatches it, and it needs no armed clock_timers row
 * per vote. A vote that every member casts on still closes at once, by the cast.
 *
 * THE ETL PARADIGM:
 *   bounded     one sweep closes at most HostCapacity::clockSweepBudget() votes, read in keyset
 *               chunks of HostCapacity::sweepChunk() ids over the partial index on open votes.
 *   resumable   each vote closes in its own transaction. A kill costs one vote. A closed vote
 *               leaves the due set, so the next sweep continues with the oldest due vote.
 *   visible     each chunk logs closed, failed and the budget.
 *   evidenced   a vote whose close throws is logged with its id and counted as failed; the job
 *               goes on, and that vote stays due for the next sweep.
 */
class CloseDueChamberVotesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly ?string $timerId = null)
    {
    }

    public function handle(ChamberVoteService $votes): void
    {
        // Close on the write-leader only, as the clock sweep does (EvaluateClocksJob).
        if (! app(LeaderProbe::class)->isPrimary()) {
            return;
        }

        self::sweep($votes, HostCapacity::clockSweepBudget(), HostCapacity::sweepChunk());

        // The motions of organizations and households that are due (the same rule, their own table).
        if (\Illuminate\Support\Facades\Schema::hasTable('body_motions')) {
            $motions = app(\App\Services\Proceedings\BodyProceedings::class)->closeDueMotions(HostCapacity::sweepChunk());
            if ($motions['closed'] + $motions['failed'] > 0) {
                Log::info('CloseDueChamberVotesJob: body motions closed', $motions);
            }
        }
    }

    /**
     * Close the due votes, oldest closing time first.
     *
     * @return array{closed: int, failed: int}
     */
    public static function sweep(ChamberVoteService $votes, int $budget, int $chunk): array
    {
        $closed = $failed = 0;
        $afterAt = null;
        $afterId = null;
        $now = now();

        // Ruling vote-closing-committee-board (2026-12-19, night): every vote has a closing time.
        // An open vote from before that rule gets its time here, one bounded chunk a sweep.
        $votes->giveMissingClosingTimes($chunk);

        while ($closed + $failed < $budget) {
            $query = ChamberVote::query()
                ->where('status', ChamberVote::STATUS_OPEN)
                ->whereNotNull('closes_at')
                ->where('closes_at', '<', $now)
                ->orderBy('closes_at')
                ->orderBy('id');

            if ($afterAt !== null) {
                $query->where(function ($w) use ($afterAt, $afterId) {
                    $w->where('closes_at', '>', $afterAt)
                        ->orWhere(function ($x) use ($afterAt, $afterId) {
                            $x->where('closes_at', $afterAt)->where('id', '>', $afterId);
                        });
                });
            }

            $batch = $query->limit((int) max(1, min($chunk, $budget - $closed - $failed)))->get(['id', 'closes_at']);

            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $row) {
                $afterAt = $row->closes_at;
                $afterId = $row->id;

                try {
                    if ($votes->closeDue($row, ChamberVoteService::CLOSING_CLOCK) !== null) {
                        $closed++;
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    Log::error('CloseDueChamberVotesJob: a due vote did not close', [
                        'vote_id' => (string) $row->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }

            Log::info('CloseDueChamberVotesJob: closed chunk', [
                'closed' => $closed,
                'failed' => $failed,
                'budget' => $budget,
                'chunk'  => $batch->count(),
            ]);
        }

        return ['closed' => $closed, 'failed' => $failed];
    }
}
