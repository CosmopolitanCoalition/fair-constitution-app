<?php

namespace App\Services\Routines\Steps;

use App\Services\Notifications\AppNotificationService;
use App\Services\Routines\FlowExpression;
use App\Services\Routines\FlowRun;
use Illuminate\Support\Facades\Schema;

/**
 * W-0755 - a step that sends a notice to the person who runs the routine, on their own devices.
 * Nobody else gets it. The words are fixed; the step may add one value of an earlier step after them.
 * The notice opens the routine in the editor. Its words are kept in the run record.
 */
final class NoticeStep extends BaseStep
{
    public function fields(): array
    {
        return ['text', 'from'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $text = self::text($step['text'] ?? '', 300);
        if ($text === '') {
            return __('A notice step needs words.');
        }
        $from = is_string($step['from'] ?? null) ? trim($step['from']) : '';
        if ($from !== '' && ($problem = FlowExpression::checkPath($from)) !== null) {
            return $problem;
        }

        return $from === '' ? ['text' => $text] : ['text' => $text, 'from' => $from];
    }

    public function run(FlowRun $run, array $step): array
    {
        $words = (string) $step['text'];
        if (isset($step['from'])) {
            $value = $run->read((string) $step['from']);
            if (is_scalar($value) && ! is_bool($value) && (string) $value !== '') {
                $words .= ' '.mb_substr((string) $value, 0, 300);
            }
        }
        if ($run->dry) {
            return ['outcome' => 'dry', 'reason' => 'dry-run', 'said' => __('Would send you a notice: :words', ['words' => $words]), 'output' => ['text' => $words]];
        }
        $sent = 0;
        if (Schema::hasTable('web_push_subscriptions') && Schema::hasTable('web_push_deliveries')) {
            try {
                $sent = app(AppNotificationService::class)->toPerson($run->userId, 'messages',
                    'routine:'.($run->runId ?? '').':'.$run->position.':'.$run->taken, ['path' => '/workspace/routines/editor?id='.$run->routine->id]);
            } catch (\Throwable) {
                $sent = 0;
            }
        }

        return ['outcome' => 'ran', 'reason' => null, 'said' => $words, 'output' => ['text' => $words, 'devices' => $sent]];
    }
}
