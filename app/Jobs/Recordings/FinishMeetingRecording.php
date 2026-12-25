<?php

namespace App\Jobs\Recordings;

use App\Services\Recordings\RecordingFiles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Work row W-1119, lane 3. Makes one file of the parts of ONE recording that ended. The parts are the
 * truth: they stay until the new file is in place, so a kill loses nothing. The command recordings:pump
 * queues again a recording whose message was lost.
 */
class FinishMeetingRecording implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $recordingId)
    {
        $this->onQueue('long-running');
    }

    public function handle(RecordingFiles $files): void
    {
        $files->finish($this->recordingId);
    }
}
