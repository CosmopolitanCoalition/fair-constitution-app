<?php

namespace App\Console\Commands;

use App\Support\Clock\ScreenFilm;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * The clock of the box: the command of the scheduler container. It replaces
 * "php artisan schedule:work".
 *
 * schedule:work starts a new run every minute and never looks at the runs before. On a box
 * under load a run needs more than a minute, the runs stack, each one holds memory, the box
 * swaps, every run gets slower and the stack grows without end (Voyager 2026-12-16: 332
 * processes, 7.2 GB in swap, the box stopped answering).
 *
 * This command keeps ONE live tick. At each new minute it starts "php artisan clock:tick" only
 * when the tick before is gone. The test is the process itself: this command is its parent and
 * holds its handle, so there is no lock, no file and no timer that can be wrong. A tick that
 * died leaves nothing behind. A minute that is not started writes one log line.
 *
 * A minute that is not started is not lost. The clock keeps the oldest such minute and gives it
 * to the next tick (--since) with the minute of that tick (--minute). The tick then runs every
 * entry that was due in any of those minutes, one time. So an entry that is due in one minute
 * of the day (a nightly copy at 02:10) runs late and is not dropped. The tick reads its minute
 * from the clock and not from its own start time, so a slow PHP start does not move it.
 *
 * THE REST. On a Raspberry Pi 3 one run needs 20 to 40 seconds of processor time, so a run each
 * minute took the box from the person at its screen (Discovery, 2026-12-30). After a run the clock
 * rests until that run was at most a quarter of one processor core, at the most five minutes. A
 * box whose run needs under 15 seconds gets a run each minute, as before. The minutes of the rest
 * go to the next run like any other minute with no run, so no entry is dropped.
 *
 * A FILM. While the screen of the box plays a film (ScreenFilm), a run that needs more than 15 seconds of
 * processor time waits until the film stops, at the most FILM_WAIT seconds after the last run.
 *
 * Why here and not as a guard at the top of the run: a guard inside the run needs a full PHP
 * start in every minute only to find that it must not run, and it needs a note on disk of who
 * runs. The parent already knows.
 *
 * When the kernel stopped a program of this container for memory, the clock writes one line and
 * keeps running. It does not end: the end of the clock would stop every engine pump of the
 * container for an event outside the pumps. A program that was stopped holds no guard (the
 * guard is its process), so its entry starts again at its next time with nothing to clean.
 */
class ClockWorkCommand extends Command
{
    protected $signature = 'clock:work {--once : Check one time and return (for tests)}';

    protected $description = 'Run the clock: one tick each minute, never two at one time';

    /** The live tick, when there is one. */
    protected ?Process $tick = null;

    /** The minute (Unix time) in which the live tick started. */
    protected ?int $tickMinute = null;

    /** The oldest minute that got no tick since the last tick started. */
    protected ?int $missedSince = null;

    /** The last minute this command looked at. */
    protected ?int $lastMinute = null;

    protected ?int $memoryKills = null;

    /** No run starts before this time (Unix time): the rest after a run that needed much processor time. */
    protected int $restUntil = 0;

    /** Processor seconds of the clock when the run before the live one ended. What its branches did after that counts for the next rest. */
    protected float $spentBefore = 0.0;

    /** The longest time a film holds the next run, in seconds. */
    protected const FILM_WAIT = 1800;

    /** The processor seconds of the last finished run. */
    protected float $lastSpent = 0.0;

    protected bool $stop = false;

    public function handle(): int
    {
        $this->line('The clock runs. One tick each minute. A new tick waits while the tick before lives.');
        $this->lastMinute = $this->minuteOf(Carbon::now());
        $this->memoryKills = $this->readMemoryKills();
        $this->spentBefore = $this->spentSeconds();
        if (function_exists('pcntl_signal')) {
            $this->trap([SIGTERM, SIGINT], function () {
                $this->stop = true;
            });
        }

        while (! $this->stop) {
            usleep(100 * 1000);
            $code = $this->step(Carbon::now());
            if ($code !== null) {
                return $code;
            }
            if ($this->option('once')) {
                break;
            }
        }

        return self::SUCCESS;
    }

