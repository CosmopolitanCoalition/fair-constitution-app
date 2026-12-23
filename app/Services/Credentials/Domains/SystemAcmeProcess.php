<?php

namespace App\Services\Credentials\Domains;

/**
 * Starts the certificate client program on this box and waits for it. The output of the program
 * is dropped by the system: it can hold challenge values, so it goes to no log and no answer. No
 * pipe is read, so a program that writes much text cannot block this one.
 */
class SystemAcmeProcess implements AcmeProcess
{
    public function run(array $args, array $env, string $workDir): int
    {
        $cmd = implode(' ', array_map('escapeshellarg', $args));
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $workDir, $env + ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin']);
        if (! is_resource($proc)) {
            return 127;
        }

        return proc_close($proc);
    }
}
