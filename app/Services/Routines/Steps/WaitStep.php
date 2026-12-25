<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowRun;
use App\Services\Routines\RoutineFlow;
use Illuminate\Support\Carbon;

/**
 * W-0755 - a step that waits a number of minutes, or until a time of day in the owner's time zone.
 * The run is stored with the time it wakes at. The clock goes on with it after that time, also
 * after a restart of the node.
 */
final class WaitStep extends BaseStep
{
    public function fields(): array
    {
        return ['minutes', 'until'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $minutes = $step['minutes'] ?? null;
        $until = is_string($step['until'] ?? null) ? trim($step['until']) : '';
        $hasMinutes = $minutes !== null && $minutes !== '';
        if ($hasMinutes === ($until !== '')) {
            return __('A wait step needs either a number of minutes or a time of day, not both.');
        }
        if ($hasMinutes) {
            if (! is_numeric($minutes) || (int) $minutes < 1 || (int) $minutes > RoutineFlow::maxWaitMinutes()) {
                return trans_choice('{1} A wait step waits between 1 and :value minute.|[2,*] A wait step waits between 1 and :value minutes.', (int) RoutineFlow::maxWaitMinutes(), ['value' => RoutineFlow::maxWaitMinutes()]);
            }

            return ['minutes' => (int) $minutes];
        }
        if (! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $until)) {
            return __('Write the time of day as hour:minute, for example 07:30.');
        }

        return ['until' => $until];
    }

    public function run(FlowRun $run, array $step): array
    {
        $wake = self::wakeAt($step, $run->tz);
        $local = $wake->copy()->setTimezone($run->tz)->format('H:i');
        if ($run->dry) {
            return ['outcome' => 'dry', 'reason' => 'dry-run', 'said' => isset($step['minutes']) ? trans_choice('{1} Would wait :minutes minute.|[2,*] Would wait :minutes minutes.', (int) $step['minutes'], ['minutes' => $step['minutes']]) : __('Would wait until :local.', ['local' => $local])];
        }

        return ['outcome' => 'waiting', 'reason' => 'wait', 'said' => __('The routine waits until :local. The steps after it run then.', ['local' => $local]),
            'wait' => ['kind' => 'time', 'until' => $wake]];
    }

    public function pending(FlowRun $run, array $step, object $runRow): bool
    {
        return ! empty($runRow->wake_at) && now()->lt(Carbon::parse((string) $runRow->wake_at, 'UTC'));
    }

    public function resume(FlowRun $run, array $step, object $runRow): array
    {
        return ['outcome' => 'ran', 'reason' => null, 'said' => '', 'output' => ['woke_at' => now()->utc()->toIso8601String()]];
    }

    /** The moment the wait ends, in UTC. */
    public static function wakeAt(array $step, string $tz): Carbon
    {
        if (isset($step['minutes'])) {
            return now()->utc()->addMinutes(max(1, (int) $step['minutes']));
        }
        [$h, $m] = array_map('intval', explode(':', (string) ($step['until'] ?? '00:00')));
        $at = now($tz)->setTime($h, $m, 0);
        if ($at->lte(now($tz))) {
            $at->addDay();
        }

        return $at->utc();
    }
}
