<?php

namespace App\Jobs\Transcripts;

use App\Services\Transcripts\LiveCaptions;
use App\Services\Transcripts\TranscriptSizing;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Work row W-0935. Turns ONE short piece of room audio into one caption line that is not kept.
 *
 * It uses the same lanes as the transcript pieces (TranscriptSizing::claimLane), so captions and
 * transcripts together never run more speech-to-text work than the box has lanes. With every lane
 * busy the piece is offered again after one second. A piece that waited too long is dropped and
 * its audio is removed: a late caption helps nobody, and nothing of it is kept.
 */
class TranscribeLiveCaption implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    /** @param  array{path: string, kind: string, id: string, speaker_id: ?string, speaker: ?string, at: int}  $piece */
    public function __construct(public readonly array $piece, public readonly int $offers = 0) {}

    public function handle(LiveCaptions $captions, TranscriptSizing $sizing): void
    {
        if ($captions->late($this->piece) || $this->offers >= LiveCaptions::OFFERS) {
            $captions->drop($this->piece);

            return;
        }
        $lane = $sizing->claimLane();
        if ($lane === null) {
            self::dispatch($this->piece, $this->offers + 1)->delay(now()->addSecond());

            return;
        }
        try {
            $captions->hear($this->piece);
        } finally {
            $lane->release();
        }
    }
}
