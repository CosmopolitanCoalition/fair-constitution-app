<?php

namespace App\Services\Routines\Pack;

use App\Services\Assistant\SpokenTasks;
use App\Services\Assistant\ToolCatalog;
use App\Services\Routines\FlowExpression;
use App\Services\Routines\Routines;
use App\Services\Routines\RoutineTools;

/**
 * Lane routine-pack (W-0677). Maps one flow of a feature package to a routine of the stored shape.
 *
 * A flow comes in one of two forms. Both are read as data and checked field by field.
 *
 * 1. The package form: a trigger and a list of steps.
 *      {"key": "pods-morning", "name": "Morning", "group": "pods",
 *       "trigger": {"kind": "time", "at": "07:00", "days": [1,2,3,4,5]},
 *       "steps": [{"key": "a", "kind": "tool", "tool": "agenda", "args": {"days": 1}}, {"kind": "wait", "minutes": 5}, ...]}
 *    Trigger kinds: button, voice (phrase), time (at, days), repeat (every_minutes), hook.
 *    Step kinds and the routine step each one becomes:
 *      tool       a tool step of the tool catalog (tool, args)
 *      say, notice, stop, wait, set, ask, condition   the step of the same kind
 *      events, tasks_due, mail_count, add_task        the fixed step of the same kind
 *      device     the tool "Switch a home device" (device, action, level)
 *      media      the tools Play, Pause, Next or Volume (action, what, where, level)
 *      timer      the tool "Timers and alarms" (text)
 *      watch      the tool "Watches" (text)
 *      show       the tool "Show a page on a screen" (page, screen)
 *    A condition names the keys of the steps it goes to (then, else), or "end".
 *
 * 2. The export form of an outside workflow program: a list of nodes and the connections between
 *    them. The steps are read in the order of the connections from the start node. A wait, a
 *    switch of a home device, a set of plain values, a start by button, a start at a time or a
 *    repeat are mapped. Program code, a test written as code, a call to an outside address and a
 *    command on a machine are not mapped. The outside program is never called.
 *
 * A step that cannot be mapped becomes a marked step: a step that says it is not filled in yet and
 * names what it was. It is listed in the report. Nothing is dropped without a line in the report.
 * Personal values are replaced by placeholders (PackScrubber). A stored sign-in is never copied.
 */
final class FlowMapper
{
    public const GROUPS = ['pods', 'devices', 'tools'];

    /** The fields a flow may have. The export form of the outside program brings the others. */
    public const FLOW_FIELDS = ['key', 'name', 'group', 'trigger', 'steps', 'nodes', 'connections',
        'id', 'active', 'settings', 'tags', 'meta', 'versionId', 'pinData', 'staticData', 'createdAt', 'updatedAt', 'isArchived', 'triggerCount'];

    /** Fields of the export form that hold saved data of earlier runs. They are never read. */
    private const SAVED_DATA = ['pinData', 'staticData'];

    /** The fields of a step of the package form. */
    private const STEP_FIELDS = ['key', 'kind', 'tool', 'args', 'text', 'minutes', 'until', 'test', 'then', 'else', 'next', 'name', 'value', 'from',
        'question', 'choices', 'device', 'action', 'level', 'what', 'where', 'page', 'screen'];

    /** The fields of a trigger of the package form. */
    private const TRIGGER_FIELDS = ['kind', 'at', 'days', 'every_minutes', 'phrase'];

    private PackScrubber $scrub;

    /** @var list<array<string, mixed>> */
    private array $steps = [];

    /** @var list<array{n: int, label: string, state: string, reason: ?string}> */
    private array $lines = [];

    /** @var list<string> things left out, each a plain sentence */
    private array $leftOut = [];

