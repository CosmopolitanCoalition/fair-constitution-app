<?php

namespace App\Services\Routines;

use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0601 - a routine step that calls a tool of the assistant.
 *
 * A step names one tool of the tool catalog and carries fixed values for it. The step runs as the
 * owner of the routine. The one permission check (AssistantAccess) decides at the moment of the run,
 * with the owner's roles and switches of that moment. A tool the owner can no longer use is skipped
 * and the reason is kept.
 *
 * A step that only reads runs at once. A step that changes something files an approval request
 * that shows every value, and the routine waits at that step. The one exception: the owner marked
 * that exact step as approved while building it, and the catalog lists the tool as safe for that.
 *
 * Every step of a run gets one record in routine_step_runs, in the owner's own space.
 */
class RoutineTools
{
    /** The step kind of a tool step. */
    public const KIND = 'tool';

    /** How many values a step may carry for a tool whose values are not listed here. */
    public const MAX_VALUES = 8;

    /**
     * The values each tool takes, for the page that builds a routine. "type" is integer, choice,
     * text or flag. A tool that is not listed here takes free name and value pairs.
     * "needed_when" names another value that makes this one required.
     */
    public const ARGS = [
        'agenda' => [['name' => 'days', 'type' => 'integer', 'min' => 1, 'max' => 42, 'label' => 'How many days ahead to read']],
        'inbox_summary' => [],
        'tasks' => [
            ['name' => 'action', 'type' => 'choice', 'options' => ['list', 'add'], 'required' => true, 'label' => 'What to do'],
            ['name' => 'title', 'type' => 'text', 'label' => 'The task to add', 'needed_when' => ['action' => 'add']],
        ],
        'contacts' => [['name' => 'query', 'type' => 'text', 'required' => true, 'label' => 'The name to look for']],
        'schedule' => [
            ['name' => 'title', 'type' => 'text', 'required' => true, 'label' => 'What to book'],
            ['name' => 'starts_at', 'type' => 'text', 'required' => true, 'label' => 'When it starts, as year-month-day hour:minute'],
            ['name' => 'minutes', 'type' => 'integer', 'min' => 5, 'max' => 1440, 'label' => 'How many minutes it lasts'],
            ['name' => 'location', 'type' => 'text', 'label' => 'Where it is'],
        ],
        'journal' => [
            ['name' => 'action', 'type' => 'choice', 'options' => ['list', 'add'], 'required' => true, 'label' => 'What to do'],
            ['name' => 'section', 'type' => 'choice', 'options' => ['note', 'backlog', 'idea', 'scratch', 'decision'], 'label' => 'Which notes'],
            ['name' => 'body', 'type' => 'text', 'label' => 'The note to save', 'needed_when' => ['action' => 'add']],
        ],
        'server_status' => [],
        'briefing' => [],
        'my_organizations' => [],
        'play' => [
            ['name' => 'what', 'type' => 'text', 'label' => 'The title to play. Leave empty to go on with what was playing'],
            ['name' => 'where', 'type' => 'text', 'label' => 'The speaker or speaker group. Leave empty for the usual one'],
        ],
        'pause' => [
            ['name' => 'where', 'type' => 'text', 'label' => 'The speaker or speaker group. Leave empty for the usual one'],
            ['name' => 'stop', 'type' => 'flag', 'label' => 'Stop it, do not only pause it'],
        ],
        'next' => [
            ['name' => 'where', 'type' => 'text', 'label' => 'The speaker or speaker group. Leave empty for the usual one'],
            ['name' => 'direction', 'type' => 'choice', 'options' => ['next', 'previous'], 'label' => 'Which way to skip'],
        ],
        'volume' => [
            ['name' => 'where', 'type' => 'text', 'label' => 'The speaker or speaker group. Leave empty for the usual one'],
            ['name' => 'level', 'type' => 'integer', 'min' => 0, 'max' => 100, 'label' => 'The volume, from 0 to 100'],
            ['name' => 'direction', 'type' => 'choice', 'options' => ['up', 'down'], 'label' => 'Or turn it up or down'],
        ],
        'show_page' => [
            ['name' => 'page', 'type' => 'text', 'required' => true, 'label' => 'The page to open, for example calendar or tasks'],
            ['name' => 'device', 'type' => 'text', 'label' => 'The name of the paired screen that opens it'],
        ],
        'rtn_new_laws' => [],
        // Work row W-0677: the tools of the channel templates. Each one asks the person before it sends or dials.
        // The receiver and the words of a text are not marked as required here: the tool itself says what is missing at the run.
        // "max" is the longest text a value keeps; without it a text value keeps 300 letters.
        'texts' => [
            ['name' => 'to', 'type' => 'text', 'label' => 'The contact, or a number with its country code'],
            ['name' => 'body', 'type' => 'text', 'max' => 1600, 'label' => 'The words of the text'],
        ],
        'phone' => [['name' => 'to', 'type' => 'text', 'label' => 'The contact, or a number with its country code']],
        'chn_send' => [
            ['name' => 'channel', 'type' => 'choice', 'options' => ['telegram', 'whatsapp'], 'required' => true, 'label' => 'The channel'],
            ['name' => 'to', 'type' => 'text', 'label' => 'The chat or the number'],
            ['name' => 'text', 'type' => 'text', 'required' => true, 'max' => 4000, 'label' => 'The words of the message'],
        ],
    ];

