<?php

namespace App\Console\Commands;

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
 * Why here and not as a guard at the top of the run: a guard inside the run needs a full PHP
 * start in every minute only to find that it must not run, and it needs a note on disk of who
 * runs. The parent already knows.
 *
 * When the kernel stopped a program of this container for memory, the clock ends with code 137.
 * Docker then starts the container again, clean, and the installer's restart check names it.
 * CGA_CLOCK_RESTART_ON_MEMORY_KILL=0 switches that off.
 */
class ClockWorkCommand extends Command
{
    protected $signature = 'clock:work {--once : Check one time and return (for tests)}';

    protected $description = 'Run the clock: one tick each minute, never two at one time';

    /** The live tick, when there is one. */
    protected ?Process $tick = null;

    /** The minute (Unix time) in which the live tick started. */
    protected ?int $tickMinute = null;

    /** The last minute this command looked at. */
    protected ?int $lastMinute = null;

    protected ?int $memoryKills = null;

    protected bool $stop = false;

    public function handle(): int
    {
        $this->line('The clock runs. One tick each minute. A new tick waits while the tick before lives.');
        $this->lastMinute = $this->minuteOf(Carbon::now());
        $this->memoryKills = $this->readMemoryKills();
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
        }

        $minute = $this->minuteOf($now);
        if ($minute === $this->lastMinute) {
            return null;
        }
        $this->lastMinute = $minute;

        if ($this->memoryKilled()) {
            $this->say('The kernel stopped a program of the clock for memory. The clock ends now. Docker starts it again.');

            return 137;
        }

        if ($this->tick !== null) {
            $this->say(sprintf(
                'The clock did not start the %s run. The %s run still lives (process %d, %d seconds).',
                date('H:i', $minute),
                date('H:i', (int) $this->tickMinute),
                (int) $this->tick->getPid(),
                max(0, $now->getTimestamp() - (int) $this->tickMinute),
            ));

            return null;
        }

        $this->tick = $this->startTick();
        $this->tickMinute = $minute;

        return null;
    }

    /** True while a tick process is alive. */
    public function tickLives(): bool
    {
        return $this->tick !== null && $this->tick->isRunning();
    }

    /** Starts the run of this minute as a child process. A test puts its own process here. */
    protected function startTick(): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', 'clock:tick'], base_path(), null, null, null);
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

    protected function memoryKilled(): bool
    {
        if (getenv('CGA_CLOCK_RESTART_ON_MEMORY_KILL') === '0' || $this->memoryKills === null) {
            return false;
        }
        $now = $this->readMemoryKills();

        return $now !== null && $now > $this->memoryKills;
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
