<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowRun;

/** W-0755 - a step that ends the run here. It may say a last line. */
final class StopStep extends BaseStep
{
    public function fields(): array
    {
        return ['text'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $text = self::text($step['text'] ?? '', 300);

        return $text === '' ? [] : ['text' => $text];
    }

    public function run(FlowRun $run, array $step): array
    {
        return ['outcome' => 'ran', 'reason' => null, 'said' => (string) ($step['text'] ?? ''), 'end' => 'done'];
    }
}