    /**
     * Tools of the changing class that only read with one action. For each: the action that only
     * reads, and the action the tool takes when the step names none.
     */
    private const READS_WHEN = ['tasks' => ['list', 'list'], 'journal' => ['list', 'add']];

    /** The parts of the briefing, each with its fixed values. The same parts the assistant reads. */
    private const BRIEFING = [['agenda', ['days' => 1]], ['inbox_summary', []], ['tasks', ['action' => 'list']]];

    private ?bool $ready = null;

    public function __construct(
        private readonly ToolCatalog $catalog,
        private readonly AssistantAccess $access,
        private readonly AssistantTools $tools,
        private readonly Approvals $approvals,
    ) {}

    /** The longest one step may take, in seconds. A step that took longer ends the run after it. */
    public static function stepSeconds(): float
    {
        return max(0.0, (float) config('routines.step_seconds', 10));
    }

    /** The longest one run may take, in seconds. The steps that are left when it is used up do not run. */
    public static function routineSeconds(): float
    {
        return max(0.0, (float) config('routines.routine_seconds', 25));
    }

    /** How long an approval request of a routine step stays open, in minutes. */
    public static function approvalMinutes(): int
    {
        return max(1, min(1440, (int) config('routines.approval_minutes', 60)));
    }

    /** True when this node has the tables that keep the state of a run and the record of each step. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('routine_step_runs') && Schema::hasColumn('routine_runs', 'status')
            && Schema::hasTable('assistant_approvals') && Schema::hasColumn('assistant_approvals', 'tool');
    }

    /**
     * Does a step of this tool with these values change something? A tool of the reading class
     * never does. A tool that asks first always does. A changing tool does, unless the values
     * name its reading action.
     *
     * @param  array<string, mixed>  $tool  a catalog row
     * @param  array<string, mixed>  $args
     */
    public static function changes(array $tool, array $args): bool
    {
        $class = (string) ($tool['class'] ?? 'A');
        if ($class === 'R') {
            return false;
        }
        if ($class === 'W' && isset(self::READS_WHEN[$tool['id'] ?? ''])) {
            [$reads, $default] = self::READS_WHEN[$tool['id']];

            return (string) ($args['action'] ?? $default) !== $reads;
        }

        return true;
    }

