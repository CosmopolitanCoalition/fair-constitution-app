<?php

namespace App\Services\Tasks;

use App\Models\User;
use App\Services\Personal\ChangeFeed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use stdClass;

/**
 * W-1109: a list of work as one JSON file, in and out. The form is the form of
 * docs/plans/ui/tools/work.json: a head (asOf, phases, ...) and "items", one object for each row
 * with id, title, phase, order, kind, status, blocker, detail, done_when, depends_on, sources,
 * evidence and history. A key this class does not know is kept and given back.
 *
 * THE FILE COMES BACK AS IT WENT IN. A list that was imported and not changed exports to the same
 * bytes. Each task keeps the order of the keys of its row, and a hash of the row as it was read.
 *
 * A SECOND IMPORT IS SAFE. A task is known by its number in the list. Three things are compared:
 * the row in the file, the task as it would be exported now, and the hash of the last import.
 *   same      the file and the task say the same. Nothing is written.
 *   new       the list has no such number. The task is added.
 *   changed   only the file changed. The task takes the row of the file.
 *   kept      only the task changed here. It stays.
 *   conflict  both changed. The task stays, unless the person chose to take the file.
 *   removed   the task was removed here. It is not brought back.
 * A task that the file does not name is left alone.
 *
 * The write goes in pieces of CHUNK rows. Each piece is saved whole, so a stopped import is
 * finished by the same import again. The id of a new task is made from its list and its number, so
 * a task can name one that a later piece adds.
 */
class WorkListFile
{
    public const MAX_BYTES = 20971520;

    public const MAX_ROWS = 20000;

    public const CHUNK = 100;

    /** The most rows a check names. The counts are always complete. */
    public const NAMED = 200;

    /** The keys of a row, in the order a task that was made here exports them. */
    private const KEYS = ['id', 'title', 'phase', 'order', 'kind', 'status', 'blocker', 'detail', 'done_when', 'depends_on', 'sources', 'evidence', 'history'];

    /** Text keys of a row: the column of each, and its longest text. */
    private const TEXTS = ['title' => ['title', 240], 'phase' => ['section', 80], 'kind' => ['work_kind', 40], 'blocker' => ['blocker', 60],
        'detail' => ['notes', 100000], 'done_when' => ['done_when', 100000]];

    private const LISTS = ['depends_on', 'sources', 'evidence', 'history'];

    /** What a check followed by a write must carry: the file and the list are the ones that were checked. */
    public static function seen(string $text, ?object $list): string
    {
        return hash('sha256', hash('sha256', $text).'|'.($list?->id ?? ''));
    }

    // ── Reading the file ─────────────────────────────────────────────────────────────────────

