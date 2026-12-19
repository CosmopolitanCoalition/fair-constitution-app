<?php

namespace App\Jobs\Transcripts;

use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\TranscriptSizing;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Work row W-0967. Turns ONE bounded piece of room audio into a line of the transcript.
 *
 * The piece row is the truth: its audio stays on the disk until its text is saved, so a kill
 * loses the work on one piece and nothing else. The box runs only as many pieces at once as it
 * has lanes (TranscriptSizing::lanes, derived from the cores and the memory). With every lane
 * busy the piece waits and is offered again. A piece whose speech service failed is offered
 * again later, at most MeetingTranscripts::MAX_TRIES times. The command transcripts:pump queues
 * again a piece whose message was lost.
 */
class TranscribeMeetingChunk implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $chunkId) {}

    public function handle(MeetingTranscripts $transcripts, TranscriptSizing $sizing): void
    {
        $lane = $sizing->claimLane();
        if ($lane === null) {
            // Every lane is busy: the piece waits. Smaller boxes wait longer between offers.
            self::dispatch($this->chunkId)->delay(now()->addSeconds($sizing->chunkSeconds()));

            return;
        }
        try {
            $transcripts->transcribe($this->chunkId);
        } catch (\Throwable $e) {
            report($e);
            $lane->release();
            $lane = null;
            self::dispatch($this->chunkId)->delay(now()->addSeconds(2 * $sizing->chunkSeconds()));
        } finally {
            $lane?->release();
        }
    }
}
