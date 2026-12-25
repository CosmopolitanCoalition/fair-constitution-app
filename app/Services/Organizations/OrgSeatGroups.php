<?php

namespace App\Services\Organizations;

use App\Models\User;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1095: group accounts. One member of an organization holds a set of seats, pays the dues of
 * the seats, gives a seat to a person and takes it back.
 *
 * A given seat is an OFFER of membership to an email address (the same rule as an imported
 * member list, OrgMemberLevels): the person becomes a member only by accepting. A seat that is
 * taken back ends that membership (reason "removed") or withdraws the open offer, and the seat
 * is free again. The holder pays the dues of the organization for their own membership and for
 * each seat of the group (FundsTransfer, kind "dues"); a member on a seat pays none.
 */
class OrgSeatGroups
{
    /** The most seats one group holds. */
    public const MAX_SEATS = 50;

    private static bool $ready = false;

    /** Only a true answer is kept. */
    public function ready(): bool
    {
        if (self::$ready && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$ready = Schema::hasTable('org_seat_groups') && Schema::hasTable('org_seats')
            && Schema::hasColumn('org_memberships', 'seat_group_id') && Schema::hasColumn('org_member_offers', 'seat_group_id');
    }

    /**
     * The holder opens a group, or changes its number of seats. Only an active member holds a
     * group. A group is never made smaller than the seats that are given.
     */
    public function open(User $holder, string $orgId, int $seats, ?string $levelId = null): string
    {
        $this->need();
        if ($seats < 1 || $seats > self::MAX_SEATS) {
            throw new SiteRefused(trans_choice('{1} A group holds 1 to :max_seats seat.|[2,*] A group holds 1 to :max_seats seats.', self::MAX_SEATS, ['max_seats' => self::MAX_SEATS]));
        }
        $levels = app(OrgMemberLevels::class);
        if (! $levels->isMember((string) $holder->getKey(), $orgId)) {
            throw new SiteRefused(__('Only a member of the organization holds seats for others.'));
        }
        if ($this->seatOf((string) $holder->getKey(), $orgId) !== null) {
            throw new SiteRefused(__('Your own membership is on a seat of another member. You cannot hold seats.'));
        }
        if ($levelId !== null && $levels->levelName($orgId, $levelId) === null) {
            throw new SiteRefused(__('That level was not found.'));
        }
        $group = $this->groupOf((string) $holder->getKey(), $orgId);
        if ($group === null) {
            $id = (string) Str::uuid();
            DB::table('org_seat_groups')->insert(['id' => $id, 'organization_id' => $orgId, 'holder_user_id' => (string) $holder->getKey(),
                'level_id' => $levelId !== null ? strtolower($levelId) : null, 'seats' => $seats, 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        }
        if ($seats < $this->used((string) $group->id)) {
            throw new SiteRefused(__('Take seats back first: more seats are given than the new number.'));
        }
        DB::table('org_seat_groups')->where('id', $group->id)->update(['seats' => $seats, 'level_id' => $levelId !== null ? strtolower($levelId) : null, 'updated_at' => now()]);

        return (string) $group->id;
    }

    /** The holder gives a seat to the person with this email address. The person accepts it to become a member. */
    public function give(User $holder, string $orgId, string $email): string
    {
        $this->need();
        $group = $this->groupOf((string) $holder->getKey(), $orgId);
        if ($group === null) {
            throw new SiteRefused(__('You hold no seats in that organization.'));
        }
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new SiteRefused(__('Enter an email address like name@example.org.'));
        }
        $levels = app(OrgMemberLevels::class);
        if ($group->level_id !== null && $levels->isLocked((string) $group->level_id)) {
            throw new SiteRefused(__('The level of your seats is locked. It takes no new member.'));
        }
        $hash = OrgMemberLevels::hash($email);

        return DB::transaction(function () use ($holder, $orgId, $group, $email, $hash) {
            if ($this->used((string) $group->id) >= (int) $group->seats) {
                throw new SiteRefused(__('Every seat of your group is given. Take one back, or ask for more seats.'));
            }
            $offer = DB::table('org_member_offers')->where('organization_id', $orgId)->where('email_hash', $hash)->first();
            if ($offer !== null && (string) $offer->state === 'accepted') {
                throw new SiteRefused(__('That person is a member already.'));
            }
            if ($offer !== null && $offer->seat_group_id !== null && (string) $offer->state === 'offered') {
                throw new SiteRefused(__('That person has the offer of a seat already.'));
            }
            $set = ['level_id' => $group->level_id, 'state' => 'offered', 'imported_by' => (string) $holder->getKey(), 'seat_group_id' => (string) $group->id,
                'answered_at' => null, 'updated_at' => now()];
            if ($offer === null) {
                $offerId = (string) Str::uuid();
                DB::table('org_member_offers')->insert($set + ['id' => $offerId, 'organization_id' => $orgId, 'email' => Crypt::encryptString($email), 'email_hash' => $hash, 'created_at' => now()]);
            } else {
                $offerId = (string) $offer->id;
                DB::table('org_member_offers')->where('id', $offerId)->update($set);
            }
            $seatId = (string) Str::uuid();
            DB::table('org_seats')->insert(['id' => $seatId, 'seat_group_id' => (string) $group->id, 'offer_id' => $offerId, 'created_at' => now(), 'updated_at' => now()]);

            return $seatId;
        });
    }

    /** The holder takes a seat back. A member on it leaves the organization (reason "removed"); an open offer is withdrawn. */
    public function takeBack(User $holder, string $orgId, string $seatId): void
    {
        $this->need();
        $group = $this->groupOf((string) $holder->getKey(), $orgId);
        $seat = $group !== null && Str::isUuid($seatId) ? DB::table('org_seats')->where('id', strtolower($seatId))->where('seat_group_id', $group->id)->first() : null;
        if ($seat === null) {
            throw new SiteRefused(__('That seat was not found.'));
        }
        DB::transaction(function () use ($seat, $orgId) {
            if ($seat->membership_id !== null) {
                $m = DB::table('org_memberships')->where('id', $seat->membership_id)->where('status', 'active')->first(['id', 'level_id', 'user_id']);
                if ($m !== null) {
                    DB::table('org_memberships')->where('id', $m->id)->update(['status' => 'ended', 'ended_at' => now(), 'end_reason' => 'removed', 'updated_at' => now()]);
                    app(OrgMemberReport::class)->left($orgId, $m->level_id !== null ? (string) $m->level_id : null);
                    app(\App\Services\RoleService::class)->flushUser((string) $m->user_id);
                    \App\Services\Organizations\Discord\OrgDiscordRoles::changed($orgId, (string) $m->user_id); // W-1106
                    \App\Services\Payments\DuesSignal::changed((string) $m->id); // W-1104
                }
            }
            // The offer leaves with the seat, so the same person can be given a seat again later.
            DB::table('org_member_offers')->where('id', $seat->offer_id)->delete();
            DB::table('org_seats')->where('id', $seat->id)->delete();
        });
    }

    /**
     * The group of this holder with its seats, or null.
     *
     * @return array{id: string, seats: int, used: int, level_id: ?string, given: list<array{id: string, state: string, name: ?string}>}|null
     */
    public function mine(User $holder, string $orgId): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $group = $this->groupOf((string) $holder->getKey(), $orgId);
        if ($group === null) {
            return null;
        }
        $seats = DB::table('org_seats')->where('seat_group_id', $group->id)->orderBy('created_at')->limit(self::MAX_SEATS)->get(['id', 'user_id', 'membership_id']);
        $ids = $seats->pluck('user_id')->filter()->unique()->values()->all();
        $names = $ids === [] ? collect() : DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])->keyBy('id');