    /**
     * The file, checked. A row that cannot be kept whole is named in "problems" and left out.
     *
     * @return array{head: stdClass, items: array<string, stdClass>, places: array<string, int>, problems: list<string>}|string
     */
    public function read(string $text): array|string
    {
        if (strlen($text) > self::MAX_BYTES) {
            return __('The file is too large.');
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $doc = json_decode($text, false, 64);
        if (! $doc instanceof stdClass || ! is_array($doc->items ?? null)) {
            return __('This is not a list of work. The file is JSON and holds a list named "items".');
        }
        if (count($doc->items) > self::MAX_ROWS) {
            return trans_choice('{1} The file has more than :n row.|[2,*] The file has more than :n rows.', self::MAX_ROWS, ['n' => self::MAX_ROWS]);
        }
        $items = $places = $problems = [];
        foreach ($doc->items as $i => $item) {
            $problem = $this->problem($item);
            if ($problem === null && isset($items[mb_strtolower($item->id)])) {
                $problem = __('the number is in the file twice');
            }
            if ($problem !== null) {
                $problems[] = __('Row :row: :problem.', ['row' => is_string($item->id ?? null) ? $item->id : (string) ($i + 1), 'problem' => $problem]);

                continue;
            }
            $items[mb_strtolower($item->id)] = $item;
            $places[mb_strtolower($item->id)] = $i;
        }
        $head = clone $doc;
        $head->items = null; // its place among the other keys is kept

        return ['head' => $head, 'items' => $items, 'places' => $places, 'problems' => $problems];
    }

    private function problem(mixed $item): ?string
    {
        if (! $item instanceof stdClass || ! is_string($item->id ?? null) || trim($item->id) === '' || mb_strlen($item->id) > 40) {
            return __('it has no number of at most 40 signs');
        }
        if (! is_string($item->title ?? null) || trim($item->title) === '') {
            return __('it has no title');
        }
        foreach (self::TEXTS as $key => [, $max]) {
            $v = $item->{$key} ?? null;
            if ($v !== null && ! is_string($v)) {
                return __('":key" is not text', ['key' => $key]);
            }
            if (mb_strlen((string) $v) > $max) {
                return trans_choice('{1} ":key" is longer than :n sign|[2,*] ":key" is longer than :n signs', (int) $max, ['key' => $key, 'n' => $max]);
            }
        }
        if (! is_string($item->status ?? null) || preg_match('/^[a-z0-9_]{1,24}$/', $item->status) !== 1) {
            return __('its status is not one short word');
        }
        if (($item->order ?? null) !== null && (! is_int($item->order) || abs($item->order) > 2147483647)) {
            return __('its order is not a whole number');
        }
        foreach (self::LISTS as $key) {
            if (property_exists($item, $key) && ! is_array($item->{$key})) {
                return __('":key" is not a list', ['key' => $key]);
            }
        }
        foreach ($item->depends_on ?? [] as $n) {
            if (! is_string($n) || mb_strlen($n) > 40) {
                return __('it waits on something that is not a number');
            }
        }
        foreach ($item->history ?? [] as $h) {
            if (! $h instanceof stdClass || ! is_string($h->date ?? null) || mb_strlen($h->date) > 40 || ! is_string($h->note ?? null)) {
                return __('a line of its history has no date or no text');
            }
        }

        return null;
    }

    // ── The check, and the write ─────────────────────────────────────────────────────────────

    /**
     * What an import would do. Nothing is written.
     *
     * @return array<string, mixed> counts, rows (the first NAMED that are not the same), problems, sections, history, waits
     */
    public function plan(array $file, ?object $list, bool $takeFile = false): array
    {
        return $this->report($file, $this->compare($file, $list, $takeFile), $list);
    }

    /** Brings the file into the list and says what it did. The caller has checked that the person may change the list. */
    public function write(User $user, object $list, array $file, bool $takeFile = false): array
    {
        $rows = $this->compare($file, $list, $takeFile);
        $report = $this->report($file, $rows, $list);
        $this->writeList($list, $file);
        $ids = [];
        foreach ($rows as $key => $row) {
            $ids[$key] = $row['task'] !== null ? (string) $row['task']->id : (string) Uuid::uuid5((string) $list->id, $key);
        }
        // The id made from the list and the number can be taken: a task that was brought in here and then moved to
        // another list keeps it. The new task of that number then gets an id of its own.
        $new = array_keys(array_filter($rows, fn ($r) => $r['task'] === null));
        foreach (array_chunk($new, 500) as $part) {
            $taken = DB::table('personal_tasks')->whereIn('id', array_map(fn ($key) => $ids[$key], $part))->pluck('id')->map(fn ($v) => (string) $v)->flip();
            foreach ($part as $key) {
                if (isset($taken[$ids[$key]])) {
                    $ids[$key] = (string) Str::uuid();
                }
            }
        }
        foreach (DB::table('personal_tasks')->where('project_id', $list->id)->whereNull('deleted_at')->whereNotNull('number')->get(['id', 'number']) as $t) {
            $ids[mb_strtolower((string) $t->number)] ??= (string) $t->id;
        }
        foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
            DB::transaction(fn () => $this->writeChunk($user, $list, $chunk, $ids));
        }
        $feed = app(ChangeFeed::class);
        $feed->recordFor([(string) $user->getKey(), ...$feed->householdMembers($list->household_id ?? null)], 'task', null, 'synced');

        return $report;
    }

