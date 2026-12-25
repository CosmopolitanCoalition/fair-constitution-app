<?php

namespace App\Services\Organizations\Groups;

use App\Jobs\Organizations\SyncOrgRooms;
use App\Models\User;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1114: groups inside an organization, for example "Garden team" or "Youth".
 *
 * An officer (the agent, or a person with the membership task) makes a group and puts members in it.
 * A person is in a group only while they are a member of the organization. A room can be for a group
 * (OrgRooms). A person can also come into a group through a Discord role (OrgDiscordPeople); that
 * entry ends with the role. An entry an officer made stays until an officer ends it.
 */
class OrgGroups
{
    public const MAX_GROUPS = 100;

    public const MAX_NAME = 60;

    public const MAX_ABOUT = 300;

    /** The most people one read of a group returns. */
    private const ROWS = 50;

    public const BY_OFFICER = 'officer';

    public const BY_DISCORD = 'discord';

    public function __construct(private readonly OrgMemberLevels $levels) {}

    /**
     * The groups an officer sees, or the groups this member is in.
     *
     * @return list<array{id: string, name: string, about: ?string, members: int, mine: bool}>
     */
    public function listed(User $u, string $orgId): array
    {
        if (! OrgRoomSignal::ready() || ! Str::isUuid($orgId)) {
            return [];
        }
        $mine = DB::table('org_group_members')->where('organization_id', $orgId)->where('user_id', (string) $u->getKey())->pluck('group_id')->map(fn ($v) => (string) $v)->all();
        $rows = DB::table('org_groups')->where('organization_id', $orgId)
            ->when(! $this->levels->mayManage($u, $orgId), fn ($q) => $q->whereIn('id', $mine))
            ->orderBy('name')->limit(self::MAX_GROUPS)->get(['id', 'name', 'about']);
        $counts = $rows->isEmpty() ? collect() : DB::table('org_group_members')->whereIn('group_id', $rows->pluck('id')->all())->groupBy('group_id')
            ->selectRaw('group_id, count(*) as n')->pluck('n', 'group_id');

        return $rows->map(fn ($g) => ['id' => (string) $g->id, 'name' => (string) $g->name, 'about' => $g->about !== null ? (string) $g->about : null,
            'members' => (int) ($counts[$g->id] ?? 0), 'mine' => in_array((string) $g->id, $mine, true)])->values()->all();
    }

