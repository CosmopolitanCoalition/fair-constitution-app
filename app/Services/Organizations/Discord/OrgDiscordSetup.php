<?php

namespace App\Services\Organizations\Discord;

use App\Jobs\Organizations\SyncOrgRooms;
use App\Models\User;
use App\Services\Organizations\Groups\OrgGroups;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Organizations\Groups\OrgRoomSignal;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114: a Discord server becomes groups and rooms of an organization.
 *
 *   read     the bot of the organization reads the roles, the categories and the channels of a server.
 *            No person of the server is read, and nothing is changed on Discord.
 *   choose   the officer says for each role: a level, a group or nothing, and for each channel: a room or
 *            nothing. Without a choice the box proposes one. The answer is a preview; nothing is made.
 *   apply    makes what the preview showed. The preview has a stamp, and only the preview the officer saw
 *            is applied. All of it is made, or nothing.
 *
 * A category becomes the section of its rooms. A room is never for more people than the channel was: a
 * channel some roles see becomes a room for the levels and groups of these roles, and for the officers
 * only when none of the roles was mapped. org_discord_links keeps what became what, so a second run
 * makes nothing twice.
 */
class OrgDiscordSetup
{
    public const TABLE = 'org_discord_setups';

    private const READY_KEY = 'org.discord_setup.ready';

    private const SKIP = 'skip';

    /** What a role may become. "new_" makes it, the plain word names one that is here. */
    private const ROLE_TO = [self::SKIP, 'level', 'group', 'new_level', 'new_group'];

    private const CHANNEL_TO = [self::SKIP, 'room', 'new_room'];

    /** Who a room is for: as the channel on Discord, every member, the officers, or as the room is now. */
    private const FOR = ['discord', 'members', 'officers', 'keep'];

    public function __construct(private readonly OrgMemberLevels $levels, private readonly OrgAccounts $accounts, private readonly OrgGroups $groups,
        private readonly OrgRooms $rooms, private readonly OrgDiscordRoles $roles) {}

