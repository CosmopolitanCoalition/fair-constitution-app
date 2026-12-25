<?php

namespace App\Services\Organizations\Discord;

use App\Jobs\Organizations\AskForDiscordAccount;
use App\Jobs\Organizations\ReadDiscordGroups;
use App\Jobs\Organizations\SyncDiscordRoles;
use App\Jobs\Organizations\SyncOrgRooms;
use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\Invites\OrganizationInvites;
use App\Services\Organizations\Groups\OrgGroups;
use App\Services\Organizations\OrgAccounts;
use App\Services\Organizations\OrgDues;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Sites\SiteRefused;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-1114: the people of a Discord server and the members of an organization.
 *
 * The box matches nobody by itself. A member writes their own Discord user ID (OrgDiscordRoles::setMine)
 * and then proves that the account is theirs, because a role on Discord opens rooms here:
 *   account  they connected their Discord account to the box, and Discord names the ID;
 *   name     they put a code in their name on the server for a moment, and the bot reads the name;
 *   officer  an officer who knows the person says so.
 * From then on the bot reads the roles of this one person now and then, and the person is in the groups
 * these roles are linked to. The box reads nobody else, and it writes nothing on the Discord server.
 *
 * An invitation goes out only when an officer asks for it: a link the officer shares, or a notice to the
 * members here who have not linked their account.
 */
class OrgDiscordPeople
{
    public const ACCOUNT = 'account';

    public const NAME = 'name';

    public const OFFICER = 'officer';

    private const CODE_MINUTES = 30;

    /** Letters and digits that are not taken for one another. */
    private const CODE_SIGNS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** The most people in the officer's list, each with one read of the name on Discord. */
    private const WAITING = 20;

    /** Notices to the members go out at most once in this time. */
    private const ASK_AGAIN_DAYS = 7;

    /** @var array<string, array{token: ?string, by: ?User, message: string}> the bot of each server, opened once for a run */
    private array $bots = [];

    public function __construct(private readonly OrgMemberLevels $levels, private readonly OrgAccounts $accounts) {}

    /** The columns of a proof, emptied. Nothing on a box that does not have them yet. @return array<string, null> */
    public static function noProof(): array
    {
        return OrgDiscordSetup::ready() ? array_fill_keys(['proved_at', 'proof', 'proof_code', 'proof_code_at', 'roles_read_at', 'roles_error'], null) : [];
    }

    /** The person has no Discord account here any more, or another one: the groups that came from Discord end. */
    public static function unlinked(string $orgId, string $userId): void
    {
        if (OrgDiscordSetup::ready() && DB::table('org_group_members')->where('organization_id', $orgId)->where('user_id', $userId)->where('source', OrgGroups::BY_DISCORD)->delete() > 0) {
            SyncOrgRooms::dispatch($orgId, null, $userId);
        }
    }

    // ── The member ───────────────────────────────────────────────────────────────────────────

    /** What the member sees about their own link. */
    public function mine(User $u, string $orgId): array
    {
        if (! OrgDiscordSetup::ready() || ! Str::isUuid($orgId)) {
            return ['ready' => false];
        }
        $row = $this->row($orgId, (string) $u->getKey());

        return [
            'ready' => true,
            'member' => $this->levels->isMember((string) $u->getKey(), $orgId),
            'servers' => $this->servers($orgId)->pluck('guild_name')->map(fn ($v) => (string) $v)->values()->all(),
            'discord_user_id' => (string) ($row->discord_user_id ?? ''),
            'proved' => ($row->proved_at ?? null) !== null, 'proof' => $row->proof ?? null,
            'can_sign_in' => $this->ownAccounts($u) !== [],
            'read_at' => ($row->roles_read_at ?? null) !== null ? Carbon::parse($row->roles_read_at)->toIso8601String() : null,
            'problem' => $row->roles_error ?? null,
        ];
    }

    /** A code the member puts in their name on the server. @return array{code: string, minutes: int, servers: list<string>} */
    public function code(User $u, string $orgId): array
    {
        $row = $this->needRow($u, $orgId);
        $servers = $this->servers($orgId);
        if ($servers->isEmpty()) {
            throw new SiteRefused(__('The organization has not read a Discord server yet. An officer does that first.'));
        }
        $code = 'SC-';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::CODE_SIGNS[random_int(0, strlen(self::CODE_SIGNS) - 1)];
        }
        DB::table('org_discord_members')->where('id', $row->id)->update(['proof_code' => $code, 'proof_code_at' => now(), 'updated_at' => now()]);

