<?php

namespace App\Jobs\Display;

use App\Services\Display\BoxCopies;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane box-files (W-0741): runs ONE bounded step of a copy from a USB drive, then queues the next step.
 *
 * Each read is written before the next one is asked for, so a worker that stops loses one read at most.
 * The step time is a setting (display.copy_step_seconds). A job of an older chain ends at once, so
 * "Go on" never runs two chains of one copy together.
 */
class BoxCopyStep implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(public string $copyId, public ?string $chain = null) {}

    public function handle(BoxCopies $copies): void
    {
        $seconds = max(2, min(300, (int) config('display.copy_step_seconds', 20)));
        $state = $copies->step($this->copyId, $this->chain, $seconds);
        if ($state === 'running') {
            self::dispatch($this->copyId, $this->chain);
        } elseif ($state === 'busy') {
            // A step of an older chain still holds the copy. This chain tries again when that step has ended.
            self::dispatch($this->copyId, $this->chain)->delay(now()->addSeconds(5));
        }
    }

    /** The last try failed. The copy is marked as stopped with a sentence; Go on starts it again. */
    public function failed(?\Throwable $e): void
    {
        \Illuminate\Support\Facades\DB::table('box_copies')->where('id', $this->copyId)->where('chain', (string) $this->chain)->where('status', 'running')
            ->update(['status' => 'failed', 'message' => __('The copy stopped before the end. Press Go on to copy the rest.'), 'updated_at' => now()]);
    }
}
