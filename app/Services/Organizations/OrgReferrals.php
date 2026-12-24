<?php

namespace App\Services\Organizations;

use App\Models\Invite;
use App\Models\User;
use App\Services\Invites\OrganizationInvites;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1105: each member of an organization may have a link of their own that invites others, when an
 * officer switches it on. The link files a request to join, as the link of an officer does; an
 * officer still decides. Each person who joined by a link counts once, for one member, for good.
 *
 * A person counts from the day the organization accepts them. A person who was a member before does
 * not count. Paid counts the people whose first dues payment the provider reported (OrgDues).
 */
class OrgReferrals
{
    /** The most members the list of an officer shows. */
    private const LIST = 100;

    public function __construct(private readonly OrgMemberLevels $levels) {}

    public function ready(): bool
    {
        return Schema::hasTable('org_referrals') && Schema::hasColumn('organizations', 'member_links');
    }

    public function isOn(string $orgId): bool
    {
        return $this->ready() && Str::isUuid($orgId) && (bool) DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->value('member_links');
    }

    /** An officer lets each member make a link, or stops it. The links made before stop working too, and work again when it is on again. */
    public function allow(User $by, string $orgId, bool $on): void
    {
        $this->needManage($by, $orgId);
        DB::table('organizations')->where('id', $orgId)->update(['member_links' => $on, 'updated_at' => now()]);
    }

    /** Does the link of this member work now? */
    public function mayInvite(string $userId, string $orgId): bool
    {
        return $this->isOn($orgId) && $this->levels->isMember($userId, $orgId);
    }

    /**
     * What a member reads about their own link.
     *
     * @return array{on: bool, link: ?Invite, joined: int, paid: int}
     */
    public function mine(User $u, string $orgId): array
    {
        $uid = (string) $u->getKey();
        if (! $this->mayInvite($uid, $orgId)) {
            return ['on' => false, 'link' => null, 'joined' => 0, 'paid' => 0];
        }
        $n = DB::table('org_referrals')->where('organization_id', $orgId)->where('referrer_user_id', $uid)->whereNotNull('joined_at')
            ->selectRaw('COUNT(*) AS joined, COUNT(paid_at) AS paid')->first();

        return ['on' => true, 'link' => $this->link($uid, $orgId), 'joined' => (int) $n->joined, 'paid' => (int) $n->paid];
    }

    /** The member makes their link. A member keeps one link for one organization. */
    public function make(User $u, string $orgId): Invite
    {
        $uid = (string) $u->getKey();
        if (! $this->levels->isMember($uid, $orgId)) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        if (! $this->isOn($orgId)) {
            throw new SiteRefused(__('This organization has not switched on links for its members.'));
        }

        return $this->link($uid, $orgId) ?? app(OrganizationInvites::class)->createForMember($u, $orgId);
    }

    /**
     * The members whose links brought people, for an officer.
     *
     * @return array{on: bool, members: list<array{name: string, joined: int, paid: int}>}
     */
    public function forOfficer(User $by, string $orgId): array
    {
        $this->needManage($by, $orgId);
        $rows = DB::table('org_referrals')->where('organization_id', $orgId)->whereNotNull('joined_at')->groupBy('referrer_user_id')
            ->selectRaw('referrer_user_id, COUNT(*) AS joined, COUNT(paid_at) AS paid')->orderByDesc('joined')->orderBy('referrer_user_id')->limit(self::LIST)->get();
        $names = $rows->isEmpty() ? collect() : DB::table('users')->whereIn('id', $rows->pluck('referrer_user_id')->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return ['on' => $this->isOn($orgId), 'members' => $rows->map(fn ($r) => [
            'name' => (string) (($names[$r->referrer_user_id]->display_name ?? null) ?: ($names[$r->referrer_user_id]->name ?? '')),
            'joined' => (int) $r->joined, 'paid' => (int) $r->paid,
        ])->values()->all()];
    }

    /** A person asked to join by the link of a member. The last link a person used before they joined counts. */
    public function asked(string $orgId, string $referrerId, string $userId, string $membershipId): void
    {
        if ($referrerId === $userId || ! $this->ready()) {
            return;
        }
        // A person who was a member before did not come by this link.
        if (DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('id', '!=', $membershipId)->whereNotNull('accepted_at')->exists()) {
            return;
        }
        $now = now();
        DB::table('org_referrals')->insertOrIgnore(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $userId, 'referrer_user_id' => $referrerId,
            'membership_id' => $membershipId, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('org_referrals')->where('organization_id', $orgId)->where('user_id', $userId)->whereNull('joined_at')
            ->update(['referrer_user_id' => $referrerId, 'membership_id' => $membershipId, 'updated_at' => $now]);
    }

    /** The organization accepted the membership. */
    public function joined(string $membershipId): void
    {
        if ($this->ready()) {
            DB::table('org_referrals')->where('membership_id', $membershipId)->whereNull('joined_at')->update(['joined_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The provider reported the first dues payment of the membership. */
    public function paid(string $membershipId, Carbon $at): void
    {
        if ($this->ready()) {
            DB::table('org_referrals')->where('membership_id', $membershipId)->whereNotNull('joined_at')->whereNull('paid_at')->update(['paid_at' => $at, 'updated_at' => now()]);
        }
    }

    private function link(string $userId, string $orgId): ?Invite
    {
        return Invite::query()->where('kind', OrganizationInvites::KIND)->where('inviter_user_id', $userId)
            ->where('destination->organization_id', $orgId)->where('destination->referral', true)->orderBy('created_at')->get()->first(fn (Invite $i) => $i->isLive());
    }

    private function needManage(User $by, string $orgId): void
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for that yet.'));
        }
        if (! $this->levels->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }
}
