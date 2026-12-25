<?php

namespace App\Services\Organizations\Groups;

use App\Domain\Organizations\StaffTask;
use App\Jobs\Organizations\SyncOrgRooms;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114: the rooms of an organization.
 *
 * A room is a private room (social_spaces) that belongs to the organization and to no person, so text,
 * calls and notices work as in every private room. Who is in it follows from its audience:
 *   every member, the members of some levels, the members of some groups, or the officers only.
 * The officers (the agent and the people with the membership task) are in every room, because they
 * look after it. The box writes the memberships itself: a person who gets a level or a group enters
 * its rooms, a person who loses it leaves them. Nobody invites a stranger into such a room by link.
 *
 * A person may leave a room. The box then does not put them back until they ask.
 */
class OrgRooms
{
    public const MAX_ROOMS = 200;

    public const MAX_NAME = 100;

    public const MEMBERS = 'members';

    public const LEVEL = 'level';

    public const GROUP = 'group';

    /** Memberships written together. */
    private const CHUNK = 500;

    /** The most targets (levels and groups together) of one room. */
    private const MAX_TARGETS = 140;

    public function __construct(private readonly OrgMemberLevels $levels) {}

    // ── What a person sees ───────────────────────────────────────────────────────────────────

    /**
     * The rooms of an organization for this person: the ones the person is in or may enter. An officer
     * also reads who each room is for.
     *
     * @return list<array<string, mixed>>
     */
    public function listed(User $u, string $orgId): array
    {
        if (! OrgRoomSignal::ready() || ! Str::isUuid($orgId)) {
            return [];
        }
        $uid = (string) $u->getKey();
        $manage = $this->levels->mayManage($u, $orgId);
        $rows = DB::table('org_rooms as r')->join('social_spaces as s', 's.id', '=', 'r.space_id')->where('r.organization_id', $orgId)->whereNull('r.closed_at')->whereNull('s.deleted_at')
            ->orderBy('r.position')->orderBy('s.title')->limit(self::MAX_ROOMS)->get(['r.space_id', 'r.section', 'r.about', 's.title']);
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('space_id')->map(fn ($v) => (string) $v)->all();
        $audiences = $this->audiences($ids);
        $facts = $this->facts($orgId, $uid);
        $in = DB::table('social_memberships')->whereIn('space_id', $ids)->where('user_id', $uid)->whereNull('deleted_at')->pluck('space_id')->map(fn ($v) => (string) $v)->all();
        $counts = $manage ? DB::table('social_memberships')->whereIn('space_id', $ids)->whereNull('deleted_at')->groupBy('space_id')->selectRaw('space_id, count(*) as n')->pluck('n', 'space_id') : collect();
        $names = $manage ? $this->names($orgId) : [];
        $out = [];
        foreach ($rows as $r) {
            $id = (string) $r->space_id;
            if (! self::sees($facts, $audiences[$id] ?? [])) {
                continue;
            }
            $room = ['id' => $id, 'name' => (string) $r->title, 'section' => $r->section !== null ? (string) $r->section : null, 'about' => $r->about !== null ? (string) $r->about : null,
                'href' => '/civic/rooms/'.$id, 'in' => in_array($id, $in, true)];
            if ($manage) {
                $room += ['members' => (int) ($counts[$id] ?? 0), 'audience' => self::audienceView($audiences[$id] ?? [], $names)];
            }
            $out[] = $room;
        }

        return $out;
    }

    /** The name of the organization a private room belongs to, or null for a room of a person. */
    public static function organizationOf(?SocialSpace $space): ?string
    {
        $id = $space?->getAttribute('owner_org_id');

        return $id !== null && $id !== '' ? (string) $id : null;
    }

    /** True when this person looks after the rooms of this organization. */
    public static function hosts(string $orgId, User $u): bool
    {
        return app(OrgMemberLevels::class)->mayManage($u, $orgId);
    }

    /**
     * Which of these people look after the rooms of the organization.
     *
     * @param  list<string>  $people
     * @return list<string>
     */
    public static function hostsAmong(string $orgId, array $people): array
    {
        return array_values(array_intersect($people, self::officers($orgId)->distinct()->pluck('user_id')->map(fn ($v) => (string) $v)->all()));
    }

    // ── What an officer does ─────────────────────────────────────────────────────────────────

