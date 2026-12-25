<?php

namespace App\Services\Flows\Social;

use App\Services\Ads\AdAccounts;
use App\Services\Ads\AdCampaigns;
use App\Services\Credentials\AssetOwners;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\OpenSocial\OpenSocial;
use App\Services\Organizations\Discord\OrgDiscordRoles;
use App\Services\Organizations\Discord\OrgDiscordSetup;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Support\Facades\DB;

/**
 * W-1114: the services of the four guides of the social media manager (bring-posts, promote-post,
 * open-profile, discord-rooms).
 *
 * A read says where the page of the job is and whether the job is done. The last act of a guide looks at
 * what is there. It starts no ad, pays nothing and calls no outside service. The one act that changes
 * something is social.openstart, which switches on the open profile of the person.
 *
 * Practice answers with a made-up sample and writes nothing.
 */
final class SocialGuide
{
    private const ARCHIVE = '/workspace/post-archive';

    private const ADS = '/workspace/ads';

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $a = (array) ($p['answers'] ?? []);
        $org = (string) ($a['org']['id'] ?? '');

        return match ($id) {
            'social.export' => Rehearsal::open() ? self::state(true, __('Practice: the sample service has your file ready.')) : self::state($this->posts($holder) > 0, __('The page shows the steps for each service.'), self::ARCHIVE.'#so-get'),
            'social.upload' => $this->upload($holder),
            'social.archivetest' => $this->archiveCheck($holder),
            'social.adaccount' => $this->adAccount($holder),
            'social.adplan' => $this->adPlan($holder),
            'social.adtest' => $this->adCheck($holder),
            'social.openstart' => $this->openStart($holder, $p),
            'social.openread' => $this->openRead($holder, $a),
            'social.orgs' => $this->orgs($holder),
            'social.bot' => $this->bot($holder, $org),
            'social.server' => $this->server($holder, $org),
            'social.made' => $this->made($holder, $org),
            'social.discordtest' => $this->discordCheck($holder, (string) ($p['organization_id'] ?? '')),
        };
    }

    private static function state(bool $done, string $words, ?string $page = null): array
    {
        return ['status' => 'read', 'done' => $done, 'words' => $words, 'page' => $page];
    }

    private static function no(string $reason): array
    {
        return ['status' => 'refused', 'reason' => $reason];
    }

    // ── The archive ──────────────────────────────────────────────────────────────────────────

    private function posts(FlowHolder $holder): int
    {
        return array_sum(app(OutsideArchive::class)->listing($holder->user, 'me')['have'] ?? []);
    }

    private function upload(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample file arrived and the box read it.'));
        }
        $n = $this->posts($holder);

        return self::state($n > 0, $n > 0 ? trans_choice('{1} One post is in your archive.|[2,*] :count posts are in your archive.', $n, ['count' => $n]) : __('Your archive is empty still.'), self::ARCHIVE);
    }

    private function archiveCheck(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: 12 sample posts came in. Nothing is saved.')];
        }
        $n = $this->posts($holder);

        return $n > 0 ? ['status' => 'accepted', 'words' => trans_choice('{1} One post is in your archive.|[2,*] :count posts are in your archive.', $n, ['count' => $n])]
            : self::no(__('Your archive is empty still. Send the export file, or switch on a connected account. The box needs some minutes to read a large file.'));
    }

    // ── A paid ad ────────────────────────────────────────────────────────────────────────────

    private function adAccount(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample account may make ads.'));
        }
        $on = AdCampaigns::ready() ? array_filter(app(AdAccounts::class)->listing('user', (string) $holder->userId()), fn (array $a) => ! empty($a['on'])) : [];

        return self::state($on !== [], $on !== [] ? __('Ads are on for a connected account.') : __('Ads are off for all your accounts. Switch them on under "Accounts that may make ads".'), self::ADS.'#so-ad-acc');
    }

    private function newestAd(FlowHolder $holder): ?array
    {
        return AdCampaigns::ready() ? (app(AdCampaigns::class)->listing($holder->user, 'me')['ads'][0] ?? null) : null;
    }

    private function adPlan(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the plan of the sample ad costs 20 euros at the most.'));
        }
        $ad = $this->newestAd($holder);

        return self::state($ad !== null, $ad !== null ? __('The plan ":name" is saved. It costs :total at the most.', ['name' => $ad['name'], 'total' => $ad['total_label']]) : __('No plan is saved yet.'), self::ADS);
    }

    private function adCheck(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the sample plan is complete. No service was asked and nothing is paid.')];
        }
        $ad = $this->newestAd($holder);

        return $ad === null ? self::no(__('No plan is saved yet. Open the page of the ads and plan one.'))
            : ['status' => 'accepted', 'words' => $ad['name'].', '.$ad['platform_name'].': '.rtrim($ad['state_label'], '.').'. '.__('It costs :total at the most.', ['total' => $ad['total_label']])];
    }

    // ── The open profile ─────────────────────────────────────────────────────────────────────

    private function openStart(FlowHolder $holder, array $p): array
    {
        $handle = trim((string) ($p['handle'] ?? ''));
        if (Rehearsal::open()) {
            return $handle === '' ? self::no(__('Type a name first.')) : ['status' => 'accepted', 'words' => __('Practice: people would find you as :name. No profile is made.', ['name' => $handle])];
        }
        if (! empty(app(OpenSocial::class)->state($holder->user, 'me')['on'])) {
            return self::no(__('Your open profile is on already. Its name cannot change.'));
        }
        $r = app(OpenSocial::class)->start($holder->user, 'me', ['handle' => $handle, 'approve' => ($p['approve'] ?? '') === 'yes']);
        if ($r === null || isset($r['problem'])) {
            return self::no((string) ($r['problem'] ?? __('The open social network is not available on this box.')));
        }

        return ['status' => 'accepted', 'words' => __('Your open profile is on. People find you as :name.', ['name' => $r['name']])];
    }

    private function openRead(FlowHolder $holder, array $a): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'read', 'words' => __('Practice: :name', ['name' => (string) ($a['name']['handle'] ?? '').'@sample.example'])];
        }
        $s = app(OpenSocial::class)->state($holder->user, 'me');

        return ['status' => 'read', 'words' => ! empty($s['on']) ? (string) $s['name'] : __('Your open profile is off.')];
    }

    // ── An organization moves in from Discord ────────────────────────────────────────────────

    private function orgs(FlowHolder $holder): array
    {
        $items = Rehearsal::open() ? [['id' => 'sample', 'name' => __('Sample garden club')]]
            : array_map(fn (array $o) => ['id' => (string) $o['id'], 'name' => (string) $o['label']], array_slice(app(AssetOwners::class)->managed($holder->user, ['organization']), 0, 50));

        return ['status' => 'read', 'lines' => $items === [] ? [['key' => 'so_no_org']] : [],
            'items' => array_map(fn (array $i) => $i + ['line' => ['key' => 'so_org', 'args' => ['name' => $i['name']]]], $items)];
    }

    /** Why the person cannot do this for the organization, or null. */
    private function stopped(FlowHolder $holder, string $org): ?string
    {
        return ! OrgDiscordSetup::ready() || ! app(OrgMemberLevels::class)->ready() || ! app(OrgMemberLevels::class)->mayManage($holder->user, $org) ? __('Only an officer of the organization does this.') : null;
    }

    private function bot(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample club has a bot account.'));
        }
        if (($why = $this->stopped($holder, $org)) !== null) {
            return self::state(false, $why);
        }
        $have = app(OrgDiscordRoles::class)->botAccounts($org) !== [];

        return self::state($have, $have ? __('The bot account is there.') : __('The organization has no Discord bot account yet. Add one under "Outside accounts of the organization", with the token of the bot.'),
            '/organizations/'.rawurlencode($org).'?section=accounts#org-accounts');
    }

    private function server(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample server has 3 roles and 5 channels.'));
        }
        if (($why = $this->stopped($holder, $org)) !== null) {
            return self::state(false, $why);
        }
        $name = DB::table(OrgDiscordSetup::TABLE)->where('organization_id', $org)->orderByDesc('read_at')->value('guild_name');

        return self::state($name !== null, $name !== null ? __('The server :name was read.', ['name' => $name]) : __('No server was read yet.'), '/organizations/'.rawurlencode($org).'/discord');
    }

    /** @return array{0: int, 1: int} the groups and levels, and the rooms, that belong to a Discord server */
    private function linked(string $org): array
    {
        $n = DB::table('org_discord_links')->where('organization_id', $org)->groupBy('kind')->selectRaw('kind, count(*) as n')->pluck('n', 'kind');

        return [(int) ($n['role'] ?? 0), (int) ($n['channel'] ?? 0)];
    }

    private function made(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: 3 groups and 5 rooms are made for the sample club.'));
        }
        if (($why = $this->stopped($holder, $org)) !== null) {
            return self::state(false, $why);
        }
        $done = array_sum($this->linked($org)) > 0;

        return self::state($done, $done ? __('Groups or rooms are linked to the server.') : __('Nothing is made yet.'), '/organizations/'.rawurlencode($org).'/discord');
    }

    private function discordCheck(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: 3 groups and 5 rooms belong to the sample server. Discord was not asked.')];
        }
        if (($why = $this->stopped($holder, $org)) !== null) {
            return self::no($why);
        }
        [$roles, $rooms] = $this->linked($org);

        return $roles + $rooms > 0 ? ['status' => 'accepted', 'words' => __('Linked to Discord: groups and levels: :groups, rooms: :rooms.', ['groups' => $roles, 'rooms' => $rooms])]
            : self::no(__('Nothing is made yet. Open the page, read the server and make the groups and rooms.'));
    }
}
