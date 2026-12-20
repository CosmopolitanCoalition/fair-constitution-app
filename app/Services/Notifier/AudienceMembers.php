<?php

namespace App\Services\Notifier;

use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane notifier (W-0736): the people one signal reaches. The audiences are the ones DisplayAlerts uses:
 *
 *   person        the one person, when the account exists
 *   household     the active members of the household
 *   guests        the same members. The household's shared display also shows its guest alerts.
 *   node          the real people of this node, oldest first, up to the node_audience_max setting
 *   organization  the officers of the organization (lane notifier-join): its agent and the people
 *                 who hold an active staff grant of it
 *
 * Lane notifier-join: with $members "officers" a household reaches only its heads and adults who
 * are not marked as minors. An organization always reaches its officers.
 *
 * Nobody outside the audience is ever returned. The simulated people of a demo box are never read.
 */
class AudienceMembers
{
    public const KINDS = ['person', 'household', 'guests', 'node', 'organization', 'people'];

    /** The ways a body is narrowed: every member, or only the people who act for it. */
    public const MEMBERS = ['all', 'officers'];

    /**
     * Work row W-0918: the people a civic signal names (the members of a chamber, the parties of a case), as real
     * accounts that still exist. Read by id in bounded chunks, at most civic_audience_max.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function people(array $ids): array
    {
        $max = max(1, (int) config('notifier.civic_audience_max', 5000));
        $ids = array_slice(array_values(array_unique(array_filter(array_map('strval', $ids), fn ($v) => \Illuminate\Support\Str::isUuid($v)))), 0, $max);
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (RealPeople::query()->whereIn('id', $chunk)->orderBy('id')->pluck('id') as $v) {
                $out[] = (string) $v;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function of(string $kind, ?string $id, string $members = 'all'): array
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
                ->where('m.household_id', $id)->where('m.status', 'active')
                ->when($members === 'officers', fn ($q) => $q->whereIn('m.role', ['head', 'adult'])
                    ->when(Schema::hasColumn('household_members', 'is_minor'), fn ($w) => $w->where(fn ($x) => $x->whereNull('m.is_minor')->orWhere('m.is_minor', false))))
                ->orderBy('m.user_id')->limit($max)
                ->pluck('m.user_id')->map(fn ($v) => (string) $v)->all();
        }
        if ($kind === 'organization') {
            return $id === null ? [] : $this->officers($id, $max);
        }
        if ($kind === 'node') {
            return RealPeople::query()->orderBy('created_at')->orderBy('id')->limit($max)->pluck('id')->map(fn ($v) => (string) $v)->all();
        }

        return [];
    }

    /**
     * Lane notifier-join: the officers of one organization while it stands. The agent of the
     * organization, and each person with an active staff grant of it. Both reads are by the
     * organization's id and bounded.
     *
     * @return list<string>
     */
    private function officers(string $organizationId, int $max): array
    {
        if (! Schema::hasTable('organizations')) {
            return [];
        }
        $org = DB::table('organizations')->where('id', $organizationId)
            ->when(Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->when(Schema::hasColumn('organizations', 'status'), fn ($q) => $q->where('status', '!=', 'dissolved'))
            ->first();
        if ($org === null) {
            return [];
        }
        $ids = [];
        if (isset($org->agent_user_id) && $org->agent_user_id !== null) {
            $ids[] = (string) $org->agent_user_id;
        }
        if (Schema::hasTable('org_staff_grants')) {
            $grants = DB::table('org_staff_grants')->where('organization_id', $organizationId)->where('status', 'active')
                ->when(Schema::hasColumn('org_staff_grants', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                ->orderBy('grantee_user_id')->limit($max)->pluck('grantee_user_id')->map(fn ($v) => (string) $v)->all();
            $ids = array_merge($ids, $grants);
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        // Only accounts that still exist are reached.
        return DB::table('users')->whereIn('id', array_slice($ids, 0, $max))->whereNull('deleted_at')->orderBy('id')
            ->pluck('id')->map(fn ($v) => (string) $v)->all();
    }
}