    /**
     * The tools the person may use right now, grouped by toolkit, with the values each one takes.
     * The page that builds a routine shows this list. The permission check decides each tool.
     *
     * @return list<array{id: string, name: string, note: string, tools: list<array<string, mixed>>}>
     */
    public function available(string $userId): array
    {
        $groups = [];
        foreach ($this->catalog->forTurn($userId) as $tool) {
            if (! $this->access->decide($userId, (string) $tool['id'])['allowed']) {
                continue;
            }
            $kit = (string) $tool['toolkit'];
            $groups[$kit] ??= ['id' => $kit, 'name' => \App\Support\Words::of((string) (ToolCatalog::TOOLKITS[$kit]['name'] ?? $kit)), 'note' => \App\Support\Words::of((string) (ToolCatalog::TOOLKITS[$kit]['note'] ?? '')), 'tools' => []];
            $groups[$kit]['tools'][] = [
                'id' => (string) $tool['id'], 'name' => (string) $tool['name'], 'does' => (string) $tool['does'],
                'reads' => (string) $tool['reads'], 'writes' => (string) $tool['writes'],
                // The values the page asks for. Null means free name and value pairs.
                'args' => \App\Support\Words::of(self::ARGS[$tool['id']] ?? null, ['label', 'hint']),
                // Whether a step of this tool changes something: never, always, or by its action.
                'changes' => $tool['class'] === 'R' ? 'never' : (isset(self::READS_WHEN[$tool['id']]) && $tool['class'] === 'W' ? 'by_action' : 'always'),
                'reads_action' => self::READS_WHEN[$tool['id']][0] ?? null,
                'default_action' => self::READS_WHEN[$tool['id']][1] ?? null,
                'can_pre_approve' => ToolCatalog::preApprovable($tool),
            ];
        }

        return array_values($groups);
    }

    /** The name of a tool for a person to read. */
    public static function name(string $toolId): string
    {
        return (string) (ToolCatalog::find($toolId)['name'] ?? $toolId);
    }

    /**
     * Checks one tool step before it is saved. Returns the step as it is kept, or a sentence when
     * it cannot be saved.
     *
     * @param  array<string, mixed>  $step
     * @return array{kind: string, tool: string, args: array<string, mixed>, pre_approved: bool}|string
     */
    public function clean(string $userId, array $step): array|string
    {
        $id = trim((string) ($step['tool'] ?? ''));
        $tool = $id === '' ? null : ToolCatalog::find($id);
        if ($tool === null || $tool['status'] === 'not_built') {
            return __('One step names a tool this box does not have.');
        }
        if (! $this->access->decide($userId, $id)['allowed']) {
            return __('You cannot use the tool :name right now. Remove that step, or switch the tool on first.', ['name' => $tool['name']]);
        }
        $args = $this->cleanArgs($id, is_array($step['args'] ?? null) ? $step['args'] : []);
        if (is_string($args)) {
            return __('The step :name is not complete.', ['name' => $tool['name']]).' '.$args;
        }
        // W-0677: a routine that is switched off may name a device that is not connected yet. Every run asks this again (step()).
        if (empty($step['off']) && ($need = $this->tools->missing($userId, $id, $args)) !== null) {
            return __('The step :name is not complete.', ['name' => $tool['name']]).' '.$need;
        }
        // Lane routine-pack (W-0677): a routine never starts a routine. An approved card of such a step
        // would run outside the routine, so the step is refused when it is saved.
        // A value read from an earlier step is checked here as a stand-in, so only the plain "list" passes.
        if ($id === 'rpk_routines' && (string) ($args['action'] ?? 'list') !== 'list') {
            return __('A routine cannot start another routine. A step of the tool Routines only lists them.');
        }
        $pre = ! empty($step['pre_approved']) && self::changes($tool, $args);
        if ($pre && ! ToolCatalog::preApprovable($tool)) {
            return __('The tool :name always asks you first. A step with it cannot be approved in advance.', ['name' => $tool['name']]);
        }

        return ['kind' => self::KIND, 'tool' => $id, 'args' => $args, 'pre_approved' => $pre];
    }

    /**
     * W-0755: the values of a step, checked against the list of the tool at the moment of the run.
     * A step that reads values of earlier steps is checked again here. Returns a sentence when a value is wrong.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>|string
     */
    public function checkArgs(string $toolId, array $given): array|string
    {
        return $this->cleanArgs($toolId, $given);
    }

