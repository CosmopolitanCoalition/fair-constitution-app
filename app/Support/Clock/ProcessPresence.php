<?php

namespace App\Support\Clock;

/**
 * The process table of this box, read from /proc. It answers one question: is a process alive.
 *
 * The clock uses it in place of timers and counts. A lock with an expiry is wrong in two ways:
 * a command that lives longer than the expiry gets a second copy, and a command that was killed
 * blocks the next start until the expiry. A process is alive or it is not.
 *
 * A process is named by its process ID and its start time (field 22 of /proc/<pid>/stat), so a
 * new process that got the same ID is never taken for the old one. A command is named by the
 * text after "artisan" in its command line, for example "timers:fire".
 *
 * Where /proc cannot be read (Windows, macOS) available() is false and callers keep their
 * expiry rule.
 */
class ProcessPresence
{
    public function __construct(private readonly string $proc = '/proc') {}

    public function available(): bool
    {
        return is_readable($this->proc.'/self/stat');
    }

    public function selfPid(): int
    {
        return (int) getmypid();
    }

    /** The start time of a process, or null when it is not alive (a dead entry that waits for its parent counts as not alive). */
    public function startOf(int $pid): ?string
    {
        if ($pid < 1) {
            return null;
        }
        $stat = @file_get_contents($this->proc.'/'.$pid.'/stat');
        if (! is_string($stat) || $stat === '') {
            return null;
        }
        // The command name stands in brackets and may hold spaces and brackets: read after the last one.
        $rest = strrchr($stat, ')');
        if ($rest === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($rest, 1))) ?: [];
        // $fields[0] is field 3 (state); field 22 (start time) is $fields[19].
        if (($fields[0] ?? 'Z') === 'Z' || ($fields[0] ?? '') === 'X' || ! isset($fields[19])) {
            return null;
        }

        return $fields[19];
    }

    /** True when the process is alive and is the same process (the start time is the same). */
    public function alive(int $pid, ?string $start = null): bool
    {
        $now = $this->startOf($pid);

        return $now !== null && ($start === null || $start === '' || $start === $now);
    }

    /**
     * The process IDs that run the given artisan command line, for example "timers:fire" or
     * "node:relay-config --refresh". The shell that started a command is not counted.
     *
     * @return list<int>
     */
    public function running(string $identity, ?int $except = null): array
    {
        $identity = self::tidy($identity);
        if ($identity === '') {
            return [];
        }
        $found = [];
        foreach ($this->commandLines() as $pid => $line) {
            if ($pid !== $except && $line === $identity && $this->startOf($pid) !== null) {
                $found[] = $pid;
            }
        }

        return $found;
    }

    /**
     * Every artisan process of the table: process ID => the text after "artisan".
     *
     * @return array<int, string>
     */
    public function commandLines(): array
    {
        $lines = [];
        foreach (@scandir($this->proc) ?: [] as $entry) {
            if (! ctype_digit($entry)) {
                continue;
            }
            $raw = @file_get_contents($this->proc.'/'.$entry.'/cmdline');
            if (! is_string($raw) || $raw === '') {
                continue;
            }
            $identity = self::identityOfCommandLine($raw);
            if ($identity !== null) {
                $lines[(int) $entry] = $identity;
            }
        }

        return $lines;
    }

    /** The number of live processes in the table (in a container: the processes of that container). */
    public function count(): int
    {
        $n = 0;
        foreach (@scandir($this->proc) ?: [] as $entry) {
            if (ctype_digit($entry)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * "php artisan timers:fire" (arguments parted by NUL bytes, or one title string) gives
     * "timers:fire". A line that is not a PHP artisan process gives null: the shell line
     * "sh -c (php artisan ...)" starts with "sh" and is not one.
     */
    public static function identityOfCommandLine(string $raw): ?string
    {
        $line = self::tidy(str_replace("\0", ' ', $raw));
        if (preg_match('~^\S*php[\w.\-]*\s+(?:\S*/)?artisan\s+(.+)$~', $line, $m) !== 1) {
            return null;
        }

        return self::tidy($m[1]);
    }

    /**
     * The same name from the command text of a schedule entry, for example
     * "'/usr/local/bin/php' 'artisan' node:relay-config --refresh".
     */
    public static function identityOfEventCommand(?string $command): ?string
    {
        if (! is_string($command) || preg_match('~artisan[\'"]?\s+(.+)$~s', $command, $m) !== 1) {
            return null;
        }
        $identity = self::tidy(str_replace(['\'', '"'], '', $m[1]));

        return $identity === '' ? null : $identity;
    }

    private static function tidy(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
