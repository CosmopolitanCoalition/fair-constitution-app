<?php

namespace App\Services\Routines;

use App\Services\Routines\Steps\AskStep;
use App\Services\Routines\Steps\ConditionStep;
use App\Services\Routines\Steps\FixedStep;
use App\Services\Routines\Steps\NoticeStep;
use App\Services\Routines\Steps\SetStep;
use App\Services\Routines\Steps\StepKind;
use App\Services\Routines\Steps\StopStep;
use App\Services\Routines\Steps\ToolStep;
use App\Services\Routines\Steps\WaitStep;
use Illuminate\Support\Facades\Schema;

/**
 * W-0755 - the stored shape of a routine as a graph of steps, and the list of step kinds.
 *
 * A routine keeps its steps as one JSON list in routines.steps. Each step is an object:
 *   id     a short name, unique in the routine: small letters, numbers, underscores ("s1")
 *   kind   one of the keys of KINDS
 *   label  optional words for the chart
 *   next   optional: the id of the step that comes after it, or "end". Without it, the next step in the list
 *   at     optional: {x, y}, the place of the box on the chart
 *   ...    the fields of the kind (see each class in Steps/)
 * A condition step goes on to "then" when its test is true and to "else" when it is false.
 * A list of steps with no ids and no next is the first routine shape, and it still runs in order.
 *
 * The file a person exports and imports holds format "cga-routine", version 2, the name, the
 * phrase, run_at, days, repeat_minutes, enabled and the steps. The hook secret is never in it.
 */
final class RoutineFlow
{
    /**
     * The step kinds. A lane adds a kind with one row at the end, after a comment that names the lane.
     * The class implements Steps\StepKind.
     */
    public const KINDS = [
        'say' => FixedStep::class,
        'events' => FixedStep::class,
        'tasks_due' => FixedStep::class,
        'mail_count' => FixedStep::class,
        'add_task' => FixedStep::class,
        'scene' => FixedStep::class,
        'tool' => ToolStep::class,
        'condition' => ConditionStep::class,
        'wait' => WaitStep::class,
        'ask' => AskStep::class,
        'set' => SetStep::class,
        'notice' => NoticeStep::class,
        'stop' => StopStep::class,
    ];

    /** The fields every step may have, beside the fields of its kind. */
    public const SHARED = ['id', 'kind', 'label', 'next', 'at'];

    /** Fields a page may send back that are only for showing. They are dropped. */
    private const DISPLAY = ['tool_name'];

    public const FORMAT = 'cga-routine';

    public const VERSION = 2;

    /** The fields of an exported file. A file with any other field is refused. */
    public const FILE_FIELDS = ['format', 'version', 'name', 'phrase', 'run_at', 'days', 'repeat_minutes', 'enabled', 'steps'];

    /** The largest import file, in bytes. */
    public const MAX_FILE_BYTES = 65536;

    /** The largest output of one step that is kept, in bytes of JSON. */
    private const MAX_OUTPUT_BYTES = 8000;

    private const ID = '/^[a-z][a-z0-9_]{0,31}$/';

    /** The handler of a step kind, or null for a kind this node does not know. */
    public static function kind(string $kind): ?StepKind
    {
        $class = self::KINDS[$kind] ?? null;

        return $class === null ? null : app($class);
    }

    /** True when this node has the columns of the workflow editor (migration 2027_01_03_100000). */
    public static function ready(): bool
    {
        $app = app();
        if (! $app->bound('routines.flow.ready')) {
            $app->instance('routines.flow.ready', Schema::hasTable('routine_runs') && Schema::hasColumn('routine_runs', 'flow_cursor')
                && Schema::hasColumn('routine_step_runs', 'step_id') && Schema::hasColumn('routines', 'owner_kind'));
        }

        return (bool) $app->make('routines.flow.ready');
    }

