<?php

namespace App\Console\Commands;

use App\Services\Mailboxes\Mailboxes;
use App\Services\Mailboxes\MailboxCopy;
use App\Services\Mailboxes\MailboxOut;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * W-0568, W-0547: the scheduled work of the connected mailboxes. "copy" copies the inbox of each
 * mailbox, one at a time. "send" sends one batch of approved mail.
 */
class MailboxesCommand extends Command
{
    protected $signature = 'mailboxes:run {what : copy or send} {--user= : Only this person id}';

    protected $description = 'Copy the inbox of the connected mailboxes, or send their approved mail';

    public function handle(MailboxCopy $copy, MailboxOut $out): int
    {
        $what = (string) $this->argument('what');
        if ($what === 'send') {
            $this->info('Sent: '.$out->sweep().'.');

            return self::SUCCESS;
        }
        if ($what !== 'copy') {
            $this->error('Say copy or send.');

            return self::FAILURE;
        }
        if (! Mailboxes::ready()) {
            return self::SUCCESS;
        }
        $started = microtime(true);
        $n = 0;
        DB::table('connected_mailboxes')->where('enabled', true)->when($this->option('user'), fn ($q, $user) => $q->where('user_id', $user))
            ->orderBy('id')->chunkById(50, function ($boxes) use ($copy, $started, &$n) {
                foreach ($boxes as $box) {
                    $r = $copy->run($box);
                    $n++;
                    // No address and no subject is printed.
                    $this->line(sprintf('Mailbox %d %s: %s (%.1fs elapsed)', $n, $r['ok'] ? 'ok' : 'failed', $r['message'], microtime(true) - $started));
                }
            });
        $this->info('Mailboxes read: '.$n.'.');

        return self::SUCCESS;
    }
}