    /** Makes a group and answers its id. */
    public function create(User $by, string $orgId, string $name, ?string $about = null): string
    {
        $this->needManage($by, $orgId);
        $name = $this->nameFor($orgId, $name, null);
        if (DB::table('org_groups')->where('organization_id', $orgId)->count() >= self::MAX_GROUPS) {
            throw new SiteRefused(trans_choice('{1} An organization keeps up to :max group.|[2,*] An organization keeps up to :max groups.', self::MAX_GROUPS, ['max' => self::MAX_GROUPS]));
        }
        $id = (string) Str::uuid();
        DB::table('org_groups')->insert(['id' => $id, 'organization_id' => $orgId, 'name' => $name, 'about' => self::text($about, self::MAX_ABOUT),
            'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function change(User $by, string $orgId, string $groupId, string $name, ?string $about): void
    {
        $this->needManage($by, $orgId);
        $group = $this->group($orgId, $groupId);
        DB::table('org_groups')->where('id', $group->id)->update(['name' => $this->nameFor($orgId, $name, (string) $group->id),
            'about' => self::text($about, self::MAX_ABOUT), 'updated_at' => now()]);
    }

    /** Ends a group. A room that was for this group only is then for the officers, never for more people. */
    public function remove(User $by, string $orgId, string $groupId): void
    {
        $this->needManage($by, $orgId);
        $id = (string) $this->group($orgId, $groupId)->id;
        $rooms = DB::table('org_room_audiences')->where('organization_id', $orgId)->where('kind', OrgRooms::GROUP)->where('target_id', $id)->pluck('space_id')->unique()->all();
        DB::transaction(function () use ($id, $orgId) {
            DB::table('org_room_audiences')->where('organization_id', $orgId)->where('kind', OrgRooms::GROUP)->where('target_id', $id)->delete();
            DB::table('org_discord_links')->where('organization_id', $orgId)->where('target', 'group')->where('target_id', $id)->delete();
            DB::table('org_group_members')->where('group_id', $id)->delete();
            DB::table('org_groups')->where('id', $id)->delete();
        });
        foreach ($rooms as $room) {
            SyncOrgRooms::dispatch($orgId, (string) $room);
        }
    }

    /**
     * The people of a group for an officer. A name narrows the list.
     *
     * @return array{members: list<array{user_id: string, name: string, by: string}>, more: bool}
     */
    public function members(User $by, string $orgId, string $groupId, string $q = ''): array
    {
        $this->needManage($by, $orgId);
        $id = (string) $this->group($orgId, $groupId)->id;
        $q = mb_strtolower(trim($q));
        $rows = DB::table('org_group_members as g')->join('users as u', 'u.id', '=', 'g.user_id')->where('g.group_id', $id)
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
                $w->where(fn ($x) => $x->whereRaw("lower(u.name) like ? escape '!'", [$like])->orWhereRaw("lower(u.display_name) like ? escape '!'", [$like]));
            })
            ->orderBy('u.name')->limit(self::ROWS + 1)->get(['g.user_id', 'g.source', 'u.name', 'u.display_name']);

        return ['more' => $rows->count() > self::ROWS, 'members' => $rows->take(self::ROWS)->map(fn ($r) => ['user_id' => (string) $r->user_id,
            'name' => (string) ($r->display_name ?: $r->name), 'by' => (string) $r->source])->values()->all()];
    }

    /** An officer puts a member in a group. An entry that came from Discord becomes an entry of the officer. */
    public function add(User $by, string $orgId, string $groupId, string $userId): void
    {
        $this->needManage($by, $orgId);
        $id = (string) $this->group($orgId, $groupId)->id;
        if (! Str::isUuid($userId) || ! $this->levels->isMember(strtolower($userId), $orgId)) {
            throw new SiteRefused(__('That person is not a member.'));
        }
        self::enter($orgId, $id, strtolower($userId), self::BY_OFFICER, (string) $by->getKey());
        SyncOrgRooms::dispatch($orgId, null, strtolower($userId));
    }

    public function take(User $by, string $orgId, string $groupId, string $userId): void
    {
        $this->needManage($by, $orgId);
        $id = (string) $this->group($orgId, $groupId)->id;
        $row = Str::isUuid($userId) ? DB::table('org_group_members')->where('group_id', $id)->where('user_id', strtolower($userId))->first(['id', 'source']) : null;
        if ($row === null) {
            return;
        }
        if ((string) $row->source === self::BY_DISCORD && DB::table('org_discord_links')->where('organization_id', $orgId)->where('target', 'group')->where('target_id', $id)->exists()) {
            throw new SiteRefused(__('This person is in the group through a role on Discord. Take the role in Discord, or end the link of the role here.'));
        }
        DB::table('org_group_members')->where('id', $row->id)->delete();
        SyncOrgRooms::dispatch($orgId, null, strtolower($userId));
    }

    /** One person into one group. The entry of an officer is stronger than the entry of a Discord role. */
    public static function enter(string $orgId, string $groupId, string $userId, string $source, ?string $by): bool
    {
        $new = DB::table('org_group_members')->insertOrIgnore(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'group_id' => $groupId, 'user_id' => $userId,
            'source' => $source, 'added_by' => $by, 'created_at' => now(), 'updated_at' => now()]) > 0;
        if (! $new && $source === self::BY_OFFICER) {
            DB::table('org_group_members')->where('group_id', $groupId)->where('user_id', $userId)->where('source', self::BY_DISCORD)
                ->update(['source' => $source, 'added_by' => $by, 'updated_at' => now()]);
        }

        return $new;
    }

    public static function text(?string $text, int $max): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function nameFor(string $orgId, string $name, ?string $self): string
    {
        $name = self::text($name, self::MAX_NAME);
        if ($name === null) {
            throw new SiteRefused(__('Write the name of the group.'));
        }
        if (DB::table('org_groups')->where('organization_id', $orgId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($self !== null, fn ($q) => $q->where('id', '!=', $self))->exists()) {
            throw new SiteRefused(__('The organization has a group with that name already.'));
        }

        return $name;
    }

    private function group(string $orgId, string $groupId): object
    {
        $g = Str::isUuid($groupId) ? DB::table('org_groups')->where('organization_id', $orgId)->where('id', strtolower($groupId))->first(['id', 'name']) : null;
        if ($g === null) {
            throw new SiteRefused(__('That group was not found.'), 404);
        }

        return $g;
    }

    private function needManage(User $by, string $orgId): void
    {
        if (! OrgRoomSignal::ready()) {
            throw new SiteRefused(__('This box is not ready for groups and rooms of an organization yet.'));
        }
        if (! $this->levels->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }
}
