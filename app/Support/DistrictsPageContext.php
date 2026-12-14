<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The place switcher context of the districts map page, read with column lists only
 * (lane districts-read, W-0670).
 *
 * JurisdictionContext::for() takes a Jurisdiction model. Loading that model, and the
 * parent chain its ancestors accessor walks, read every row in full, the geometry
 * included: a country page read the whole planet's shape to print a breadcrumb. This
 * class reads only id, name, slug, parent_id and adm_level, and returns the same array.
 */
final class DistrictsPageContext
{
    /** Deepest parent chain followed. The tree is far shallower; this only stops a loop. */
    private const MAX_HOPS = 64;

    /**
     * The same array JurisdictionContext::for(Jurisdiction::find($id)) returns, or null when
     * the place is missing or deleted.
     *
     * @return array{current: array{id:string,name:string,slug:string,admLevel:int}, chain: list<array{id:string,name:string,slug:string,admLevel:int}>, cosmicPrefix: string}|null
     */
    public static function forId(string $jurisdictionId): ?array
    {
        $row = self::row($jurisdictionId);
        if ($row === null) {
            return null;
        }

        $current = JurisdictionContext::chip($row);

        // The model's ancestors accessor follows the parent relation, which skips deleted
        // rows: a deleted parent ends the chain there. The same rule holds here.
        $ancestors = [];
        $parentId  = $row->parent_id;
        for ($hops = 0; $parentId !== null && $hops < self::MAX_HOPS; $hops++) {
            $parent = self::row((string) $parentId);
            if ($parent === null) {
                break;
            }
            array_unshift($ancestors, $parent);
            $parentId = $parent->parent_id;
        }

        $chain = [];
        foreach ($ancestors as $a) {
            $chip = JurisdictionContext::chip($a);
            if ($chip !== null) {
                $chain[] = $chip;
            }
        }
        $chain[] = $current;

        return [
            'current'      => $current,
            'chain'        => $chain,
            'cosmicPrefix' => JurisdictionContext::cosmicPrefix(),
        ];
    }

    private static function row(string $id): ?object
    {
        return DB::table('jurisdictions')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'slug', 'parent_id', 'adm_level']);
    }
}
