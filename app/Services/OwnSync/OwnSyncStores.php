<?php

namespace App\Services\OwnSync;

use App\Support\CredentialVault;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane home-shares (W-0723): the stores of a person that the person's own nodes keep in step,
 * the calendar and the task list, and (W-0517) what the assistant remembers about the person,
 * and how one item of each is read, checked and written.
 *
 * An item has the same id on every node of the person. That id is the item's stable id, so an
 * item that travels to another node and back is never doubled.
 *
 * Only the person's own items take part: the person's own calendars, task lists, notes and contacts,
 * never a household's or an organization's. An event or a contact copied from an outside account takes
 * part with the mark of that account: only the box where the person signed in there reads the account,
 * and every box shows the item (2026-12-30). When a second box signs in too, the mark finds the same
 * item, so it is never doubled. A task from outside stays on its box. The calendar or task list an item sits in is not sent:
 * the ids of those differ on each node. A new item lands in the person's own calendar or with no
 * task list.
 *
 * Every value is put in one form before it is compared: times as "Y-m-d H:i:s" in UTC, flags as
 * true or false, whole numbers as numbers. So two databases that print a time differently still
 * agree on the value.
 */
class OwnSyncStores
{
    /**
     * Each store: its table, the item kind of the change feed, the link scope it needs, and its
     * fields with their type. "deleted" stands for the deleted_at column.
     */
    public const STORES = [
        'calendar' => [
            'table' => 'personal_events', 'kind' => 'event', 'scope' => 'calendar', 'container' => ['calendar_id', 'personal_calendars'],
            'required' => ['title', 'starts_at', 'ends_at'],
            'fields' => [
                'title' => ['text', 200, false], 'starts_at' => ['time', 0, false], 'ends_at' => ['time', 0, false],
                'all_day' => ['flag', 0, false], 'location' => ['text', 200, true], 'notes' => ['text', 5000, true],
                'status' => ['pick', ['confirmed', 'tentative', 'cancelled'], false], 'deleted' => ['flag', 0, false],
                'external_source' => ['text', 24, true], 'external_id' => ['text', 200, true],
            ],
        ],
        'tasks' => [
            'table' => 'personal_tasks', 'kind' => 'task', 'scope' => 'datastore', 'container' => ['project_id', 'task_projects'],
            'required' => ['title'],
            'fields' => [
                'title' => ['text', 240, false], 'notes' => ['text', 5000, true], 'status' => ['pick', ['open', 'done', 'cancelled'], false],
                'priority' => ['number', [1, 5], false], 'due_at' => ['time', 0, true], 'remind_at' => ['time', 0, true],
                'completed_at' => ['time', 0, true], 'repeat_rule' => ['text', 60, true], 'deleted' => ['flag', 0, false],
            ],
        ],
        // The notes and the contacts of the person. "grant" names the consent that covers the store, when it is not its own name.
        'notes' => [
            'table' => 'personal_notes', 'kind' => 'note', 'scope' => 'datastore', 'container' => null, 'cards' => false, 'later' => true,
            'grant' => 'assistant_memory', 'required' => ['body'],
            'fields' => [
                'section' => ['pick', ['note', 'backlog', 'idea', 'scratch', 'decision'], false], 'title' => ['text', 200, true],
                'body' => ['text', 200000, false], 'pinned' => ['flag', 0, false], 'status' => ['pick', ['active', 'done', 'archived'], false],
                'deleted' => ['flag', 0, false],
            ],
        ],
        'contacts' => [
            'table' => 'crm_contacts', 'kind' => 'contact', 'scope' => 'datastore', 'container' => null, 'cards' => false, 'later' => true,
            'required' => ['name'],
            'fields' => [
                'name' => ['text', 160, false], 'organization' => ['text', 160, true], 'email' => ['text', 255, true], 'phone' => ['text', 40, true],
                'contact_class' => ['pick', ['standard', 'vip', 'blocked'], false], 'tags' => ['list', 4000, true], 'deleted' => ['flag', 0, false],
                'external_source' => ['text', 24, true], 'external_id' => ['text', 200, true],
            ],
        ],
        // W-0517: what the assistant remembers about the person. The text is sealed with the key of the
        // person on each node: it is opened to send and sealed again where it lands. "cards" false: a
        // field changed on both nodes is settled by a fixed rule, so no open text waits in a card.
        'assistant_memory' => [
            'table' => 'assistant_memories', 'kind' => 'memory', 'scope' => 'datastore', 'container' => null, 'cards' => false, 'later' => true,
            'required' => ['text'],
            'fields' => [
                'text' => ['text', 500, false], 'kind' => ['pick', ['preference', 'person', 'place', 'routine', 'fact'], false],
                'status' => ['pick', ['proposed', 'kept'], false], 'pinned' => ['flag', 0, false],
                'source' => ['pick', ['owner', 'assistant'], false], 'confidence' => ['number', [0, 100], false],
                'from_stores' => ['list', 4000, true], 'deleted' => ['flag', 0, false],
            ],
        ],
    ];

