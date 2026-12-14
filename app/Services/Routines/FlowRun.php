<?php

namespace App\Services\Routines;

/**
 * W-0755 - the state one run of a routine carries from step to step.
 *
 * values holds three parts, each read by the expression form (FlowExpression):
 *   steps    the result of each earlier step by its id: text, outcome, and the step's own output
 *   values   the values the set steps gave
 *   trigger  what started the run: via, and the checked data of a hook
 *
 * A dry run calls no tool that changes something, waits for nothing and asks nobody.
 */
final class FlowRun
{
    /**
     * @param  array{steps: array<string, mixed>, values: array<string, mixed>, trigger: array<string, mixed>}  $values
     * @param  array<string, string>  $answers  in a dry run, the answer to use for an ask step, by step id
     */
    public function __construct(
        public readonly string $userId,
        public readonly object $routine,
        public readonly string $tz,
        public array $values,
        public readonly bool $dry = false,
        public readonly ?string $householdId = null,
        public readonly ?string $runId = null,
        public int $position = 0,
        public int $taken = 0,
        public readonly array $answers = [],
    ) {}

    /** The value at a path, or null. */
    public function read(string $path): mixed
    {
        return FlowExpression::read($path, $this->values);
    }

    /** The empty set of values a new run starts with. */
    public static function fresh(array $trigger = []): array
    {
        return ['steps' => [], 'values' => [], 'trigger' => $trigger];
    }
}
