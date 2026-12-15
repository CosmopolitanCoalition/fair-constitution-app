<?php

namespace App\Support;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * The grant form's applicant search (2027-01-09, the executive actions page).
 *
 * The page used to load the first 200 organizations of the planet sorted by
 * name. With no index on that sort, the statement timed out. This search reads
 * a bounded window instead:
 *
 *  1. A name PREFIX seek on the organizations name index
 *     (lower(name) COLLATE "C", id) WHERE deleted_at IS NULL, at most
 *     CANDIDATE_WINDOW rows. A user wildcard is matched literally.
 *  2. The candidates' places are walked up the parent chain one level per
 *     read, for the distinct places of the window only.
 *  3. A candidate is kept when its place is the executive's place, inside it,
 *     or above it. At most LIMIT rows are returned.
 *
 * A very common prefix can fill the window with organizations from other
 * places; the person then types more letters. No read grows with the size of
 * the register.
 */
final class GrantApplicantLookup
{
    /** The fewest characters a search takes. */
    public const MIN_CHARS = 2;

    /** The most rows one answer returns. */
    public const LIMIT = 20;

    /** The most name-index rows one search reads. */
    public const CANDIDATE_WINDOW = 200;

    /** The deepest parent chain walked (the place tree is far shallower). */
    private const MAX_DEPTH = 32;

    /**
     * @return list<array{id: string, name: string}>
     */
    public function search(string $placeId, string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < self::MIN_CHARS) {
            return [];
        }

        $nameKey = DB::getDriverName() === 'pgsql' ? 'lower(name) COLLATE "C"' : 'lower(name)';
        $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));

        $candidates = Organization::query()
            ->select(['id', 'name', 'jurisdiction_id', 'type', 'status'])
            ->selectRaw($nameKey.' as directory_name')
            ->whereRaw($nameKey." LIKE ? ESCAPE '!'", [$prefix.'%'])
            ->orderBy('directory_name')
            ->orderBy('id')
            ->limit(self::CANDIDATE_WINDOW)
            ->get()
            ->filter(fn (Organization $org) => $org->type !== Organization::TYPE_COMMON_GOOD_CORP
                && $org->status !== Organization::STATUS_DISSOLVED
                && $org->jurisdiction_id !== null);

        if ($candidates->isEmpty()) {
            return [];
        }

        $parents = $this->chains(array_merge(
            [$placeId],
            $candidates->pluck('jurisdiction_id')->map(fn ($id) => (string) $id)->unique()->values()->all(),
        ));
        $above = array_fill_keys($this->ancestry($placeId, $parents), true);

        $out = [];
        foreach ($candidates as $org) {
            $place = (string) $org->jurisdiction_id;
            $inside = in_array($placeId, $this->ancestry($place, $parents), true);
            if ($inside || isset($above[$place])) {
                $out[] = ['id' => (string) $org->id, 'name' => (string) $org->name];
                if (count($out) >= self::LIMIT) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Parent of every place on the chains above $ids, one read per level.
     *
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    private function chains(array $ids): array
    {
        $parents = [];
        $frontier = array_values(array_unique($ids));
        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier !== []; $depth++) {
            $next = [];
            foreach (DB::table('jurisdictions')->whereIn('id', $frontier)->get(['id', 'parent_id']) as $row) {
                $parent = $row->parent_id !== null ? (string) $row->parent_id : null;
                $parents[(string) $row->id] = $parent;
                if ($parent !== null && ! array_key_exists($parent, $parents)) {
                    $next[$parent] = true;
                }
            }
            foreach ($frontier as $id) {
                $parents[$id] ??= null;
            }
            $frontier = array_keys($next);
        }

        return $parents;
    }

    /**
     * The place itself and every place above it.
     *
     * @param  array<string, string|null>  $parents
     * @return list<string>
     */
    private function ancestry(string $id, array $parents): array
    {
        $out = [];
        for ($depth = 0; $depth <= self::MAX_DEPTH && $id !== null && ! in_array($id, $out, true); $depth++) {
            $out[] = $id;
            $id = $parents[$id] ?? null;
        }

        return $out;
    }
}
