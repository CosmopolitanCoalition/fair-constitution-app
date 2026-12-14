<?php

namespace App\Jobs\Publishing;

use App\Services\Publishing\PostSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane post-queue (W-0642). Sends ONE approved outside post. PostSender::sendOne does the work and
 * checks the approval again.
 *
 * $tries is 1: the queue never runs the same send twice. The retries of a failed send are counted
 * on the post itself (outside_posts.attempts), so the node knows how many tries were made and stops
 * at the limit with a plain sentence. A job that dies mid-send leaves the post in "sending" until its
 * lease runs out; then PostSender::stopStale marks it failed and says to look on the platform first.
 */
class SendOutsidePostJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $postId) {}

    public function handle(PostSender $sender): void
    {
        $sender->sendOne($this->postId);
    }
}
