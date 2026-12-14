<?php

namespace App\Services\OwnSync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane home-shares (W-0723): the two stores of a person that the person's own nodes keep in step,
 * the calendar and the task list, and how one item of each is read, checked and written.
 *
 * An item has the same id on every node of the person. That id is the item's stable id, so an
 * item that travels to another node and back is never doubled.
 *
 * Only the person's own items take part: the person's own calendars and task lists, never a
 * household's or an organization's, and never an item copied from an outside account (that
 * account has its own copy on each node). The calendar or task list an item sits in is not sent:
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
    ];

    /** @var array<string, bool> */
    private array $columns = [];

    /** True when this node has the table of the store. */
    public function has(string $store): bool
    {
        $def = self::STORES[$store] ?? null;

        return $def !== null && Schema::hasTable($def['table']);
    }

    /** The values of one stored row, in the one form. */
    public function values(string $store, object $row): array
    {
        $out = [];
        foreach (self::STORES[$store]['fields'] as $field => [$type]) {
            $raw = $field === 'deleted' ? ($row->deleted_at ?? null) !== null : ($row->{$field} ?? null);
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
        $row['updated_at'] = now();
        DB::table(self::STORES[$store]['table'])->where('id', $itemId)->update($row);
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
        $row = $this->columnsFor($store, $values) + ['id' => $itemId, 'user_id' => $ownerId, 'created_at' => now(), 'updated_at' => now()];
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

    /** The items of the person that this sync may read and write: own, not from an outside account, not in a shared list. */
    private function scoped(string $store, string $ownerId)
    {
        $def = self::STORES[$store];
        [$column, $parent] = $def['container'];
        $q = DB::table($def['table'])->where('user_id', $ownerId);
        if ($this->column($def['table'], 'external_source')) {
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