    /** The store whose text is sealed at rest. */
    public const SEALED = 'assistant_memory';

    /** @var array<string, bool> */
    private array $columns = [];

    /** True when this node has the table of the store. */
    public function has(string $store): bool
    {
        $def = self::STORES[$store] ?? null;
        if ($def === null || ! Schema::hasTable($def['table'])) {
            return false;
        }

        // The memories need the mark of a removed memory, from a later database update.
        return $store !== self::SEALED || $this->column($def['table'], 'deleted_at');
    }

    /** The values of one stored row, in the one form. */
    public function values(string $store, object $row): array
    {
        $out = [];
        foreach (self::STORES[$store]['fields'] as $field => [$type]) {
            $raw = $field === 'deleted' ? ($row->deleted_at ?? null) !== null : ($row->{$field} ?? null);
            if ($store === self::SEALED && $field === 'text') {
                // A removed memory has no text. A text that cannot be opened here is sent as nothing,
                // which the other node does not take, so its own text stays.
                $raw = ($row->deleted_at ?? null) !== null ? '' : rescue(fn () => CredentialVault::open($row), null, false);
            }
            $out[$field] = self::normal($type, $raw);
        }

        return $out;
    }

    /**
     * A received value checked against its field. Returns [true, value] when it is valid, or
     * [false, null] when it is not.
     *
     * @return array{0: bool, 1: mixed}
     */
    public function check(string $store, string $field, mixed $value): array
    {
        $def = self::STORES[$store]['fields'][$field] ?? null;
        if ($def === null) {
            return [false, null];
        }
        [$type, $limit, $nullable] = $def;
        if ($value === null) {
            return [$nullable, null];
        }

        return match ($type) {
            'text' => is_string($value) && mb_strlen($value) <= $limit && ! str_contains($value, "\0") ? [true, $value] : [false, null],
            // A JSON list kept as text.
            'list' => is_string($value) && strlen($value) <= $limit && is_array($list = json_decode($value, true)) && array_is_list($list) ? [true, $value] : [false, null],
            'flag' => is_bool($value) ? [true, $value] : [false, null],
            'pick' => is_string($value) && in_array($value, $limit, true) ? [true, $value] : [false, null],
            'number' => is_int($value) && $value >= $limit[0] && $value <= $limit[1] ? [true, $value] : [false, null],
            'time' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1 ? [true, self::normal('time', $value)] : [false, null],
            default => [false, null],
        };
    }

    /** One item of the person by its id, deleted or not, or null. Only items in the synced part count. */
    public function find(string $store, string $ownerId, string $itemId): ?object
    {
        if (! Str::isUuid($itemId)) {
            return null;
        }
        $row = $this->scoped($store, $ownerId)->where('id', $itemId)->first();

        return $row ?: null;
    }

