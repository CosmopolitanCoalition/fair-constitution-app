<?php

namespace App\Console\Commands;

use App\Support\Clock\ClockGuard;
use App\Support\Clock\PresenceEventMutex;
use App\Support\Clock\ProcessPresence;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One tick of the clock: every schedule entry that is due in this minute. clock:work starts it.
 *
 * "php artisan schedule:run" started one PHP process for each background entry and a second
 * one (schedule:finish) when it ended. The schedule of 2026-12-16 held 19 background entries
 * and one foreground command in every minute: 40 PHP starts a minute, the run included.
 * Measured on Vinculum (Raspberry Pi 5, idle fresh install): 32 processes and 19 PHP processes
 * at one time at each minute start.
 * This tick is ONE PHP start for the small entries, and two for each ->ownProcess() entry
 * that runs (13 a minute with the six engine pumps on, 1 with them off). Measured in a test
 * container on Vinculum with no database: 16 processes and 10 PHP processes at one time,
 * 2 processes at rest.
 *
 *   1. The entries marked ->ownProcess() (the engine pumps) start first, each as its own
 *      background PHP process, exactly as before. Nothing below can delay or stop them.
 *   2. Every other entry runs in the small lane, in the order of routes/console.php. Each one
 *      runs in a branch of this process (a fork): the application is already loaded, so the
 *      branch costs no PHP start. A branch that fails or is killed ends alone.
 *   3. The tick waits for a branch for its fair share of the time left in the minute. A branch
 *      that needs longer keeps running as its own process and the tick goes on to the next
 *      entry. So a slow entry does not stop the others, and the tick ends inside its minute.
 *   4. No entry gets a second copy while its first copy is alive (PresenceEventMutex).
 *
 * CGA_CLOCK_TICK_SECONDS is the time the small lane may hold the tick (default 54: the minute
 * less a tenth, so the tick is gone before the next minute starts).
 * Where PHP cannot fork (Windows), the small lane runs inside this process, one entry after
 * the other, each in its own try block.
 */
class ClockTickCommand extends Command
{
    protected $signature = 'clock:tick';

    protected $description = 'Run the schedule entries that are due in this minute (started by clock:work)';

    public function handle(Schedule $schedule, ProcessPresence $presence): int
    {
        $t0 = microtime(true);
        $startedAt = Carbon::now();
        $deadline = $this->tickEnds($startedAt);

        $own = [];
        $small = [];
        foreach ($schedule->dueEvents($this->laravel) as $event) {
            if (ClockGuard::isOwnProcess($event)) {
                $own[] = $event;
            } else {
                $small[] = $event;
            }
        }

        $started = 0;
        foreach ($own as $event) {
            $started += $this->startOwnProcess($schedule, $event, $startedAt) ? 1 : 0;
        }

        $fork = function_exists('pcntl_fork') && $presence->available();
        $ran = 0;
        $failed = 0;
        $left = 0;
        $left_names = [];
        $n = count($small);
        foreach ($small as $i => $event) {
            $name = PresenceEventMutex::identity($event);
            $label = $event instanceof CallbackEvent ? $event->getSummaryForDisplay() : $name;
            if (! $fork) {
                $code = $this->runEntry($schedule, $event, $startedAt);
            } else {
                $wait = ClockGuard::isNoWait($event) ? 0.0 : max(0.0, ($deadline - microtime(true)) / ($n - $i));
                $code = $this->runBranch($schedule, $event, $startedAt, $name, $wait);
            }
            if ($code === null) {
                $left++;
                if (! ClockGuard::isNoWait($event)) {
                    $left_names[] = $label;
                }
            } elseif ($code === 0) {
                $ran++;
            } else {
                $failed++;
                $this->say("The clock entry [{$label}] ended with an error (code {$code}). The other entries ran.");
            }
        }
        if ($left_names !== []) {
            $this->say('These clock entries still run after their share of the minute: '.implode(', ', $left_names).'. Each keeps its own process. The tick went on.');
        }

        $this->line(sprintf(
            '%s clock tick: %d own processes started, %d small entries done, %d with an error, %d still running, %.1f seconds.',
            $startedAt->format('Y-m-d H:i'), $started, $ran, $failed, $left, microtime(true) - $t0,
        ));

        return self::SUCCESS;
    }

