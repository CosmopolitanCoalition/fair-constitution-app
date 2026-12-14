<?php

namespace App\Services\Routines;

use App\Domain\Organizations\StaffTask;
use App\Models\User;
use App\Services\Household\HouseholdKit;
use App\Services\Household\Households;
use App\Services\Organizations\OrgDelegationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0755 - who owns a routine, and who may change and start it.
 *
 * A person's routine: only that person. A household's routine: the household's own rule for its
 * acts decides (HouseholdKit::refusal): under "the head decides" only a head, otherwise a head or
 * an adult who is not a minor. An organization's routine: its agent, or a person who holds the
 * organization's profile grant (OrgDelegationService::mayPerform).
 *
 * A routine of a household or an organization runs as the person who starts it, with that
 * person's own rights. A run by the clock or by a hook runs as the person who saved it last, and
 * only while that person still may change it. A household's own tool switches apply to its routines.
 */
final class RoutineOwners
{
    public const KINDS = ['person', 'household', 'organization'];

    /** The most households or organizations one person's list reads. */
    private const MAX_BODIES = 50;

    /** The owner kind of a stored routine. A routine from before owners existed is a person's. */
    public static function kindOf(object $routine): string
    {
        $kind = (string) ($routine->owner_kind ?? 'person');

        return in_array($kind, self::KINDS, true) ? $kind : 'person';
    }

    /** The household whose switches apply to the routine's tool steps, or null. */
    public static function householdOf(object $routine): ?string
    {
        return self::kindOf($routine) === 'household' && ! empty($routine->owner_id) ? (string) $routine->owner_id : null;
    }

    /** May this person change, remove and start this routine? */
    public function may(string $userId, object $routine): bool
    {
        $kind = self::kindOf($routine);
        if ($kind === 'person') {
            return (string) $routine->user_id === $userId;
        }

        return $this->mayForBody($userId, $kind, (string) ($routine->owner_id ?? ''));
    }

    /** May this person make and change routines for this household or organization? */
    public function mayForBody(string $userId, string $kind, string $ownerId): bool
    {
        if ($ownerId === '') {
            return false;
        }
        try {
            if ($kind === 'household') {
                return app(HouseholdKit::class)->refusal($userId, $ownerId, 'routines', 'no') === null;
            }
            if ($kind === 'organization') {
                $user = User::query()->find($userId);

                return $user !== null && app(OrgDelegationService::class)->mayPerform($ownerId, $user, StaffTask::PROFILE);
            }
        } catch (\Throwable) {
            // A body whose tables this node lacks gives no right.
        }

        return false;
    }

    /** May this person read this routine? A person's routine is private. A body's routine is read by its members. */
    public function mayRead(string $userId, object $routine): bool
    {
        if ($this->may($userId, $routine)) {
            return true;
        }
        $kind = self::kindOf($routine);

        return $kind !== 'person' && in_array((string) ($routine->owner_id ?? ''), $this->bodies($userId)[$kind] ?? [], true);
    }

    /**
     * The households and organizations whose routines this person reads, by kind, with names.
     *
     * @return array{household: list<string>, organization: list<string>, names: array<string, string>}
     */
    public function bodies(string $userId): array
    {
        $out = ['household' => [], 'organization' => [], 'names' => []];
        try {
            if (Schema::hasTable('household_members')) {
                $out['household'] = array_slice(app(Households::class)->ids($userId), 0, self::MAX_BODIES);
                if ($out['household'] !== []) {
                    $out['names'] += DB::table('households')->whereIn('id', $out['household'])->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
                }
            }
            if (Schema::hasTable('organizations')) {
                $ids = DB::table('organizations')->where('agent_user_id', $userId)->whereNull('deleted_at')->limit(self::MAX_BODIES)->pluck('id')->map(fn ($v) => (string) $v)->all();
                if (Schema::hasTable('org_staff_grants')) {
                    $ids = array_merge($ids, DB::table('org_staff_grants')->where('grantee_user_id', $userId)->where('task', StaffTask::PROFILE)
                        ->where('status', 'active')->whereNull('deleted_at')->limit(self::MAX_BODIES)->pluck('organization_id')->map(fn ($v) => (string) $v)->all());
                }
                $out['organization'] = array_values(array_unique($ids));
                if ($out['organization'] !== []) {
                    $out['names'] += DB::table('organizations')->whereIn('id', $out['organization'])->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
                }
            }
        } catch (\Throwable) {
            // A node without these tables has no bodies to list.
        }

        return $out;
    }
}
