<?php

namespace App\Jobs;

use App\Services\Articles\ArticleMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Lane long-posts (W-0749): sends the mail of one new article in bounded batches.
 *
 * Each run queues one batch of confirmed addresses and sends one batch of queued mail. Every mail
 * is recorded in article_mail_sends, so a run that stops costs at most one batch, and the next run
 * goes on from there. When work is left, the job puts itself on the queue again.
 */
class SendArticleMail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $postId) {}

    public function handle(ArticleMail $mail): void
    {
        if ($mail->step($this->postId)) {
            self::dispatch($this->postId);
        }
    }
}