    /**
     * Maps one flow. The result holds the routine values, the steps, and the parts of the report.
     *
     * @param  array<string, mixed>  $flow
     * @return array<string, mixed>|string  a sentence when the flow is not in a shape this node reads
     */
    public function map(array $flow, int $index): array|string
    {
        $this->scrub = new PackScrubber;
        $this->steps = [];
        $this->lines = [];
        $this->leftOut = [];
        $unknown = array_diff(array_map('strval', array_keys($flow)), self::FLOW_FIELDS);
        if ($unknown !== []) {
            return __('The flow has a field this box does not read: :unknown.', ['unknown' => self::plainName((string) reset($unknown))]);
        }
        foreach (self::SAVED_DATA as $k) {
            if (! empty($flow[$k])) {
                $this->leftOut[] = __('Saved data of earlier runs of the flow was left out.');
                break;
            }
        }
        $group = in_array($flow['group'] ?? null, self::GROUPS, true) ? (string) $flow['group'] : self::guessGroup($flow);
        $name = self::flowName($flow['name'] ?? null, $index);
        $key = is_string($flow['key'] ?? null) && preg_match('/^[A-Za-z0-9_.\-]{1,80}$/', $flow['key']) ? $flow['key'] : 'flow-'.($index + 1);

        if (isset($flow['nodes'])) {
            if (! is_array($flow['nodes']) || ! array_is_list($flow['nodes'])) {
                return __('The steps of the flow are not a list.');
            }
            $trigger = $this->mapNodes($flow['nodes'], is_array($flow['connections'] ?? null) ? $flow['connections'] : []);
        } else {
            if (isset($flow['steps']) && (! is_array($flow['steps']) || ! array_is_list($flow['steps']))) {
                return __('The steps of the flow are not a list.');
            }
            $trigger = $this->mapTrigger(is_array($flow['trigger'] ?? null) ? $flow['trigger'] : []);
            $this->mapSteps($flow['steps'] ?? []);
        }
        if ($this->steps === []) {
            $this->marked(__('This flow had no step that this box could bring in.'));
        }
        if (count($this->steps) > Routines::MAX_STEPS) {
            $cut = count($this->steps) - Routines::MAX_STEPS + 1;
            $this->steps = array_slice($this->steps, 0, Routines::MAX_STEPS - 1);
            $this->lines = array_slice($this->lines, 0, Routines::MAX_STEPS - 1);
            $this->marked(trans_choice('{1} The flow had :cut more step than a routine holds. It was left out.|[2,*] The flow had :cut more steps than a routine holds. They were left out.', (int) $cut, ['cut' => $cut]));
            $this->leftOut[] = trans_choice('{1} :cut step at the end of the flow was left out, because a routine holds at most :max_steps steps.|[2,*] :cut steps at the end of the flow were left out, because a routine holds at most :max_steps steps.', (int) $cut, ['cut' => $cut, 'max_steps' => Routines::MAX_STEPS]);
        }

        return [
            'key' => $key, 'name' => $name, 'group' => $group,
            'phrase' => $trigger['phrase'] ?? null, 'run_at' => $trigger['run_at'] ?? null, 'days' => $trigger['days'] ?? [],
            'repeat_minutes' => $trigger['repeat_minutes'] ?? null, 'trigger' => $trigger['said'] ?? __('Starts by button.'),
            'steps' => $this->steps, 'lines' => $this->lines, 'fills' => $this->scrub->fills(), 'left_out' => $this->leftOut,
        ];
    }

    // ── The package form ─────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private function mapTrigger(array $t): array
    {
        if (array_diff(array_map('strval', array_keys($t)), self::TRIGGER_FIELDS) !== []) {
            $this->leftOut[] = __('The start of the flow had a field this box does not read. It starts by button.');

            return ['said' => __('Starts by button.')];
        }
        $out = [];
        $raw = is_string($t['phrase'] ?? null) ? trim($t['phrase']) : '';
        if ($raw !== '') {
            // Words that may hold a name, an address or a key are not kept. The person sets new words.
            if (Placeholders::looksSecret($raw) || Placeholders::looksAddress($raw) || Placeholders::looksContact($raw) || PackScrubber::hasInnerCapital($raw)) {
                $this->leftOut[] = __('The words that started the flow may hold a personal value. They were left out. Set new words on the routines page.');
            } elseif (($phrase = SpokenTasks::words($raw)) !== '') {
                $out['phrase'] = mb_substr($phrase, 0, 80);
            }
        }
        switch ($t['kind'] ?? 'button') {
            case 'time':
                if (is_string($t['at'] ?? null) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $t['at'])) {
                    $out['run_at'] = $t['at'];
                    $out['days'] = self::days($t['days'] ?? []);
                    $out['said'] = __('Starts at :at.', ['at' => $t['at']]);
                } else {
                    $this->leftOut[] = __('The time of day of the start is not in the form hour:minute. Set the time on the routines page.');
                }
                break;
            case 'repeat':
                $out += $this->repeat($t['every_minutes'] ?? null);
                break;
            case 'hook':
                $this->leftOut[] = __('The flow started from an outside call. Make a new hook address in the workflow editor. The old address was not brought in.');
                break;
            case 'button':
            case 'voice':
                break;
            default:
                $this->leftOut[] = __('The flow started in a way this box does not know. It starts by button.');
        }
        $out['said'] ??= isset($out['phrase']) ? __('Starts by button or by the words ":phrase".', ['phrase' => $out['phrase']]) : __('Starts by button.');

