<?php

namespace App\Services\Assistant\Brain;

/**
 * Starts the coding agent program once and waits for it. Tests bind a fake in its place, so no
 * test starts a real program.
 */
interface AgentProcess
{
    /**
     * @param  list<string>  $argv  the program and its arguments. No shell reads them.
     * @param  string  $folder  the folder the program starts in
     * @param  string  $input  the text the program reads on its standard input
     * @param  int  $seconds  the program is stopped after this many seconds
     * @param  int  $maxBytes  the program is stopped once it has written this much
     * @return array{exit: ?int, output: string, errors: string, timed_out: bool, cut: bool, started: bool}
     */
    public function run(array $argv, string $folder, string $input, int $seconds, int $maxBytes): array;
}