    /** True when an item with this id exists on this node but is not one this sync may touch. */
    public function takenElsewhere(string $store, string $ownerId, string $itemId): bool
    {
        return DB::table(self::STORES[$store]['table'])->where('id', $itemId)->exists() && $this->find($store, $ownerId, $itemId) === null;
    }

    /**
     * The person's items changed after the cursor, oldest change first, at most $limit.
     * The cursor is "time|id" of the last item read before.
     *
     * @return list<object>
     */
    public function after(string $store, string $ownerId, ?string $cursor, int $limit): array
    {
        [$at, $id] = self::cursorParts($cursor);
        $q = $this->scoped($store, $ownerId);
        if ($at !== null) {
            $q->where(fn ($w) => $w->where('updated_at', '>', $at)->orWhere(fn ($x) => $x->where('updated_at', $at)->where('id', '>', $id)));
        }

        return $q->orderBy('updated_at')->orderBy('id')->limit(max(1, $limit))->get()->all();
    }

    /** The cursor after one row. */
    public static function cursorOf(object $row): string
    {
        return self::normal('time', $row->updated_at).'|'.$row->id;
    }

    /** @return array{0: ?string, 1: string} */
    public static function cursorParts(?string $cursor): array
    {
        if ($cursor === null || preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([0-9a-f-]{36})$/', $cursor, $m) !== 1) {
            return [null, ''];
        }

        return [$m[1], $m[2]];
    }

    /** A cursor some seconds before this one, before every item of that second. */
    public static function backoff(string $cursor, int $seconds): ?string
    {
        [$at] = self::cursorParts($cursor);
        if ($at === null) {
            return null;
        }

        return CarbonImmutable::parse($at, 'UTC')->subSeconds(max(0, $seconds))->format('Y-m-d H:i:s').'|00000000-0000-0000-0000-000000000000';
    }

    /** True when the text is a cursor of the right form. */
    public static function isCursor(mixed $cursor): bool
    {
        return is_string($cursor) && self::cursorParts($cursor)[0] !== null;
    }

    /**
     * Writes changed fields to an item that exists. The change time is set, so the item is sent to
     * the person's other nodes next time.
     */
    public function update(string $store, string $itemId, array $values): void
    {
        $row = $this->columnsFor($store, $values);
        if ($store === self::SEALED) {
            $kept = DB::table(self::STORES[$store]['table'])->where('id', $itemId)->first(['user_id', 'deleted_at']);
            if ($kept === null) {
                return;
            }
            $removed = array_key_exists('deleted', $values) ? (bool) $values['deleted'] : $kept->deleted_at !== null;
            $row = $this->sealed($row, (string) $kept->user_id, $itemId, $removed);
        }
        $row['updated_at'] = now();
        DB::table(self::STORES[$store]['table'])->where('id', $itemId)->update($row);
    }

    /**
     * The columns of a memory with its text sealed under the key of the person on this node.
     * A removed memory keeps no text, no source turn and no source store.
     */
    private function sealed(array $row, string $ownerId, string $itemId, bool $removed): array
    {
        $text = array_key_exists('text', $row) ? (string) $row['text'] : null;
        unset($row['text']);
        if ($removed) {
            $row = ['ciphertext' => '', 'wrapped_key' => '', 'from_stores' => null] + $row;
            if ($this->column('assistant_memories', 'source_turn')) {
                $row += ['source_turn' => null, 'source_turn_key' => null];
            }
        } elseif ($text !== null) {
            $row = CredentialVault::seal('user', $ownerId, $itemId, $text) + ['owner_type' => 'user', 'owner_id' => $ownerId] + $row;
        }

        return $row;
    }

