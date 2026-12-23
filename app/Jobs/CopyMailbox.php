<?php

namespace App\Jobs;

use App\Services\Mailboxes\MailboxCopy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** W-0568: one copy of one connected mailbox, asked for by its owner. */
class CopyMailbox implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $mailboxId) {}

    public function handle(MailboxCopy $copy): void
    {
        $box = DB::table('connected_mailboxes')->where('id', $this->mailboxId)->first();
        if ($box !== null) {
            $copy->run($box);
        }
    }
}
