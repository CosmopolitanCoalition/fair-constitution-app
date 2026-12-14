<?php

namespace App\Support;

use App\Models\LegislatureMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lane exec-articles: the chambers in which a signed-in person holds a
 * current seat, keyed by the chamber's jurisdiction. A page uses it to show
 * an action button only to a member who may file it. It reads the person's
 * own seat rows only (a few rows), never a whole table.
 */
final class ViewerSeats
{
    /** @return array<string, string> jurisdiction_id => legislature_id */
    public static function byJurisdiction(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return DB::table('legislature_members as m')
            ->join('legislatures as l', 'l.id', '=', 'm.legislature_id')
            ->where('m.user_id', (string) $user->getKey())
            ->whereIn('m.status', LegislatureMember::CURRENT_STATUSES)
            ->whereNull('m.deleted_at')
            ->whereNull('l.deleted_at')
            ->limit(50)
            ->pluck('l.id', 'l.jurisdiction_id')
            ->mapWithKeys(fn ($legislatureId, $jurisdictionId) => [(string) $jurisdictionId => (string) $legislatureId])
            ->all();
    }
}
