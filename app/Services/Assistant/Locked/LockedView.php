<?php

namespace App\Services\Assistant\Locked;

use App\Contracts\LockedItems;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * W-0608 - what one tool call knows about the person's locked area. The permission check
 * (AssistantAccess) makes it and puts it on the permit. A tool handler uses it in its query, so a
 * locked item is never read while the area is closed.
 *
 * The list of locked ids is read once, on first use, by the person's id.
 */
final class LockedView
{
    /** @var array<string, list<string>>|null */
    private ?array $byKind = null;

    private bool $loaded = false;

    public function __construct(
        private readonly ?LockedItems $items,
        public readonly ?string $userId,
        public readonly bool $closed,
        private readonly ?LockedTurn $turn = null,
    ) {}

    /** A view that reads nothing that could be locked. Used when the lock cannot be asked. */
    public static function sealed(?string $userId): self
    {
        return new self(null, $userId, true);
    }

    /** True when the locked ids are not known. While the area is closed, nothing that could be locked is read. */
    public function blind(): bool
    {
        return $this->load() === null;
    }

    /**
     * The locked ids of one kind.
     *
     * @return list<string>
     */
    public function ids(string $kind): array
    {
        return $this->load()[$kind] ?? [];
    }

    /** True when the area is closed and it holds an item of one of these kinds, or the ids are not known. */
    public function holds(string ...$kinds): bool
    {
        if (! $this->closed) {
            return false;
        }
        if ($this->blind()) {
            return true;
        }
        foreach ($kinds as $kind) {
            if ($this->ids($kind) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Leaves the locked rows of one kind out of a query while the area is closed. $column is the
     * column that holds the id: the row's own id, or the id of its calendar or task list.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public function apply($query, string $kind, string $column = 'id'): void
    {
        if (! $this->closed) {
            return;
        }
        if ($this->blind()) {
            $query->whereRaw('1 = 0');

            return;
        }
        // Only an id in the form of the row ids goes into the query. Another form matches no row of these tables.
        $ids = array_values(array_filter($this->ids($kind), fn ($id) => Str::isUuid($id)));
        if ($ids === []) {
            return;
        }
        if ($column === 'id') {
            $query->whereNotIn($column, $ids);

            return;
        }
        // A row with no calendar or list is kept. A plain "not in" would drop it.
        $query->where(fn ($w) => $w->whereNull($column)->orWhereNotIn($column, $ids));
    }

    /**
     * Tells the turn that these rows were read. When the area is open and one of them is locked,
     * the turn is marked, so it is not stored in words another screen can read back.
     *
     * @param  iterable<mixed>  $ids
     */
    public function saw(string $kind, iterable $ids): void
    {
        if ($this->closed || $this->turn === null) {
            return;
        }
        if ($this->blind()) {
            $this->turn->mark();

            return;
        }
        $locked = $this->ids($kind);
        if ($locked === []) {
            return;
        }
        foreach ($ids as $id) {
            if ($id !== null && in_array(strtolower((string) $id), $locked, true)) {
                $this->turn->mark();

                return;
            }
        }
    }

    /**
     * The rows a guest may be told: the rows that nobody locked. A guest has no account, so the
     * lock is asked about the rows themselves.
     *
     * @param  Collection<int, object>  $rows  each with an id
     * @return Collection<int, object>
     */
    public function strip(string $kind, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        if ($this->items === null) {
            return $rows->take(0);
        }
        $asked = $rows->map(fn ($r) => strtolower((string) ($r->id ?? '')))->all();
        // When the lock cannot be asked, every row is treated as locked.
        $locked = rescue(fn () => $this->items->among($kind, $asked), $asked, false);

        return $locked === [] ? $rows : $rows->reject(fn ($r) => in_array(strtolower((string) ($r->id ?? '')), $locked, true))->values();
    }

    /**
     * The rows a guest may be told, after the rows of a locked calendar or a locked task list are
     * left out. $holders gives the id of the calendar or the list of each row, by the row id.
     *
     * @param  Collection<int, object>  $rows  each with an id
     * @param  array<array-key, mixed>  $holders
     * @return Collection<int, object>
     */
    public function stripHeld(string $holderKind, Collection $rows, array $holders): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        if ($this->items === null) {
            return $rows->take(0);
        }
        $of = [];
        foreach ($holders as $rowId => $holderId) {
            if ($holderId !== null && $holderId !== '') {
                $of[strtolower((string) $rowId)] = strtolower((string) $holderId);
            }
        }
        if ($of === []) {
            return $rows;
        }
        $asked = array_values(array_unique($of));
        // When the lock cannot be asked, every calendar or list is treated as locked.
        $locked = rescue(fn () => $this->items->among($holderKind, $asked), $asked, false);

        return $locked === [] ? $rows : $rows->reject(fn ($r) => in_array($of[strtolower((string) ($r->id ?? ''))] ?? '', $locked, true))->values();
    }

    /** @return array<string, list<string>>|null */
    private function load(): ?array
    {
        if (! $this->loaded) {
            $this->loaded = true;
            $this->byKind = match (true) {
                $this->items === null => null,
                // A guest has no account and so no locked area of their own.
                $this->userId === null => [],
                default => rescue(fn () => $this->items->all((string) $this->userId), null, false),
            };
        }

        return $this->byKind;
    }
}
