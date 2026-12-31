<?php

namespace App\Services\Media\Worker;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Lane media-worker (W-0633). The real runner of outside programs.
 *
 * The first array element is a bare program name. It is looked up on the PATH of the queue
 * worker. The program gets a short list of plain environment values. It does not get this
 * app's settings, keys or database password. No shell is used.
 */
class ProcessMediaRunner implements MediaRunner
{
    /** The only environment values the program inherits. */
    private const KEEP = [
        'PATH', 'HOME', 'USER', 'LOGNAME', 'LANG', 'LC_ALL', 'TZ', 'TMPDIR',
        'SYSTEMROOT', 'USERPROFILE', 'TEMP', 'TMP', 'PATHEXT', 'COMSPEC',
    ];

    /** The most standard output kept from one run. ffprobe writes a few kilobytes. */
    private const OUTPUT_MAX = 1048576;

    /** The size of the tail kept for an error message. */
    private const TAIL_MAX = 4000;

    /** How often the switch is asked while a program runs, in seconds. */
    private const ASK_EVERY = 1.0;

    public function run(array $argv, string $folder, int $seconds, ?callable $keepGoing = null): MediaRunResult
    {
        $argv = array_values(array_map('strval', $argv));
        $path = $argv === [] ? null : $this->find($argv[0]);
        if ($path === null || ! is_dir($folder)) {
            return new MediaRunResult(null, '', $path === null ? __('The program was not found on this box.') : __('The work folder does not exist.'), started: false);
        }
        $argv[0] = $path;
        $begin = microtime(true);
        try {
            $process = new Process($argv, $folder, $this->environment(), null, (float) max(1, $seconds));
            $process->start();
        } catch (\Throwable $e) {
            return new MediaRunResult(null, '', mb_substr($e->getMessage(), 0, self::TAIL_MAX), started: false);
        }

        $output = '';
        $tail = '';
        $timedOut = false;
        $stopped = false;
        $asked = microtime(true);
        try {
            while ($process->isRunning()) {
                $process->checkTimeout();
                $this->collect($process, $output, $tail);
                if ($keepGoing !== null && microtime(true) - $asked >= self::ASK_EVERY) {
                    $asked = microtime(true);
                    if (! $keepGoing()) {
                        $stopped = true;
                        $process->stop(3);
                        break;
                    }
                }
                usleep(100000);
            }
        } catch (ProcessTimedOutException) {
            // checkTimeout stopped the program before it threw.
            $timedOut = true;
        } catch (\Throwable $e) {
            $process->stop(3);
            $tail .= "\n".$e->getMessage();
        }
        $this->collect($process, $output, $tail);

        return new MediaRunResult(
            $timedOut || $stopped ? null : $process->getExitCode(),
            $output,
            self::cut($tail),
            $timedOut,
            $stopped,
            true,
            round(microtime(true) - $begin, 3),
        );
    }

    /**
     * Runs a program and hands on what it writes, part by part. The program waits while a part is on its way, so a
     * player that stands still holds it back. $write answers false to stop the program.
     *
     * @param  list<string>  $argv
     * @param  callable(string): bool  $write
     */
    public function stream(array $argv, string $folder, callable $write): void
    {
        $path = $argv === [] ? null : $this->find($argv[0]);
        if ($path === null || ! is_dir($folder)) {
            return;
        }
        $argv[0] = $path;
        $process = new Process($argv, $folder, $this->environment(), null, null);
        $process->start();
        try {
            foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $part) {
                if (! $write((string) $part)) {
                    break;
                }
            }
        } finally {
            $process->stop(1);
        }
    }

    public function has(string $program): bool
    {
        return $this->find($program) !== null;
    }

    /** The full path of a bare program name, or null. A name with a folder in it is refused. */
    private function find(string $program): ?string
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $program)) {
            return null;
        }

        return (new ExecutableFinder)->find($program);
    }

    /** Adds what the program wrote since the last read. Standard output is kept up to a limit. */
    private function collect(Process $process, string &$output, string &$tail): void
    {
        $chunk = $process->getIncrementalOutput();
        if ($chunk !== '') {
            $room = self::OUTPUT_MAX - strlen($output);
            if ($room > 0) {
                $output .= substr($chunk, 0, $room);
            }
            $tail = self::cut($tail.$chunk);
        }
        $errors = $process->getIncrementalErrorOutput();
        if ($errors !== '') {
            $tail = self::cut($tail.$errors);
        }
    }

    /** The last part of a text, at most TAIL_MAX bytes. */
    private static function cut(string $text): string
    {
        return strlen($text) > self::TAIL_MAX ? substr($text, -self::TAIL_MAX) : $text;
    }

    /**
     * Every inherited value that is not on the short list is removed. Symfony Process removes a
     * value whose entry here is false.
     *
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        $env = [];
        foreach (array_keys((array) getenv() + $_ENV) as $name) {
            if (! in_array(strtoupper((string) $name), self::KEEP, true)) {
                $env[(string) $name] = false;
            }
        }

        return $env;
    }
}