    /**
     * Makes an item that came from another node of the person, with the same id. Returns false
     * when a required field is missing.
     */
    public function insert(string $store, string $ownerId, string $itemId, array $values): bool
    {
        $def = self::STORES[$store];
        foreach ($def['required'] as $field) {
            if (! array_key_exists($field, $values) || $values[$field] === null) {
                return false;
            }
        }
        // This box reads the same outside account itself, so it has this item under its own id.
        if (($values['external_source'] ?? null) !== null && DB::table($def['table'])->where('user_id', $ownerId)
            ->where('external_source', $values['external_source'])->where('external_id', $values['external_id'] ?? null)->exists()) {
            return false;
        }
        $row = $this->columnsFor($store, $values) + ['id' => $itemId, 'user_id' => $ownerId, 'created_at' => now(), 'updated_at' => now()];
        if ($store === self::SEALED) {
            $row = $this->sealed($row, $ownerId, $itemId, ! empty($values['deleted'])) + ['owner_type' => 'user', 'owner_id' => $ownerId, 'ciphertext' => '', 'wrapped_key' => ''];
        }
        if ($store === 'calendar') {
            $row['calendar_id'] = $this->ownCalendar($ownerId);
        }
        DB::table($def['table'])->insert($row);

        return true;
    }

    /** The columns for a set of field values. */
    private function columnsFor(string $store, array $values): array
    {
        $row = [];
        foreach ($values as $field => $value) {
            if (! isset(self::STORES[$store]['fields'][$field])) {
                continue;
            }
            if ($field === 'deleted') {
                $row['deleted_at'] = $value ? now() : null;
            } else {
                $row[$field] = $value;
            }
        }

        return $row;
    }

    /** The person's own calendar on this node. One is made the way the calendar page makes it when none exists. */
    private function ownCalendar(string $ownerId): string
    {
        $q = DB::table('personal_calendars')->where('user_id', $ownerId)->where('source', 'native');
        $this->ownOnly($q, 'personal_calendars');
        $id = $q->orderBy('created_at')->value('id');
        if ($id !== null) {
            return (string) $id;
        }
        $id = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $id, 'user_id' => $ownerId, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The items of the person that this sync may read and write: own, not in a shared list, and no outside task. */
    private function scoped(string $store, string $ownerId)
    {
        $def = self::STORES[$store];
        if ($def['container'] === null) {
            // A store with no lists: every row of the person takes part, but not a row a household or an organization owns.
            $q = DB::table($def['table'])->where('user_id', $ownerId);
            $this->ownOnly($q, $def['table']);

            return $q;
        }
        [$column, $parent] = $def['container'];
        $q = DB::table($def['table'])->where('user_id', $ownerId);
        if (! isset($def['fields']['external_source']) && $this->column($def['table'], 'external_source')) {
            $q->whereNull('external_source');
        }
        if ($this->column($def['table'], 'organization_id')) {
            $q->whereNull('organization_id');
        }
        $own = function ($s) use ($parent, $ownerId) {
            $s->select('id')->from($parent)->where('user_id', $ownerId);
            $this->ownOnly($s, $parent);
        };
        if ($store === 'calendar') {
            $q->whereIn($column, $own);
        } else {
            $q->where(fn ($w) => $w->whereNull($column)->orWhereIn($column, $own));
        }

        return $q;
    }

    /** Leaves out the lists a household or an organization owns. */
    private function ownOnly($q, string $table): void
    {
        foreach (['household_id', 'organization_id'] as $column) {
            if ($this->column($table, $column)) {
                $q->whereNull($column);
            }
        }
    }

    private function column(string $table, string $column): bool
    {
        return $this->columns[$table.'.'.$column] ??= Schema::hasColumn($table, $column);
    }

    /** One value in the one form. */
    public static function normal(string $type, mixed $raw): mixed
    {
        if ($raw === null) {
            return $type === 'flag' ? false : null;
        }

        return match ($type) {
            'flag' => (bool) $raw,
            'number' => (int) $raw,
            'list' => (string) $raw === '' ? null : (string) $raw,
            'time' => self::time($raw),
            default => (string) $raw,
        };
    }

    private static function time(mixed $raw): ?string
    {
        try {
            return CarbonImmutable::parse((string) $raw, 'UTC')->utc()->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
