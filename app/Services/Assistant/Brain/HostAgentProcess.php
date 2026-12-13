<?php

namespace App\Services\Assistant\Brain;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The real runner. It starts the program as the user the queue worker runs as, so the program
 * uses that user's own sign-in to the agent tool. The program gets a short list of plain
 * environment values. It does not get this app's settings, keys or database password.
 */
class HostAgentProcess implements AgentProcess
{
    /** The only environment values the program inherits. */
    private const KEEP = [
        'PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'LANG', 'LC_ALL', 'TERM', 'TZ', 'TMPDIR',
        'XDG_CONFIG_HOME', 'XDG_DATA_HOME', 'XDG_CACHE_HOME',
        'SYSTEMROOT', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'TEMP', 'TMP', 'PATHEXT', 'COMSPEC',
    ];

    public function run(array $argv, string $folder, string $input, int $seconds, int $maxBytes): array
    {
        $out = ['exit' => null, 'output' => '', 'errors' => '', 'timed_out' => false, 'cut' => false, 'started' => false];
        try {
            $process = new Process($argv, $folder, $this->environment(), $input, (float) $seconds);
            $process->start();
            $out['started'] = true;
        } catch (\Throwable $e) {
            $out['errors'] = mb_substr($e->getMessage(), 0, 500);

            return $out;
        }

        try {
            while ($process->isRunning()) {
                $process->checkTimeout();
                $this->collect($process, $out, $maxBytes);
                if ($out['cut']) {
                    $process->stop(2);
                    break;
                }
                usleep(50000);
            }
            $this->collect($process, $out, $maxBytes);
        } catch (ProcessTimedOutException) {
            // checkTimeout stopped the program before it threw.
            $out['timed_out'] = true;
            $this->collect($process, $out, $maxBytes);
        } catch (\Throwable $e) {
            $process->stop(2);
            $out['errors'] = mb_substr($out['errors'].$e->getMessage(), 0, 2000);
        }
        $out['exit'] = $process->getExitCode();

        return $out;
    }

    /** Adds what the program wrote since the last read, up to the limit. */
    private function collect(Process $process, array &$out, int $maxBytes): void
    {
        $chunk = $process->getIncrementalOutput();
        if ($chunk !== '') {
            $room = $maxBytes - strlen($out['output']);
            $out['output'] .= $room > 0 ? substr($chunk, 0, $room) : '';
            if (strlen($chunk) > $room) {
                $out['cut'] = true;
            }
        }
        $errors = $process->getIncrementalErrorOutput();
        if ($errors !== '' && strlen($out['errors']) < 2000) {
            $out['errors'] .= substr($errors, 0, 2000 - strlen($out['errors']));
        }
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
