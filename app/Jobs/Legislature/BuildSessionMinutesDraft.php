<?php

namespace App\Jobs\Legislature;

use App\Services\Legislature\MinutesDraftBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * W-0692 (lane minutes-rooms): builds the draft minutes of one session from the record and
 * keeps it in session_minutes_drafts.
 *
 * It runs when the Speaker opens the adjourn form (the session's business is closing) and
 * again inside the minutes filing, so the kept draft matches what was published. The build
 * reads one session only.
 */
class BuildSessionMinutesDraft implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $publishedRecordId = null,
    ) {}

    public function handle(MinutesDraftBuilder $builder): void
    {
        $builder->store($this->sessionId, $this->publishedRecordId);
    }
}
