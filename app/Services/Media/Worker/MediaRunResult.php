<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). What one run of an outside program reported.
 *
 *   exit       the exit code, or null when the program did not end by itself
 *   output     everything the program wrote on its standard output, up to a limit
 *   tail       the last lines it wrote on either output, for an error message
 *   timedOut   the time limit stopped it
 *   stopped    the worker switch stopped it
 *   started    false when the program could not start at all
 *   seconds    how long it ran
 */
final class MediaRunResult
{
    public function __construct(
        public readonly ?int $exit,
        public readonly string $output = '',
        public readonly string $tail = '',
        public readonly bool $timedOut = false,
        public readonly bool $stopped = false,
        public readonly bool $started = true,
        public readonly float $seconds = 0.0,
    ) {}

    /** The program ended by itself with exit code 0. */
    public function ok(): bool
    {
        return $this->started && ! $this->timedOut && ! $this->stopped && $this->exit === 0;
    }
}
