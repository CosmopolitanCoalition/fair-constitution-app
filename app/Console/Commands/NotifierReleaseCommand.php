<?php

namespace App\Console\Commands;

use App\Services\Notifier\Notifier;
use Illuminate\Console\Command;

/**
 * Lane notifier (W-0736): the release pass of the one notifier.
 *
 * The scheduler starts it once a minute. One bounded pass sends the signals whose quiet hours,
 * dictation or call ended, the flood summaries whose window ended, and the digests that are due.
 */
class NotifierReleaseCommand extends Command
{
    protected $signature = 'notifier:release';

    protected $description = 'Send the held notifier signals, flood summaries and digests that are due';

    public function handle(Notifier $notifier): int
    {
        $this->info('Notifier rows released: '.$notifier->releaseDue());

        return self::SUCCESS;
    }
}