    /**
     * Every row of the file with the task it belongs to and what an import does with it.
     *
     * @return array<string, array{what: string, item: stdClass, place: int, hash: string, task: ?object}>
     */
    private function compare(array $file, ?object $list, bool $takeFile): array
    {
        $tasks = $exports = [];
        if ($list !== null) {
            foreach (DB::table('personal_tasks')->where('project_id', $list->id)->whereNotNull('number')->orderBy('id')->get() as $t) {
                $tasks[mb_strtolower((string) $t->number)] = $t;
            }
            $exports = $this->items($list, array_values(array_filter($tasks, fn ($t) => $t->deleted_at === null && isset($file['items'][mb_strtolower((string) $t->number)]))));
        }
        $out = [];
        foreach ($file['items'] as $key => $item) {
            $task = $tasks[$key] ?? null;
            $hash = self::hash($item);
            $now = $task !== null && isset($exports[(string) $task->id]) ? self::hash($exports[(string) $task->id]) : null;
            $what = match (true) {
                $task === null => 'new',
                $task->deleted_at !== null => 'removed',
                $now === $hash => 'same',
                $task->import_hash === $hash => 'kept',
                $task->import_hash === $now => 'changed',
                default => $takeFile ? 'changed' : 'conflict',
            };
            $out[$key] = ['what' => $what, 'item' => $item, 'place' => $file['places'][$key], 'hash' => $hash, 'task' => $task];
        }

        return $out;
    }

    private function report(array $file, array $rows, ?object $list): array
    {
        $counts = array_fill_keys(['new', 'changed', 'same', 'kept', 'conflict', 'removed'], 0);
        $named = [];
        $history = $waits = 0;
        $unknown = [];
        $have = $list === null ? [] : DB::table('personal_tasks')->where('project_id', $list->id)->whereNull('deleted_at')->whereNotNull('number')->pluck('number')
            ->mapWithKeys(fn ($n) => [mb_strtolower((string) $n) => true])->all();
        foreach ($rows as $row) {
            $counts[$row['what']]++;
            if ($row['what'] !== 'same' && count($named) < self::NAMED) {
                $named[] = ['number' => $row['item']->id, 'title' => $row['item']->title, 'what' => $row['what']];
            }
            $history += count($row['item']->history ?? []);
            foreach ($row['item']->depends_on ?? [] as $n) {
                $waits++;
                if (! isset($rows[mb_strtolower($n)]) && ! isset($have[mb_strtolower($n)])) {
                    $unknown[] = __(':number waits on :other, which is not in the list.', ['number' => $row['item']->id, 'other' => $n]);
                }
            }
        }
        $problems = array_merge($file['problems'], $unknown);

        return ['rows' => count($rows), 'counts' => $counts, 'named' => $named, 'history' => $history, 'waits' => $waits,
            'sections' => count(is_array($file['head']->phases ?? null) ? $file['head']->phases : []),
            'not_in_file' => count(array_diff_key($have, $rows)), 'problems' => array_slice($problems, 0, self::NAMED), 'problem_count' => count($problems)];
    }

    /** The statuses, sections, head and number form of the list, from the file. Written only when something differs. */
    private function writeList(object $list, array $file): void
    {
        $set = [];
        $statuses = TaskBook::statuses($list);
        $known = array_column($statuses, 'key');
        foreach (array_unique(array_map(fn ($i) => $i->status, array_values($file['items']))) as $key) {
            if (! in_array($key, $known, true)) {
                $statuses[] = ['key' => $key, 'is' => match (true) {
                    in_array($key, ['closed', 'finished', 'complete', 'completed'], true) => 'done',
                    in_array($key, ['cancelled', 'canceled', 'dropped', 'rejected'], true) => 'cancelled', default => 'open',
                }, 'name' => null];
                $set['statuses'] = self::encode($statuses);
            }
        }
        $kept = json_decode((string) ($list->file_head ?? ''), false);
        $head = clone $file['head'];
        $sections = is_array($head->phases ?? null) ? $head->phases : null;
        $sectionsHash = $sections === null ? null : self::hash($sections);
        if ($sections !== null) {
            $head->phases = null; // the sections are kept with the list, where a person changes them
            if (($kept->sections_hash ?? null) !== $sectionsHash) {
                $set['sections'] = self::encode($sections);
            }
        }
        $wrapped = self::encode((object) ['head' => $head, 'sections_hash' => $sectionsHash]);
        if ($wrapped !== (string) ($list->file_head ?? '')) {
            $set['file_head'] = $wrapped;
        }
        // The form of the numbers: the most used start, as many digits as the shortest number, and one more than the largest.
        $starts = [];
        foreach ($file['items'] as $item) {
            if (preg_match('/^(.{0,16}?)(\d{1,9})$/u', $item->id, $m) === 1) {
                $starts[$m[1]]['n'] = ($starts[$m[1]]['n'] ?? 0) + 1;
                $starts[$m[1]]['max'] = max($starts[$m[1]]['max'] ?? 0, (int) $m[2]);
                $starts[$m[1]]['digits'] = min($starts[$m[1]]['digits'] ?? 9, strlen($m[2]));
            }
        }
        if ($starts !== []) {
            uasort($starts, fn ($a, $b) => $b['n'] <=> $a['n']);
            $prefix = (string) ($list->number_prefix ?? array_key_first($starts));
            if ($list->number_prefix === null && $prefix !== '') {
                $set += ['number_prefix' => $prefix, 'number_digits' => $starts[$prefix]['digits']];
            }
            $next = ($starts[$prefix]['max'] ?? 0) + 1;
            if ($next > (int) $list->next_number) {
                $set['next_number'] = $next;
            }
        }
        if ($set !== []) {
            DB::table('task_projects')->where('id', $list->id)->update($set + ['updated_at' => now()]);
        }
    }