    /**
     * The values of a step, checked against the list of the tool. Returns a sentence when a value is
     * missing or wrong.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>|string
     */
    private function cleanArgs(string $toolId, array $given): array|string
    {
        $out = [];
        if (! isset(self::ARGS[$toolId])) {
            // A tool with no list here: a few plain name and value pairs.
            foreach ($given as $name => $value) {
                if (count($out) >= self::MAX_VALUES) {
                    return trans_choice('{1} A step carries at most :max_values value.|[2,*] A step carries at most :max_values values.', self::MAX_VALUES, ['max_values' => self::MAX_VALUES]);
                }
                if (! is_string($name) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name) || ! is_scalar($value)) {
                    return __('A value name has small letters, numbers and underscores only.');
                }
                if (trim((string) $value) !== '') {
                    $out[$name] = is_bool($value) ? $value : mb_substr(trim((string) $value), 0, 300);
                }
            }

            return $out;
        }
        foreach (self::ARGS[$toolId] as $def) {
            $name = $def['name'];
            $value = $given[$name] ?? null;
            $empty = $value === null || (is_scalar($value) && trim((string) $value) === '') || ! is_scalar($value);
            if ($def['type'] === 'flag') {
                if (! $empty && filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $out[$name] = true;
                }

                continue;
            }
            if ($empty) {
                $needed = ! empty($def['required']);
                foreach ($def['needed_when'] ?? [] as $other => $is) {
                    $needed = $needed || (string) ($out[$other] ?? '') === $is;
                }
                if ($needed) {
                    return __('Fill in: :label.', ['label' => __($def['label'])]);
                }

                continue;
            }
            if ($def['type'] === 'integer') {
                if (! is_numeric($value)) {
                    return __(':label needs a number.', ['label' => __($def['label'])]);
                }
                $out[$name] = max((int) $def['min'], min((int) $def['max'], (int) $value));
            } elseif ($def['type'] === 'choice') {
                if (! in_array((string) $value, $def['options'], true)) {
                    return __(':label needs one of the listed choices.', ['label' => __($def['label'])]);
                }
                $out[$name] = (string) $value;
            } else {
                $out[$name] = mb_substr(trim((string) $value), 0, (int) ($def['max'] ?? 300));
            }
        }

