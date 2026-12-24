<?php

namespace App\Services\Judiciary;

use App\Models\Judiciary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chain of courts (W-0707, court chain lane). Each court names the court
 * of its nearest ancestor jurisdiction that has a seated court, in
 * judiciaries.parent_judiciary_id. Appeals go up this chain (F-IND-027).
 *
 * How the parent court is found: start at the court's jurisdiction, step to
 * its parent jurisdiction, and read that jurisdiction's court. A court counts
 * when it is seated (appointed or elected, Judiciary::OPERATING_STATUSES).
 * Each step is two single-row reads on indexed columns. The walk stops after
 * MAX_STEPS steps. It never scans the tree.
 *
 * When the link is written:
 *   - when a court is created (F-LEG-017), its own link;
 *   - when a court is seated, its own link and the links of nearby courts
 *     that now have a nearer parent (a bounded batch);
 *   - when a court is dissolved, the links of the courts that named it
 *     (a bounded batch);
 *   - everything else: the courts:link-parents command, in bounded batches.
 *
 * Each instance keeps a small memory of answers per jurisdiction, so a batch
 * of sibling courts reads each ancestor once. Make a new instance per batch
 * or request (app(CourtChain::class) does that).
 */
class CourtChain
{
    /** The deepest jurisdiction tree is far below this many levels. */
    public const MAX_STEPS = 32;

    /** Memory of answers per jurisdiction is cleared above this many entries. */
    private const MEMO_LIMIT = 20000;

    /** @var array<string, ?string> jurisdiction id => nearest seated court id at or above it */
    private array $seatedAtOrAbove = [];

    /** @var array<string, ?string> jurisdiction id => parent jurisdiction id */
    private array $parentOf = [];

    /** Whether the tables this needs are present (a test fixture may lack them). */
    public function available(): bool
    {
        return Schema::hasTable('judiciaries')
            && Schema::hasColumn('judiciaries', 'parent_judiciary_id')
            && Schema::hasTable('jurisdictions')
            && Schema::hasColumn('jurisdictions', 'parent_id');
    }

    /** The id of the court appeals from $court go to, found by walking up. */
    public function parentCourtIdFor(Judiciary $court): ?string
    {
        $parentJurisdiction = $this->parentJurisdiction((string) $court->jurisdiction_id);

        if ($parentJurisdiction === null) {
            return null;
        }

        $found = $this->seatedCourtAtOrAbove($parentJurisdiction);

        return $found !== null && $found !== (string) $court->id ? $found : null;
    }

    /**
     * Store the court's parent link. Returns true when the stored value changed.
     */
    public function link(Judiciary $court): bool
    {
        $parentId = $this->parentCourtIdFor($court);
        $stored = $court->parent_judiciary_id !== null ? (string) $court->parent_judiciary_id : null;

        if ($parentId === $stored) {
            return false;
        }

        // A direct write keeps the court's own updated_at unchanged: the link
        // is derived from the tree, not an act on the court.
        DB::table('judiciaries')->where('id', (string) $court->id)->update(['parent_judiciary_id' => $parentId]);
        $court->setAttribute('parent_judiciary_id', $parentId);
        $court->syncOriginalAttribute('parent_judiciary_id');
        $court->unsetRelation('parentJudiciary');

        return true;
    }

    /**
     * The court that hears an appeal from $court: the stored parent when it is
     * seated, else the nearest seated court found by walking up (and the link
     * is stored). Null when there is no seated court above.
     */
    public function appellateCourt(Judiciary $court): ?Judiciary
    {
        if ($court->parent_judiciary_id !== null) {
            $stored = Judiciary::query()->find((string) $court->parent_judiciary_id);

            if ($stored !== null && in_array((string) $stored->status, Judiciary::OPERATING_STATUSES, true)) {
                return $stored;
            }
        }

        if (! $this->available()) {
            return null;
        }

        $this->link($court);

        return $court->parent_judiciary_id !== null
            ? Judiciary::query()->find((string) $court->parent_judiciary_id)
            : null;
    }

    /**
     * A court was seated. Link it, then relink up to $limit nearby courts that
     * may now have it as their nearest parent: courts that named its own parent
     * court, and courts in its direct child jurisdictions with no link yet.
     * Returns the number of links changed. The command covers the rest.
     */
    public function onCourtSeated(Judiciary $court, ?int $limit = null): int
    {
        if (! $this->available()) {
            return 0;
        }

        $limit ??= self::inlineLimit();
        $this->forget();
        $changed = $this->link($court) ? 1 : 0;
        $candidates = collect();

        if ($court->parent_judiciary_id !== null) {
            $candidates = $candidates->merge(
                Judiciary::query()
                    ->where('parent_judiciary_id', (string) $court->parent_judiciary_id)
                    ->where('id', '!=', (string) $court->id)
                    ->orderBy('id')
                    ->limit($limit)
                    ->get()
            );
        }

        $room = $limit - $candidates->count();

        if ($room > 0) {
            $candidates = $candidates->merge(
                Judiciary::query()
                    ->whereNull('parent_judiciary_id')
                    ->where('id', '!=', (string) $court->id)
                    ->whereIn('jurisdiction_id', DB::table('jurisdictions')->select('id')->where('parent_id', (string) $court->jurisdiction_id))
                    ->orderBy('id')
                    ->limit($room)
                    ->get()
            );
        }

        foreach ($candidates as $candidate) {
            $changed += $this->link($candidate) ? 1 : 0;
        }

        return $changed;
    }

