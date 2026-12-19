<?php

namespace App\Services\Flows\Spoken;

use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRuns;

/**
 * Lane F29-W1: one step of a spoken run, as a spoken contract sees it (SpokenScreen): the step, the
 * run, the words, the read service of the step and what waits from the turn before.
 */
final class SpokenStep
{
    private ?array $read = null;

    private bool $readDone = false;

    public function __construct(
        public readonly array $def,
        public readonly object $row,
        public readonly FlowHolder $holder,
        public readonly array $step,
        /** What the contract left for this turn (hear's `pending`). */
        public readonly array $pending,
        /** The sealed values held for a later act, by sealed key. */
        public readonly array $held,
        private readonly SpokenWords $words,
        private readonly FlowActs $acts,
    ) {}

    public function practice(): bool
    {
        return $this->row->mode === 'practice';
    }

    /** The text of a key of the flow's catalogue. */
    public function t(?string $key, array $args = []): string
    {
        return $this->words->t($this->def, $key, $args);
    }

    /** The answer of the step in the run now, or []. */
    public function mine(): array
    {
        $a = FlowRuns::decode($this->row->answers)[$this->step['id']] ?? null;

        return is_array($a) ? $a : [];
    }

    /** The answers of the run, by step id. */
    public function answers(): array
    {
        return FlowRuns::decode($this->row->answers);
    }

    /** The acts of the current pass, by step id. */
    public function acts(): array
    {
        return FlowRuns::currentActs($this->row);
    }

    /** The answer of the step's read service (once per turn), or null when it did not come. */
    public function read(): ?array
    {
        if (! $this->readDone) {
            $this->readDone = true;
            try {
                $this->read = $this->acts->read($this->def, $this->row, $this->holder, (string) $this->step['id']);
            } catch (\Throwable $e) {
                report($e);
                $this->read = null;
            }
        }

        return $this->read;
    }
}