        return $out;
    }

    /**
     * Runs one tool step for the owner of the routine, or files its approval request.
     *
     * $householdId is set for a routine of a household. That household's tool switches then apply too (W-0755).
     *
     * @param  array<string, mixed>  $step
     * @return array{outcome: string, reason: ?string, said: string, approval: ?string, data: array<string, mixed>}
     */
    public function step(string $userId, object $routine, array $step, int $position, ?string $householdId = null): array
    {
        $id = (string) ($step['tool'] ?? '');
        $args = is_array($step['args'] ?? null) ? $step['args'] : [];
        $name = self::name($id);
        if (! $this->ready()) {
            return self::result('skipped', 'needs-update', __('The step :name was skipped. This box needs a database update before a routine can use a tool.', ['name' => $name]));
        }
        // The one permission check, at this moment: the kit, the switches, the owner's roles now and the owner's rights.
        $d = $this->access->call($userId, $id, 'routine', $householdId);
        if (! $d['allowed']) {
            return self::result('skipped', (string) $d['reason'], __('The step :name was skipped.', ['name' => $name]).' '.$d['text']);
        }
        if ($id === 'briefing') {
            return self::result('ran', null, $this->briefing($userId));
        }
        if (($need = $this->tools->missing($userId, $id, $args)) !== null) {
            return self::result('failed', 'incomplete', __('The step :name did not run.', ['name' => $name]).' '.$need);
        }
        $tool = ToolCatalog::find($id) ?? [];
        $outcome = 'ran';
        if (self::changes($tool, $args)) {
            // The owner approved this exact step in advance, and the catalog still lists the tool as safe for that.
            if (empty($step['pre_approved']) || ! ToolCatalog::preApprovable($tool)) {
                $approval = $this->ask($userId, $routine, $tool, $args, $position);

                return self::result('waiting', 'approval-pending', __('The step :name waits for your approval. The steps after it run when you approve it.', ['name' => $name]), $approval);
            }
            $outcome = 'ran_preapproved';
        }
        $r = $this->tools->run($d['permit'], $args);
        $this->audit($userId, $id);

        return self::result($outcome, null, trim((string) ($r['text'] ?? '')), null, is_array($r['data'] ?? null) ? $r['data'] : []);
    }

    /**
     * May the tool behind an approved step still run for the owner now? Returns the reason and the
     * sentence when it may not. Asked again at the moment the owner approves.
     *
     * @return array{reason: string, text: string}|null
     */
    public function lost(string $userId, string $toolId, ?string $householdId = null): ?array
    {
        // W-0755: a household routine is checked with the household's tool switches too.
        $d = $this->access->call($userId, $toolId, 'routine', $householdId);

        return $d['allowed'] ? null : ['reason' => (string) $d['reason'], 'text' => __('The step :tool_id was skipped.', ['tool_id' => self::name($toolId)]).' '.$d['text']];
    }

    /**
     * Writes the records of the steps of one run.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function record(string $runId, string $userId, array $records): void
    {
        if (! $this->ready() || $records === []) {
            return;
        }
        $rows = [];
        $flow = RoutineFlow::ready();
        foreach ($records as $r) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'routine_run_id' => $runId, 'user_id' => $userId, 'position' => (int) $r['position'],
                'kind' => mb_substr((string) $r['kind'], 0, 16), 'tool' => isset($r['tool']) ? mb_substr((string) $r['tool'], 0, 64) : null,
                'outcome' => mb_substr((string) $r['outcome'], 0, 16), 'reason' => isset($r['reason']) ? mb_substr((string) $r['reason'], 0, 64) : null,
                'said' => isset($r['said']) && $r['said'] !== '' ? mb_substr((string) $r['said'], 0, 4000) : null, 'ms' => max(0, (int) ($r['ms'] ?? 0)),
                'approval_id' => $r['approval'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ] + ($flow ? ['step_id' => isset($r['step_id']) ? mb_substr((string) $r['step_id'], 0, 40) : null,
                // W-0755: what the step used and what it gave, as JSON.
                'input' => isset($r['input']) ? self::json($r['input']) : null, 'output' => isset($r['output']) && $r['output'] !== [] ? self::json($r['output']) : null] : []);
        }
        DB::table('routine_step_runs')->insert($rows);
    }

    /**
     * Sets the outcome of the step a run waited at, after the owner decided, the answer came, the time came or the request ran out.
     *
     * @param  array<string, mixed>  $output  what the step gave, kept on a node with the flow columns (W-0755)
     */
    public function settle(string $runId, int $position, string $outcome, ?string $reason, string $said, array $output = []): void
    {
        DB::table('routine_step_runs')->where('routine_run_id', $runId)->where('position', $position)->where('outcome', 'waiting')
            ->update(['outcome' => $outcome, 'reason' => $reason, 'said' => $said !== '' ? mb_substr($said, 0, 4000) : null, 'updated_at' => now()]
                + ($output !== [] && RoutineFlow::ready() ? ['output' => self::json($output)] : []));
    }

    /** A value as JSON for a record, cut when it is too large. */
    private static function json(mixed $value): string
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return strlen($json) > 8000 ? '{"cut":true}' : $json;
    }

    /**
     * One run as the page shows it: its state, the outcome of each step, and the approval request
     * it waits for. Null on a node that keeps no step records yet.
     *
     * @return array<string, mixed>|null
     */
    public function runView(string $userId, object $run): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        // W-0755: a run of a graph may take a step more than once. Each record is shown in the order it was made.
        $flow = RoutineFlow::ready();
        $steps = DB::table('routine_step_runs')->where('routine_run_id', $run->id)->where('user_id', $userId)->orderBy('created_at')->orderBy('position')
            ->limit(RoutineFlow::maxSteps() + 1)
            ->get($flow ? ['position', 'kind', 'tool', 'outcome', 'reason', 'said', 'ms', 'step_id', 'input', 'output'] : ['position', 'kind', 'tool', 'outcome', 'reason', 'said', 'ms'])
            ->map(fn ($s) => ['position' => (int) $s->position, 'kind' => (string) $s->kind, 'tool' => $s->tool, 'tool_name' => $s->tool ? self::name((string) $s->tool) : null,
                'outcome' => (string) $s->outcome, 'reason' => $s->reason, 'said' => $s->said, 'ms' => (int) $s->ms]
                + ($flow ? ['step_id' => $s->step_id, 'input' => json_decode((string) $s->input, true), 'output' => json_decode((string) $s->output, true)] : []))->all();
        $approval = null;
        if ((string) ($run->status ?? '') === 'waiting' && ! empty($run->waiting_approval_id)) {
            $a = $this->approvals->find($userId, (string) $run->waiting_approval_id);
            if ($a) {
                $approval = ['id' => (string) $a->id, 'title' => (string) $a->title, 'detail' => $a->detail, 'state' => (string) $a->status,
                    'expires_at' => Carbon::parse((string) $a->expires_at)->toIso8601String()];
            }
        }

        // W-0755: a run that waits for a choice shows the question and its choices; a run that waits for a time shows the time.
        $question = null;
        if ($flow && (string) ($run->status ?? '') === 'waiting' && ! empty($run->question_id)) {
            $q = DB::table('assistant_questions')->where('id', $run->question_id)->where('user_id', $userId)->first(['question', 'options', 'status']);
            if ($q) {
                $question = ['text' => (string) $q->question, 'choices' => json_decode((string) $q->options, true) ?: [], 'state' => (string) $q->status];
            }
        }

        return ['id' => (string) $run->id, 'status' => (string) ($run->status ?? 'done'), 'via' => (string) $run->via,
            'at' => Carbon::parse((string) $run->created_at)->toIso8601String(), 'steps' => $steps, 'approval' => $approval, 'question' => $question,
            'wake_at' => $flow && ! empty($run->wake_at) ? Carbon::parse((string) $run->wake_at, 'UTC')->toIso8601String() : null];
    }

    /** The briefing: each part passes the permission check on its own, as it does for the assistant. */
    private function briefing(string $userId): string
    {
        $parts = [];
        foreach (self::BRIEFING as [$id, $args]) {
            $d = $this->access->call($userId, $id, 'routine');
            $parts[] = $d['allowed'] ? (string) $this->tools->run($d['permit'], $args)['text'] : (string) $d['text'];
        }
        $this->audit($userId, 'briefing');

        return implode("\n\n", $parts);
    }

    /**
     * Files the approval request of one step. The card shows the routine, the step, what the tool
     * does and every value. The request carries the tool and its values, so approving it on any
     * screen or by voice runs exactly this step. Returns the id of the request.
     *
     * @param  array<string, mixed>  $tool
     * @param  array<string, mixed>  $args
     */
    private function ask(string $userId, object $routine, array $tool, array $args, int $position): string
    {
        $lines = [__('Routine: :name', ['name' => $routine->name]), __('Step :number: :text', ['number' => $position + 1, 'text' => $tool['name']]), (string) $tool['does']];
        foreach ($args as $k => $v) {
            $lines[] = $k.': '.mb_substr(is_scalar($v) ? (is_bool($v) ? ($v ? __('yes') : __('no')) : (string) $v) : (string) json_encode($v), 0, 300);
        }
        if ($args === []) {
            $lines[] = __('This step has no values.');
        }
        $a = $this->approvals->create($userId, ['kind' => 'routine', 'title' => mb_substr(__('Routine :name: :text', ['name' => $routine->name, 'text' => $tool['name']]), 0, 200),
            'detail' => implode("\n", $lines), 'risk' => 'normal', 'minutes' => self::approvalMinutes()]);
        DB::table('assistant_approvals')->where('id', $a->id)->update(['tool' => (string) $tool['id'], 'tool_args' => json_encode($args)]);

        return (string) $a->id;
    }

    /** A tool run is noted the same way the assistant notes one: the tool id only. */
    private function audit(string $userId, string $toolId): void
    {
        try {
            app(\App\Services\AuditService::class)->append('assistant', 'tool.run', ['tool' => $toolId], 'users', $userId);
        } catch (\Throwable) {
            // The tool ran. A missing audit sink does not undo it.
        }
    }

    /** @return array{outcome: string, reason: ?string, said: string, approval: ?string, data: array<string, mixed>} */
    private static function result(string $outcome, ?string $reason, string $said, ?string $approval = null, array $data = []): array
    {
        return ['outcome' => $outcome, 'reason' => $reason, 'said' => $said, 'approval' => $approval, 'data' => $data];
    }
}