    /**
     * Makes a room. Its people come in a moment later, from the queue.
     *
     * @param  array{members?: bool, officers?: bool, levels?: list<string>, groups?: list<string>}  $audience
     */
    public function create(User $by, string $orgId, string $name, array $audience, ?string $section = null, ?string $about = null, ?int $position = null): string
    {
        $this->needManage($by, $orgId);
        $name = OrgGroups::text($name, self::MAX_NAME);
        if ($name === null) {
            throw new SiteRefused(__('Write the name of the room.'));
        }
        $targets = $this->targets($orgId, $audience);
        $count = DB::table('org_rooms')->where('organization_id', $orgId)->whereNull('closed_at')->count();
        if ($count >= self::MAX_ROOMS) {
            throw new SiteRefused(trans_choice('{1} An organization keeps up to :max room.|[2,*] An organization keeps up to :max rooms.', self::MAX_ROOMS, ['max' => self::MAX_ROOMS]));
        }
        $id = DB::transaction(function () use ($by, $orgId, $name, $targets, $section, $about, $position, $count) {
            $space = SocialSpace::query()->create(['space_type' => SocialSpace::TYPE_GROUP, 'title' => $name, 'status' => SocialSpace::STATUS_OPEN,
                'is_private' => true, 'owner_org_id' => $orgId]);
            $id = (string) $space->getKey();
            DB::table('org_rooms')->insert(['space_id' => $id, 'organization_id' => $orgId, 'section' => OrgGroups::text($section, 100), 'about' => OrgGroups::text($about, OrgGroups::MAX_ABOUT),
                'position' => $position ?? $count, 'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now()]);
            $this->writeAudience($orgId, $id, $targets);

            return $id;
        });
        SyncOrgRooms::dispatch($orgId, $id)->afterCommit();

        return $id;
    }

    /**
     * Changes a room. Only the keys given are changed.
     *
     * @param  array{name?: string, section?: ?string, about?: ?string, audience?: array{members?: bool, levels?: list<string>, groups?: list<string>}}  $in
     */
    public function change(User $by, string $orgId, string $roomId, array $in): void
    {
        $this->needManage($by, $orgId);
        $id = $this->room($orgId, $roomId);
        $name = array_key_exists('name', $in) ? OrgGroups::text($in['name'], self::MAX_NAME) : null;
        if (array_key_exists('name', $in) && $name === null) {
            throw new SiteRefused(__('Write the name of the room.'));
        }
        $targets = isset($in['audience']) ? $this->targets($orgId, $in['audience']) : null;
        DB::transaction(function () use ($orgId, $id, $in, $name, $targets) {
            if ($name !== null) {
                DB::table('social_spaces')->where('id', $id)->update(['title' => $name, 'updated_at' => now()]);
            }
            $set = [];
            foreach (['section' => 100, 'about' => OrgGroups::MAX_ABOUT] as $key => $max) {
                if (array_key_exists($key, $in)) {
                    $set[$key] = OrgGroups::text($in[$key], $max);
                }
            }
            DB::table('org_rooms')->where('space_id', $id)->update($set + ['updated_at' => now()]);
            if ($targets !== null) {
                $this->writeAudience($orgId, $id, $targets);
            }
        });
        if ($targets !== null) {
            SyncOrgRooms::dispatch($orgId, $id)->afterCommit();
        }
    }

    /** Closes a room: nobody is in it any more. The messages stay on the message server and nobody reads them here. */
    public function close(User $by, string $orgId, string $roomId): void
    {
        $this->needManage($by, $orgId);
        $id = $this->room($orgId, $roomId);
        DB::transaction(function () use ($id, $orgId) {
            DB::table('org_rooms')->where('space_id', $id)->update(['closed_at' => now(), 'updated_at' => now()]);
            DB::table('social_spaces')->where('id', $id)->update(['status' => SocialSpace::STATUS_ARCHIVED, 'updated_at' => now()]);
            DB::table('org_discord_links')->where('organization_id', $orgId)->where('target', 'room')->where('target_id', $id)->delete();
        });
        SyncOrgRooms::dispatch($orgId, $id)->afterCommit();
    }

    // ── What a member does ───────────────────────────────────────────────────────────────────

    /** The person leaves the room by their own choice. The box does not put them back. */
    public static function left(SocialSpace $space, User $u): void
    {
        if (! OrgRoomSignal::ready()) {
            return;
        }
        DB::table('org_room_leaves')->insertOrIgnore(['id' => (string) Str::uuid(), 'space_id' => (string) $space->getKey(), 'user_id' => (string) $u->getKey(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('social_memberships')->where('space_id', (string) $space->getKey())->where('user_id', (string) $u->getKey())->delete();
    }

    /** The person enters a room that is for them. */
    public function enter(User $u, string $orgId, string $roomId): void
    {
        $id = OrgRoomSignal::ready() ? $this->room($orgId, $roomId) : null;
        $uid = (string) $u->getKey();
        if ($id === null || ! self::sees($this->facts($orgId, $uid), $this->audiences([$id])[$id] ?? [])) {
            throw new SiteRefused(__('That room was not found.'), 404);
        }
        DB::table('org_room_leaves')->where('space_id', $id)->where('user_id', $uid)->delete();
        $this->syncPerson($orgId, $uid);
    }

    // ── The right people in the right rooms ──────────────────────────────────────────────────

    /**
     * Puts one person in the rooms that are for them and takes them out of the others. A person who is
     * no longer a member also leaves the groups. Bounded by the rooms of one organization.
     *
     * @return array{in: int, out: int}
     */
    public function syncPerson(string $orgId, string $userId): array
    {
        if (! OrgRoomSignal::ready() || ! Str::isUuid($orgId) || ! Str::isUuid($userId)) {
            return ['in' => 0, 'out' => 0];
        }

        return $this->alone($orgId, function () use ($orgId, $userId) {
            if (! $this->levels->isMember($userId, $orgId)) {
                DB::table('org_group_members')->where('organization_id', $orgId)->where('user_id', $userId)->delete();
            }
            $rooms = DB::table('org_rooms')->where('organization_id', $orgId)->get(['space_id', 'closed_at']);
            $ids = $rooms->pluck('space_id')->map(fn ($v) => (string) $v)->all();
            if ($ids === []) {
                return ['in' => 0, 'out' => 0];
            }
            $facts = $this->facts($orgId, $userId);
            $audiences = $this->audiences($ids);
            $left = DB::table('org_room_leaves')->whereIn('space_id', $ids)->where('user_id', $userId)->pluck('space_id')->map(fn ($v) => (string) $v)->all();
            $want = $rooms->filter(fn ($r) => $r->closed_at === null && self::sees($facts, $audiences[(string) $r->space_id] ?? []))
                ->map(fn ($r) => (string) $r->space_id)->diff($left)->values()->all();
            $have = DB::table('social_memberships')->whereIn('space_id', $ids)->where('user_id', $userId)->whereNull('deleted_at')->pluck('space_id')->map(fn ($v) => (string) $v)->unique()->all();
            $out = array_values(array_diff($have, $want));
            if ($out !== []) {
                DB::table('social_memberships')->whereIn('space_id', $out)->where('user_id', $userId)->delete();
            }
            $in = array_values(array_diff($want, $have));
            $this->admit(array_map(fn ($room) => [$room, $userId], $in));

            return ['in' => count($in), 'out' => count($out)];
        });
    }

    /**
     * Puts the right people in one room, in committed parts. It may stop at any point and run again.
     *
     * @return array{in: int, out: int}
     */
    public function syncRoom(string $orgId, string $roomId): array
    {
        $done = ['in' => 0, 'out' => 0];
        $row = OrgRoomSignal::ready() && Str::isUuid($roomId) ? DB::table('org_rooms')->where('organization_id', $orgId)->where('space_id', $roomId)->first() : null;
        if ($row === null) {
            return $done;
        }
        $id = (string) $row->space_id;

        return $this->alone($orgId, function () use ($orgId, $id, $row, $done) {
            $allowed = fn () => $row->closed_at !== null ? null : $this->allowed($orgId, $id, $this->audiences([$id])[$id] ?? []);
            do {
                $q = DB::table('social_memberships')->where('space_id', $id);
                if (($people = $allowed()) !== null) {
                    $q->whereNotIn('user_id', $people);
                }
                $ids = $q->limit(self::CHUNK)->pluck('id')->all();
                $done['out'] += $ids === [] ? 0 : DB::table('social_memberships')->whereIn('id', $ids)->delete();
            } while (count($ids) === self::CHUNK);
            while (($people = $allowed()) !== null) {
                $new = DB::query()->fromSub($people, 'a')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('social_memberships as m')
                    ->where('m.space_id', $id)->whereNull('m.deleted_at')->whereColumn('m.user_id', 'a.user_id'))
                    ->limit(self::CHUNK)->pluck('a.user_id')->map(fn ($v) => (string) $v)->all();
                $this->admit(array_map(fn ($person) => [$id, $person], $new));
                $done['in'] += count($new);
                if (count($new) < self::CHUNK) {
                    break;
                }
            }
            DB::table('org_rooms')->where('space_id', $id)->update(['checked_at' => now()]);

            return $done;
        });
    }

    /**
     * The sweep: the open rooms whose check is the oldest. It corrects a change that no signal
     * reported, for example a person who is no longer an officer. One room is one step.
     *
     * @param  callable(int, int): void|null  $progress
     * @return array{done: int, total: int, in: int, out: int}
     */
    public function sweep(int $limit, ?callable $progress = null): array
    {
        $out = ['done' => 0, 'total' => 0, 'in' => 0, 'out' => 0];
        if (! OrgRoomSignal::ready()) {
            return $out;
        }
        $rows = DB::table('org_rooms')->whereNull('closed_at')->orderByRaw('checked_at is not null')->orderBy('checked_at')->limit(max(1, min(1000, $limit)))->get(['space_id', 'organization_id']);
        $out['total'] = $rows->count();
        foreach ($rows as $r) {
            $n = $this->syncRoom((string) $r->organization_id, (string) $r->space_id);
            $out['done']++;
            $out['in'] += $n['in'];
            $out['out'] += $n['out'];
            $progress !== null && $progress($out['done'], $out['total']);
        }

        return $out;
    }

    /** Writes who a room is for, in the names of the levels and the groups. @param  list<array{0: string, 1: ?string}>  $targets */
    public function writeAudience(string $orgId, string $roomId, array $targets): void
    {
        DB::table('org_room_audiences')->where('space_id', $roomId)->delete();
        DB::table('org_room_audiences')->insert(array_map(fn ($t) => ['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'space_id' => $roomId,
            'kind' => $t[0], 'target_id' => $t[1], 'created_at' => now(), 'updated_at' => now()], $targets));
    }

    /**
     * The audience of a request as rows. A level or group that is not of this organization is refused.
     * No row means the officers only, so that choice must be named; an empty request is refused.
     *
     * @param  array{members?: bool, officers?: bool, levels?: list<string>, groups?: list<string>}  $audience
     * @return list<array{0: string, 1: ?string}>
     */
    public function targets(string $orgId, array $audience): array
    {
        if (! empty($audience['members'])) {
            return [[self::MEMBERS, null]];
        }
        $out = [];
        foreach ([self::LEVEL => ['levels', 'org_member_levels'], self::GROUP => ['groups', 'org_groups']] as $kind => [$key, $table]) {
            $ids = array_values(array_unique(array_map(fn ($v) => strtolower((string) $v), (array) ($audience[$key] ?? []))));
            $known = $ids === [] ? [] : DB::table($table)->where('organization_id', $orgId)->whereIn('id', array_filter($ids, fn ($v) => Str::isUuid($v)))->pluck('id')->map(fn ($v) => (string) $v)->all();
            if (count($known) !== count($ids)) {
                throw new SiteRefused($kind === self::LEVEL ? __('That level was not found.') : __('That group was not found.'));
            }
            foreach ($known as $id) {
                $out[] = [$kind, $id];
            }
        }

        if ($out === [] && empty($audience['officers'])) {
            throw new SiteRefused(__('Choose who the room is for.'));
        }

        return array_slice($out, 0, self::MAX_TARGETS);
    }

    /** One change of the rooms of an organization at a time, so nobody is entered twice. */
    private function alone(string $orgId, callable $fn): array
    {
        return Cache::lock('org-rooms:'.$orgId, 300)->block(60, $fn);
    }

    /** @param  list<array{0: string, 1: string}>  $pairs  room, person */
    private function admit(array $pairs): void
    {
        foreach (array_chunk($pairs, self::CHUNK) as $chunk) {
            DB::table('social_memberships')->insert(array_map(fn ($p) => ['id' => (string) Str::uuid(), 'space_id' => $p[0], 'user_id' => $p[1], 'role' => 'member',
                'created_at' => now(), 'updated_at' => now()], $chunk));
        }
    }

    /** The people a room is for now, without the ones who left it. */
    private function allowed(string $orgId, string $roomId, array $audience): Builder
    {
        $people = self::officers($orgId);
        $members = fn () => DB::table('org_memberships as ms')->where('ms.organization_id', $orgId)->where('ms.status', 'active')->whereNull('ms.deleted_at');
        $of = fn (string $kind) => array_values(array_filter(array_map(fn ($a) => $a['kind'] === $kind ? $a['id'] : null, $audience)));
        if (in_array(self::MEMBERS, array_column($audience, 'kind'), true)) {
            $people->union($members()->select('ms.user_id'));
        }
        if (($levels = $of(self::LEVEL)) !== []) {
            $people->union($members()->whereIn('ms.level_id', $levels)->select('ms.user_id'));
        }
        if (($groups = $of(self::GROUP)) !== []) {
            $people->union($members()->join('org_group_members as gm', 'gm.user_id', '=', 'ms.user_id')->whereIn('gm.group_id', $groups)->select('ms.user_id'));
        }

        return DB::query()->fromSub($people, 'p')->whereNotIn('p.user_id', fn ($q) => $q->from('org_room_leaves')->where('space_id', $roomId)->select('user_id'))->select('p.user_id');
    }

    /** The agent and the people with the membership task, as one column user_id. The same people as OrgMemberLevels::mayManage. */
    private static function officers(string $orgId): Builder
    {
        $q = DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->whereNotNull('agent_user_id')->select('agent_user_id as user_id');
        if (Schema::hasTable('org_staff_grants')) {
            $q->union(DB::table('org_staff_grants')->where('organization_id', $orgId)->where('task', StaffTask::MEMBERSHIP)->where('status', 'active')
                ->whereNull('deleted_at')->select('grantee_user_id as user_id'));
        }

        return DB::query()->fromSub($q, 'o')->select('o.user_id');
    }

    /** @return array{officer: bool, member: bool, levels: list<string>, groups: list<string>} */
    private function facts(string $orgId, string $userId): array
    {
        $rows = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('status', 'active')->whereNull('deleted_at')->get(['level_id']);

        return [
            'officer' => self::hostsAmong($orgId, [$userId]) !== [],
            'member' => $rows->isNotEmpty(),
            'levels' => $rows->pluck('level_id')->filter()->map(fn ($v) => (string) $v)->values()->all(),
            'groups' => $rows->isEmpty() ? [] : DB::table('org_group_members')->where('organization_id', $orgId)->where('user_id', $userId)->pluck('group_id')->map(fn ($v) => (string) $v)->all(),
        ];
    }

    /** @param  list<array{kind: string, id: ?string}>  $audience */
    private static function sees(array $facts, array $audience): bool
    {
        if ($facts['officer']) {
            return true;
        }
        foreach ($facts['member'] ? $audience : [] as $a) {
            if ($a['kind'] === self::MEMBERS || ($a['kind'] === self::LEVEL && in_array($a['id'], $facts['levels'], true)) || ($a['kind'] === self::GROUP && in_array($a['id'], $facts['groups'], true))) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $ids @return array<string, list<array{kind: string, id: ?string}>> by room */
    public function audiences(array $ids): array
    {
        $out = [];
        foreach ($ids === [] ? [] : DB::table('org_room_audiences')->whereIn('space_id', $ids)->orderBy('kind')->orderBy('id')->get(['space_id', 'kind', 'target_id']) as $a) {
            $out[(string) $a->space_id][] = ['kind' => (string) $a->kind, 'id' => $a->target_id !== null ? (string) $a->target_id : null];
        }

        return $out;
    }

    /** The names of the levels and groups of an organization, by id. @return array<string, string> */
    public function names(string $orgId): array
    {
        return DB::table('org_groups')->where('organization_id', $orgId)->limit(OrgGroups::MAX_GROUPS)->pluck('name', 'id')
            ->union(array_column($this->levels->levels($orgId), 'name', 'id'))->map(fn ($v) => (string) $v)->all();
    }

    /** @return array{members: bool, officers: bool, levels: list<array{id: string, name: string}>, groups: list<array{id: string, name: string}>} */
    public static function audienceView(array $audience, array $names): array
    {
        $of = fn (string $kind) => array_values(array_map(fn ($a) => ['id' => $a['id'], 'name' => $names[$a['id']] ?? ''], array_filter($audience, fn ($a) => $a['kind'] === $kind)));

        return ['members' => in_array(self::MEMBERS, array_column($audience, 'kind'), true), 'officers' => $audience === [], 'levels' => $of(self::LEVEL), 'groups' => $of(self::GROUP)];
    }

    private function room(string $orgId, string $roomId): string
    {
        $id = Str::isUuid($roomId) ? DB::table('org_rooms')->where('organization_id', $orgId)->where('space_id', strtolower($roomId))->whereNull('closed_at')->value('space_id') : null;
        if ($id === null) {
            throw new SiteRefused(__('That room was not found.'), 404);
        }

        return (string) $id;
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
