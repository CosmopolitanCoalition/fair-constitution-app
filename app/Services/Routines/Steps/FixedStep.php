<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowRun;
use App\Services\Routines\Routines;

/**
 * W-0755 - the fixed step kinds of the first routines: say a line, read today's events, read the
 * tasks due, count unread mail, add a task, start a Home Assistant scene. Routines::step runs them.
 */
final class FixedStep extends BaseStep
{
    /** The fixed kinds that change something. A dry run does not run them. */
    private const CHANGES = ['add_task', 'scene'];

    public function fields(): array
    {
        return ['text'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $kind = (string) ($step['kind'] ?? '');
        if (! isset(Routines::KINDS[$kind])) {
            return __('One step is not a kind this box knows.');
        }
        $text = self::text($step['text'] ?? '', 300);
        if (Routines::KINDS[$kind] && $text === '') {
            return __('One step needs words. Fill it in or remove it.');
        }

        return Routines::KINDS[$kind] ? ['text' => $text] : [];
    }

    public function run(FlowRun $run, array $step): array
    {
        $kind = (string) $step['kind'];
        $text = (string) ($step['text'] ?? '');
        if ($run->dry && in_array($kind, self::CHANGES, true)) {
            $said = $kind === 'add_task' ? __('Would add the task: :text.', ['text' => $text]) : __('Would start the scene :text.', ['text' => $text]);

            return ['outcome' => 'dry', 'reason' => 'dry-run', 'said' => $said];
        }

        return ['outcome' => 'ran', 'reason' => null, 'said' => trim(app(Routines::class)->fixed($run->userId, $step, $run->tz))];
    }
}