        return ['code' => $code, 'minutes' => self::CODE_MINUTES, 'servers' => $servers->pluck('guild_name')->map(fn ($v) => (string) $v)->values()->all()];
    }

    /** The bot looks for the code in the name of this one account. */
    public function checkCode(User $u, string $orgId): void
    {
        $row = $this->needRow($u, $orgId);
        if ($row->proof_code === null || $row->proof_code_at === null || Carbon::parse($row->proof_code_at)->lt(now()->subMinutes(self::CODE_MINUTES))) {
            throw new SiteRefused(__('The code is too old. Get a new code.'));
        }
        $said = null;
        foreach ($this->servers($orgId) as $s) {
            $m = $this->member($s, (string) $row->discord_user_id);
            foreach ($m['names'] as $name) {
                if (str_contains(mb_strtoupper($name), (string) $row->proof_code)) {
                    $this->proved($orgId, (string) $u->getKey(), self::NAME);

                    return;
                }
            }
            $said = $m['here'] ? $said : ($m['message'] ?: $said);
        }
        throw new SiteRefused($said ?? __('The code is not in your name on the server yet. Change your name there, then check again.'));
    }

    /** Discord names the account the member connected to this box. */
    public function bySignIn(User $u, string $orgId): void
    {
        $this->needReady();
        $uid = (string) $u->getKey();
        if (! $this->levels->isMember($uid, $orgId)) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        $typed = (string) ($this->row($orgId, $uid)->discord_user_id ?? '');
        $ids = [];
        foreach ($this->ownAccounts($u) as $provider) {
            $r = rescue(fn () => app(Integrations::class)->client($uid, $provider)?->get('/users/@me'), null, false);
            $id = $r !== null && $r->successful() ? (string) $r->json('id', '') : '';
            if (preg_match(OrgDiscordRoles::ID, $id) === 1) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            throw new SiteRefused(__('Connect your Discord account on the page "Connections" first, then come back.'));
        }
        $id = in_array($typed, $ids, true) ? $typed : $ids[0];
        $other = DB::table('org_discord_members')->where('organization_id', $orgId)->where('discord_user_id', $id)->where('user_id', '!=', $uid)->first(['id', 'user_id', 'proved_at']);
        if ($other !== null && $other->proved_at !== null) {
            throw new SiteRefused(__('Another member already showed that this Discord account is theirs. Ask an officer.'));
        }
        if ($other !== null) {
            // Somebody typed this ID without a proof. The proof is stronger.
            DB::table('org_discord_members')->where('id', $other->id)->delete();
            SyncDiscordRoles::dispatch($orgId, (string) $other->user_id);
        }
        if ($id !== $typed) {
            app(OrgDiscordRoles::class)->setMine($u, $orgId, $id);
        }
        $this->proved($orgId, $uid, self::ACCOUNT);
    }

    // ── The officer ──────────────────────────────────────────────────────────────────────────

    /** Counts, the members who wait for an officer, and what Discord refused. */
    public function view(User $by, string $orgId): array
    {
        $this->needManage($by, $orgId);
        $rows = DB::table('org_discord_members')->where('organization_id', $orgId);
        $asked = DB::table(OrgDiscordSetup::TABLE)->where('organization_id', $orgId)->max('asked_at');
        $bad = (clone $rows)->whereNotNull('roles_error')->orderByDesc('roles_read_at')->limit(50)->get(['user_id', 'roles_error']);
        $names = $this->names($bad->pluck('user_id')->all());

        return [
            'members' => DB::table('org_memberships')->where('organization_id', $orgId)->where('status', 'active')->whereNull('deleted_at')->distinct()->count('user_id'),
            'linked' => (clone $rows)->count(), 'proved' => (clone $rows)->whereNotNull('proved_at')->count(),
            'asked_at' => $asked !== null ? Carbon::parse($asked)->toIso8601String() : null,
            'problems' => $bad->map(fn ($r) => ['name' => $names[(string) $r->user_id] ?? '', 'message' => (string) $r->roles_error])->values()->all(),
        ];
    }

    /**
     * The members who wrote a Discord ID and did not prove it, with the name Discord shows for that ID.
     *
     * @return list<array{user_id: string, name: string, discord_name: ?string, message: ?string}>
     */
    public function waiting(User $by, string $orgId): array
    {
        $this->needManage($by, $orgId);
        $rows = DB::table('org_discord_members')->where('organization_id', $orgId)->whereNull('proved_at')->orderBy('created_at')->limit(self::WAITING)->get(['user_id', 'discord_user_id']);
        $names = $this->names($rows->pluck('user_id')->all());
        $servers = $this->servers($orgId);

        return $rows->map(function ($r) use ($names, $servers) {
            $shown = null;
            $said = null;
            foreach ($servers as $s) {
                $m = $this->member($s, (string) $r->discord_user_id);
                if ($m['names'] !== []) {
                    $shown = implode(' / ', array_unique($m['names']));
                    $said = null;
                    break;
                }
                $said = $m['message'] ?: $said;
            }

            return ['user_id' => (string) $r->user_id, 'name' => $names[(string) $r->user_id] ?? '', 'discord_name' => $shown, 'message' => $said];
        })->values()->all();
    }

    /** An officer who knows the person confirms the link. */
    public function confirm(User $by, string $orgId, string $userId): void
    {
        $this->needManage($by, $orgId);
        $userId = strtolower($userId);
        if ($userId === (string) $by->getKey()) {
            throw new SiteRefused(__('Another officer confirms your own account. Or use the code, or your connected Discord account.'));
        }
        if ($this->row($orgId, $userId) === null) {
            throw new SiteRefused(__('That member did not write a Discord user ID.'), 404);
        }
        $this->proved($orgId, $userId, self::OFFICER);
    }

    /**
     * The officer orders an invitation: a link that files a request to join, and a text around it. The box
     * sends it to nobody. The officer posts it on Discord with their own hands.
     *
     * @return array{url: string, text: string}
     */
    public function invite(User $by, string $orgId, ?int $days, ?Request $request = null): array
    {
        $this->needManage($by, $orgId);
        try {
            $made = app(OrganizationInvites::class)->create($by, $orgId, ['ttl_days' => $days], $request);
        } catch (InvalidArgumentException $e) {
            throw new SiteRefused($e->getMessage());
        }

        return ['url' => $made['url'], 'text' => __(':name has its own place now, with groups, rooms and calls. Join here: :url', ['name' => (string) $made['invite']->label, 'url' => $made['url']])];
    }

    /** The officer orders a notice to every member here who has not linked a Discord account. @return int how many people */
    public function ask(User $by, string $orgId): int
    {
        $this->needManage($by, $orgId);
        $first = DB::table(OrgDiscordSetup::TABLE)->where('organization_id', $orgId)->whereNotNull('applied_at')->orderBy('created_at')->value('id');
        if ($first === null) {
            throw new SiteRefused(__('Apply the setup of a Discord server first.'));
        }
        // The one update decides, so two presses at the same moment send one notice.
        if (DB::table(OrgDiscordSetup::TABLE)->where('id', $first)->where(fn ($q) => $q->whereNull('asked_at')->orWhere('asked_at', '<', now()->subDays(self::ASK_AGAIN_DAYS)))
            ->update(['asked_at' => now(), 'updated_at' => now()]) === 0) {
            throw new SiteRefused(trans_choice('{1} The members were asked in the last :days day. Wait a little.|[2,*] The members were asked in the last :days days. Wait a little.', self::ASK_AGAIN_DAYS, ['days' => self::ASK_AGAIN_DAYS]));
        }
        $count = self::notLinked($orgId)->count();
        if ($count > 0) {
            AskForDiscordAccount::dispatch($orgId, (string) $by->getKey());
        }

        return $count;
    }

    /** The active members without a Discord ID, one column user_id. */
    public static function notLinked(string $orgId): \Illuminate\Database\Query\Builder
    {
        return DB::table('org_memberships as ms')->where('ms.organization_id', $orgId)->where('ms.kind', 'member')->where('ms.status', 'active')->whereNull('ms.deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('org_discord_members as dm')->where('dm.organization_id', $orgId)->whereColumn('dm.user_id', 'ms.user_id'));
    }

    // ── The groups of a linked person ────────────────────────────────────────────────────────

    /**
     * Reads the roles of one linked person and puts them in the groups of these roles. When Discord
     * gives no clear answer for a server, nothing of that server changes.
     *
     * @return array{in: int, out: int, retry: bool, error: ?string}
     */
    public function readPerson(string $orgId, string $userId): array
    {
        $out = ['in' => 0, 'out' => 0, 'retry' => false, 'error' => null];
        $row = OrgDiscordSetup::ready() && Str::isUuid($orgId) && Str::isUuid($userId) ? $this->row($orgId, $userId) : null;
        if ($row === null || $row->proved_at === null || ! $this->levels->isMember($userId, $orgId)) {
            return $out;
        }
        $links = DB::table('org_discord_links')->where('organization_id', $orgId)->where('kind', 'role')->orderByDesc('position')->limit(1000)->get();
        $want = [];
        $keep = [];
        $level = null;
        foreach ($this->servers($orgId) as $s) {
            $here = $links->where('guild_id', $s->guild_id);
            if ($here->isEmpty()) {
                continue;
            }
            $m = $this->member($s, (string) $row->discord_user_id);
            if (! $m['ok']) {
                $out['error'] = $m['message'] ?: __('Discord did not answer.');
                $out['retry'] = $out['retry'] || $m['retry'];
                $keep = array_merge($keep, $here->where('target', 'group')->pluck('target_id')->map(fn ($v) => (string) $v)->all());

                continue;
            }
            foreach ($here as $l) {
                if (in_array((string) $l->discord_id, $m['roles'], true)) {
                    if ($l->target === 'group') {
                        $want[(string) $l->target_id] = true;
                    } else {
                        $level ??= [(string) $l->target_id, (string) $s->applied_by];
                    }
                }
            }
        }
        $known = $links->where('target', 'group')->pluck('target_id')->map(fn ($v) => (string) $v)->all();
        foreach (array_keys($want) as $group) {
            $out['in'] += OrgGroups::enter($orgId, (string) $group, $userId, OrgGroups::BY_DISCORD, null) ? 1 : 0;
        }
        $gone = array_values(array_diff($known, array_keys($want), $keep));
        $out['out'] = $gone === [] ? 0 : DB::table('org_group_members')->where('user_id', $userId)->whereIn('group_id', $gone)->where('source', OrgGroups::BY_DISCORD)->delete();
        if ($level !== null) {
            $this->giveLevel($orgId, $userId, $level[0], $level[1]);
        }
        DB::table('org_discord_members')->where('id', $row->id)->update(['roles_read_at' => now(), 'roles_error' => $out['error'] !== null ? mb_substr($out['error'], 0, 300) : null]);
        if ($out['in'] + $out['out'] > 0) {
            SyncOrgRooms::dispatch($orgId, null, $userId);
        }

        return $out;
    }

    /**
     * The sweep: the linked people whose roles were read the longest time ago. One person is one
     * committed step. It stops when Discord is busy, and the next run goes on.
     *
     * @param  callable(int, int): void|null  $progress
     * @return array{done: int, total: int, in: int, out: int, problems: int, stopped: bool}
     */
    public function sweep(int $limit, ?string $orgId = null, ?callable $progress = null): array
    {
        $out = ['done' => 0, 'total' => 0, 'in' => 0, 'out' => 0, 'problems' => 0, 'stopped' => false];
        if (! OrgDiscordSetup::ready()) {
            return $out;
        }
        $this->bots = [];
        $rows = DB::table('org_discord_members as m')->whereNotNull('m.proved_at')->when($orgId !== null, fn ($q) => $q->where('m.organization_id', $orgId))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('org_discord_links as l')->whereColumn('l.organization_id', 'm.organization_id')->where('l.kind', 'role'))
            ->orderByRaw('m.roles_read_at is not null')->orderBy('m.roles_read_at')->orderBy('m.id')->limit(max(1, min(500, $limit)))->get(['m.organization_id', 'm.user_id']);
        $out['total'] = $rows->count();
        foreach ($rows as $r) {
            $n = $this->readPerson((string) $r->organization_id, (string) $r->user_id);
            $out['done']++;
            $out['in'] += $n['in'];
            $out['out'] += $n['out'];
            $out['problems'] += $n['error'] !== null ? 1 : 0;
            $progress !== null && $progress($out['done'], $out['total']);
            if ($n['retry']) {
                $out['stopped'] = true;
                break;
            }
        }

        return $out;
    }

    /** A person with no level gets the level of their role, in the name of the officer who applied the setup. */
    private function giveLevel(string $orgId, string $userId, string $levelId, string $officerId): void
    {
        $free = DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('kind', 'member')->where('status', 'active')
            ->whereNull('deleted_at')->whereNull('level_id')->exists();
        // A level with a price is for the person to pay, not for a role to give.
        if (! $free || $this->levels->isLocked($levelId) || isset(app(OrgDues::class)->prices($orgId, null)[$levelId])) {
            return;
        }
        $officer = User::query()->find($officerId);
        try {
            $officer !== null && $this->levels->setMemberLevel($officer, $orgId, $userId, $levelId);
        } catch (SiteRefused) {
            // The officer does not manage the members any more. The person stays without a level.
        }
    }

    private function proved(string $orgId, string $userId, string $how): void
    {
        DB::table('org_discord_members')->where('organization_id', $orgId)->where('user_id', $userId)
            ->update(['proved_at' => now(), 'proof' => $how, 'proof_code' => null, 'proof_code_at' => null, 'roles_read_at' => null, 'roles_error' => null, 'updated_at' => now()]);
        ReadDiscordGroups::dispatch($orgId, $userId);
    }

    /** The servers of an organization the bot reads people of. */
    private function servers(string $orgId): \Illuminate\Support\Collection
    {
        return DB::table(OrgDiscordSetup::TABLE)->where('organization_id', $orgId)->orderBy('created_at')->limit(20)
            ->get(['id', 'organization_id', 'guild_id', 'guild_name', 'account_id', 'read_by', 'applied_by']);
    }

    /** One read of one person on one server, in the name of the officer who set the server up. */
    private function member(object $server, string $discordUserId): array
    {
        $bot = $this->bots[(string) $server->id] ??= $this->bot($server);

        return $bot['token'] === null ? ['ok' => false, 'here' => false, 'retry' => false, 'roles' => [], 'names' => [], 'message' => $bot['message']]
            : OrgDiscordSetup::api()->member($bot['token'], (string) $server->guild_id, $discordUserId);
    }

    /** @return array{token: ?string, message: ?string} */
    private function bot(object $server): array
    {
        $officer = User::query()->find($server->applied_by ?? $server->read_by);
        if ($officer === null || ! $this->levels->mayManage($officer, (string) $server->organization_id)) {
            return ['token' => null, 'message' => __('The officer who set up this Discord server no longer manages the members. An officer reads the server again and applies the setup.')];
        }
        $refusal = null;
        $token = $this->accounts->key((string) $server->account_id, $officer, [OrgDiscordRoles::USE], $refusal, __('The Discord roles of linked members, for their groups.'))?->token();

        return $token !== null && $token !== '' ? ['token' => $token, 'message' => null]
            : ['token' => null, 'message' => (string) ($refusal['message'] ?? __('The Discord bot account cannot be opened. An officer adds it again.'))];
    }

    /** The Discord sign-ins of this person on this box. @return list<string> */
    private function ownAccounts(User $u): array
    {
        return DB::table('user_integrations')->where('user_id', (string) $u->getKey())->where('enabled', true)
            ->where(fn ($q) => $q->where('provider', 'discord')->orWhere('provider', 'like', 'discord.%'))->orderBy('created_at')->limit(5)->pluck('provider')->map(fn ($v) => (string) $v)->all();
    }

    private function row(string $orgId, string $userId): ?object
    {
        return DB::table('org_discord_members')->where('organization_id', $orgId)->where('user_id', $userId)->first();
    }

    private function needRow(User $u, string $orgId): object
    {
        $this->needReady();
        $row = Str::isUuid($orgId) ? $this->row($orgId, (string) $u->getKey()) : null;
        if ($row === null) {
            throw new SiteRefused(__('Write your Discord user ID first.'));
        }

        return $row;
    }

    /** @return array<string, string> */
    private function names(array $ids): array
    {
        return $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->mapWithKeys(fn ($u) => [(string) $u->id => (string) ($u->display_name ?: $u->name)])->all();
    }

    private function needReady(): void
    {
        if (! OrgDiscordSetup::ready()) {
            throw new SiteRefused(__('This box is not ready for groups and rooms from Discord yet.'));
        }
    }

    private function needManage(User $by, string $orgId): void
    {
        $this->needReady();
        if (! $this->levels->mayManage($by, $orgId)) {
            throw new SiteRefused(__('You do not manage the members of that organization.'), 403);
        }
    }
}
