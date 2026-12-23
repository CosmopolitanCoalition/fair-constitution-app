<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowRun;

/** W-0755 - the shared parts of a step kind that never waits. */
abstract class BaseStep implements StepKind
{
    public function pending(FlowRun $run, array $step, object $runRow): bool
    {
        return false;
    }

    public function resume(FlowRun $run, array $step, object $runRow): array
    {
        return ['outcome' => 'failed', 'reason' => 'not-waiting', 'said' => __('Step :position was not waiting. The routine stopped there.', ['position' => $run->position + 1]), 'end' => 'stopped'];
    }

    /** Trimmed text of at most $max letters, or '' when the value is not text. */
    protected static function text(mixed $value, int $max): string
    {
        return is_scalar($value) && ! is_bool($value) ? mb_substr(trim((string) $value), 0, $max) : '';
    }

    /** A plain value for the record and for later steps: text, a number, a flag or null. Lists and objects become null. */
    protected static function plain(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_substr($value, 0, 2000);
        }

        return is_int($value) || is_float($value) || is_bool($value) || $value === null ? $value : null;
    }
}
