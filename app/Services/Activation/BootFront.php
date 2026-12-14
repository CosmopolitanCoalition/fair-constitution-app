<?php

namespace App\Services\Activation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

/**
 * Lane atlas-boot (W-0721) - opening a place that waits to boot moves its boot to the front.
 *
 * A subtree boot is a pile of rows in subtree_boot_items, one per place, claimed by lanes through
 * SubtreeBootService::claim(). When a person opens the page of a place whose row is pending, this
 * class stamps `boost_at` on that one row. A place boots only after its parent, so the pending
 * rows of its parents in the same pile get the same stamp. That is a handful of rows read and
 * written by key, never a reorder of the pile.
 *
 * The claim takes stamped rows first, oldest stamp first, then the usual order (depth, name).
 * A person cannot starve the queue: each person (or each address, for a visitor) may stamp
 * PER_MINUTE places a minute, and a place stamped earlier stays ahead of a place stamped later.
 *
 * The pile row is found by key: its root is the place itself or one of its parents, and the pile
 * has a unique (root_id, jurisdiction_id) index. No large table is scanned.
 */
class BootFront
{
    /** Places one person may move to the front in one minute. */
    public const PER_MINUTE = 6;

    /** The deepest chain of parents this class walks. Deeper than any map level. */
    private const MAX_DEPTH = 24;

    /** The schema check, read once per instance: a place page calls this class on every open. */
    private ?bool $ready = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                $this->ready = Schema::hasTable('subtree_boot_items') && Schema::hasColumn('subtree_boot_items', 'boost_at');
            } catch (\Throwable) {
                $this->ready = false;
            }
        }

        return $this->ready;
    }

    /**
     * Called when a person opens the page of a place. Moves a pending boot to the front, within
     * the per-person bound, and returns the state the page shows.
     *
     * @return array{state: string, raised: bool}
     */
    public function onOpen(string $jurisdictionId, string $actorKey): array
    {
        $chain = $this->parents($jurisdictionId);
        $row = $this->row($jurisdictionId, $chain);
        if ($row === null) {
            return ['state' => 'none', 'raised' => false];
        }
        if ($row->status !== 'pending') {
            return ['state' => self::stateOf($row), 'raised' => false];
        }
        if (! $this->ready()) {
            return ['state' => 'waiting', 'raised' => false];
        }
        if ($row->boost_at !== null) {
            // Already at the front. Opening the page again costs nothing.
            return ['state' => 'starting', 'raised' => false];
        }
        $key = 'atb-boot-front:'.$actorKey;
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            return ['state' => 'waiting', 'raised' => false];
        }
        RateLimiter::hit($key, 60);

        $now = now();
        DB::table('subtree_boot_items')
            ->where('root_id', $row->root_id)
            ->whereIn('jurisdiction_id', array_merge([$jurisdictionId], $chain))
            ->where('status', 'pending')
            ->whereNull('boost_at')
            ->update(['boost_at' => $now]);

        return ['state' => 'starting', 'raised' => true];
    }

    /**
     * The state the page shows, read without changing anything. The page polls this.
     *
     * @return array{state: string}
     */
    public function state(string $jurisdictionId): array
    {
        $row = $this->row($jurisdictionId, $this->parents($jurisdictionId));

        return ['state' => $row === null ? 'none' : self::stateOf($row)];
    }

    /** none | waiting | starting | ready | review */
    private static function stateOf(object $row): string
    {
        return match ((string) $row->status) {
            'done' => 'ready',
            'review' => 'review',
            'running' => 'starting',
            default => ($row->boost_at ?? null) !== null ? 'starting' : 'waiting',
        };
    }

    /**
     * The newest pile row of this place, under any root that is the place or one of its parents.
     *
     * @param  list<string>  $chain
     */
    private function row(string $jurisdictionId, array $chain): ?object
    {
        try {
            if (! Schema::hasTable('subtree_boot_items')) {
                return null;
            }
            $cols = ['root_id', 'status', 'created_at'];
            if ($this->ready()) {
                $cols[] = 'boost_at';
            }

            $row = DB::table('subtree_boot_items')
                ->whereIn('root_id', array_merge([$jurisdictionId], $chain))
                ->where('jurisdiction_id', $jurisdictionId)
                ->orderByDesc('created_at')
                ->first($cols);
        } catch (\Throwable) {
            return null;
        }
        if ($row !== null && ! property_exists($row, 'boost_at')) {
            $row->boost_at = null;
        }

        return $row;
    }

    /**
     * The ids of the place's parents, nearest first, read one row at a time by key.
     *
     * @return list<string>
     */
    private function parents(string $jurisdictionId): array
    {
        $out = [];
        $id = $jurisdictionId;
        for ($i = 0; $i < self::MAX_DEPTH; $i++) {
            try {
                $parent = DB::table('jurisdictions')->where('id', $id)->value('parent_id');
            } catch (\Throwable) {
                break;
            }
            if ($parent === null || in_array((string) $parent, $out, true) || (string) $parent === $jurisdictionId) {
                break;
            }
            $out[] = (string) $parent;
            $id = (string) $parent;
        }

        return $out;
    }
}
