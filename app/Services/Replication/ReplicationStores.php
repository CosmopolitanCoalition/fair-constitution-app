<?php

namespace App\Services\Replication;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The stores an owner can copy to another box, and how each is read in bounded parts (W-0505).
 *
 * A store is a short list of tables that belong to one owner: a person (rows with their user id)
 * or a household (rows with the household id, and the rows inside its shared calendars and task
 * lists). Rows are read by key in batches and packed as JSON lines until a part is full. The files
 * of a household are read from disk in pieces of one part each. No read here touches the users
 * table, and every read is bounded by one owner and one batch.
 */
class ReplicationStores
{
    public const OWNER_TYPES = ['person', 'household'];

    /**
     * Each table entry is [table], read by the owner column, or [table, parent table, key column],
     * read through the rows of the parent table that belong to the owner.
     */
    private const STORES = [
        'notes' => ['owner' => 'person', 'tables' => [['personal_notes']]],
        'calendar' => ['owner' => 'person', 'tables' => [['personal_calendars'], ['personal_events'], ['availability_rules']]],
        'tasks' => ['owner' => 'person', 'tables' => [['task_projects'], ['personal_tasks'],
            ['task_dependencies', 'personal_tasks', 'task_id'], ['task_history', 'personal_tasks', 'task_id']]],
        'contacts' => ['owner' => 'person', 'tables' => [['crm_contacts'], ['crm_notes'], ['crm_followups']]],
        'mail' => ['owner' => 'person', 'tables' => [['mail_messages'], ['mail_drafts']]],
        'household_shared' => ['owner' => 'household', 'tables' => [
            ['personal_calendars'], ['personal_events', 'personal_calendars', 'calendar_id'],
            ['task_projects'], ['personal_tasks', 'task_projects', 'project_id'],
            ['task_dependencies', 'task_projects', 'project_id'], ['task_history', 'task_projects', 'project_id'], ['personal_notes'],
        ]],
        'household_files' => ['owner' => 'household', 'tables' => [['household_files']], 'files' => true],
    ];

    private const OWNER_COLUMN = ['person' => 'user_id', 'household' => 'household_id'];

    /** @return list<string> the stores of this owner type that this box keeps */
    public function available(string $ownerType): array
    {
        $out = [];
        foreach (self::STORES as $store => $def) {
            if ($def['owner'] === $ownerType && $this->tables($store) !== []) {
                $out[] = $store;
            }
        }

        return $out;
    }

    public function ownerTypeOf(string $store): ?string
    {
        return self::STORES[$store]['owner'] ?? null;
    }

    /**
     * The parts of one store of one owner, in a fixed order. Each part is a unit name, a number
     * inside the unit, and the bytes. The same data gives the same parts.
     *
     * @return \Generator<int, array{unit: string, seq: int, plain: string}>
     */
    public function units(string $ownerType, string $ownerId, string $store, int $partBytes, int $batchRows): \Generator
    {
        $partBytes = max(1024, $partBytes);
        $batchRows = max(1, $batchRows);
        foreach ($this->tables($store) as $def) {
            yield from $this->tableUnits($def, self::OWNER_COLUMN[$ownerType], $ownerId, $partBytes, $batchRows);
        }
        if ((self::STORES[$store]['files'] ?? false) && $ownerType === 'household' && $this->has('household_files', 'household_id')) {
            yield from $this->fileUnits($ownerId, $partBytes, $batchRows);
        }
    }

    // Lane copies-restore: what a restore needs to know about a store.
    /**
     * The table entries of a store in the order they are written back: [table] for a table read
     * by the owner column, [table, parent table, key column] for a table read through its parent.
     *
     * @return list<array{0: string, 1?: string, 2?: string}>
     */
    public function restoreTables(string $store): array
    {
        return $this->tables($store);
    }

    /** The column that names the owner in a table of this owner type. */
    public function ownerColumn(string $ownerType): ?string
    {
        return self::OWNER_COLUMN[$ownerType] ?? null;
    }

    /** The table entries of a store that exist on this box with the columns the read needs. */
    private function tables(string $store): array
    {
        $def = self::STORES[$store] ?? null;
        if ($def === null) {
            return [];
        }
        $column = self::OWNER_COLUMN[$def['owner']];
        $out = [];
        foreach ($def['tables'] as $entry) {
            $ok = isset($entry[1])
                ? $this->has($entry[0], $entry[2]) && $this->has($entry[1], $column)
                : $this->has($entry[0], $column);
            if ($ok) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private function has(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, 'id') && Schema::hasColumn($table, $column);
    }

    /** One batch of rows of a table entry, after the given id, in id order. */
    private function rows(array $def, string $column, string $ownerId, ?string $after, int $limit): \Illuminate\Support\Collection
    {
        $q = DB::table($def[0]);
        if (isset($def[1])) {
            $parent = $def[1];
            $q->whereIn($def[2], fn ($s) => $s->select('id')->from($parent)->where($column, $ownerId));
        } else {
            $q->where($column, $ownerId);
        }
        if ($after !== null) {
            $q->where('id', '>', $after);
        }

        return $q->orderBy('id')->limit($limit)->get();
    }

    private function tableUnits(array $def, string $column, string $ownerId, int $partBytes, int $batchRows): \Generator
    {
        $buffer = '';
        $seq = 0;
        $after = null;
        do {
            $rows = $this->rows($def, $column, $ownerId, $after, $batchRows);
            foreach ($rows as $row) {
                $buffer .= json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                $after = (string) $row->id;
                if (strlen($buffer) >= $partBytes) {
                    yield ['unit' => $def[0], 'seq' => $seq++, 'plain' => $buffer];
                    $buffer = '';
                }
            }
        } while ($rows->count() === $batchRows);
        if ($buffer !== '') {
            yield ['unit' => $def[0], 'seq' => $seq, 'plain' => $buffer];
        }
    }

    /** The bytes of each file of the household, one part at a time. A file that is gone from the disk is left out. */
    private function fileUnits(string $householdId, int $partBytes, int $batchRows): \Generator
    {
        $disk = Storage::disk((string) config('household.files.disk', 'local'));
        $after = null;
        do {
            $rows = DB::table('household_files')->where('household_id', $householdId)->whereNull('deleted_at')
                ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit($batchRows)->get(['id', 'path']);
            foreach ($rows as $row) {
                $after = (string) $row->id;
                $stream = null;
                try {
                    $stream = $disk->readStream((string) $row->path);
                } catch (\Throwable) {
                    $stream = null;
                }
                if (! is_resource($stream)) {
                    continue;
                }
                try {
                    $seq = 0;
                    while (! feof($stream)) {
                        $piece = stream_get_contents($stream, $partBytes);
                        if ($piece === false || $piece === '') {
                            break;
                        }
                        yield ['unit' => 'file:'.$row->id, 'seq' => $seq++, 'plain' => $piece];
                    }
                } finally {
                    fclose($stream);
                }
            }
        } while ($rows->count() === $batchRows);
    }
}
