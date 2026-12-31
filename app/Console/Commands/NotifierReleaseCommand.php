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
        // Lane notifier-join: presence read from Home Assistant first, so the signals of this pass see it. Then the
        // scheduled routine results that no room said in time go to the digest. Both passes are bounded.
        $this->info('Presence read from Home Assistant: '.(int) rescue(fn () => app(\App\Services\Notifier\PresenceFromHome::class)->pass(), 0));
        $this->info('Routine results sent to the digest: '.(int) rescue(fn () => app(\App\Services\Notifier\NoticeBridge::class)->routineLeftovers(), 0));
        \App\Services\Links\JoinAlerts::endAnswered();
        $this->info('Notifier rows released: '.$notifier->releaseDue());

        return self::SUCCESS;
    }
}