    /** The most steps one run may take, counted over all its stretches. */
    public static function maxSteps(): int
    {
        return max(1, (int) config('routines.max_steps_per_run', 100));
    }

    public static function maxWaitMinutes(): int
    {
        return max(1, min(43200, (int) config('routines.max_wait_minutes', 10080)));
    }

    /** A run older than this many days is closed when it would go on. */
    public static function runDays(): int
    {
        return max(1, (int) config('routines.run_days', 8));
    }

    /**
     * Checks a list of steps before it is saved. Returns the steps as they are kept, or a sentence.
     *
     * @return list<array<string, mixed>>|string
     */
    public function clean(string $userId, mixed $steps, bool $off = false): array|string
    {
        if (! is_array($steps) || ! array_is_list($steps)) {
            return __('The steps must be a list.');
        }
        if ($steps === [] || count($steps) > Routines::MAX_STEPS) {
            return trans_choice('{1} A routine has between 1 and :max_steps step.|[2,*] A routine has between 1 and :max_steps steps.', Routines::MAX_STEPS, ['max_steps' => Routines::MAX_STEPS]);
        }
        $ids = [];
        foreach ($steps as $s) {
            if (! is_array($s) || array_is_list($s)) {
                return __('One step is not in the right shape.');
            }
            $id = $s['id'] ?? null;
            if ($id === null || $id === '') {
                continue;
            }
            if (! is_string($id) || ! preg_match(self::ID, $id) || $id === 'end') {
                return __('A step id has small letters, numbers and underscores, and starts with a letter.');
            }
            if (isset($ids[$id])) {
                return __('Two steps have the same id: :id.', ['id' => $id]);
            }
            $ids[$id] = true;
        }
        // A step with no id gets the first free "s" and a number.
        $given = [];
        $n = 1;
        foreach ($steps as $i => $s) {
            $id = $s['id'] ?? null;
            if ($id === null || $id === '') {
                while (isset($ids['s'.$n])) {
                    $n++;
                }
                $id = 's'.$n;
                $ids[$id] = true;
            }
            $given[$i] = (string) $id;
        }
        $out = [];
        foreach ($steps as $i => $s) {
            $kind = is_string($s['kind'] ?? null) ? $s['kind'] : '';
            $handler = self::kind($kind);
            if ($handler === null) {
                return __('One step is not a kind this box knows.');
            }
            $unknown = array_diff(array_map('strval', array_keys($s)), array_merge(self::SHARED, self::DISPLAY, $handler->fields()));
            if ($unknown !== []) {
                return __('Step :count has a field this box does not know: :unknown.', ['count' => $i + 1, 'unknown' => mb_substr((string) reset($unknown), 0, 40)]);
            }
            // "off" is set here only, after the check of the fields: a step never brings it along (W-0677).
            $own = $handler->clean($userId, $off ? $s + ['off' => true] : $s);
            if (is_string($own)) {
                return $own;
            }
            $row = ['id' => $given[$i], 'kind' => $kind] + $own;
            $label = is_string($s['label'] ?? null) ? mb_substr(trim($s['label']), 0, 60) : '';
            if ($label !== '') {
                $row['label'] = $label;
            }
            $next = $s['next'] ?? null;
            if ($next !== null && $next !== '') {
                if (! is_string($next) || ($next !== 'end' && ! isset($ids[$next]))) {
                    return __('Step :count goes on to a step that does not exist.', ['count' => $i + 1]);
                }
                $row['next'] = $next;
            }
            if (is_array($s['at'] ?? null) && isset($s['at']['x'], $s['at']['y']) && is_numeric($s['at']['x']) && is_numeric($s['at']['y'])) {
                $row['at'] = ['x' => max(0, min(5000, (int) $s['at']['x'])), 'y' => max(0, min(5000, (int) $s['at']['y']))];
            }
            $out[] = $row;
        }
        foreach ($out as $i => $row) {
            foreach (['then', 'else'] as $way) {
                if (isset($row[$way]) && $row[$way] !== 'end' && ! isset($ids[$row[$way]])) {
                    return __('Step :count goes on to a step that does not exist.', ['count' => $i + 1]);
                }
            }
        }

        return $out;
    }