    /**
     * A court was dissolved. Relink up to $limit courts that named it; each
     * moves to the next seated court above. Returns the number changed.
     */
    public function onCourtDissolved(Judiciary $court, ?int $limit = null): int
    {
        if (! $this->available()) {
            return 0;
        }

        $limit ??= self::inlineLimit();
        $this->forget();
        $changed = 0;

        $children = Judiciary::query()
            ->where('parent_judiciary_id', (string) $court->id)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($children as $child) {
            $changed += $this->link($child) ? 1 : 0;
        }

        return $changed;
    }

    /**
     * The court page block: where appeals go, and one page of the courts whose
     * appeals come here. Reads one row for the parent and at most $perPage + 1
     * rows for the children (indexed on parent_judiciary_id). No count query.
     *
     * @return array<string, mixed>
     */
    public function pageProps(Judiciary $court, int $page = 1, int $perPage = 20): array
    {
        $page = max(1, $page);
        $parent = $court->parent_judiciary_id !== null
            ? Judiciary::query()->with('jurisdiction:id,name')->find((string) $court->parent_judiciary_id)
            : null;

        $children = Judiciary::query()
            ->with('jurisdiction:id,name')
            ->where('parent_judiciary_id', (string) $court->id)
            ->orderBy('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage + 1)
            ->get();

        $hasMore = $children->count() > $perPage;

        return [
            'goes_to' => $parent !== null ? $this->courtRow($parent) : null,
            'comes_from' => $children->take($perPage)->map(fn (Judiciary $c) => $this->courtRow($c))->values()->all(),
            'page' => $page,
            'has_more' => $hasMore,
            'has_previous' => $page > 1,
        ];
    }

    /** @return array{id:string, name:string, jurisdiction:?string, status:string, seated:bool, href:string} */
    private function courtRow(Judiciary $court): array
    {
        $jurisdictionName = $court->jurisdiction?->name;

        return [
            'id' => (string) $court->id,
            'name' => (string) ($court->court_name ?? ($jurisdictionName !== null ? __(':name court', ['name' => $jurisdictionName]) : __('Court'))),
            'jurisdiction' => $jurisdictionName,
            'status' => (string) $court->status,
            'seated' => in_array((string) $court->status, Judiciary::OPERATING_STATUSES, true),
            'href' => '/judiciaries/'.$court->id,
        ];
    }

    /** How many links a create, seat or dissolve fixes at once; the command does the rest. */
    public static function inlineLimit(): int
    {
        return max(1, (int) config('cga.court_chain_inline_limit', 200));
    }

    /** Clear the memory of answers (after a court changes state). */
    public function forget(): void
    {
        $this->seatedAtOrAbove = [];
        $this->parentOf = [];
    }

    private function parentJurisdiction(string $jurisdictionId): ?string
    {
        if (array_key_exists($jurisdictionId, $this->parentOf)) {
            return $this->parentOf[$jurisdictionId];
        }

        $parent = DB::table('jurisdictions')->where('id', $jurisdictionId)->value('parent_id');
        $parent = $parent !== null ? (string) $parent : null;
        $this->remember($this->parentOf, $jurisdictionId, $parent);

        return $parent;
    }

    /** The nearest seated court at or above a jurisdiction, by a bounded walk. */
    private function seatedCourtAtOrAbove(string $jurisdictionId): ?string
    {
        $visited = [];
        $current = $jurisdictionId;
        $found = null;

        for ($step = 0; $step < self::MAX_STEPS && $current !== null; $step++) {
            if (array_key_exists($current, $this->seatedAtOrAbove)) {
                $found = $this->seatedAtOrAbove[$current];
                break;
            }

            $visited[] = $current;

            $court = Judiciary::query()->general()
                ->where('jurisdiction_id', $current)
                ->whereIn('status', Judiciary::OPERATING_STATUSES)
                ->orderBy('id')
                ->value('id');

            if ($court !== null) {
                $found = (string) $court;
                break;
            }

            $current = $this->parentJurisdiction($current);
        }

        foreach ($visited as $jurisdiction) {
            $this->remember($this->seatedAtOrAbove, $jurisdiction, $found);
        }

        return $found;
    }

    /** @param  array<string, ?string>  $memo */
    private function remember(array &$memo, string $key, ?string $value): void
    {
        if (count($memo) >= self::MEMO_LIMIT) {
            $memo = [];
        }

        $memo[$key] = $value;
    }
}
