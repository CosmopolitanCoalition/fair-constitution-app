<?php

namespace App\Services\Routines\Steps;

use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\ToolCatalog;
use App\Services\Routines\FlowExpression;
use App\Services\Routines\FlowRun;
use App\Services\Routines\RoutineTools;
use Illuminate\Support\Facades\DB;

/**
 * W-0601 and W-0755 - a step that calls one tool of the tool catalog.
 *
 * The step carries fixed values (args) and may read more values from earlier steps (map: the
 * name of the value and a path). The values read from earlier steps are checked against the
 * tool's list again at the moment of the run. RoutineTools runs the step: the one permission
 * check decides, a tool that changes something files an approval request and the run waits.
 * A step that reads values from earlier steps can never be approved in advance, because its
 * values are not known when the owner builds it.
 */
final class ToolStep extends BaseStep
{
    /** How long after the yes an approved step may still be running on another screen, in minutes. */
    private const LATE_MINUTES = 10;

    public function fields(): array
    {
        return ['tool', 'args', 'map', 'pre_approved'];
    }

    public function clean(string $userId, array $step): array|string
    {
        $id = trim((string) ($step['tool'] ?? ''));
        $map = $step['map'] ?? [];
        if (! is_array($map)) {
            return __('The values a step reads from earlier steps must be a list of names and paths.');
        }
        if (count($map) > RoutineTools::MAX_VALUES) {
            return trans_choice('{1} A step reads at most :max_values value from earlier steps.|[2,*] A step reads at most :max_values values from earlier steps.', RoutineTools::MAX_VALUES, ['max_values' => RoutineTools::MAX_VALUES]);
        }
        $defs = RoutineTools::ARGS[$id] ?? null;
        $probe = is_array($step['args'] ?? null) ? $step['args'] : [];
        $keptMap = [];
        foreach ($map as $name => $path) {
            if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name)) {
                return __('A value name has small letters, numbers and underscores only.');
            }
            if (! is_string($path) || ($problem = FlowExpression::checkPath($path)) !== null) {
                return __('One step reads a value in a way that is not allowed.').' '.($problem ?? '');
            }
            $def = null;
            foreach ($defs ?? [] as $d) {
                if ($d['name'] === $name) {
                    $def = $d;
                }
            }
            if ($defs !== null && $def === null) {
                return __('The tool has no value called :name.', ['name' => $name]);
            }
            $keptMap[$name] = trim($path);
            // A stand-in value lets the usual check of the tool's values run. It is not kept.
            $probe[$name] = self::standIn($def);
        }
        $pre = ! empty($step['pre_approved']);
        $tool = ToolCatalog::find($id);
        if ($pre && $keptMap !== [] && $tool !== null && RoutineTools::changes($tool, $probe)) {
            return __('A step that uses values of earlier steps cannot be approved in advance. It asks you each time.');
        }
        $clean = app(RoutineTools::class)->clean($userId, ['tool' => $id, 'args' => $probe, 'pre_approved' => $pre, 'off' => ! empty($step['off'])]);
        if (is_string($clean)) {
            return $clean;
        }
        $kept = ['tool' => $clean['tool'], 'args' => array_diff_key($clean['args'], $keptMap), 'pre_approved' => $clean['pre_approved']];

        return $keptMap === [] ? $kept : $kept + ['map' => $keptMap];
    }

    public function run(FlowRun $run, array $step): array
    {
        $id = (string) ($step['tool'] ?? '');
        $args = is_array($step['args'] ?? null) ? $step['args'] : [];
        $tools = app(RoutineTools::class);
        $name = RoutineTools::name($id);
        if (! empty($step['map']) && is_array($step['map'])) {
            foreach ($step['map'] as $argName => $path) {
                $value = $run->read((string) $path);
                // Only a plain value is passed on. A list or an object from an earlier step is left out.
                if (is_scalar($value) && $value !== '') {
                    $args[(string) $argName] = $value;
                }
            }
            $checked = $tools->checkArgs($id, $args);
            if (is_string($checked)) {
                return ['outcome' => 'failed', 'reason' => 'incomplete', 'said' => __('The step :name did not run.', ['name' => $name]).' '.$checked, 'input' => $args];
            }
            $args = $checked;
        }
        if ($run->dry) {
            $d = app(AssistantAccess::class)->decide($run->userId, $id, $run->householdId);
            if (! $d['allowed']) {
                return ['outcome' => 'skipped', 'reason' => (string) $d['reason'], 'said' => __('The step :name would be skipped.', ['name' => $name]).' '.AssistantAccess::sentence((string) $d['reason']), 'input' => $args];
            }
            if (RoutineTools::changes(ToolCatalog::find($id) ?? [], $args)) {
                return ['outcome' => 'dry', 'reason' => 'dry-run', 'said' => __('Would ask you to approve the step :name, then run it.', ['name' => $name]), 'input' => $args];
            }
        }
        $res = $tools->step($run->userId, $run->routine, ['args' => $args] + $step, $run->position, $run->householdId);
        $waiting = $res['outcome'] === 'waiting' && $res['approval'] !== null;

        return ['outcome' => $res['outcome'], 'reason' => $res['reason'], 'said' => $res['said'], 'input' => $args,
            'output' => ['data' => $res['data'] ?? []], 'approval' => $res['approval'],
            'wait' => $waiting ? ['kind' => 'approval', 'id' => (string) $res['approval']] : null];
    }

    public function pending(FlowRun $run, array $step, object $runRow): bool
    {
        return self::approvalState($run->userId, $runRow->waiting_approval_id ?? null) === 'pending';
    }

    public function resume(FlowRun $run, array $step, object $runRow): array
    {
        $userId = $run->userId;
        $n = $run->position + 1;
        $state = self::approvalState($userId, $runRow->waiting_approval_id ?? null, $a);
        if ($state === 'approved' && $a !== null) {
            // Another screen may have run the approved tool already. Its answer is on the request.
            $text = trim((string) ($a->result ?? ''));
            $lost = $text === '' ? app(RoutineTools::class)->lost($userId, (string) ($step['tool'] ?? ''), $run->householdId) : null;
            if ($lost !== null) {
                // The owner lost the tool between the request and the approval. The step is skipped.
                return ['outcome' => 'skipped', 'reason' => $lost['reason'], 'said' => $lost['text']];
            }
            if ($text === '') {
                // The same path a card uses: the approved request runs its tool once, checked again at this moment.
                $ran = app(AssistantService::class)->runApproved($userId, (string) $a->id);
                $text = trim((string) ($ran ?? DB::table('assistant_approvals')->where('id', $a->id)->value('result')));
            }
            if ($text === '' && ! ($a->decided_at && now()->subMinutes(self::LATE_MINUTES)->greaterThan($a->decided_at))) {
                // Another screen is running the tool at this moment. The run waits for its answer.
                return ['outcome' => 'waiting', 'reason' => 'approval-running', 'said' => ''];
            }
            if ($text === '') {
                // The answer never came. The step is closed, so the run does not wait for ever.
                return ['outcome' => 'failed', 'reason' => 'no-answer', 'said' => __('Step :count was approved, but it gave no answer.', ['count' => $n])];
            }

            return ['outcome' => 'approved', 'reason' => null, 'said' => $text];
        }
        if ($state === 'rejected') {
            return ['outcome' => 'rejected', 'reason' => null, 'said' => __('You said no to step :count. The routine stopped there.', ['count' => $n]), 'end' => 'rejected'];
        }

        return ['outcome' => 'expired', 'reason' => null, 'said' => __('Nobody approved step :count in time. The routine stopped there.', ['count' => $n]), 'end' => 'expired'];
    }

    /**
     * The state of an approval request of the owner: pending, approved, rejected or expired.
     * A request that is gone, or past its time while still open, is expired.
     */
    public static function approvalState(string $userId, ?string $approvalId, ?object &$row = null): string
    {
        $row = $approvalId ? DB::table('assistant_approvals')->where('id', $approvalId)->where('user_id', $userId)->first() : null;
        if (! $row) {
            return 'expired';
        }
        if ((string) $row->status === 'pending') {
            return now()->greaterThan($row->expires_at) ? 'expired' : 'pending';
        }

        return (string) $row->status;
    }

    /** A value of the right type that passes the check of one listed value. */
    private static function standIn(?array $def): mixed
    {
        return match ($def['type'] ?? 'text') {
            'integer' => (int) ($def['min'] ?? 1),
            'choice' => (string) ($def['options'][0] ?? 'x'),
            'flag' => true,
            default => 'x',
        };
    }
}