    /**
     * One piece of the import, saved whole.
     *
     * @param  array<string, array<string, mixed>>  $chunk
     * @param  array<string, string>  $ids  the id of every task of the list, by its number in lower case
     */
    private function writeChunk(User $user, object $list, array $chunk, array $ids): void
    {
        $tasks = $waits = $lines = [];
        $statuses = array_column(TaskBook::statuses(DB::table('task_projects')->where('id', $list->id)->first()), 'is', 'key');
        $changed = array_filter($chunk, fn ($r) => $r['what'] === 'changed');
        $old = $changed === [] ? collect() : DB::table('task_history')->whereIn('task_id', array_map(fn ($r) => $r['task']->id, array_values($changed)))
            ->orderBy('seq')->get()->groupBy('task_id');
        $names = app(TaskBook::class)->names($old->flatten(1)->pluck('by_id')->all());
        foreach ($chunk as $key => $row) {
            $task = $row['task'];
            if (! in_array($row['what'], ['new', 'changed'], true)) {
                $set = array_filter(['position' => $row['place'] !== ($task->position === null ? null : (int) $task->position) ? $row['place'] : null,
                    'import_hash' => $row['what'] === 'same' && $task->import_hash !== $row['hash'] ? $row['hash'] : null], fn ($v) => $v !== null);
                if ($set !== []) {
                    DB::table('personal_tasks')->where('id', $task->id)->update($set);
                }

                continue;
            }
            $id = $ids[$key];
            $values = $this->columns($row['item'], $statuses, $task) + ['position' => $row['place'], 'import_hash' => $row['hash'], 'updated_at' => now()];
            if ($task === null) {
                $tasks[] = ['id' => $id, 'user_id' => ($list->organization_id ?? null) !== null ? null : (string) $user->getKey(), 'project_id' => (string) $list->id,
                    'created_at' => now()] + $values;
                $have = [];
            } else {
                DB::table('personal_tasks')->where('id', $id)->update($values);
                DB::table('task_dependencies')->where('task_id', $id)->delete();
                $have = $old->get($id, collect())->all();
            }
            foreach (array_values($row['item']->depends_on ?? []) as $i => $number) {
                $waits[] = ['id' => (string) Str::uuid(), 'task_id' => $id, 'project_id' => (string) $list->id, 'needs_id' => $ids[mb_strtolower($number)] ?? null,
                    'needs_number' => $number, 'place' => min(65535, $i), 'created_at' => now()];
            }
            array_push($lines, ...$this->lines($id, (string) $list->id, $row['item']->history ?? [], $have, $names));
        }
        if ($changed !== []) {
            DB::table('task_history')->whereIn('task_id', array_map(fn ($r) => $r['task']->id, array_values($changed)))->delete();
        }
        foreach ([['personal_tasks', $tasks], ['task_dependencies', $waits], ['task_history', $lines]] as [$table, $rows]) {
            foreach (array_chunk($rows, 500) as $part) {
                DB::table($table)->insert($part);
            }
        }
    }

