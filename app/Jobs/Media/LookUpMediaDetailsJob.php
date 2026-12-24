<?php

namespace App\Jobs\Media;

use App\Support\ReaderLanguage;
use App\Services\Media\Details\MediaDetails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane media-details (W-0727): runs ONE step of a person's details run, then queues the next
 * step. A short pause between catalogue calls is held here. A long wait, asked for by the
 * catalogue, is a delayed job, so no worker sits idle through it.
 *
 * The step is committed before the next job is queued. A worker that stops loses one step at most.
 */
class LookUpMediaDetailsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The longest pause held inside a job. A longer wait becomes a delayed job. */
    private const HOLD_MS = 2000;

    public int $tries = 3;

    public int $timeout = 300;

    /** The mark Start gave this chain. A job of an older chain ends, so Start never runs two chains at once. */
    public function __construct(public string $userId, public ?string $chain = null) {}

    public function handle(MediaDetails $details): void
    {
        if (! $details->currentChain($this->userId, $this->chain)) {
            return;
        }
        // Lane reader-language: a message the step keeps on the run is in the language of its person.
        $out = ReaderLanguage::as($this->userId, fn () => $details->step($this->userId));
        if (! $out['more']) {
            return;
        }
        $wait = max(0, (int) $out['wait_ms']);
        if ($wait <= self::HOLD_MS) {
            if ($wait > 0) {
                usleep($wait * 1000);
            }
            self::dispatch($this->userId, $this->chain);

            return;
        }
        // A queue that runs jobs at once cannot wait. The run stays "waiting" and Start, or the next
        // step after the time shown, goes on with it.
        if (config('queue.default') === 'sync') {
            return;
        }
        self::dispatch($this->userId, $this->chain)->delay(now()->addSeconds((int) ceil($wait / 1000)));
    }

    /** The last try failed. The run is marked as stopped. The person starts it again from the page. */
    public function failed(?\Throwable $e): void
    {
        $details = app(MediaDetails::class);
        if (! $details->currentChain($this->userId, $this->chain)) {
            return;
        }
        $details->halt($this->userId, 'stopped', ReaderLanguage::as($this->userId, fn () => __('The lookup stopped before the end. Press Start to go on.')));
    }
}
