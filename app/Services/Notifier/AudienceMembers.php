<?php

namespace App\Services\Notifier;

use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736): the people one signal reaches. The audiences are the ones DisplayAlerts uses:
 *
 *   person     the one person, when the account exists
 *   household  the active members of the household
 *   guests     the same members. The household's shared display also shows its guest alerts.
 *   node       the real people of this node, oldest first, up to the node_audience_max setting
 *
 * Nobody outside the audience is ever returned. The simulated people of a demo box are never read.
 */
class AudienceMembers
{
    public const KINDS = ['person', 'household', 'guests', 'node'];

    /** @return list<string> */
    public function of(string $kind, ?string $id): array
    {
        $max = max(1, (int) config('notifier.node_audience_max', 500));
        if ($kind === 'person') {
            return $id !== null && DB::table('users')->where('id', $id)->whereNull('deleted_at')->exists() ? [$id] : [];
        }
        if ($kind === 'household' || $kind === 'guests') {
            if ($id === null || ! Schema::hasTable('household_members')) {
                return [];
            }

            return DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')->whereNull('h.deleted_at')
                ->where('m.household_id', $id)->where('m.status', 'active')->orderBy('m.user_id')->limit($max)
                ->pluck('m.user_id')->map(fn ($v) => (string) $v)->all();
        }
        if ($kind === 'node') {
            return RealPeople::query()->orderBy('created_at')->orderBy('id')->limit($max)->pluck('id')->map(fn ($v) => (string) $v)->all();
        }

        return [];
    }
}
