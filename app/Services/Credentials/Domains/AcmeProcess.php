<?php

namespace App\Services\Credentials\Domains;

/**
 * Runs the certificate client program one time. The real one starts the program on this box.
 * A test binds a double that plays the certificate authority.
 */
interface AcmeProcess
{
    /**
     * @param  list<string>  $args  the program and its words
     * @param  array<string, string>  $env  the environment of this one run. It can hold the DNS provider token.
     * @return int the exit code. 0 means the program finished well.
     */
    public function run(array $args, array $env, string $workDir): int;
}
