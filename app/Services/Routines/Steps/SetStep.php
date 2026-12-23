<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowExpression;
use App\Services\Routines\FlowRun;

/**
 * W-0755 - a step that sets a named value: a fixed value, or the value at a path of an earlier step.
 * Later steps read it at values.<name>. Only plain values are kept: text, numbers, yes or no.
 */
final class SetStep extends BaseStep
{
    public function fields(): array
    {
        return ['name', 'value', 'from'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $name = is_string($step['name'] ?? null) ? trim($step['name']) : '';
        if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name)) {
            return __('A value name has small letters, numbers and underscores only, and starts with a letter.');
        }
        $from = is_string($step['from'] ?? null) ? trim($step['from']) : '';
        if ($from !== '') {
            if (($problem = FlowExpression::checkPath($from)) !== null) {
                return $problem;
            }

            return ['name' => $name, 'from' => $from];
        }
        $value = $step['value'] ?? null;
        if (! ($value === null || is_scalar($value))) {
            return __('A set step keeps a plain value: text, a number, or yes or no.');
        }

        return ['name' => $name, 'value' => is_string($value) ? mb_substr($value, 0, 300) : $value];
    }

    public function run(FlowRun $run, array $step): array
    {
        $name = (string) $step['name'];
        $value = isset($step['from']) ? self::plain($run->read((string) $step['from'])) : self::plain($step['value'] ?? null);
        $run->values['values'][$name] = $value;

        return ['outcome' => 'ran', 'reason' => null, 'said' => '', 'output' => ['value' => $value]];
    }
}
