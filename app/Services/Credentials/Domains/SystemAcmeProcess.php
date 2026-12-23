<?php

namespace App\Services\Credentials\Domains;

/**
 * Starts the certificate client program on this box and waits for it. The output of the program
 * is read and dropped: it can hold challenge values, so it goes to no log and no answer.
 */
class SystemAcmeProcess implements AcmeProcess
{
    public function run(array $args, array $env, string $workDir): int
    {
        $cmd = implode(' ', array_map('escapeshellarg', $args));
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workDir, $env + ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin']);
        if (! is_resource($proc)) {
            return 127;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        return proc_close($proc);
    }
}