    /**
     * One look at the clock. Returns an exit code when the clock must end, else null.
     * Public so that the tests can drive the minutes.
     */
    public function step(Carbon $now): ?int
    {
        $this->relay();
        if ($this->tick !== null && ! $this->tick->isRunning()) {
            $this->relay();
            $this->tick = null;
            $spent = $this->spentSeconds();
            $this->restUntil = (int) $this->tickMinute + $this->restSeconds($spent - $this->spentBefore);
            $this->lastSpent = $spent - $this->spentBefore;
            $this->spentBefore = $spent;
        }

        $minute = $this->minuteOf($now);
        if ($minute === $this->lastMinute) {
            return null;
        }
        $this->lastMinute = $minute;

        $kills = $this->newMemoryKills();
        if ($kills > 0) {
            $this->say(sprintf('The kernel stopped %d of the programs of the clock for memory in the last minute. The clock keeps running. Each stopped entry starts again at its next time. See the memory plan:  ./get-started.sh --show-memory', $kills));
        }

        if ($this->tick !== null) {
            $this->missedSince ??= $minute;
            $this->say(sprintf(
                'The clock did not start the %s run. The %s run still lives (process %d, %d seconds). The next run starts the entries of this minute.',
                date('H:i', $minute),
                date('H:i', (int) $this->tickMinute),
                (int) $this->tick->getPid(),
                max(0, $now->getTimestamp() - (int) $this->tickMinute),
            ));

            return null;
        }

        $film = $this->lastSpent > 15 && $minute < (int) $this->tickMinute + static::FILM_WAIT && $this->filmPlays();
        if ($minute < $this->restUntil || $film) {
            $this->missedSince ??= $minute;

            return null;
        }

        $this->tick = $this->startTick($minute, $this->missedSince ?? $minute);
        $this->tickMinute = $minute;
        $this->missedSince = null;

        return null;
    }

    /** True while the screen of this box plays a film. */
    protected function filmPlays(): bool
    {
        return ScreenFilm::plays();
    }

    /** Seconds from the start of a run to the next one, so that the run is a quarter of one core. Five minutes at the most. */
    public function restSeconds(float $spent): int
    {
        return (int) min(300, max(0, $spent) * 4);
    }

    /**
     * Processor seconds of everything the clock started. The container counts them. A branch that lives
     * longer than its run goes to process 1 of the container, so the time of the own children alone misses
     * most of the work (Discovery, 2026-12-30: a run each minute and no rest).
     */
    protected function spentSeconds(): float
    {
        foreach (['/sys/fs/cgroup/cpu.stat' => 1e6, '/sys/fs/cgroup/cpuacct/cpuacct.usage' => 1e9] as $file => $unit) {
            $text = @file_get_contents($file);
            if (is_string($text) && preg_match('/^(?:usage_usec\s+)?(\d+)\s*$/m', $text, $m) === 1) {
                return (float) $m[1] / $unit;
            }
        }
        $t = function_exists('posix_times') ? posix_times() : false;

        return $t === false ? 0.0 : ($t['cutime'] + $t['cstime']) / 100;
    }

    /** True while a tick process is alive. */
    public function tickLives(): bool
    {
        return $this->tick !== null && $this->tick->isRunning();
    }

    /**
     * Starts the run of this minute as a child process. $since is the oldest minute that got no
     * run (the same as $minute when none was missed). A test puts its own process here.
     */
    protected function startTick(int $minute, int $since): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', 'clock:tick', '--minute='.$minute, '--since='.$since], base_path(), null, null, null);
        $process->start();

        return $process;
    }

    protected function minuteOf(Carbon $now): int
    {
        return intdiv($now->getTimestamp(), 60) * 60;
    }

    /** Passes what the tick wrote on to the container log. */
    protected function relay(): void
    {
        if ($this->tick === null) {
            return;
        }
        $text = $this->tick->getIncrementalOutput().$this->tick->getIncrementalErrorOutput();
        if ($text !== '') {
            $this->output->write($text);
        }
    }

    protected function say(string $line): void
    {
        $this->line($line);
        try {
            Log::warning('[clock] '.$line);
        } catch (\Throwable) {
            // The log is not the clock. A log that cannot be written does not stop it.
        }
    }

    /** The number of programs of this container the kernel stopped for memory since the last look. */
    protected function newMemoryKills(): int
    {
        $now = $this->readMemoryKills();
        if ($now === null) {
            return 0;
        }
        $new = $this->memoryKills === null ? 0 : max(0, $now - $this->memoryKills);
        $this->memoryKills = $now;

        return $new;
    }

    /**
     * The number of programs the kernel stopped for memory in this container, from the memory
     * group of the container. Null when the kernel does not tell (no memory control on the box).
     */
    protected function readMemoryKills(): ?int
    {
        foreach (['/sys/fs/cgroup/memory.events', '/sys/fs/cgroup/memory/memory.oom_control'] as $file) {
            $text = @file_get_contents($file);
            if (is_string($text) && preg_match('/^oom_kill\s+(\d+)/m', $text, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }
}