    /**
     * The stored steps that this node still knows, each with an id. A step stored before ids
     * existed gets "s" and its place in the list.
     *
     * @return list<array<string, mixed>>
     */
    public static function load(mixed $json): array
    {
        $steps = is_string($json) ? json_decode($json, true) : $json;
        $steps = array_values(array_filter(is_array($steps) ? $steps : [], fn ($s) => is_array($s) && isset(self::KINDS[$s['kind'] ?? ''])
            && (($s['kind'] ?? '') !== RoutineTools::KIND || is_string($s['tool'] ?? null))));
        $taken = [];
        foreach ($steps as $s) {
            if (is_string($s['id'] ?? null)) {
                $taken[$s['id']] = true;
            }
        }
        foreach ($steps as $i => $s) {
            if (! is_string($s['id'] ?? null) || $s['id'] === '') {
                $id = 's'.($i + 1);
                while (isset($taken[$id])) {
                    $id .= '_';
                }
                $taken[$id] = true;
                $steps[$i]['id'] = $id;
            }
        }

        return $steps;
    }

    /** @return array<string, int> the place in the list of each step, by id */
    public static function index(array $steps): array
    {
        $out = [];
        foreach ($steps as $i => $s) {
            $out[(string) ($s['id'] ?? '')] = $i;
        }

        return $out;
    }

    /** The place of the step after step $i, or null at the end. $to is the way a step chose ("then", "else" or none). */
    public static function next(array $steps, int $i, array $index, ?string $to): ?int
    {
        $target = $to ?? ($steps[$i]['next'] ?? null);
        if ($target === 'end') {
            return null;
        }
        if (is_string($target) && $target !== '') {
            return $index[$target] ?? null;
        }

        return isset($steps[$i + 1]) ? $i + 1 : null;
    }

    /**
     * The places of the steps that would come from step $i on, by the usual next step, each once.
     * It stops at a test step, because either way may come after it.
     *
     * @return list<int>
     */
    public static function chain(array $steps, int $i, array $index): array
    {
        $out = [];
        $seen = [];
        $j = $i;
        while ($j !== null && isset($steps[$j]) && ! isset($seen[$j])) {
            $seen[$j] = true;
            $out[] = $j;
            if (isset($steps[$j]['then'])) {
                break;
            }
            $j = self::next($steps, $j, $index, null);
        }

        return $out;
    }

    /**
     * The result of a step with every key filled in.
     *
     * @param  array<string, mixed>  $res
     * @return array{outcome: string, reason: ?string, said: string, input: mixed, output: array<string, mixed>, next: ?string, end: ?string, wait: ?array, approval: ?string}
     */
    public static function result(array $res): array
    {
        return [
            'outcome' => (string) ($res['outcome'] ?? 'ran'), 'reason' => isset($res['reason']) ? (string) $res['reason'] : null,
            'said' => trim((string) ($res['said'] ?? '')), 'input' => $res['input'] ?? null,
            'output' => self::bound(is_array($res['output'] ?? null) ? $res['output'] : []),
            'next' => isset($res['next']) ? (string) $res['next'] : null, 'end' => isset($res['end']) ? (string) $res['end'] : null,
            'wait' => is_array($res['wait'] ?? null) ? $res['wait'] : null, 'approval' => isset($res['approval']) ? (string) $res['approval'] : null,
        ];
    }

    /**
     * The output of a step as plain arrays, cut when it is too large to keep.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function bound(array $output): array
    {
        $json = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (! is_string($json)) {
            return [];
        }
        if (strlen($json) > self::MAX_OUTPUT_BYTES) {
            return ['cut' => true];
        }
        $plain = json_decode($json, true);

        return is_array($plain) ? $plain : [];
    }

    /** The fields of a step beside the shared ones: what the step was given. */
    public static function given(array $step): array
    {
        return array_diff_key($step, array_flip(self::SHARED));
    }