    /** The columns of a task from a row of the file. */
    private function columns(stdClass $item, array $statuses, ?object $task): array
    {
        $extra = clone $item;
        $nulls = [];
        $set = ['number' => $item->id, 'state' => $item->status, 'status' => $statuses[$item->status] ?? 'open', 'sort_order' => $item->order ?? null];
        foreach (self::TEXTS as $key => [$column]) {
            $set[$column] = $item->{$key} ?? null;
            if (property_exists($item, $key) && $item->{$key} === null) {
                $nulls[] = $key;
            }
        }
        $last = collect($item->history ?? [])->last()?->date;
        $set['completed_at'] = $set['status'] === 'done' ? ($task?->completed_at ?? rescue(fn () => $last ? Carbon::parse($last) : null, null, false)) : null;
        // The parts a task made here adds to its row. A file that never names them leaves them as they are.
        // One that is not in the form item() writes is kept as it came, with the unknown keys.
        if (property_exists($item, 'due_at') && ($item->due_at === null || (is_string($item->due_at) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $item->due_at) === 1))) {
            $set['due_at'] = $item->due_at === null ? null : Carbon::parse($item->due_at)->utc()->format('Y-m-d H:i:s');
            unset($extra->due_at);
        }
        if (is_int($item->priority ?? null) && $item->priority >= 1 && $item->priority <= 5) {
            $set['priority'] = $item->priority;
            unset($extra->priority);
        } elseif ($task === null) {
            $set['priority'] = 3;
        }
        $to = $item->assignee ?? null;
        if ($to instanceof stdClass && array_keys((array) $to) === ['kind', 'name'] && in_array($to->kind, ['person', 'agent'], true) && is_string($to->name)) {
            $same = $task !== null && $task->assignee_kind === $to->kind;
            $set += ['assignee_kind' => $to->kind, 'assignee_id' => $same ? $task->assignee_id : null, 'assignee_name' => mb_substr($to->name, 0, 120)];
            unset($extra->assignee);
        }
        foreach (self::KEYS as $key) {
            unset($extra->{$key});
        }
        $set['work'] = self::encode((object) ['keys' => array_keys((array) $item), 'nulls' => $nulls, 'sources' => $item->sources ?? [], 'evidence' => $item->evidence ?? [], 'extra' => $extra]);

