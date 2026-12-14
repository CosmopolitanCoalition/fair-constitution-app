<?php

namespace App\Services\Bodies;

use App\Services\Organizations\OrgAssets;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0624 (lane body-homes) - the menu entries of the bodies a person belongs to: one entry for
 * each household and one for each organization.
 *
 * The menu shows a small number of each. When the person has more, the menu shows a "more" link.
 * A person with no household gets one entry that starts one.
 *
 * Every page view reads the entries, so they are kept in the cache for each person. A change of
 * membership drops every kept answer: a listener on the database sees each write to a membership
 * table and moves the cache generation on. The next page view of each person reads the tables
 * again. Each read is bounded and uses the index on the person's id, so no read scans a large table.
 */
class BodyMenu
{
    /** The most entries of one kind the menu shows. */
    public const LIMIT = 5;

    /** How long one person's entries are kept when nothing changes. */
    private const KEEP_SECONDS = 600;

    private const GENERATION = 'bodies.menu.generation';

    /** The tables whose writes change who belongs to what, or the name of a body. */
    public const WATCHED = ['household_members', 'households', 'org_memberships', 'org_staff_grants', 'organizations'];

    /**
     * The connections that have a drop waiting for the commit of their open transaction, by name.
     *
     * @var array<string, bool>
     */
    private array $queued = [];

    /**
     * The entries for one person, from the cache when they are there.
     *
     * @return array{households: list<array{id: string, name: string}>, households_more: bool, organizations: list<array{id: string, name: string}>, organizations_more: bool, limit: int}
     */
    public function forPerson(string $userId): array
    {
        if (! Str::isUuid($userId)) {
            return $this->empty();
        }

        return Cache::remember($this->key($userId), self::KEEP_SECONDS, fn () => $this->build($userId));
    }

    /** Drops the kept entries of one person. */
    public function forget(string $userId): void
    {
        Cache::forget($this->key($userId));
    }

    /** Drops the kept entries of every person. The next page view of each person reads the tables again. */
    public function changed(): void
    {
        // add() makes the counter, kept with no end, when it is missing; increment() then moves it on.
        Cache::add(self::GENERATION, 0);
        Cache::increment(self::GENERATION);
    }

    /**
     * Called for every query the app runs. A write to a membership table drops the kept entries.
     * Outside a transaction each such write drops them once. Inside a transaction the first such
     * write drops them once, and they are dropped again after the commit, so an answer read before
     * the commit is never the one that stays. A long transaction costs two drops, however many rows it writes.
     */
    public function onQuery(QueryExecuted $event): void
    {
        // Only the first word is read in lower case, so a long bulk statement is not copied.
        $head = strtolower(substr(ltrim($event->sql), 0, 6));
        if ($head !== 'insert' && $head !== 'update' && $head !== 'delete') {
            return;
        }
        $hit = false;
        foreach (self::WATCHED as $table) {
            if (stripos($event->sql, $table) !== false) {
                $hit = true;
                break;
            }
        }
        if (! $hit) {
            return;
        }
        $name = (string) $event->connectionName;
        // A cache that cannot be reached never stops the write that was made.
        try {
            if ($event->connection->transactionLevel() < 1) {
                unset($this->queued[$name]);
                $this->changed();

                return;
            }
            if (isset($this->queued[$name])) {
                return;
            }
            $this->changed();
            // Set before the callback is given: with no transaction the manager counts, the callback runs at once and clears it.
            $this->queued[$name] = true;
            try {
                $event->connection->afterCommit(function () use ($name) {
                    unset($this->queued[$name]);
                    try {
                        $this->changed();
                    } catch (\Throwable) {
                        // The entries were dropped once already, before the commit.
                    }
                });
            } catch (\Throwable) {
                unset($this->queued[$name]);
                // No transaction manager on this connection. Every write of the transaction drops the entries.
            }
        } catch (\Throwable) {
            // The kept entries end on their own after KEEP_SECONDS.
        }
    }

    /**
     * A transaction on this connection was rolled back, or a new outermost one began. A drop that
     * waited for a commit is gone, so the next write queues a new one.
     */
    public function rolledBack(?string $connectionName = null): void
    {
        if ($connectionName === null) {
            $this->queued = [];

            return;
        }
        unset($this->queued[$connectionName]);
    }

    /** The cache key of one person under the current generation. */
    private function key(string $userId): string
    {
        return 'bodies.menu.'.(int) Cache::get(self::GENERATION, 0).'.'.$userId;
    }

    /** @return array<string, mixed> */
    private function empty(): array
    {
        return ['households' => [], 'households_more' => false, 'organizations' => [], 'organizations_more' => false, 'limit' => self::LIMIT];
    }

    /** Reads the entries from the tables. */
    private function build(string $userId): array
    {
        $out = $this->empty();
        if (Schema::hasTable('households') && Schema::hasTable('household_members')) {
            $rows = DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
                ->where('m.user_id', $userId)->where('m.status', 'active')->whereNull('h.deleted_at')
                ->orderBy('h.created_at')->orderBy('h.id')->limit(self::LIMIT + 1)->get(['h.id', 'h.name']);
            $out['households'] = $rows->take(self::LIMIT)->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name])->values()->all();
            $out['households_more'] = $rows->count() > self::LIMIT;
        }
        if (Schema::hasTable('organizations')) {
            // The same rule of belonging that decides who reads what an organization owns (W-0603).
            $ids = app(OrgAssets::class)->orgsOf($userId);
            if ($ids !== []) {
                $rows = DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->orderBy('id')->limit(self::LIMIT + 1)->get(['id', 'name']);
                $out['organizations'] = $rows->take(self::LIMIT)->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->values()->all();
                $out['organizations_more'] = count($ids) > self::LIMIT;
            }
        }

        return $out;
    }
}