    /** Starts one ->ownProcess() entry the Laravel way: a background PHP process of its own. */
    protected function startOwnProcess(Schedule $schedule, Event $event, Carbon $startedAt): bool
    {
        try {
            if (! $event->filtersPass($this->laravel)) {
                return false;
            }
            if ($event->onOneServer && ! $schedule->serverShouldRun($event, $startedAt)) {
                return false;
            }
            $event->run($this->laravel);

            return true;
        } catch (Throwable $e) {
            $this->say('The clock could not start ['.PresenceEventMutex::identity($event).']: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Runs one entry in a branch of this process. Returns its exit code, or null when the
     * branch still runs after $wait seconds (it then keeps running alone).
     */
    protected function runBranch(Schedule $schedule, Event $event, Carbon $startedAt, string $name, float $wait): ?int
    {
        // A branch must not share an open connection with this process: close them first.
        // Each side opens its own when it needs one.
        $this->closeConnections();

        $pid = pcntl_fork();
        if ($pid === -1) {
            return $this->runEntry($schedule, $event, $startedAt);
        }
        if ($pid === 0) {
            // The process table shows the branch under the name of its entry, so the presence
            // guard finds it the same way it finds a command that was started on its own.
            @cli_set_process_title('php artisan '.$name);
            $this->endBranch($this->runEntry($schedule, $event, $startedAt));
        }

        $until = microtime(true) + $wait;
        do {
            $done = pcntl_waitpid($pid, $status, WNOHANG);
            if ($done === $pid) {
                return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + (pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0);
            }
            if ($done === -1) {
                return 1;
            }
            if (microtime(true) >= $until) {
                return null;
            }
            usleep(10 * 1000);
        } while (true);
    }

    /** Runs one entry inside this process. Never throws. Returns an exit code. */
    protected function runEntry(Schedule $schedule, Event $event, Carbon $startedAt): int
    {
        try {
            if (! $event->filtersPass($this->laravel)) {
                return 0;
            }
            if ($event->onOneServer && ! $schedule->serverShouldRun($event, $startedAt)) {
                return 0;
            }
            if ($event instanceof CallbackEvent) {
                $event->run($this->laravel);

                return 0;
            }
            $command = ProcessPresence::identityOfEventCommand($event->command);
            if ($command === null) {
                // Not an artisan command (Schedule::exec): the Laravel way, a process of its own.
                $event->run($this->laravel);

                return (int) ($event->exitCode ?? 0);
            }
            if ($event->shouldSkipDueToOverlapping()) {
                return 0;
            }
            try {
                return (int) Artisan::call($command);
            } finally {
                $event->mutex->forget($event);
            }
        } catch (Throwable $e) {
            try {
                report($e);
            } catch (Throwable) {
                // The report failed too. The entry still counts as failed.
            }

            return 1;
        }
    }

    /** Ends a branch. The unit tests replace it, because a test process must not end this way. */
    protected function endBranch(int $code): never
    {
        exit($code);
    }

    protected function closeConnections(): void
    {
        try {
            foreach (array_keys(DB::getConnections()) as $name) {
                DB::purge($name);
            }
            if ($this->laravel->resolved('redis')) {
                $redis = $this->laravel->make('redis');
                foreach (array_keys($redis->connections() ?? []) as $name) {
                    $redis->purge($name);
                }
            }
        } catch (Throwable) {
            // Nothing was open, or it could not be closed: the branch opens its own in any case.
        }
    }

    /** The time (Unix seconds) at which the small lane stops waiting for its entries. */
    protected function tickEnds(Carbon $startedAt): float
    {
        return (float) (intdiv($startedAt->getTimestamp(), 60) * 60 + $this->tickSeconds());
    }

    protected function tickSeconds(): int
    {
        $v = getenv('CGA_CLOCK_TICK_SECONDS');

        return is_string($v) && ctype_digit($v) && (int) $v >= 1 ? min(60, (int) $v) : 54;
    }

    protected function say(string $line): void
    {
        $this->line($line);
        try {
            Log::warning('[clock] '.$line);
        } catch (Throwable) {
        }
    }
}