        return $out;
    }

    /** @return array<string, mixed> */
    private function repeat(mixed $minutes): array
    {
        if (! is_int($minutes) && ! (is_string($minutes) && ctype_digit($minutes))) {
            $this->leftOut[] = __('The repeat of the flow is not a number of minutes. Set it in the workflow editor.');

            return [];
        }
        $m = max(Routines::REPEAT_MIN, min(Routines::REPEAT_MAX, (int) $minutes));
        if ($m !== (int) $minutes) {
            $this->leftOut[] = trans_choice('{1} The flow repeated every :minutes minute. A routine repeats every :repeat_min to :repeat_max minutes, so it repeats every :value minutes.|[2,*] The flow repeated every :minutes minutes. A routine repeats every :repeat_min to :repeat_max minutes, so it repeats every :value minutes.', (int) $minutes, ['minutes' => (int) $minutes, 'repeat_min' => Routines::REPEAT_MIN, 'repeat_max' => Routines::REPEAT_MAX, 'value' => $m]);
        }

        return ['repeat_minutes' => $m, 'said' => trans_choice('{1} Starts every :value minute.|[2,*] Starts every :value minutes.', (int) $m, ['value' => $m])];
    }

    /** @param  mixed  $steps */
    private function mapSteps(mixed $steps): void
    {
        $steps = is_array($steps) ? array_values($steps) : [];
        // The id of each step comes from its place. The keys of the package are only used for the links.
        $ids = [];
        foreach ($steps as $i => $s) {
            if (is_array($s) && is_string($s['key'] ?? null) && $s['key'] !== '') {
                $ids[$s['key']] = 'p'.($i + 1);
            }
        }
        $link = fn ($to) => $to === 'end' ? 'end' : (is_string($to) ? ($ids[$to] ?? null) : null);
        foreach ($steps as $i => $s) {
            $n = $i + 1;
            $id = 'p'.$n;
            if (! is_array($s) || array_is_list($s)) {
                $this->marked(__('Step :count was not in the right shape.', ['count' => $n]), $id);

                continue;
            }
            $unknown = array_diff(array_map('strval', array_keys($s)), self::STEP_FIELDS);
            if ($unknown !== []) {
                $this->marked(__('Step :count had a field this box does not read: :unknown.', ['count' => $n, 'unknown' => self::plainName((string) reset($unknown))]), $id);

                continue;
            }
            $kind = is_string($s['kind'] ?? null) ? $s['kind'] : '';
            $mapped = $this->mapStep($kind, $s, $n, $link);
            if (is_string($mapped)) {
                $this->marked($mapped, $id);

                continue;
            }
            if (isset($s['next']) && $kind !== 'condition') {
                $to = $link($s['next']);
                if ($to === null) {
                    $this->leftOut[] = __('Step :count went on to a step that is not in the flow. It now goes on to the next step.', ['count' => $n]);
                } else {
                    $mapped['next'] = $to;
                }
            }
            $this->add(['id' => $id] + $mapped);
        }
    }

    /**
     * One step of the package form. Returns the routine step without its id, or the sentence
     * that says what it was when it cannot be mapped.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>|string
     */
    private function mapStep(string $kind, array $s, int $n, \Closure $link): array|string
    {
        switch ($kind) {
            case 'say':
            case 'notice':
            case 'stop':
                $text = $this->scrub->sentence(self::str($s['text'] ?? ''), __('step :count, the words', ['count' => $n]));
                if ($kind !== 'stop' && $text === '') {
                    return __('Step :count was a step with no words.', ['count' => $n]);
                }

                return ['kind' => $kind, 'label' => ['say' => __('Say'), 'notice' => __('Send a notice'), 'stop' => __('Stop')][$kind]] + ($text === '' ? [] : ['text' => $text]);
            case 'events':
            case 'tasks_due':
            case 'mail_count':
                return ['kind' => $kind];
            case 'add_task':
                $text = $this->scrub->sentence(self::str($s['text'] ?? ''), __('step :count, the task', ['count' => $n]));

                return $text === '' ? __('Step :count was a task with no words.', ['count' => $n]) : ['kind' => 'add_task', 'text' => $text];
            case 'wait':
                if (isset($s['minutes']) && (is_int($s['minutes']) || (is_string($s['minutes']) && ctype_digit($s['minutes'])))) {
                    return ['kind' => 'wait', 'minutes' => max(1, (int) $s['minutes']), 'label' => __('Wait')];
                }
                if (is_string($s['until'] ?? null) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $s['until'])) {
                    return ['kind' => 'wait', 'until' => $s['until'], 'label' => __('Wait')];
                }

                return __('Step :count was a wait with no number of minutes and no time of day.', ['count' => $n]);
            case 'set':
                $name = self::str($s['name'] ?? '');
                if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name)) {
                    return __('Step :count was a value with a name this box does not read.', ['count' => $n]);
                }
                if (is_string($s['from'] ?? null)) {
                    return FlowExpression::checkPath($s['from']) === null ? ['kind' => 'set', 'name' => $name, 'from' => trim($s['from'])] : __('Step :count was a value read in a way that is not allowed.', ['count' => $n]);
                }
                $value = $s['value'] ?? null;
                if (! ($value === null || is_scalar($value))) {
                    return __('Step :count was a value that is a list or an object.', ['count' => $n]);
                }

                return ['kind' => 'set', 'name' => $name, 'value' => is_string($value) ? $this->scrub->value($name, $value, __('step :count, the value :name', ['count' => $n, 'name' => $name])) : $value];
            case 'condition':
                $test = self::str($s['test'] ?? '');
                if (FlowExpression::check($test) !== null) {
                    return __('Step :count was a test written in a form this box does not read.', ['count' => $n]);
                }
                $then = $link($s['then'] ?? null);
                $else = $link($s['else'] ?? null);
                if ($then === null || $else === null) {
                    return __('Step :count was a test that goes on to a step that is not in the flow.', ['count' => $n]);
                }

                return ['kind' => 'condition', 'test' => $test, 'then' => $then, 'else' => $else, 'label' => __('Test')];
            case 'ask':
                $q = $this->scrub->sentence(self::str($s['question'] ?? ''), __('step :count, the question', ['count' => $n]));
                if ($q === '') {
                    return __('Step :count was a question with no words.', ['count' => $n]);
                }
                $choices = [];
                foreach (is_array($s['choices'] ?? null) ? array_values($s['choices']) : [] as $c) {
                    $choices[] = $this->scrub->sentence(self::str($c), __('step :count, a choice', ['count' => $n]));
                }

                return ['kind' => 'ask', 'question' => $q, 'choices' => array_values(array_filter($choices, fn ($c) => $c !== '')), 'label' => __('Ask')];
            case 'tool':
                return $this->tool(self::str($s['tool'] ?? ''), is_array($s['args'] ?? null) ? $s['args'] : [], $n);
            case 'device':
                $action = strtolower(self::str($s['action'] ?? ''));
                if (! in_array($action, ['on', 'off', 'level'], true)) {
                    return __('Step :count was a switch of a home device with an action this box does not know.', ['count' => $n]);
                }
                $args = ['device' => self::str($s['device'] ?? ''), 'action' => $action] + (is_numeric($s['level'] ?? null) ? ['level' => (int) $s['level']] : []);

                return $this->tool('pac_device', $args, $n);
            case 'media':
                $action = strtolower(self::str($s['action'] ?? ''));
                $tool = ['play' => 'play', 'pause' => 'pause', 'stop' => 'pause', 'next' => 'next', 'volume' => 'volume'][$action] ?? null;
                if ($tool === null) {
                    return __('Step :count was a media step with an action this box does not know.', ['count' => $n]);
                }
                $args = array_filter(['what' => $tool === 'play' ? self::str($s['what'] ?? '') : '', 'where' => self::str($s['where'] ?? '')], fn ($v) => $v !== '')
                    + ($action === 'stop' ? ['stop' => true] : []) + ($tool === 'volume' && is_numeric($s['level'] ?? null) ? ['level' => (int) $s['level']] : []);

                return $this->tool($tool, $args, $n);
            case 'timer':
                return $this->tool('tmr_timers', ['text' => self::str($s['text'] ?? '')], $n);
            case 'watch':
                return $this->tool('wch_watches', ['text' => self::str($s['text'] ?? '')], $n);
            case 'show':
                return $this->tool('show_page', array_filter(['page' => self::str($s['page'] ?? ''), 'device' => self::str($s['screen'] ?? '')], fn ($v) => $v !== ''), $n);
            case 'scene':
                return __('Step :count was the start of a Home Assistant scene. A scene starts without asking you, so it is not brought in. Use the step "Switch a home device", which asks you first.', ['count' => $n]);
            default:
                return $kind !== '' ? __('Step :count was a step of a kind this box does not know (:name).', ['count' => $n, 'name' => self::plainName($kind)]) : __('Step :count was a step of a kind this box does not know.', ['count' => $n]);
        }
    }

    /**
     * A tool step. The tool must be in the tool catalog and built. Each value is scrubbed by the
     * name of its field. A tool step from a package is never approved in advance.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>|string
     */
    private function tool(string $toolId, array $args, int $n): array|string
    {
        $tool = ToolCatalog::find($toolId);
        if ($tool === null || $tool['status'] === 'not_built') {
            return $toolId !== '' ? __('Step :count was a tool this box does not have (:name).', ['count' => $n, 'name' => self::plainName($toolId)]) : __('Step :count was a tool this box does not have.', ['count' => $n]);
        }
        $kept = [];
        foreach ($args as $name => $value) {
            if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name)) {
                $this->leftOut[] = __('A value of :where had a name this box does not read. It was left out.', ['where' => __('step :count', ['count' => $n])]);

                continue;
            }
            if (! is_scalar($value)) {
                $this->leftOut[] = __('The value :name of :where was a list or an object. It was left out.', ['name' => $name, 'where' => __('step :count', ['count' => $n])]);

                continue;
            }
            // The value "device" of the tool "Show a page on a screen" names a screen, so its placeholder is a screen.
            $field = $toolId === 'show_page' && $name === 'device' ? 'screen' : $name;
            $kept[$name] = is_string($value) ? (in_array($name, ['text', 'body', 'title', 'what', 'query'], true)
                ? $this->scrub->sentence($value, __('step :count, the value :name', ['count' => $n, 'name' => $name])) : $this->scrub->value($field, $value, __('step :count, the value :name', ['count' => $n, 'name' => $name]))) : $value;
        }

        return ['kind' => RoutineTools::KIND, 'tool' => $toolId, 'args' => array_filter($kept, fn ($v) => $v !== ''), 'label' => (string) $tool['name']];
    }

    // ── The export form of an outside workflow program ───────────────────────────────────────

    /**
     * Reads the nodes in the order of their connections from the start node.
     *
     * @param  list<mixed>  $nodes
     * @param  array<string, mixed>  $connections
     * @return array<string, mixed>  the trigger
     */
    private function mapNodes(array $nodes, array $connections): array
    {
        $byName = [];
        foreach ($nodes as $node) {
            if (is_array($node) && is_string($node['name'] ?? null)) {
                $byName[$node['name']] = $node;
            }
        }
        // Every stored sign-in a node names is left out. Only the kind of sign-in is named in the report.
        foreach ($byName as $node) {
            if (is_array($node['credentials'] ?? null)) {
                foreach (array_keys($node['credentials']) as $type) {
                    $this->leftOut[] = __('A stored sign-in (:type) was left out. Connect that service on the Services page of this box.', ['type' => self::plainName((string) $type)]);
                }
            }
        }
        $start = null;
        foreach ($byName as $name => $node) {
            if (self::isTrigger(self::shortType($node))) {
                $start = $name;
                break;
            }
        }
        $trigger = $start === null ? ['said' => __('Starts by button.')] : $this->nodeTrigger($byName[$start]);
        $order = [];
        $seen = $start === null ? [] : [$start => true];
        $at = $start;
        while ($at !== null) {
            $next = $connections[$at]['main'][0][0]['node'] ?? null;
            if (! is_string($next) || ! isset($byName[$next]) || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $order[] = $next;
            $at = $next;
        }
        if ($start === null) {
            // With no start node, the nodes are read in the order of the list.
            $order = array_keys($byName);
        }
        $n = 0;
        foreach ($order as $name) {
            $n++;
            $this->mapNode($byName[$name], $n);
        }
        // A node that is not on the first path of the connections is marked, never dropped.
        foreach ($byName as $name => $node) {
            if (! isset($seen[$name]) && ! in_array($name, $order, true)) {
                $n++;
                $what = $this->nodeWords($node);
                $this->marked(__('Step :count sat on a second path of the flow. It was :what', ['count' => $n, 'what' => $what]));
            }
        }

        return $trigger;
    }

    /** @param  array<string, mixed>  $node */
    private function nodeTrigger(array $node): array
    {
        $type = self::shortType($node);
        $p = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
        if (in_array($type, ['manualTrigger', 'start'], true)) {
            return ['said' => __('Starts by button.')];
        }
        if ($type === 'webhook') {
            $this->leftOut[] = __('The flow started from an outside call. Make a new hook address in the workflow editor. The old address was not brought in.');

            return ['said' => __('Starts by button.')];
        }
        if (in_array($type, ['scheduleTrigger', 'cron', 'interval'], true)) {
            $rule = $p['rule']['interval'][0] ?? ($p['triggerTimes']['item'][0] ?? null);
            if ($type === 'interval' && isset($p['interval'])) {
                $unit = (string) ($p['unit'] ?? 'seconds');

                return $this->repeat(self::toMinutes($p['interval'], $unit));
            }
            if (is_array($rule)) {
                $field = (string) ($rule['field'] ?? ($rule['mode'] ?? ''));
                if ($field === 'minutes') {
                    return $this->repeat($rule['minutesInterval'] ?? 5);
                }
                if ($field === 'hours') {
                    return $this->repeat((int) ($rule['hoursInterval'] ?? 1) * 60);
                }
                if (in_array($field, ['days', 'everyDay', 'weeks', 'everyWeek'], true)) {
                    $h = (int) ($rule['triggerAtHour'] ?? $rule['hour'] ?? 0);
                    $m = (int) ($rule['triggerAtMinute'] ?? $rule['minute'] ?? 0);
                    if ($h >= 0 && $h <= 23 && $m >= 0 && $m <= 59) {
                        $at = sprintf('%02d:%02d', $h, $m);
                        $days = [];
                        foreach ((array) ($rule['triggerAtDay'] ?? ($rule['weekday'] ?? [])) as $d) {
                            // The outside program counts Sunday as 0. A routine counts Monday as 1 and Sunday as 7.
                            if (is_numeric($d) && (int) $d >= 0 && (int) $d <= 6) {
                                $days[] = (int) $d === 0 ? 7 : (int) $d;
                            }
                        }

                        return ['run_at' => $at, 'days' => self::days($days), 'said' => __('Starts at :at.', ['at' => $at])];
                    }
                }
                if ($field === 'cronExpression' && is_string($rule['expression'] ?? null)) {
                    $cron = $this->cron($rule['expression']);
                    if ($cron !== null) {
                        return $cron;
                    }
                }
            }
            $this->leftOut[] = __('The flow started on a schedule this box does not read. It starts by button. Set the time on the routines page.');

            return ['said' => __('Starts by button.')];
        }
        $this->leftOut[] = __('The flow started on an outside event (:type). This box cannot listen for it. It starts by button.', ['type' => self::plainName($type)]);

        return ['said' => __('Starts by button.')];
    }

    /** A simple schedule line: minute, hour, any day of the month, any month, and any or listed week days. */
    private function cron(string $expr): ?array
    {
        $parts = preg_split('/\s+/', trim($expr)) ?: [];
        if (count($parts) !== 5 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || $parts[2] !== '*' || $parts[3] !== '*'
            || (int) $parts[0] > 59 || (int) $parts[1] > 23) {
            return null;
        }
        $days = [];
        if ($parts[4] !== '*') {
            foreach (explode(',', $parts[4]) as $piece) {
                if (preg_match('/^([0-7])-([0-7])$/', $piece, $m)) {
                    $days = array_merge($days, range((int) $m[1], (int) $m[2]));
                } elseif (preg_match('/^[0-7]$/', $piece)) {
                    $days[] = (int) $piece;
                } else {
                    return null;
                }
            }
            $days = array_map(fn ($d) => $d === 0 ? 7 : $d, $days);
        }
        $at = sprintf('%02d:%02d', (int) $parts[1], (int) $parts[0]);

        return ['run_at' => $at, 'days' => self::days($days), 'said' => __('Starts at :at.', ['at' => $at])];
    }

    /** @param  array<string, mixed>  $node */
    private function mapNode(array $node, int $n): void
    {
        $id = 'p'.$n;
        $type = self::shortType($node);
        $p = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
        if (! empty($node['disabled'])) {
            $this->marked(__('Step :count was switched off in the flow.', ['count' => $n]).' '.$this->nodeWords($node, $n), $id);

            return;
        }
        if ($type === 'wait') {
            $resume = (string) ($p['resume'] ?? 'timeInterval');
            if ($resume === 'timeInterval' && (isset($p['amount']) || isset($p['value']))) {
                $minutes = self::toMinutes($p['amount'] ?? $p['value'], (string) ($p['unit'] ?? 'hours'));
                if ($minutes !== null) {
                    $this->add(['id' => $id, 'kind' => 'wait', 'minutes' => $minutes, 'label' => __('Wait')]);

                    return;
                }
            }
            $this->marked(__('Step :count was a wait for an outside call or a set date. A routine waits a number of minutes or until a time of day.', ['count' => $n]), $id);

            return;
        }
        if ($type === 'homeAssistant') {
            $domain = (string) ($p['domain'] ?? '');
            $service = (string) ($p['service'] ?? '');
            $action = ['turn_on' => 'on', 'turn_off' => 'off'][$service] ?? null;
            if (in_array($domain, ['light', 'switch', 'fan', 'input_boolean'], true) && $action !== null) {
                $mapped = $this->tool('pac_device', ['device' => self::entity($p), 'action' => $action], $n);
                if (is_array($mapped)) {
                    $this->add(['id' => $id] + $mapped);

                    return;
                }
            }
            $this->marked(__('Step :count was a call to Home Assistant of a kind this box does not map. Use the step "Switch a home device".', ['count' => $n]), $id);

            return;
        }
        if ($type === 'set') {
            $pairs = [];
            foreach (['string', 'number', 'boolean'] as $t) {
                foreach ((array) ($p['values'][$t] ?? []) as $row) {
                    $pairs[] = $row;
                }
            }
            foreach ((array) ($p['assignments']['assignments'] ?? []) as $row) {
                $pairs[] = $row;
            }
            $made = 0;
            foreach ($pairs as $row) {
                $name = is_array($row) ? strtolower((string) preg_replace('/[^A-Za-z0-9_]/', '_', (string) ($row['name'] ?? ''))) : '';
                $value = is_array($row) ? ($row['value'] ?? null) : null;
                if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) || ! (is_scalar($value) || $value === null) || (is_string($value) && str_starts_with($value, '='))) {
                    continue;
                }
                $made++;
                $this->add(['id' => $id.($made > 1 ? '_'.$made : ''), 'kind' => 'set', 'name' => $name,
                    'value' => is_string($value) ? $this->scrub->value($name, $value, __('step :count, the value :name', ['count' => $n, 'name' => $name])) : $value, 'label' => __('Keep a value')]);
            }
            if ($made < count($pairs) || $pairs === []) {
                $this->marked($pairs === [] ? __('Step :count set no value. Set the value in the workflow editor.', ['count' => $n])
                    : __('Step :count set a value made by an expression of the outside program. Set the value in the workflow editor.', ['count' => $n]), $made === 0 ? $id : $id.'_x');
            }

            return;
        }
        if ($type === 'noOp') {
            $this->leftOut[] = __('Step :count did nothing. It was left out.', ['count' => $n]);

            return;
        }
        if ($type === 'stickyNote') {
            $this->leftOut[] = __('A note on the chart of the flow was left out.');

            return;
        }
        $this->marked($this->nodeWords($node, $n), $id);
    }

    /** The whole sentence that says what a node of the outside program did, ending with a full stop. */
    private function nodeWords(array $node, int $n): string
    {
        $type = self::shortType($node);
        $plain = match (true) {
            in_array($type, ['code', 'function', 'functionItem', 'executeCommand', 'ssh'], true) => __('Step :count was a piece of program code or a command on a machine. A routine never runs code', ['count' => $n]),
            in_array($type, ['if', 'switch', 'filter', 'merge', 'splitInBatches', 'loop'], true) => __('Step :count was a test or a path choice written as code. Use a test step in the workflow editor', ['count' => $n]),
            in_array($type, ['httpRequest', 'webhook', 'respondToWebhook'], true) => __('Step :count was a call to an outside web address', ['count' => $n]),
            in_array($type, ['emailSend', 'gmail', 'telegram', 'slack', 'discord', 'twilio', 'matrix'], true) => __('Step :count was a message sent through an outside service. Use the tool "Send a message", which asks you first', ['count' => $n]),
            $type === 'homeAssistant' => __('Step :count was a call to Home Assistant', ['count' => $n]),
            $type === 'wait' => __('Step :count was a wait', ['count' => $n]),
            default => __('Step :count was a step of a kind this box does not know', ['count' => $n]),
        };

        return $plain.($type !== '' ? ' ('.self::plainName($type).').' : '.');
    }

    // ── Shared parts ─────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $step */
    private function add(array $step): void
    {
        $this->steps[] = $step;
        $this->lines[] = ['n' => count($this->steps), 'label' => (string) ($step['label'] ?? $step['kind']), 'state' => 'mapped', 'reason' => null];
    }

    /** A step that says it is not filled in yet, with the reason, and its line in the report. */
    public function marked(string $reason, ?string $id = null): void
    {
        $n = count($this->steps) + 1;
        $id ??= 'm'.$n;
        $taken = array_column($this->steps, 'id');
        while (in_array($id, $taken, true)) {
            $id .= '_';
        }
        $this->steps[] = ['id' => $id, 'kind' => 'say', 'label' => __('To fill in'), 'text' => mb_substr(__('This step is not filled in yet.').' '.$reason, 0, 300)];
        $this->lines[] = ['n' => $n, 'label' => __('To fill in'), 'state' => 'marked', 'reason' => $reason];
    }

    private static function isTrigger(string $type): bool
    {
        return str_ends_with($type, 'Trigger') || in_array($type, ['cron', 'interval', 'webhook', 'start'], true);
    }

    /** The node type after the last dot, for example "wait" for "n8n-nodes-base.wait". */
    private static function shortType(array $node): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $short = str_contains($type, '.') ? substr($type, (int) strrpos($type, '.') + 1) : $type;

        return preg_match('/^[A-Za-z0-9_]{1,60}$/', $short) ? $short : '';
    }

    /** The device a Home Assistant node names, read from its known places. */
    private static function entity(array $p): string
    {
        if (is_string($p['entityId'] ?? null)) {
            return $p['entityId'];
        }
        foreach ((array) ($p['serviceAttributes']['attributes'] ?? []) as $row) {
            if (is_array($row) && ($row['name'] ?? null) === 'entity_id' && is_scalar($row['value'] ?? null)) {
                return (string) $row['value'];
            }
        }

        return 'device';
    }

    /** A number of a unit as whole minutes, at least 1. Null when it is not a number. */
    private static function toMinutes(mixed $amount, string $unit): ?int
    {
        if (! is_numeric($amount) || (float) $amount <= 0) {
            return null;
        }
        $minutes = match ($unit) {
            'seconds' => (float) $amount / 60, 'hours' => (float) $amount * 60, 'days' => (float) $amount * 1440, default => (float) $amount,
        };

        return max(1, (int) ceil($minutes));
    }

    /** @return list<int> week days 1 to 7, each once, sorted */
    private static function days(mixed $days): array
    {
        $out = array_values(array_unique(array_filter(array_map('intval', is_array($days) ? array_filter($days, 'is_numeric') : []), fn ($d) => $d >= 1 && $d <= 7)));
        sort($out);

        return count($out) === 7 ? [] : $out;
    }

    /** The group of a flow that names none: by the kind of its steps. */
    private static function guessGroup(array $flow): string
    {
        $text = strtolower((string) json_encode([$flow['steps'] ?? null, array_map(fn ($n) => is_array($n) ? ($n['type'] ?? null) : null, is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [])]));

        return str_contains($text, 'device') || str_contains($text, 'homeassistant') ? 'devices' : 'tools';
    }

    /** The name of a flow, kept only when it holds no personal value. */
    private static function flowName(mixed $name, int $index): string
    {
        $text = is_string($name) ? trim((string) preg_replace('/\s+/u', ' ', $name)) : '';
        if ($text === '' || mb_strlen($text) > 80 || Placeholders::looksSecret($text) || Placeholders::looksAddress($text) || Placeholders::looksContact($text)
            || preg_match(Placeholders::TOKEN, $text) || SpokenTasks::words($text) === '') {
            return __('Flow :number', ['number' => $index + 1]);
        }

        return $text;
    }

    /** A name from the package, as plain letters, numbers and underscores only. */
    private static function plainName(string $name): string
    {
        $clean = (string) preg_replace('/[^A-Za-z0-9_]/', '', $name);

        return $clean === '' ? __('no name') : mb_substr($clean, 0, 40);
    }

    private static function str(mixed $v): string
    {
        return is_scalar($v) && ! is_bool($v) ? trim((string) $v) : '';
    }
}
