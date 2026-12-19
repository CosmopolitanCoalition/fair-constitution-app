<?php

namespace App\Jobs\Transcripts;

use App\Services\Transcripts\MeetingTranscripts;
use App\Services\Transcripts\TranscriptTranslation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Work row W-0967. Translates ONE bounded batch of the lines of a transcript into one caption
 * language, saves it, and queues the next batch while lines are left. One chain runs for each
 * transcript and language. A batch no means could translate ends the chain; the lines stay in the
 * spoken language and the page says so.
 */
class TranslateMeetingTranscript implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $transcriptId, public readonly string $language) {}

    public function handle(MeetingTranscripts $transcripts, TranscriptTranslation $translation): void
    {
        $t = $transcripts->find($this->transcriptId);
        if ($t === null || ! $t->translate || MeetingTranscripts::language($this->language) === null || $this->language === 'auto') {
            return;
        }
        $lock = Cache::lock('meeting-transcripts:translate:'.$this->transcriptId.':'.$this->language, 900);
        if (! $lock->get()) {
            return;
        }
        try {
            $left = $translation->fill($t, $this->language);
        } finally {
            $lock->release();
        }
        if ($left !== null && $left > 0) {
            self::dispatch($this->transcriptId, $this->language);
        }
    }
}
