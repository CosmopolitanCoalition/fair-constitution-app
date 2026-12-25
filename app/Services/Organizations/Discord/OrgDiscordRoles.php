<?php

namespace App\Services\Organizations\Discord;

use App\Jobs\Organizations\SyncDiscordRoles;
use App\Models\User;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1106: a Discord role given and taken with a membership level.
 *
 * An officer links a level to a role: the ID of the Discord server, the ID of the role and the bot
 * account of the organization that gives it (the organization switches on the use "Give and take
 * roles" for that account). A member writes their own Discord user ID. From then on:
 *   - a member at a linked level has the role;
 *   - a member who changes level loses the old role and gets the new one;
 *   - a member whose membership ends (they leave, an officer removes them, a seat is taken back)
 *     loses the role.
 * Each membership change queues one job for that person (SyncDiscordRoles). The job compares what
 * the level asks with the rows of org_discord_grants, the roles the node gave. A change Discord
 * refuses is kept as one plain line for the officers; a bounded sweep (discord:roles-sweep) tries
 * again and corrects a missed change.
 *
 * The bot is used in the name of the officer who made the link, through OrgAccounts::key: when that
 * person no longer may use the accounts of the organization, nothing is sent and the officers read why.
 * The node sends Discord three ids. It sends no name and no email address.
 */
class OrgDiscordRoles
{
    public const USE = 'roles';

    public const BOT_PROVIDER = 'discord_bot';

    /** A Discord ID (server, role, user): a number of 15 to 20 digits. */
    public const ID = '/^[0-9]{15,20}$/';

    private const READY_KEY = 'org.discord_roles.ready';

    private const MAX_PROBLEMS = 50;

    public function __construct(private readonly OrgMemberLevels $levels, private readonly OrgAccounts $accounts) {}

    /** True when this box has the tables and columns of this row. Only a true answer is kept. */
    public static function ready(): bool
    {
        return DiscordRoleSignal::ready();
    }

    private function api(): DiscordRoleApi
    {
        return app()->bound(DiscordRoleApi::class) ? app(DiscordRoleApi::class) : app(HttpDiscordRoleApi::class);
    }

    /**
     * A membership of this person in this organization changed. Called from every place that
     * changes one. A person with no Discord ID and no given role costs two small reads and no job.
     */
    public static function changed(string $organizationId, string $userId): void
    {
        DiscordRoleSignal::changed($organizationId, $userId);
    }

    /** An officer links a level to a role, or removes the link (all three values empty). */
    public function linkLevel(User $by, string $orgId, string $levelId, ?string $guildId, ?string $roleId, ?string $accountId): void
    {
        $this->needManage($by, $orgId);
        $level = Str::isUuid($levelId) ? DB::table('org_member_levels')->where('organization_id', $orgId)->where('id', strtolower($levelId))->first(['id']) : null;
        if ($level === null) {
            throw new SiteRefused(__('That level was not found.'));
        }
        $guildId = trim((string) $guildId);
        $roleId = trim((string) $roleId);
        $accountId = strtolower(trim((string) $accountId));
        if ($guildId === '' && $roleId === '' && $accountId === '') {
            DB::table('org_member_levels')->where('id', $level->id)->update(['discord_guild_id' => null, 'discord_role_id' => null,
                'discord_account_id' => null, 'discord_linked_by' => null, 'updated_at' => now()]);
            $this->queueLevel($orgId, (string) $level->id);

            return;
        }
        if (preg_match(self::ID, $guildId) !== 1) {
            throw new SiteRefused(__('Write the ID of the Discord server: a number of 15 to 20 digits.'));
        }
        if (preg_match(self::ID, $roleId) !== 1) {
            throw new SiteRefused(__('Write the ID of the Discord role: a number of 15 to 20 digits.'));
        }
        if ($guildId === $roleId) {
            throw new SiteRefused(__('That role ID is the role of everyone on the server. Choose another role.'));
        }
        if (! in_array($accountId, array_column($this->botAccounts($orgId), 'id'), true)) {
            throw new SiteRefused(__('Choose a Discord bot account of this organization.'));
        }
        $problem = $this->accounts->useProblem($orgId, $accountId, [self::USE]);
        if ($problem !== null) {
            throw new SiteRefused($problem);
        }
        if (! $this->accounts->mayUseAccounts($by, $orgId)) {
            throw new SiteRefused(__('Only an officer or a staff member of the organization uses its accounts.'));
        }
        DB::table('org_member_levels')->where('id', $level->id)->update(['discord_guild_id' => $guildId, 'discord_role_id' => $roleId,
            'discord_account_id' => $accountId, 'discord_linked_by' => (string) $by->getKey(), 'updated_at' => now()]);
        $this->queueLevel($orgId, (string) $level->id);
    }

    /**
     * The names an officer chooses from: the servers the bot account is in, or the roles of one server.
     *
     * @return array{items: list<array{id: string, name: string}>, message: string}
     */
    public function choices(User $by, string $orgId, string $accountId, ?string $guildId): array
    {
        $this->needManage($by, $orgId);
        $accountId = strtolower(trim($accountId));
        if (! in_array($accountId, array_column($this->botAccounts($orgId), 'id'), true)) {
            throw new SiteRefused(__('Choose a Discord bot account of this organization.'));
        }
        $refusal = null;
        $key = $this->accounts->key($accountId, $by, [self::USE], $refusal, __('The names of the Discord servers and roles.'));
        $token = $key?->token();
        if ($key === null || $token === null || $token === '') {
            throw new SiteRefused((string) ($refusal['message'] ?? __('The Discord bot account cannot be opened. An officer adds it again.')));
        }

        return trim((string) $guildId) === '' ? $this->api()->servers($token) : $this->api()->roles($token, trim((string) $guildId));
    }

    /** A member writes their own Discord user ID for this organization, or removes it (empty). */
    public function setMine(User $u, string $orgId, ?string $discordUserId): void
    {
        if (! self::ready() || ! Str::isUuid($orgId)) {
            throw new SiteRefused(__('This box is not ready for Discord roles yet.'));
        }
        $uid = (string) $u->getKey();
        $id = trim((string) $discordUserId);
        $row = DB::table('org_discord_members')->where('organization_id', $orgId)->where('user_id', $uid)->first(['id', 'discord_user_id']);
        if ($id === '') {
            if ($row !== null) {
                DB::table('org_discord_members')->where('id', $row->id)->delete();
                OrgDiscordPeople::unlinked($orgId, $uid); // W-1114: the groups that came from Discord
                // The role the node gave is taken. A take that fails stays in the grants and the sweep tries again.
                SyncDiscordRoles::dispatch($orgId, $uid);
            }

            return;
        }
        if (preg_match(self::ID, $id) !== 1) {
            throw new SiteRefused(__('Write your Discord user ID: a number of 15 to 20 digits. In Discord turn on the developer mode, press your name and choose "Copy User ID".'));
        }
        if (! $this->levels->isMember($uid, $orgId)) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        if (DB::table('org_discord_members')->where('organization_id', $orgId)->where('discord_user_id', $id)->where('user_id', '!=', $uid)->exists()) {
            throw new SiteRefused(__('Another member of this organization gave that Discord user ID.'));
        }
        if ($row === null) {
            DB::table('org_discord_members')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $uid, 'discord_user_id' => $id,
                'created_at' => now(), 'updated_at' => now()]);
        } elseif ((string) $row->discord_user_id !== $id) {
            DB::table('org_discord_members')->where('id', $row->id)->update(['discord_user_id' => $id, 'last_error' => null, 'updated_at' => now()] + OrgDiscordPeople::noProof());
            OrgDiscordPeople::unlinked($orgId, $uid); // W-1114: another account needs its own proof
        }
        SyncDiscordRoles::dispatch($orgId, $uid);
    }

    /**
     * Compares what the level of this person asks with the roles the node gave, and gives or takes.
     *
     * @return array{given: int, taken: int, retry: bool, error: ?string}
     */
    public function sync(string $orgId, string $userId): array
    {
        $out = ['given' => 0, 'taken' => 0, 'retry' => false, 'error' => null];
        if (! self::ready() || ! Str::isUuid($orgId) || ! Str::isUuid($userId)) {
            return $out;
        }
        $member = DB::table('org_discord_members')->where('organization_id', $orgId)->where('user_id', $userId)->first();
        $want = $member !== null ? $this->wanted($orgId, $userId, (string) $member->discord_user_id) : null;
        $grants = DB::table('org_discord_grants')->where('organization_id', $orgId)->where('user_id', $userId)->limit(20)->get();
        $has = false;
        foreach ($grants as $g) {
            if ($want !== null && $g->guild_id === $want['guild_id'] && $g->role_id === $want['role_id'] && $g->discord_user_id === $want['discord_user_id']) {
                $has = true;

                continue;
            }
            // A role the level no longer asks for: take it, with the bot account that gave it.
            $answer = $this->call('take', $orgId, (string) $g->account_id, (string) $g->linked_by, (string) $g->guild_id, (string) $g->discord_user_id, (string) $g->role_id);
            if ($answer['ok'] || $answer['gone']) {
                DB::table('org_discord_grants')->where('id', $g->id)->delete();
                $out['taken']++;
            } else {
                DB::table('org_discord_grants')->where('id', $g->id)->update(['last_error' => mb_substr($answer['message'], 0, 300), 'updated_at' => now()]);
                $out['retry'] = $out['retry'] || $answer['retry'];
                $out['error'] = $answer['message'];
            }
        }
        if ($want !== null && ! $has) {
            $answer = $this->call('give', $orgId, $want['account_id'], $want['linked_by'], $want['guild_id'], $want['discord_user_id'], $want['role_id']);
            if ($answer['ok']) {
                DB::table('org_discord_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $orgId, 'user_id' => $userId,
                    'guild_id' => $want['guild_id'], 'role_id' => $want['role_id'], 'discord_user_id' => $want['discord_user_id'],
                    'account_id' => $want['account_id'], 'linked_by' => $want['linked_by'], 'given_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $out['given']++;
            } else {
                $out['retry'] = $out['retry'] || $answer['retry'];
                $out['error'] = $answer['message'];
            }
        }
        if ($member !== null) {
            DB::table('org_discord_members')->where('id', $member->id)->update(['last_error' => $out['error'] !== null ? mb_substr($out['error'], 0, 300) : null,
                'checked_at' => now(), 'updated_at' => now()]);
        }

        return $out;
    }

    /**
     * The sweep: the members whose check is the oldest, then the given roles of people who removed
     * their Discord ID. Each person is one committed step.
     *
     * @param  callable(int, int, bool): void|null  $progress  done, total, without a problem
     * @return array{done: int, total: int, given: int, taken: int, problems: int}
     */
    public function sweep(int $limit, ?string $orgId = null, ?callable $progress = null): array
    {
        $out = ['done' => 0, 'total' => 0, 'given' => 0, 'taken' => 0, 'problems' => 0];
        if (! self::ready()) {
            return $out;
        }
        $limit = max(1, min(500, $limit));
        $pairs = DB::table('org_discord_members')->when($orgId !== null, fn ($q) => $q->where('organization_id', $orgId))
            ->orderByRaw('checked_at is not null')->orderBy('checked_at')->orderBy('id')->limit($limit)->get(['organization_id', 'user_id'])
            ->map(fn ($r) => [(string) $r->organization_id, (string) $r->user_id])->all();
        $left = $limit - count($pairs);
        if ($left > 0) {
            foreach (DB::table('org_discord_grants as g')->leftJoin('org_discord_members as m', fn ($j) => $j->on('m.organization_id', '=', 'g.organization_id')->on('m.user_id', '=', 'g.user_id'))
                ->whereNull('m.id')->when($orgId !== null, fn ($q) => $q->where('g.organization_id', $orgId))
                ->orderBy('g.updated_at')->limit($left)->get(['g.organization_id', 'g.user_id']) as $r) {
                $pairs[(string) $r->organization_id.'|'.(string) $r->user_id] = [(string) $r->organization_id, (string) $r->user_id];
            }
        }
        $out['total'] = count($pairs);
        foreach ($pairs as [$org, $user]) {
            $r = $this->sync($org, $user);
            $out['done']++;
            $out['given'] += $r['given'];
            $out['taken'] += $r['taken'];
            $out['problems'] += $r['error'] !== null ? 1 : 0;
            if ($progress !== null) {
                $progress($out['done'], $out['total'], $r['error'] === null);
            }
        }

        return $out;
    }

    /** What the page of one organization shows this person. */
    public function view(User $u, string $orgId): array
    {
        if (! self::ready() || ! Str::isUuid($orgId)) {
            return ['ready' => false];
        }
        $uid = (string) $u->getKey();
        $mine = DB::table('org_discord_members')->where('organization_id', $orgId)->where('user_id', $uid)->first(['discord_user_id', 'last_error', 'checked_at']);
        $manage = $this->levels->mayManage($u, $orgId);
        $out = [
            'ready' => true,
            'member' => $this->levels->isMember($uid, $orgId),
            'mine' => ['discord_user_id' => (string) ($mine->discord_user_id ?? ''), 'problem' => $mine !== null && $mine->last_error !== null ? (string) $mine->last_error : null,
                'has_role' => DB::table('org_discord_grants')->where('organization_id', $orgId)->where('user_id', $uid)->exists()],
            'manage' => $manage,
        ];
        if ($manage) {
            $out['levels'] = DB::table('org_member_levels')->where('organization_id', $orgId)->orderBy('position')->orderBy('name')->limit(OrgMemberLevels::MAX_LEVELS)
                ->get(['id', 'name', 'discord_guild_id', 'discord_role_id', 'discord_account_id'])
                ->map(fn ($l) => ['id' => (string) $l->id, 'name' => (string) $l->name, 'guild_id' => (string) ($l->discord_guild_id ?? ''),
                    'role_id' => (string) ($l->discord_role_id ?? ''), 'account_id' => (string) ($l->discord_account_id ?? '')])->values()->all();
            $out['accounts'] = $this->botAccounts($orgId);
            $out['given'] = DB::table('org_discord_grants')->where('organization_id', $orgId)->count();
            $out['problems'] = $this->problems($orgId);
        }

        return $out;
    }

    /** @return list<array{id: string, name: string, roles_on: bool}> the Discord bot accounts of the organization */
    public function botAccounts(string $orgId): array
    {
        $out = [];
        foreach ($this->accounts->listed($orgId) as $a) {
            if ($a['provider'] === self::BOT_PROVIDER) {
                $out[] = ['id' => $a['id'], 'name' => $a['name'], 'roles_on' => $this->accounts->useProblem($orgId, $a['id'], [self::USE]) === null];
            }
        }

        return $out;
    }

    /** @return list<array{name: string, message: string}> one plain line per member the last check failed for */
    private function problems(string $orgId): array
    {
        $rows = DB::table('org_discord_members')->where('organization_id', $orgId)->whereNotNull('last_error')->orderByDesc('checked_at')->limit(self::MAX_PROBLEMS)->get(['user_id', 'last_error']);
        $more = DB::table('org_discord_grants')->where('organization_id', $orgId)->whereNotNull('last_error')->orderByDesc('updated_at')->limit(self::MAX_PROBLEMS)->get(['user_id', 'last_error']);
        $rows = $rows->concat($more)->unique('user_id')->take(self::MAX_PROBLEMS);
        $names = $rows->isEmpty() ? collect() : DB::table('users')->whereIn('id', $rows->pluck('user_id')->all())->get(['id', 'name', 'display_name'])->keyBy('id');

        return $rows->map(fn ($r) => ['name' => (string) (($names[$r->user_id]->display_name ?? null) ?: ($names[$r->user_id]->name ?? '')), 'message' => (string) $r->last_error])->values()->all();
    }

    /** The role the level of this person asks for now, or null. */
    private function wanted(string $orgId, string $userId, string $discordUserId): ?array
    {
        $m = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('kind', 'member')->where('status', 'active')
            ->whereNull('deleted_at')->whereNotNull('level_id')->first(['level_id']);
        if ($m === null) {
            return null;
        }
        $l = DB::table('org_member_levels')->where('organization_id', $orgId)->where('id', $m->level_id)->first(['discord_guild_id', 'discord_role_id', 'discord_account_id', 'discord_linked_by']);
        if ($l === null || $l->discord_guild_id === null || $l->discord_role_id === null || $l->discord_account_id === null || $l->discord_linked_by === null) {
            return null;
        }

        return ['guild_id' => (string) $l->discord_guild_id, 'role_id' => (string) $l->discord_role_id, 'account_id' => (string) $l->discord_account_id,
            'linked_by' => (string) $l->discord_linked_by, 'discord_user_id' => $discordUserId];
    }

    /** One call of Discord with the bot of the organization, in the name of the officer who made the link. */
    private function call(string $what, string $orgId, string $accountId, string $linkedBy, string $guildId, string $discordUserId, string $roleId): array
    {
        $no = fn (string $message) => ['ok' => false, 'gone' => false, 'retry' => false, 'message' => $message];
        $officer = User::query()->find($linkedBy);
        if ($officer === null) {
            return $no(__('The officer who linked this role is no longer here. An officer saves the link of the level again.'));
        }
        $account = DB::table('org_accounts')->where('id', $accountId)->where('organization_id', $orgId)->first(['id', 'provider']);
        if ($account === null || (string) $account->provider !== self::BOT_PROVIDER) {
            return $no(__('The Discord bot account of this role was removed. An officer chooses a bot account for the level again.'));
        }
        $refusal = null;
        $key = $this->accounts->key($accountId, $officer, [self::USE], $refusal, __('Discord role of a membership level.'));
        $token = $key?->token();
        if ($key === null || $token === null || $token === '') {
            return $no((string) ($refusal['message'] ?? __('The Discord bot account cannot be opened. An officer adds it again.')));
        }

        return $what === 'give' ? $this->api()->give($token, $guildId, $discordUserId, $roleId) : $this->api()->take($token, $guildId, $discordUserId, $roleId);
    }

    /** After a link changed: every member of the level who gave a Discord ID is checked again. Bounded. */
    private function queueLevel(string $orgId, string $levelId): void
    {
        $ids = DB::table('org_memberships as ms')->join('org_discord_members as dm', fn ($j) => $j->on('dm.organization_id', '=', 'ms.organization_id')->on('dm.user_id', '=', 'ms.user_id'))
            ->where('ms.organization_id', $orgId)->where('ms.level_id', $levelId)->where('ms.status', 'active')->limit(OrgMemberLevels::MAX_LINES)->pluck('ms.user_id');
        foreach ($ids as $id) {
            SyncDiscordRoles::dispatch($orgId, (string) $id);
        }
    }

    private function needManage(User $by, string $orgId): void
    {
        if (! self::ready()) {
            throw new SiteRefused(__('This box is not ready for Discord roles yet.'));
        }
        if (! $this->levels->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }
}