    /** True when this box has the tables of this row. Only a true answer is kept. */
    public static function ready(): bool
    {
        if (app()->bound(self::READY_KEY)) {
            return true;
        }
        $ok = OrgRoomSignal::ready() && DiscordRoleSignal::ready() && Schema::hasTable(self::TABLE) && Schema::hasTable('org_discord_links')
            && Schema::hasColumn('org_discord_members', 'proved_at');
        if ($ok) {
            app()->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    public static function api(): DiscordRoleApi
    {
        return app()->bound(DiscordRoleApi::class) ? app(DiscordRoleApi::class) : app(HttpDiscordRoleApi::class);
    }

    /** The servers read so far and what is linked, for an officer. */
    public function view(User $by, string $orgId): array
    {
        $this->needManage($by, $orgId);
        $names = $this->rooms->names($orgId);
        $links = DB::table('org_discord_links')->where('organization_id', $orgId)->orderBy('kind')->orderByDesc('position')->orderBy('discord_name')->limit(800)->get();
        $titles = DB::table('social_spaces')->whereIn('id', $links->where('target', 'room')->pluck('target_id')->all())->pluck('title', 'id');

        return [
            'accounts' => $this->roles->botAccounts($orgId),
            'servers' => DB::table(self::TABLE)->where('organization_id', $orgId)->orderBy('guild_name')->limit(50)->get()->map(fn ($s) => ['id' => (string) $s->id, 'guild_id' => (string) $s->guild_id,
                'name' => (string) $s->guild_name, 'account_id' => (string) $s->account_id, 'read_at' => self::iso($s->read_at), 'applied_at' => self::iso($s->applied_at)])->values()->all(),
            'links' => $links->map(fn ($l) => ['id' => (string) $l->id, 'guild_id' => (string) $l->guild_id, 'kind' => (string) $l->kind, 'discord_name' => (string) $l->discord_name,
                'to' => (string) $l->target, 'name' => (string) ($l->target === 'room' ? ($titles[$l->target_id] ?? '') : ($names[$l->target_id] ?? ''))])->values()->all(),
        ];
    }

    /** The bot reads the server. Answers the preview. */
    public function read(User $by, string $orgId, string $accountId, string $guildId): array
    {
        $this->needManage($by, $orgId);
        $accountId = strtolower(trim($accountId));
        if (! in_array($accountId, array_column($this->roles->botAccounts($orgId), 'id'), true)) {
            throw new SiteRefused(__('Choose a Discord bot account of this organization.'));
        }
        $answer = self::api()->server($this->token($by, $accountId, __('The roles and channels of a Discord server, for the groups and rooms.')), trim($guildId));
        if ($answer['server'] === null) {
            throw new SiteRefused($answer['message']);
        }
        $server = $answer['server'];
        $set = ['account_id' => $accountId, 'guild_name' => $server['name'], 'snapshot' => json_encode($server, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'read_by' => (string) $by->getKey(), 'read_at' => now(), 'updated_at' => now()];
        $id = DB::table(self::TABLE)->where('organization_id', $orgId)->where('guild_id', $server['id'])->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            DB::table(self::TABLE)->insert($set + ['id' => $id, 'organization_id' => $orgId, 'guild_id' => $server['id'], 'created_at' => now()]);
        } else {
            DB::table(self::TABLE)->where('id', $id)->update($set);
        }

        return $this->preview($by, $orgId, (string) $id);
    }

    /** What an apply would do now. */
    public function preview(User $by, string $orgId, string $setupId): array
    {
        $this->needManage($by, $orgId);

        return $this->plan($orgId, $this->setup($orgId, $setupId));
    }

    /**
     * The officer changes choices. Only the roles and channels given are changed.
     *
     * @param  array{roles?: array<string, array>, channels?: array<string, array>}  $choices  by Discord ID
     */
    public function choose(User $by, string $orgId, string $setupId, array $choices): array
    {
        $this->needManage($by, $orgId);
        $row = $this->setup($orgId, $setupId);
        $server = self::snapshot($row);
        $kept = json_decode((string) $row->choices, true) ?: [];
        foreach (['roles' => self::ROLE_TO, 'channels' => self::CHANNEL_TO] as $what => $allowed) {
            $known = array_column($server[$what], 'id');
            foreach ((array) ($choices[$what] ?? []) as $id => $c) {
                if (! in_array((string) $id, $known, true)) {
                    throw new SiteRefused(__('That role or channel is not on the server as it was read. Read the server again.'));
                }
                $kept[$what][(string) $id] = $this->clean($orgId, (array) $c, $allowed, $what);
            }
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(['choices' => json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_at' => now()]);

        return $this->plan($orgId, $this->setup($orgId, $setupId));
    }

    /**
     * Makes what the preview showed.
     *
     * @return array{levels: int, groups: int, rooms: int, links: int, ended: int}
     */
    public function apply(User $by, string $orgId, string $setupId, string $stamp): array
    {
        $this->needManage($by, $orgId);

        return Cache::lock('org-discord-setup:'.$orgId, 120)->block(10, function () use ($by, $orgId, $setupId, $stamp) {
            $row = $this->setup($orgId, $setupId);
            $plan = $this->plan($orgId, $row);
            if (! hash_equals($plan['stamp'], $stamp)) {
                throw new SiteRefused(__('Something changed since this preview. Look at the new preview, then apply it.'), 409);
            }
            if ($plan['problems'] !== []) {
                throw new SiteRefused($plan['problems'][0]);
            }
            $synced = [];
            $done = DB::transaction(function () use ($by, $orgId, $row, $plan, &$synced) {
                $done = ['levels' => 0, 'groups' => 0, 'rooms' => 0, 'links' => 0, 'ended' => 0];
                $made = [];
                $becomes = [];
                foreach ($plan['roles'] as $r) {
                    if ($r['to'] === self::SKIP) {
                        $done['ended'] += $this->endLink($by, $orgId, (string) $row->guild_id, 'role', $r['id']);

                        continue;
                    }
                    $target = $r['target_id'];
                    if ($target === null) {
                        // Two roles with one name become one group.
                        $key = $r['to'].'|'.mb_strtolower($r['name']);
                        if (! isset($made[$key])) {
                            $made[$key] = $r['to'] === 'level' ? $this->levels->addLevel($by, $orgId, $r['name']) : $this->groups->create($by, $orgId, $r['name']);
                            $done[$r['to'] === 'level' ? 'levels' : 'groups']++;
                        }
                        $target = $made[$key];
                    }
                    $becomes[$r['id']] = [$r['to'], $target];
                    $done['links'] += $this->link($orgId, (string) $row->guild_id, 'role', $r['id'], $r['discord_name'], $r['position'], $r['to'], $target) ? 1 : 0;
                }
                foreach ($plan['channels'] as $c) {
                    if ($c['to'] === self::SKIP) {
                        $done['ended'] += $this->endLink($by, $orgId, (string) $row->guild_id, 'channel', $c['id']);

                        continue;
                    }
                    $audience = $c['for'] === 'members' ? ['members' => true] : ['officers' => true, 'levels' => [], 'groups' => []];
                    foreach ($c['for'] === 'discord' ? $c['seen_by'] : [] as $roleId) {
                        if (isset($becomes[$roleId])) {
                            $audience[$becomes[$roleId][0].'s'][] = $becomes[$roleId][1];
                        }
                    }
                    if ($c['for'] === 'discord' && $c['everyone']) {
                        $audience = ['members' => true];
                    }
                    $target = $c['target_id'];
                    if ($target === null) {
                        $target = $this->rooms->create($by, $orgId, $c['name'], $audience, $c['section'], $c['about'], $c['position']);
                        $done['rooms']++;
                    } elseif ($c['for'] !== 'keep') {
                        $this->rooms->writeAudience($orgId, $target, $this->rooms->targets($orgId, $audience));
                        $synced[] = $target;
                    }
                    $done['links'] += $this->link($orgId, (string) $row->guild_id, 'channel', $c['id'], $c['discord_name'], $c['position'], 'room', $target) ? 1 : 0;
                }
                DB::table(self::TABLE)->where('id', $row->id)->update(['applied_by' => (string) $by->getKey(), 'applied_at' => now(), 'choices' => null, 'updated_at' => now()]);
                // The members who linked their account are read again, the first ones at the next run.
                DB::table('org_discord_members')->where('organization_id', $orgId)->whereNotNull('proved_at')->update(['roles_read_at' => null]);

                return $done;
            });
            foreach ($synced as $room) {
                SyncOrgRooms::dispatch($orgId, $room);
            }

            return $done;
        });
    }

    /** An officer ends one link. The group, the level or the room stays, and so do the people in it. */
    public function unlink(User $by, string $orgId, string $linkId): void
    {
        $this->needManage($by, $orgId);
        $l = Str::isUuid($linkId) ? DB::table('org_discord_links')->where('organization_id', $orgId)->where('id', strtolower($linkId))->first() : null;
        if ($l === null) {
            throw new SiteRefused(__('That link was not found.'), 404);
        }
        $this->endLink($by, $orgId, (string) $l->guild_id, (string) $l->kind, (string) $l->discord_id);
    }

    /** The box forgets a server: the reading, the choices and the links. What was made stays. */
    public function forget(User $by, string $orgId, string $setupId): void
    {
        $this->needManage($by, $orgId);
        $row = $this->setup($orgId, $setupId);
        DB::transaction(function () use ($by, $orgId, $row) {
            foreach (DB::table('org_discord_links')->where('organization_id', $orgId)->where('guild_id', $row->guild_id)->get(['kind', 'discord_id']) as $l) {
                $this->endLink($by, $orgId, (string) $row->guild_id, (string) $l->kind, (string) $l->discord_id);
            }
            DB::table(self::TABLE)->where('id', $row->id)->delete();
        });
    }

    // ── The plan ─────────────────────────────────────────────────────────────────────────────

    /** The preview: every role and channel with what it becomes, and the stamp of exactly this answer. */
    private function plan(string $orgId, object $row): array
    {
        $server = self::snapshot($row);
        $choices = json_decode((string) $row->choices, true) ?: [];
        $links = DB::table('org_discord_links')->where('organization_id', $orgId)->where('guild_id', $row->guild_id)->get()->keyBy(fn ($l) => $l->kind.'|'.$l->discord_id);
        $levels = array_column($this->levels->levels($orgId), 'name', 'id');
        $groups = DB::table('org_groups')->where('organization_id', $orgId)->pluck('name', 'id')->all();
        $rooms = DB::table('org_rooms as r')->join('social_spaces as s', 's.id', '=', 'r.space_id')->where('r.organization_id', $orgId)->whereNull('r.closed_at')->pluck('s.title', 'r.space_id')->all();
        $levelRoles = DB::table('org_member_levels')->where('organization_id', $orgId)->where('discord_guild_id', $row->guild_id)->whereNotNull('discord_role_id')->pluck('id', 'discord_role_id')->all();
        $space = ['level' => OrgMemberLevels::MAX_LEVELS - count($levels), 'group' => OrgGroups::MAX_GROUPS - count($groups), 'room' => OrgRooms::MAX_ROOMS - count($rooms)];
        $new = ['level' => [], 'group' => [], 'room' => 0];

        // The roles, the highest first. The role of everyone and the roles of bots have no choice.
        $roles = [];
        $asked = array_filter($server['roles'], fn ($r) => $r['id'] !== $server['id'] && ! $r['managed']);
        usort($asked, fn ($a, $b) => [$b['position'], $a['id']] <=> [$a['position'], $b['id']]);
        foreach ($asked as $r) {
            $link = $links['role|'.$r['id']] ?? null;
            $have = ['level' => $levels, 'group' => $groups];
            $linked = $link !== null && isset($have[$link->target][$link->target_id]) ? ['to' => (string) $link->target, 'id' => (string) $link->target_id] : null;
            $c = $choices['roles'][$r['id']] ?? $linked ?? (isset($levelRoles[$r['id']]) ? ['to' => 'level', 'id' => (string) $levelRoles[$r['id']]] : null);
            $c ??= count($new['group']) < $space['group'] || self::idOf($groups, $r['name']) !== null || isset($new['group'][mb_strtolower($r['name'])]) ? ['to' => 'new_group'] : ['to' => self::SKIP];
            $name = OrgGroups::text($c['name'] ?? $r['name'], OrgGroups::MAX_NAME) ?? $r['id'];
            $to = str_replace('new_', '', $c['to']);
            $target = $c['id'] ?? null;
            if ($target !== null && ! isset($have[$to][$target])) {
                $to = self::SKIP; // the level or group was removed after the choice
                $target = null;
            }
            if ($to !== self::SKIP && $target === null) {
                // A level or group with this name is here already: that one is used.
                $target = self::idOf($have[$to], $name);
                if ($target === null) {
                    $new[$to][mb_strtolower($name)] = true;
                }
            }
            $notes = [];
            if (($r['rights'] & DiscordRights::ADMINISTRATOR) !== 0) {
                $notes[] = __('This role is an administrator on Discord. Here it gives no right to manage. An officer gives the membership task for that.');
            }
            if ($to === 'level') {
                $notes[] = __('A linked person with this role gets the level only when they have no level yet, the level is open and it has no price. The level stays when the role is taken.');
            }
            $roles[] = ['id' => $r['id'], 'discord_name' => $r['name'], 'position' => $r['position'], 'to' => $to, 'target_id' => $target, 'name' => $target !== null ? (string) $have[$to][$target] : $name,
                'state' => self::state($to, $target, $link), 'notes' => $notes];
        }
        $mapped = array_column(array_filter($roles, fn ($r) => $r['to'] !== self::SKIP), 'name', 'id');

        // The channels, in the order of the server: by category, then by place.
        $sections = array_filter($server['channels'], fn ($c) => $c['type'] === DiscordRights::CATEGORY);
        $sections = array_combine(array_column($sections, 'id'), $sections);
        $asked = array_filter($server['channels'], fn ($c) => in_array($c['type'], DiscordRights::ROOMS, true));
        $place = fn ($c) => [$c['parent'] !== null ? ($sections[$c['parent']]['position'] ?? 0) + 1 : 0, (string) $c['parent'], in_array($c['type'], [DiscordRights::VOICE, DiscordRights::STAGE], true) ? 1 : 0, $c['position'], $c['id']];
        usort($asked, fn ($a, $b) => $place($a) <=> $place($b));
        $channels = [];
        foreach ($asked as $at => $ch) {
            $link = $links['channel|'.$ch['id']] ?? null;
            $linked = $link !== null && isset($rooms[$link->target_id]) ? ['to' => 'room', 'id' => (string) $link->target_id, 'for' => 'keep'] : null;
            $c = $choices['channels'][$ch['id']] ?? $linked ?? ($new['room'] < $space['room'] ? ['to' => 'new_room'] : ['to' => self::SKIP]);
            $to = str_replace('new_', '', $c['to']);
            $target = $c['id'] ?? null;
            if ($target !== null && ! isset($rooms[$target])) {
                $to = self::SKIP;
                $target = null;
            }
            $new['room'] += $to === 'room' && $target === null ? 1 : 0;
            $for = $c['for'] ?? ($target !== null ? 'keep' : 'discord');
            $for = $target === null && $for === 'keep' ? 'discord' : $for;
            $seen = DiscordRights::of($server, $ch);
            $here = array_values(array_unique(array_values(array_intersect_key($mapped, array_flip($seen['roles'])))));
            $notes = [];
            if ($to !== self::SKIP) {
                if ($for === 'discord' && ! $seen['everyone'] && $here === []) {
                    $notes[] = __('On Discord only some roles see this channel, and none of them became a level or a group. The room is for the officers only.');
                }
                if ($seen['people'] > 0) {
                    $notes[] = __('On Discord single people have a rule of their own in this channel (:count). These rules do not come along.', ['count' => $seen['people']]);
                }
                if (! $seen['all_write']) {
                    $notes[] = __('On Discord not everyone writes in this channel. Here everyone in the room writes.');
                }
                if (in_array($ch['type'], [DiscordRights::FORUM, DiscordRights::MEDIA], true)) {
                    $notes[] = __('This channel has posts with answers on Discord. Here it is one conversation.');
                }
            }
            $channels[] = ['id' => $ch['id'], 'discord_name' => $ch['name'], 'voice' => in_array($ch['type'], [DiscordRights::VOICE, DiscordRights::STAGE], true), 'position' => $at,
                'section' => $ch['parent'] !== null ? ($sections[$ch['parent']]['name'] ?? null) : null, 'about' => $ch['topic'], 'to' => $to, 'target_id' => $target,
                'name' => $target !== null ? (string) $rooms[$target] : (OrgGroups::text($c['name'] ?? $ch['name'], OrgRooms::MAX_NAME) ?? $ch['id']),
                'for' => $for, 'everyone' => $seen['everyone'], 'seen_by' => $seen['roles'], 'seen_by_names' => $here, 'state' => self::state($to, $target, $link), 'notes' => $notes];
        }

        $problems = [];
        foreach (['level' => __('This would make more levels than an organization keeps (:max).', ['max' => OrgMemberLevels::MAX_LEVELS]),
            'group' => __('This would make more groups than an organization keeps (:max).', ['max' => OrgGroups::MAX_GROUPS])] as $kind => $words) {
            if (count($new[$kind]) > $space[$kind]) {
                $problems[] = $words;
            }
        }
        if ($new['room'] > $space['room']) {
            $problems[] = __('This would make more rooms than an organization keeps (:max).', ['max' => OrgRooms::MAX_ROOMS]);
        }
        $plan = [
            'id' => (string) $row->id,
            'server' => ['id' => $server['id'], 'name' => $server['name'], 'people' => $server['people']],
            'account_id' => (string) $row->account_id, 'read_at' => self::iso($row->read_at), 'applied_at' => self::iso($row->applied_at),
            'roles' => $roles, 'channels' => $channels,
            'makes' => ['levels' => count($new['level']), 'groups' => count($new['group']), 'rooms' => $new['room']],
            'ends' => count(array_filter(array_merge($roles, $channels), fn ($x) => $x['state'] === 'ends')),
            'problems' => $problems,
        ];

        // The channels of a room that is kept show who it is for now.
        return $plan + ['stamp' => hash('sha256', (string) json_encode([$plan, $this->audienceMark($channels)])),
            'levels' => self::choices($levels), 'groups' => self::choices($groups), 'rooms' => self::choices($rooms)];
    }

    /** The audience of the rooms this plan touches, so an audience that changes elsewhere makes a new preview. */
    private function audienceMark(array $channels): array
    {
        return $this->rooms->audiences(array_values(array_filter(array_column($channels, 'target_id'))));
    }

    private static function state(string $to, ?string $target, ?object $link): string
    {
        if ($to === self::SKIP) {
            return $link !== null ? 'ends' : 'left';
        }
        if ($target === null) {
            return 'new';
        }

        return $link !== null && (string) $link->target_id === $target ? 'linked' : 'links';
    }

    /** One choice of the officer, checked. */
    private function clean(string $orgId, array $c, array $allowed, string $what): array
    {
        $to = (string) ($c['to'] ?? '');
        if (! in_array($to, $allowed, true)) {
            throw new SiteRefused(__('Choose what this becomes.'));
        }
        $out = ['to' => $to];
        if (in_array($to, ['level', 'group', 'room'], true)) {
            $id = strtolower((string) ($c['id'] ?? ''));
            $known = Str::isUuid($id) && match ($to) {
                'level' => $this->levels->levelName($orgId, $id) !== null,
                'group' => DB::table('org_groups')->where('organization_id', $orgId)->where('id', $id)->exists(),
                default => DB::table('org_rooms')->where('organization_id', $orgId)->where('space_id', $id)->whereNull('closed_at')->exists(),
            };
            if (! $known) {
                throw new SiteRefused(__('Choose a level, a group or a room of this organization.'));
            }
            $out['id'] = $id;
        } elseif (($name = OrgGroups::text($c['name'] ?? null, $what === 'channels' ? OrgRooms::MAX_NAME : OrgGroups::MAX_NAME)) !== null) {
            $out['name'] = $name;
        }
        if ($what === 'channels' && isset($c['for'])) {
            if (! in_array($c['for'], self::FOR, true)) {
                throw new SiteRefused(__('Choose who the room is for.'));
            }
            $out['for'] = (string) $c['for'];
        }

        return $out;
    }

    /** Keeps what a role or channel became. True when this is new. */
    private function link(string $orgId, string $guildId, string $kind, string $discordId, string $name, int $position, string $target, string $targetId): bool
    {
        $at = ['organization_id' => $orgId, 'guild_id' => $guildId, 'kind' => $kind, 'discord_id' => $discordId];
        $old = DB::table('org_discord_links')->where($at)->first(['id', 'target', 'target_id']);
        $set = ['discord_name' => $name, 'position' => $position, 'target' => $target, 'target_id' => $targetId, 'updated_at' => now()];
        if ($old === null) {
            DB::table('org_discord_links')->insert($at + $set + ['id' => (string) Str::uuid(), 'created_at' => now()]);

            return true;
        }
        DB::table('org_discord_links')->where('id', $old->id)->update($set);

        return (string) $old->target_id !== $targetId;
    }

    /** Ends the link of a role or channel. The people it brought into a group stay, as entries of the officer. */
    private function endLink(User $by, string $orgId, string $guildId, string $kind, string $discordId): int
    {
        $l = DB::table('org_discord_links')->where('organization_id', $orgId)->where('guild_id', $guildId)->where('kind', $kind)->where('discord_id', $discordId)->first();
        if ($l === null) {
            return 0;
        }
        DB::table('org_discord_links')->where('id', $l->id)->delete();
        if ($l->target === 'group' && ! DB::table('org_discord_links')->where('organization_id', $orgId)->where('target', 'group')->where('target_id', $l->target_id)->exists()) {
            DB::table('org_group_members')->where('group_id', $l->target_id)->where('source', OrgGroups::BY_DISCORD)
                ->update(['source' => OrgGroups::BY_OFFICER, 'added_by' => (string) $by->getKey(), 'updated_at' => now()]);
        }

        return 1;
    }

    /** The bot token of an account, for one act of an officer. */
    public function token(User $by, string $accountId, string $detail): string
    {
        $refusal = null;
        $token = $this->accounts->key($accountId, $by, [OrgDiscordRoles::USE], $refusal, $detail)?->token();
        if ($token === null || $token === '') {
            throw new SiteRefused((string) ($refusal['message'] ?? __('The Discord bot account cannot be opened. An officer adds it again.')));
        }

        return $token;
    }

    private function setup(string $orgId, string $setupId): object
    {
        $row = Str::isUuid($setupId) ? DB::table(self::TABLE)->where('organization_id', $orgId)->where('id', strtolower($setupId))->first() : null;
        if ($row === null) {
            throw new SiteRefused(__('That Discord server was not read yet.'), 404);
        }

        return $row;
    }

    private function needManage(User $by, string $orgId): void
    {
        if (! self::ready()) {
            throw new SiteRefused(__('This box is not ready for groups and rooms from Discord yet.'));
        }
        if (! $this->levels->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }

    private static function snapshot(object $row): array
    {
        return (json_decode((string) $row->snapshot, true) ?: []) + ['id' => (string) $row->guild_id, 'name' => (string) $row->guild_name, 'people' => null, 'roles' => [], 'channels' => []];
    }

    /** @param  array<string, string>  $names  by id */
    private static function idOf(array $names, string $name): ?string
    {
        foreach ($names as $id => $n) {
            if (mb_strtolower((string) $n) === mb_strtolower(trim($name))) {
                return (string) $id;
            }
        }

        return null;
    }

    /** @return list<array{id: string, name: string}> */
    private static function choices(array $names): array
    {
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map(fn ($id) => ['id' => (string) $id, 'name' => (string) $names[$id]], array_keys($names));
    }

    private static function iso(mixed $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->toIso8601String();
    }
}
