<?php

namespace App\Console\Commands;

use App\Support\Clock\ClockGuard;
use App\Support\Clock\PresenceEventMutex;
use App\Support\Clock\ProcessPresence;
use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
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
 *   5. THE MINUTE. clock:work gives the minute of the run (--minute) and the oldest minute that
 *      did not start (--since). The tick runs every entry that was due in any minute from
 *      --since to --minute, one time. So an entry that is due in one minute of the day
 *      (a nightly copy) still runs when its minute did not start, and a tick whose PHP start
 *      was slow runs the entries of the minute it was started for.
 *   6. THE ROOM. The memory limit of the container holds a number of PHP processes (the limit
 *      less a base, over the size of one process; the same two sizes the installer plans
 *      with). The tick starts a branch only while there is room for it AND for every engine
 *      pump that is switched on and does not run now. So the small lane never takes the memory
 *      of a pump. Two branches are always allowed. An entry that found no room before the end
 *      of the tick is OWED: a note in the cache names it and the next tick runs it first.
 *      The same holds for an entry that could not be started at all.
 *
 * When a branch cannot be made (the kernel refuses the fork, which happens under memory
 * pressure), an artisan entry starts as a background PHP process of its own, the Laravel way,
 * and a callback entry is owed. Nothing runs inside the tick process in that case, so a slow
 * entry cannot hold the tick past its minute.
 *
 * CGA_CLOCK_TICK_SECONDS is the time the small lane may hold the tick (default 54: the minute
 * less a tenth, so the tick is gone before the next minute starts).
 * CGA_CLOCK_PROCESSES sets the number of PHP processes the container holds (default: derived).
 * Where PHP cannot fork at all (Windows, a developer's own system), the small lane runs inside
 * this process, one entry after the other, each in its own try block. After the end of the
 * tick time no further entry starts there; the rest is owed.
 *
 * A small-lane artisan entry runs through Artisan::call in the branch. Its before and after
 * hooks run. Output redirection (sendOutputTo, emailOutputTo) needs a process of its own: give
 * such an entry ->ownProcess(). ClockTest fails when a small-lane entry redirects its output.
 */
class ClockTickCommand extends Command
{
    /** The entry was not started in this tick. The next tick runs it first. */
    protected const OWED = -1;

    /**
     * The branches the small lane may always hold, whatever the room: the entry the tick waits
     * for, and the entry that lives for most of the minute by design (timers:fire).
     */
    protected const BRANCH_FLOOR = 2;

    protected const OWED_KEY = 'clock-owed';

    protected $signature = 'clock:tick
        {--minute= : The minute of this run, as Unix time (clock:work gives it)}
        {--since= : The oldest minute that did not start, as Unix time}';

    protected $description = 'Run the schedule entries that are due in this minute (started by clock:work)';

    /** @var array<int, string> Branches that still ran when the tick went on: process ID => entry. */
    protected array $left = [];

    public function handle(Schedule $schedule, ProcessPresence $presence): int
    {
        $t0 = microtime(true);
        $now = Carbon::now();
        $minute = $this->minuteOption('minute') ?? intdiv($now->getTimestamp(), 60) * 60;
        $since = min($minute, $this->minuteOption('since') ?? $minute);
        $at = Carbon::createFromTimestamp($minute, (string) config('app.timezone', 'UTC'));
        $deadline = $this->tickEnds($now);

        $owed = $this->takeOwed();
        $own = [];
        $first = [];
        $small = [];
        $late = [];
        foreach ($schedule->events() as $event) {
            $due = $this->dueIn($event, $since, $minute);
            $isOwed = in_array($event->mutexName(), $owed, true) && $this->open($event);
            if ($due === null && ! $isOwed) {
                continue;
            }
            if (ClockGuard::isOwnProcess($event)) {
                $own[] = $event;
            } elseif ($isOwed || $due < $minute) {
                $first[] = $event;
                $late[] = $this->label($event);
            } else {
                $small[] = $event;
            }
        }
        $small = array_merge($first, $small);
        if ($late !== []) {
            $this->say('These clock entries were due in a minute that did not run them. They run now: '.implode(', ', $late).'.');
        }

        // Which pumps are switched on is read before they start: a pump that has just started
        // holds its own guard, and its conditions then say "not now".
        $fork = function_exists('pcntl_fork') && $presence->available();
        $pumps = $fork ? $this->pumps($schedule, $presence) : ['all' => [], 'on' => []];

        $started = 0;
        foreach ($own as $event) {
            $started += $this->startOwnProcess($schedule, $event, $at) ? 1 : 0;
        }

        $ran = 0;
        $failed = 0;
        $left = 0;
        $left_names = [];
        $owe = [];
        $n = count($small);
        foreach ($small as $i => $event) {
            $name = PresenceEventMutex::identity($event);
            $label = $this->label($event);
            $noWait = ClockGuard::isNoWait($event);
            $code = self::OWED;
            if (! $fork) {
                if ($i === 0 || microtime(true) < $deadline) {
                    $code = $this->runEntry($schedule, $event, $at);
                }
            } elseif ($this->waitForRoom($presence, $pumps, $deadline)) {
                $wait = $noWait ? 0.0 : max(0.0, ($deadline - microtime(true)) / ($n - $i));
                $code = $this->runBranch($schedule, $event, $at, $name, $label, $wait);
            }
            if ($code === self::OWED) {
                $owe[$event->mutexName()] = $label;
            } elseif ($code === null) {
                $left++;
                if (! $noWait) {
                    $left_names[] = $label;
                }
            } elseif ($code === 0) {
                $ran++;
            } else {
                $failed++;
                $this->say("The clock entry [{$label}] ended with an error (code {$code}). The other entries ran.");
            }
        }
        $this->reap();
        if ($left_names !== []) {
            $this->say('These clock entries still run after their share of the minute: '.implode(', ', $left_names).'. Each keeps its own process. The tick went on.');
        }
        if ($owe !== []) {
            $this->keepOwed(array_keys($owe));
            $this->say('The clock did not start these entries in this minute: '.implode(', ', $owe).'. There was no room in the memory of the clock, or no time left. The next run starts them first.');
        }

        $this->line(sprintf(
            '%s clock tick: %d own processes started, %d small entries done, %d with an error, %d still running, %d not started, %.1f seconds.',
            $at->format('Y-m-d H:i'), $started, $ran, $failed, $left, count($owe), microtime(true) - $t0,
        ));

        return self::SUCCESS;
    }

    /**
     * The last minute (Unix time) from $since to $minute in which the entry was due, or null.
     * The same rule as Event::isDue, for a minute that clock:work names and not for "now".
     */
    protected function dueIn(Event $event, int $since, int $minute): ?int
    {
        if (! $this->open($event)) {
            return null;
        }
        try {
            $zone = $event->timezone instanceof DateTimeZone ? $event->timezone->getName() : (string) ($event->timezone ?: config('app.timezone', 'UTC'));
            $last = (new CronExpression($event->expression))
                ->getPreviousRunDate(Carbon::createFromTimestamp($minute, $zone), 0, true, $zone)
                ->getTimestamp();
        } catch (Throwable) {
            return null;
        }

        return $last >= $since ? $last : null;
    }

    /** False when the entry does not run here at all: maintenance mode, or another environment. */
    protected function open(Event $event): bool
    {
        if (! $event->runsInMaintenanceMode() && $this->laravel->isDownForMaintenance()) {
            return false;
        }

        return $event->runsInEnvironment($this->laravel->environment());
    }

    protected function label(Event $event): string
    {
        return $event instanceof CallbackEvent ? (string) $event->getSummaryForDisplay() : PresenceEventMutex::identity($event);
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
     * Runs one entry in a branch of this process. Returns its exit code, null when the branch
     * still runs after $wait seconds (it then keeps running alone), or OWED when no branch and
     * no process could be started for it.
     */
    protected function runBranch(Schedule $schedule, Event $event, Carbon $startedAt, string $name, string $label, float $wait): ?int
    {
        // A branch must not share an open connection with this process: close them first.
        // Each side opens its own when it needs one.
        $this->closeConnections();

        $pid = $this->fork();
        if ($pid === -1) {
            return $this->startApart($schedule, $event, $startedAt, $label);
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
                return $this->codeOf($status);
            }
            if ($done === -1) {
                return 1;
            }
            if (microtime(true) >= $until) {
                $this->left[$pid] = $label;

                return null;
            }
            usleep(10 * 1000);
        } while (true);
    }

    /** Makes the branch. -1 when the kernel refuses. A test puts its own answer here. */
    protected function fork(): int
    {
        return pcntl_fork();
    }

    /**
     * The path for an entry that got no branch. An artisan entry starts as a background PHP
     * process of its own (the Laravel way: its end is marked by schedule:finish). Returns null
     * when it was started, 0 when a condition of the entry says it does not run now, and OWED
     * when it is a callback or the start failed. Nothing runs inside the tick process here.
     */
    protected function startApart(Schedule $schedule, Event $event, Carbon $startedAt, string $label): ?int
    {
        if ($event instanceof CallbackEvent) {
            $this->say("The clock could not make a branch for [{$label}]. The next run starts it first.");

            return self::OWED;
        }
        $was = $event->runInBackground;
        try {
            if (! $event->filtersPass($this->laravel)) {
                return 0;
            }
            if ($event->onOneServer && ! $schedule->serverShouldRun($event, $startedAt)) {
                return 0;
            }
            $event->runInBackground = true;
            $event->run($this->laravel);
            $this->say("The clock could not make a branch for [{$label}]. It runs as a process of its own.");

            return null;
        } catch (Throwable $e) {
            $this->say("The clock could not make a branch for [{$label}] and could not start it as a process: ".$e->getMessage().' The next run starts it first.');

            return self::OWED;
        } finally {
            $event->runInBackground = $was;
        }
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
            // The hooks of the entry run as they do under schedule:run: before, the command,
            // then after (with the exit code, so onSuccess and onFailure see it). finish() also
            // frees the guard.
            $code = 1;
            try {
                $event->callBeforeCallbacks($this->laravel);
                $code = (int) Artisan::call($command);
            } finally {
                $event->finish($this->laravel, $code);
            }

            return $code;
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

    // ── the room ─────────────────────────────────────────────────────────

    /**
     * Waits until the container has room for one more branch. Returns false when there is none
     * at the end of the tick time. Branches of this tick that ended are collected on the way.
     *
     * @param  array{all: list<string>, on: list<string>}  $pumps
     */
    protected function waitForRoom(ProcessPresence $presence, array $pumps, float $deadline): bool
    {
        do {
            $this->reap();
            if ($this->room($presence, $pumps)) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(250 * 1000);
        } while (true);
    }

    /**
     * True when one more branch may start. The count is of the PHP processes of the container
     * that run an artisan command: the clock, this tick, the pumps, the branches. A pump that
     * is switched on and does not run now keeps its place.
     *
     * $pumps holds the names of the entries with a process of their own: all of them, and
     * those that are switched on.
     *
     * @param  array{all: list<string>, on: list<string>}  $pumps
     */
    protected function room(ProcessPresence $presence, array $pumps): bool
    {
        $slots = $this->slots();
        if ($slots === null) {
            return true;
        }
        $lines = $presence->commandLines();
        $branches = 0;
        $live = [];
        foreach ($lines as $line) {
            if (in_array($line, $pumps['all'], true)) {
                $live[$line] = true;
            } elseif (preg_match('/^(clock:work|clock:tick|schedule:finish)\b/', $line) !== 1) {
                $branches++;
            }
        }
        if ($branches < static::BRANCH_FLOOR) {
            return true;
        }

        return count($lines) + count(array_diff($pumps['on'], array_keys($live))) < $slots;
    }

    /**
     * The names of the ->ownProcess() entries: all of them, and those that are switched on
     * (their conditions pass, or they run now).
     *
     * @return array{all: list<string>, on: list<string>}
     */
    protected function pumps(Schedule $schedule, ProcessPresence $presence): array
    {
        $all = [];
        $on = [];
        foreach ($schedule->events() as $event) {
            if (! ClockGuard::isOwnProcess($event)) {
                continue;
            }
            $name = PresenceEventMutex::identity($event);
            $all[$name] = true;
            try {
                if ($presence->running($name) !== [] || $event->filtersPass($this->laravel)) {
                    $on[$name] = true;
                }
            } catch (Throwable) {
                $on[$name] = true;
            }
        }

        return ['all' => array_map('strval', array_keys($all)), 'on' => array_map('strval', array_keys($on))];
    }

    /**
     * The number of PHP processes the memory of this container holds: the limit less the base,
     * over the size of one process. The two sizes are the ones the installer plans the clock
     * with (scripts/install/light_lib.sh, cga_sched_need_mb, measured there):
     * CGA_MEM_CLOCK_BASE_MB (64) and CGA_MEM_CLOCK_MB_PER_PROCESS (64). CGA_CLOCK_PROCESSES
     * sets the number directly. Null when no memory size can be read: then there is no bound.
     */
    protected function slots(): ?int
    {
        $set = getenv('CGA_CLOCK_PROCESSES');
        if (is_string($set) && ctype_digit($set) && (int) $set >= 1) {
            return (int) $set;
        }
        $limit = $this->memoryLimitMb();
        if ($limit === null) {
            return null;
        }
        $base = $this->envInt('CGA_MEM_CLOCK_BASE_MB', 64, 0);
        $per = $this->envInt('CGA_MEM_CLOCK_MB_PER_PROCESS', 64, 1);

        return max(1, intdiv(max(0, $limit - $base), $per));
    }

    /** The memory limit of this container in MB. With no limit: the memory of the box. */
    protected function memoryLimitMb(): ?int
    {
        $total = null;
        $info = @file_get_contents('/proc/meminfo');
        if (is_string($info) && preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $info, $m) === 1) {
            $total = intdiv((int) $m[1], 1024);
        }
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $text = @file_get_contents($file);
            if (is_string($text) && ctype_digit(trim($text))) {
                $mb = (int) (((float) trim($text)) / 1048576);
                if ($mb >= 1 && ($total === null || $mb < $total)) {
                    return $mb;
                }
            }
        }

        return $total;
    }

    protected function envInt(string $name, int $default, int $least): int
    {
        $v = getenv($name);

        return is_string($v) && ctype_digit($v) && (int) $v >= $least ? (int) $v : $default;
    }

    /** Collects the branches of this tick that ended. One that ended with an error is named. */
    protected function reap(): void
    {
        if ($this->left === [] || ! function_exists('pcntl_waitpid')) {
            return;
        }
        foreach ($this->left as $pid => $label) {
            $done = pcntl_waitpid($pid, $status, WNOHANG);
            if ($done === 0) {
                continue;
            }
            unset($this->left[$pid]);
            if ($done === $pid && ($code = $this->codeOf($status)) !== 0) {
                $this->say("The clock entry [{$label}] ended with an error (code {$code}). The other entries ran.");
            }
        }
    }

    protected function codeOf(int $status): int
    {
        return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 128 + (pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0);
    }

    // ── the owed entries ─────────────────────────────────────────────────

    /**
     * The entries the tick before did not start. The note is read and removed in one step.
     *
     * @return list<string>
     */
    protected function takeOwed(): array
    {
        try {
            $owed = Cache::pull(static::OWED_KEY);
        } catch (Throwable) {
            return [];
        }

        return is_array($owed) ? array_values(array_filter($owed, 'is_string')) : [];
    }

    /** @param  list<string>  $names */
    protected function keepOwed(array $names): void
    {
        try {
            // A day: an entry that is owed for longer was due again in between.
            Cache::put(static::OWED_KEY, array_values($names), 86400);
        } catch (Throwable) {
            // The note could not be written. The log line of the tick names the entries.
        }
    }

    // ── small parts ──────────────────────────────────────────────────────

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

    /** A minute option of the command line: Unix time, cut to the start of its minute. */
    protected function minuteOption(string $name): ?int
    {
        $v = $this->option($name);

        return is_string($v) && ctype_digit($v) && (int) $v > 0 ? intdiv((int) $v, 60) * 60 : null;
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
