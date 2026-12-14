<?php

namespace App\Console\Commands;

use App\Services\Timers\Timers;
use Illuminate\Console\Command;

/**
 * Lane timers (W-0623): the backstop that rings due timers when the queue did not.
 *
 * The scheduler starts it once a minute. It runs for most of that minute. It sleeps until the next
 * timer is due or for a few seconds, whichever comes first, then runs one bounded pass. So a due
 * timer rings within a few seconds even when no queue worker runs, and the command never spins.
 * With --once it runs one pass and stops.
 */
class FireTimersCommand extends Command
{
    protected $signature = 'timers:fire {--once : Run one pass and stop}';

    protected $description = 'Ring the timers and alarms that are due';

    /** The longest sleep between two passes, in seconds. A timer that starts during a sleep waits at most this long. */
    private const MAX_SLEEP = 5;

    /** The command stops after this many seconds, before the next minute starts the next one. */
    private const RUN_SECONDS = 55;

    public function handle(Timers $timers): int
    {
        if (! Timers::ready()) {
            return self::SUCCESS;
        }
        $started = microtime(true);
        $rings = 0;
        do {
            $rings += $timers->fireDue();
            if ($this->option('once')) {
                break;
            }
            $next = $timers->nextDue();
            $wait = $next === null ? self::MAX_SLEEP : max(1, min(self::MAX_SLEEP, (int) ceil(now()->diffInSeconds($next, false))));
            if (microtime(true) - $started + $wait >= self::RUN_SECONDS) {
                break;
            }
            sleep($wait);
        } while (true);
        $this->info('Timer rings: '.$rings);

        return self::SUCCESS;
    }
}
