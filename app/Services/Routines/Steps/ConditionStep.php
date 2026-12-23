<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowExpression;
use App\Services\Routines\FlowRun;

/**
 * W-0755 - a step that tests the values of earlier steps and goes one of two ways.
 * "then" is the step for a true test, "else" the step for a false test. Each is a step id or "end".
 * The engine checks that both name a step of the routine.
 */
final class ConditionStep extends BaseStep
{
    public function fields(): array
    {
        return ['test', 'then', 'else'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $test = is_string($step['test'] ?? null) ? trim($step['test']) : '';
        if (($problem = FlowExpression::check($test)) !== null) {
            return $problem;
        }
        foreach (['then', 'else'] as $way) {
            if (! is_string($step[$way] ?? null) || trim($step[$way]) === '') {
                return __('A test step needs a step for yes and a step for no. Pick one, or pick the end.');
            }
        }

        return ['test' => $test, 'then' => trim($step['then']), 'else' => trim($step['else'])];
    }

    public function run(FlowRun $run, array $step): array
    {
        $yes = FlowExpression::test((string) $step['test'], $run->values);

        return ['outcome' => 'ran', 'reason' => null, 'said' => '', 'input' => ['test' => (string) $step['test']],
            'output' => ['result' => $yes], 'next' => (string) ($yes ? $step['then'] : $step['else'])];
    }
}
