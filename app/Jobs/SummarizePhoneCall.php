<?php

namespace App\Jobs;

use App\Services\Outside\PhoneAttendant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Writes the summary of one call the phone assistant answered (W-0622), for the owner of the number.
 * It runs on the queue, so the telephone provider gets its answer at once. The job holds the id of
 * the call record only: no word of the call is in the queue.
 */
class SummarizePhoneCall implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(public string $recordId) {}

    public function handle(PhoneAttendant $attendant): void
    {
        $attendant->summarize($this->recordId);
    }
}