    /**
     * A routine as the file a person exports.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    public static function export(object $routine, array $steps): array
    {
        return [
            'format' => self::FORMAT, 'version' => self::VERSION, 'name' => (string) $routine->name, 'phrase' => $routine->phrase ?? null,
            'run_at' => $routine->run_at ?? null, 'days' => ! empty($routine->days) ? array_map('intval', explode(',', (string) $routine->days)) : [],
            'repeat_minutes' => ! empty($routine->repeat_minutes) ? (int) $routine->repeat_minutes : null,
            'enabled' => (bool) ($routine->enabled ?? true), 'steps' => $steps,
        ];
    }

    /**
     * Reads an import file. Returns the routine to save, or a sentence when the file is not a routine.
     * The steps are checked again by the save, the same way as steps built on the page.
     *
     * @return array<string, mixed>|string
     */
    public static function parse(string $text): array|string
    {
        if ($text === '' || strlen($text) > self::MAX_FILE_BYTES) {
            return __('The file is empty or too large.');
        }
        try {
            $d = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return __('The file is not a routine file. It could not be read.');
        }
        if (! is_array($d) || array_is_list($d)) {
            return __('The file is not a routine file.');
        }
        if (($d['format'] ?? null) !== self::FORMAT || ! in_array($d['version'] ?? null, [1, self::VERSION], true)) {
            return __('The file is not a routine file of a version this box reads.');
        }
        $unknown = array_diff(array_map('strval', array_keys($d)), self::FILE_FIELDS);
        if ($unknown !== []) {
            return __('The file has a field this box does not know: :unknown.', ['unknown' => mb_substr((string) reset($unknown), 0, 40)]);
        }
        if (! is_string($d['name'] ?? null) || trim($d['name']) === '' || mb_strlen($d['name']) > 80) {
            return __('The routine in the file needs a name of at most 80 letters.');
        }
        foreach (['phrase', 'run_at'] as $k) {
            if (isset($d[$k]) && ! is_string($d[$k])) {
                return __('The file has a value of the wrong type: :value.', ['value' => $k]);
            }
        }
        if (isset($d['run_at']) && $d['run_at'] !== '' && ! preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $d['run_at'])) {
            return __('The time of day in the file is not in the form hour:minute.');
        }
        if (isset($d['days']) && (! is_array($d['days']) || ! array_is_list($d['days']) || count($d['days']) > 7
            || array_filter($d['days'], fn ($n) => ! is_int($n) || $n < 1 || $n > 7) !== [])) {
            return __('The days in the file must be numbers from 1 to 7.');
        }
        if (isset($d['repeat_minutes']) && ! is_int($d['repeat_minutes'])) {
            return __('The file has a value of the wrong type: repeat_minutes.');
        }
        if (isset($d['enabled']) && ! is_bool($d['enabled'])) {
            return __('The file has a value of the wrong type: enabled.');
        }
        if (! is_array($d['steps'] ?? null) || ! array_is_list($d['steps'])) {
            return __('The routine in the file has no list of steps.');
        }
        // Lane sec-injection (W-0657): a step from a file is never approved in advance. Only the person marks a step
        // as approved, in the editor, after the routine is theirs. The file's mark is dropped, so the step asks each time.
        $steps = array_map(function ($s) {
            if (is_array($s)) {
                unset($s['pre_approved']);
            }

            return $s;
        }, $d['steps']);

        return ['name' => trim($d['name']), 'phrase' => $d['phrase'] ?? null, 'run_at' => ($d['run_at'] ?? null) ?: null, 'days' => $d['days'] ?? [],
            'repeat_minutes' => $d['repeat_minutes'] ?? null, 'enabled' => false, 'steps' => $steps];
    }
}