        return $set + ['due_at' => $task?->due_at, 'assignee_kind' => $task?->assignee_kind, 'assignee_id' => $task?->assignee_id, 'assignee_name' => $task?->assignee_name];
    }

    /**
     * The history of a task after an import: the lines of the file in their order, then the lines
     * written here that the file does not hold. A line of the file that was written here keeps who wrote it.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(string $taskId, string $listId, array $fromFile, array $have, array $names): array
    {
        $known = [];
        foreach ($have as $h) {
            $known[self::hash($this->line($h, $names))][] = $h;
        }
        $out = [];
        $row = function (array $v) use (&$out, $taskId, $listId) {
            return $v + ['id' => (string) Str::uuid(), 'task_id' => $taskId, 'project_id' => $listId, 'seq' => count($out) + 1, 'on_date' => null, 'note' => null,
                'by_kind' => null, 'by_id' => null, 'by_name' => null, 'changes' => null, 'extra' => null, 'imported' => true, 'created_at' => now()];
        };
        $again = fn (object $h) => $row(array_diff_key((array) $h, ['id' => 1, 'task_id' => 1, 'project_id' => 1, 'seq' => 1]));
        foreach ($fromFile as $line) {
            $match = self::hash($line);
            if (($known[$match] ?? []) !== []) {
                $out[] = $again(array_shift($known[$match]));

                continue;
            }
            $extra = clone $line;
            unset($extra->date, $extra->note);
            $by = $line->by ?? null;
            $named = $by instanceof stdClass && in_array($by->kind ?? null, ['person', 'agent'], true) && is_string($by->name ?? null);
            $out[] = $row(['on_date' => $line->date, 'note' => $line->note, 'extra' => (array) $extra === [] ? null : self::encode($extra)]
                + ($named ? ['by_kind' => $by->kind, 'by_name' => mb_substr($by->name, 0, 120)] : []));
        }
        foreach ($have as $h) {
            $left = $known[self::hash($this->line($h, $names))] ?? [];
            if (! $h->imported && in_array($h->id, array_map(fn ($l) => $l->id, $left), true)) {
                $out[] = $again($h);
            }
        }

        return $out;
    }

    // ── Writing the file ─────────────────────────────────────────────────────────────────────

    /** The whole list as a file. An imported list that nobody changed gives the same bytes back. */
    public function export(object $list): string
    {
        $tasks = DB::table('personal_tasks')->where('project_id', $list->id)->whereNull('deleted_at')
            ->orderByRaw('position is null, position')->orderBy('created_at')->orderBy('id')->get()->all();
        $items = $this->items($list, $tasks);
        $kept = json_decode((string) ($list->file_head ?? ''), false);
        $head = ($kept->head ?? null) instanceof stdClass ? $kept->head : (object) ['asOf' => now()->format('Y-m-d'), 'phases' => null, 'items' => null];
        if (property_exists($head, 'phases') || ($list->sections ?? null) !== null) {
            $head->phases = json_decode((string) ($list->sections ?? '[]'), false) ?: [];
        }
        // The date of the file moves with the newest change made here.
        $newest = DB::table('task_history')->where('project_id', $list->id)->where('imported', false)->max('on_date');
        if (is_string($head->asOf ?? null) && $newest !== null && (string) $newest > $head->asOf) {
            $head->asOf = (string) $newest;
        }
        $head->items = array_values(array_filter(array_map(fn ($t) => $items[(string) $t->id] ?? null, $tasks)));

        // One space for each level, as the file has it. Only the spaces that open a line are touched: a text never holds a line break.
        return preg_replace_callback('/^(?: {4})+/m', fn ($m) => str_repeat(' ', intdiv(strlen($m[0]), 4)), self::encode($head, JSON_PRETTY_PRINT))."\n";
    }

    /**
     * Tasks as rows of the file, by the id of the task. Read in pieces.
     *
     * @param  list<object>  $tasks
     * @return array<string, stdClass>
     */
    private function items(object $list, array $tasks): array
    {
        $out = [];
        $book = app(TaskBook::class);
        foreach (array_chunk($tasks, 500) as $part) {
            $ids = array_map(fn ($t) => (string) $t->id, $part);
            $waits = DB::table('task_dependencies as d')->leftJoin('personal_tasks as n', 'n.id', '=', 'd.needs_id')->whereIn('d.task_id', $ids)
                ->orderBy('d.place')->get(['d.task_id', 'd.needs_number', 'n.number'])->groupBy('task_id');
            $history = DB::table('task_history')->whereIn('task_id', $ids)->orderBy('seq')->get()->groupBy('task_id');
            $names = $book->names([...array_column($part, 'assignee_id'), ...$history->flatten(1)->pluck('by_id')->all()]);
            foreach ($part as $t) {
                $out[(string) $t->id] = $this->item($t, $list, $waits->get($t->id, collect())->map(fn ($w) => $w->number ?? $w->needs_number)->filter()->values()->all(),
                    $history->get($t->id, collect())->all(), $names);
            }
        }

        return $out;
    }

    private function item(object $t, object $list, array $waits, array $history, array $names): stdClass
    {
        $work = json_decode((string) ($t->work ?? ''), false) ?: new stdClass;
        $nulls = (array) ($work->nulls ?? []);
        $text = fn (string $key, ?string $v) => $v ?? (in_array($key, $nulls, true) || $key === 'blocker' ? null : '');
        $value = ['id' => $t->number ?? (string) $t->id, 'order' => $t->sort_order === null ? null : (int) $t->sort_order, 'status' => TaskBook::stateOf($t, $list),
            'depends_on' => $waits, 'sources' => $work->sources ?? [], 'evidence' => $work->evidence ?? [], 'history' => array_map(fn ($h) => $this->line($h, $names), $history)];
        foreach (self::TEXTS as $key => [$column]) {
            $value[$key] = $text($key, $t->{$column});
        }
        $value += (array) ($work->extra ?? []);
        if ($t->due_at !== null) {
            $value['due_at'] = Carbon::parse((string) $t->due_at)->utc()->format('Y-m-d\TH:i:s\Z');
        }
        if ((int) $t->priority !== 3) {
            $value['priority'] = (int) $t->priority;
        }
        if ($t->assignee_kind !== null) {
            $value['assignee'] = (object) ['kind' => $t->assignee_kind, 'name' => $this->nameOf($t->assignee_kind, $t->assignee_id, $t->assignee_name, $names)];
        }
        $out = new stdClass;
        $keys = $work->keys ?? null;
        foreach ($keys ?? self::KEYS as $key) {
            // A part of the row that was taken away here (a due date) leaves the row; a key of the file with no value stays as null.
            if (array_key_exists($key, $value)) {
                $out->{$key} = $value[$key];
            } elseif (in_array($key, ['due_at', 'priority', 'assignee'], true)) {
                $key === 'priority' ? $out->priority = 3 : $out->{$key} = null;
            }
        }
        foreach ($value as $key => $v) {
            // A key the row of the file did not have is added only when it says something.
            if (! property_exists($out, $key) && ($v !== null && $v !== '' && $v !== [])) {
                $out->{$key} = $v;
            }
        }

        return $out;
    }

    /** One line of history as the file writes it. The file is in English, whoever exports it. */
    private function line(object $h, array $names): stdClass
    {
        if ($h->imported) {
            return (object) (['date' => $h->on_date, 'note' => (string) $h->note] + (array) (json_decode((string) $h->extra, false) ?: []));
        }
        $note = trim(implode(' ', array_filter([self::sentence(TaskBook::json($h->changes), 'en'), (string) $h->note])));

        return (object) ['date' => $h->on_date, 'note' => $note, 'by' => (object) array_filter(['kind' => $h->by_kind, 'name' => $this->nameOf((string) $h->by_kind, $h->by_id, $h->by_name, $names),
            'for' => $h->by_kind === 'agent' ? ($names[(string) $h->by_id] ?? null) : null])];
    }

    private function nameOf(string $kind, ?string $id, ?string $name, array $names): string
    {
        return $kind === 'agent' ? (string) $name : (string) ($names[(string) $id] ?? $name ?? '');
    }

    /** What a change did, in one or more short sentences. */
    public static function sentence(array $changes, ?string $locale = null): string
    {
        $field = [
            'title' => __('Title', [], $locale), 'section' => __('Section', [], $locale), 'kind' => __('Kind', [], $locale), 'blocker' => __('Blocker', [], $locale),
            'priority' => __('Priority', [], $locale), 'sort_order' => __('Order', [], $locale), 'state' => __('Status', [], $locale), 'due_at' => __('Due', [], $locale),
            'assignee' => __('Given to', [], $locale), 'depends_on' => __('Waits on', [], $locale), 'list' => __('List', [], $locale), 'notes' => __('Details', [], $locale),
            'done_when' => __('Done when', [], $locale), 'sources' => __('Sources', [], $locale),
        ];
        $none = __('nothing', [], $locale);

        return implode(' ', array_map(fn ($c) => match (true) {
            $c['f'] === 'added' => __('Added.', [], $locale), $c['f'] === 'removed' => __('Removed.', [], $locale),
            ! array_key_exists('to', $c) => __(':field changed.', ['field' => $field[$c['f']] ?? $c['f']], $locale),
            default => __(':field: :from to :to.', ['field' => $field[$c['f']] ?? $c['f'], 'from' => $c['from'] !== '' ? $c['from'] : $none, 'to' => $c['to'] !== '' ? $c['to'] : $none], $locale),
        }, $changes));
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    private static function encode(mixed $value, int $more = 0): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR | $more);
    }

    /** A hash of a value that does not depend on the order of its keys. */
    private static function hash(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort): mixed {
            if ($v instanceof stdClass) {
                $a = (array) $v;
                ksort($a, SORT_STRING);

                return (object) array_map($sort, $a);
            }

            return is_array($v) ? array_map($sort, $v) : $v;
        };

        return hash('sha256', self::encode($sort($value)));
    }
}