        return ['id' => (string) $group->id, 'seats' => (int) $group->seats, 'used' => $seats->count(), 'level_id' => $group->level_id !== null ? (string) $group->level_id : null,
            'given' => $seats->map(fn ($s) => ['id' => (string) $s->id, 'state' => $s->membership_id !== null ? 'member' : 'offered',
                'name' => $s->user_id !== null && isset($names[$s->user_id]) ? (string) (($names[$s->user_id]->display_name ?? null) ?: $names[$s->user_id]->name) : null])->values()->all()];
    }

    /** OrgMemberLevels::accept: the person accepted the offer of a seat. */
    public function seated(string $offerId, string $userId, string $membershipId): void
    {
        if ($this->ready()) {
            DB::table('org_seats')->where('offer_id', $offerId)->update(['user_id' => $userId, 'membership_id' => $membershipId, 'updated_at' => now()]);
        }
    }

    /** A membership ended by another path (an officer, the bylaws): the seat it sat on is free again. */
    public function membershipEnded(string $membershipId): void
    {
        if (! $this->ready()) {
            return;
        }
        $seat = DB::table('org_seats')->where('membership_id', $membershipId)->first(['id', 'offer_id']);
        if ($seat !== null) {
            DB::table('org_member_offers')->where('id', $seat->offer_id)->delete();
            DB::table('org_seats')->where('id', $seat->id)->delete();
        }
    }

    /** OrgMemberLevels::decline: the person declined the offer of a seat. */
    public function freed(string $offerId): void
    {
        if ($this->ready()) {
            DB::table('org_seats')->where('offer_id', $offerId)->delete();
        }
    }

    /**
     * How many dues one payment of this member covers: their own membership and each seat of the
     * group they hold. 1 for a member with no group.
     */
    public function duesFactor(string $userId, string $orgId): int
    {
        if (! $this->ready()) {
            return 1;
        }
        $group = $this->groupOf($userId, $orgId);

        return 1 + ($group !== null ? (int) $group->seats : 0);
    }

    /** The group whose seat this member sits on, or null. One read by the organization and the person. */
    public function seatOf(string $userId, string $orgId): ?string
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return null;
        }
        $id = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('kind', 'member')->where('status', 'active')
            ->whereNull('deleted_at')->value('seat_group_id');

        return $id !== null ? (string) $id : null;
    }

    private function groupOf(string $userId, string $orgId): ?object
    {
        return Str::isUuid($orgId) ? DB::table('org_seat_groups')->where('organization_id', $orgId)->where('holder_user_id', $userId)->first() : null;
    }

    private function used(string $groupId): int
    {
        return DB::table('org_seats')->where('seat_group_id', $groupId)->count();
    }

    private function need(): void
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for group seats yet.'));
        }
    }
}
