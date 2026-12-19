<?php

namespace App\Services\Flows\Practice;

use Illuminate\Support\Testing\Fakes\BusFake;

/** Lane GF2: the job dispatcher of a rehearsal. Every job is held (never run) and counted once. */
final class HeldBus extends BusFake
{
    /** @var array<int, object> by object id */
    public array $held = [];

    private function hold(mixed $command): void
    {
        if (is_object($command)) {
            $this->held[spl_object_id($command)] = $command;
        }
    }

    public function dispatch($command)
    {
        $this->hold($command);

        return parent::dispatch($command);
    }

    public function dispatchSync($command, $handler = null)
    {
        $this->hold($command);

        return parent::dispatchSync($command, $handler);
    }

    public function dispatchNow($command, $handler = null)
    {
        $this->hold($command);

        return parent::dispatchNow($command, $handler);
    }

    public function dispatchToQueue($command)
    {
        $this->hold($command);

        return parent::dispatchToQueue($command);
    }

    public function dispatchAfterResponse($command)
    {
        $this->hold($command);

        return parent::dispatchAfterResponse($command);
    }
}
