<?php

namespace App\Jobs\Admin;

use App\Services\Admin\Code\CodeOffers;
use App\Services\Admin\Code\CodeWork;
use App\Support\StoredText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * W-1111 - one step of a code change request that talks to box_admin: an agent run, more work by the
 * agent, a review, the join queue, a rollback, or taking the offer of a linked box into a working
 * copy. The queue worker does it, never the web request. Each step claims its row first, so a step
 * never runs twice. The job is tried once.
 */
class CodeWorkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 0;

    public function __construct(public readonly string $step, public readonly string $id, public readonly ?string $with = null)
    {
        $this->onQueue('long-running');
    }

    public function handle(CodeWork $work): void
    {
        match ($this->step) {
            'agent' => $work->runAgent($this->id),
            'more' => $work->runAgent($this->id, false),
            'review' => $work->runReview($this->id, (string) $this->with),
            'join' => $work->joinNext(),
            'rollback' => $work->rollbackNow($this->id, (string) $this->with),
            'take' => app(CodeOffers::class)->takeNow($this->id),
            'close' => $work->closeCopy($this->id),
            default => null,
        };
    }

    /** A step that broke leaves its row in a state the page can read, never in the middle. */
    public function failed(?\Throwable $e): void
    {
        $why = StoredText::of('The step stopped with an error.');
        $set = fn (array $from, string $to, string $words) => DB::table('code_changes')->where('id', $this->id)->whereIn('status', $from)
            ->update(['status' => $to, 'problem' => $words, 'finished_at' => now(), 'updated_at' => now()]);
        match ($this->step) {
            'agent', 'more', 'take' => $set(['waiting', 'working', 'checking'], 'failed', $why),
            // The queue is not held up by a join that broke. The owner checks the live code.
            'join' => DB::table('code_changes')->where('status', 'joining')->update(['status' => 'join_failed', 'problem' => $why.' '.StoredText::of('Check the live code before you try again.'), 'finished_at' => now(), 'updated_at' => now()]),
            'rollback' => DB::table('code_changes')->where('id', $this->id)->where('status', 'rolling_back')->update(['status' => 'joined', 'result' => $why.' '.StoredText::of('The change may still be applied.'), 'updated_at' => now()]),
            default => null,
        };
    }
}
