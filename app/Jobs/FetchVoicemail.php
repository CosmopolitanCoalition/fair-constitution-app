<?php

namespace App\Jobs;

use App\Services\Outside\TwilioVoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Fetches one voicemail from Twilio and stores it for the number's owner (W-0622).
 * It runs on the queue, so the provider's report gets its answer at once. A failed fetch is tried
 * again a few minutes later, three times at most.
 */
class FetchVoicemail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public string $callId, public string $recordingUrl, public ?int $seconds = null) {}

    public function handle(TwilioVoice $voice): void
    {
        if (! $voice->fetchRecording($this->callId, $this->recordingUrl, $this->seconds) && $this->attempts() < $this->tries) {
            $this->release(180);
        }
    }
}
