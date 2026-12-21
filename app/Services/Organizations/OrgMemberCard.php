<?php

namespace App\Services\Organizations;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1096: the membership card of a member, and W-1097: the badges of a person's levels.
 *
 * The card shows the organization, the name of the member, the level with its badge, and the
 * dates: member since, and the day the card was read. It exists only while the membership is
 * active: after the membership ends there is no card.
 *
 * A badge of a level shows on the profile of a member to the member and to the people of the
 * same organization (the member list of an organization is for its people only).
 */
class OrgMemberCard
{
    /** The most memberships read for the badges of one person. */
    private const MAX_BADGES = 20;

    public function __construct(private readonly OrgMemberLevels $levels) {}

    /**
     * @return array{organization: string, organization_id: string, name: string, level: ?string, badge: ?string, since: ?string, read_on: string, membership_id: string, on_seat: bool}|null
     */
    public function card(User $u, string $orgId): ?array
    {
        if (! Str::isUuid($orgId) || ! Schema::hasTable('org_memberships')) {
            return null;
        }
        $level = $this->levels->ready();
        $seat = Schema::hasColumn('org_memberships', 'seat_group_id');
        $m = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', (string) $u->getKey())->where('kind', 'member')
            ->where('status', 'active')->whereNull('deleted_at')->first(array_merge(['id', 'accepted_at'], $level ? ['level_id'] : [], $seat ? ['seat_group_id'] : []));
        $org = $m !== null ? DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->first(['id', 'name']) : null;
        if ($m === null || $org === null) {
            return null;
        }
        $fact = null;
        if ($level && $m->level_id !== null) {
            foreach ($this->levels->levelFacts($orgId) as $l) {
                if ($l['id'] === (string) $m->level_id) {
                    $fact = $l;
                }
            }
        }

        return [
            'organization' => (string) $org->name,
            'organization_id' => (string) $org->id,
            'name' => (string) (($u->display_name ?? null) ?: $u->name),
            'level' => $fact['name'] ?? null,
            'badge' => $fact['badge'] ?? null,
            'since' => $m->accepted_at !== null ? Carbon::parse($m->accepted_at)->utc()->toDateString() : null,
            'read_on' => now()->utc()->toDateString(),
            'membership_id' => (string) $m->id,
            'on_seat' => $seat && $m->seat_group_id !== null,
        ];
    }

    /**
     * The badges of the levels this person holds, as this reader may see them.
     *
     * @return list<array{organization: string, organization_id: string, level: string, badge: string}>
     */
    public function badgesFor(?string $viewerId, string $ownerId): array
    {
        if ($viewerId === null || ! Str::isUuid($ownerId) || ! $this->levels->factsReady()) {
            return [];
        }
        // The active memberships of one person: read by the index on the person.
        $rows = DB::table('org_memberships as m')->join('org_member_levels as l', 'l.id', '=', 'm.level_id')->join('organizations as g', 'g.id', '=', 'm.organization_id')
            ->where('m.user_id', $ownerId)->where('m.status', 'active')->whereNull('m.deleted_at')->whereNotNull('l.badge')->whereNull('g.deleted_at')
            ->orderBy('g.name')->limit(self::MAX_BADGES)->get(['g.id as org_id', 'g.name as org_name', 'l.name as level_name', 'l.badge']);
        $out = [];
        foreach ($rows as $r) {
            if ($viewerId !== $ownerId && ! $this->levels->isMember($viewerId, (string) $r->org_id) && ! $this->isAgent($viewerId, (string) $r->org_id)) {
                continue;
            }
            $out[] = ['organization' => (string) $r->org_name, 'organization_id' => (string) $r->org_id, 'level' => (string) $r->level_name, 'badge' => (string) $r->badge];
        }

        return $out;
    }

    private function isAgent(string $userId, string $orgId): bool
    {
        return (string) DB::table('organizations')->where('id', $orgId)->value('agent_user_id') === $userId;
    }
}
