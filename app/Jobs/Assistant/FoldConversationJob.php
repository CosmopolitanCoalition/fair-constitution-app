<?php

namespace App\Jobs\Assistant;

use App\Services\Assistant\Upkeep\ConversationUpkeep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * W-0631 - folds the older turns of one conversation into a summary, outside the web request.
 * On a node with no queue it runs at once. It is tried once: a failed fold leaves every turn in
 * place and marks the conversation, and the next fold starts later or when the person asks.
 */
class FoldConversationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $conversationId, public readonly string $userId, public readonly bool $evenUnderLimit = false) {}

    public function handle(ConversationUpkeep $upkeep): void
    {
        if ($upkeep->fold($this->conversationId, $this->userId, $this->evenUnderLimit)) {
            $upkeep->carryOn($this->conversationId, $this->userId);
        }
    }

    /** A job that broke leaves the conversation marked as failed, never as waiting. Its turns stay. */
    public function failed(?\Throwable $e): void
    {
        rescue(fn () => DB::table('assistant_conversations')->where('id', $this->conversationId)
            ->where(fn ($w) => $w->where('user_id', $this->userId)->orWhereNull('user_id'))
            ->update(['fold_state' => 'failed', 'fold_state_at' => now()]), null, false);
    }
}
