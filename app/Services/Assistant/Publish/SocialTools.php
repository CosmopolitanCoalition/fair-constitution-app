<?php

namespace App\Services\Assistant\Publish;

use App\Models\User;
use App\Services\Ads\AdCampaigns;
use App\Services\Ads\PostFigures;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Credentials\AssetOwners;
use App\Services\OpenSocial\OpenSocial;
use App\Services\Organizations\Groups\OrgRooms;
use App\Services\Organizations\OrgAssets;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\PlatformRules;
use App\Services\Publishing\Reposts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1114: the social media manager by voice and through the assistant.
 *
 *   smm_archive   how many posts the archive holds from each service, and the newest ones the words name
 *   smm_figures   the numbers of the newest posts, in each place and on this site
 *   smm_ads       the paid ads: where each one stands, its total and what it spent
 *   smm_profile   the open profile: its name, its followers, and who asks
 *   smm_rooms     the rooms of the organizations of the person
 *   smm_repost    makes drafts of one archived post. The drafts wait for their own approval.
 *   smm_ad_start  starts one ad that is made and paused. Its card shows the exact total, and a changed
 *                 total starts nothing.
 *   smm_ad_stop   stops one ad at once. It never costs money, so it asks no card.
 *
 * Every tool acts as the person: the services of the pages decide what the person may see and do.
 * The words name an organization by its name. With no name, the person's own posts are meant.
 */
final class SocialTools
{
    public const ARCHIVE = 'smm_archive';

    public const FIGURES = 'smm_figures';

    public const ADS = 'smm_ads';

    public const PROFILE = 'smm_profile';

    public const ROOMS = 'smm_rooms';

    public const REPOST = 'smm_repost';

    public const AD_START = 'smm_ad_start';

    public const AD_STOP = 'smm_ad_stop';

    public const TOOLS = [self::ARCHIVE, self::FIGURES, self::ADS, self::PROFILE, self::ROOMS, self::REPOST, self::AD_START, self::AD_STOP];

    public const ARCHIVE_PAGE = '/workspace/post-archive';

    public const ADS_PAGE = '/workspace/ads';

    public const FIGURES_PAGE = '/workspace/post-figures';

    public const PROFILE_PAGE = '/settings/open-profile';

    private const NAMED = 5;

    public function __construct(private readonly OutsideArchive $archive, private readonly Reposts $reposts, private readonly AdCampaigns $ads, private readonly PostFigures $figures,
        private readonly OpenSocial $open, private readonly OrgRooms $rooms, private readonly OrgAssets $orgs, private readonly AssetOwners $owners, private readonly PlatformRules $rules) {}

    /** Starting an ad spends money, so its card is a high-risk card. */
    public static function costsMoney(string $toolId): bool
    {
        return $toolId === self::AD_START;
    }

    // ── Before the card ──────────────────────────────────────────────────────────────────────

    /** Only the values the card shows. @return array<string, string> */
    public function prepared(string $userId, string $toolId, array $args): array
    {
        $said = self::plain((string) ($args['text'] ?? ''));
        $user = User::query()->find($userId);
        if ($user === null || ! in_array($toolId, [self::REPOST, self::AD_START, self::AD_STOP], true)) {
            return ['text' => $said];
        }

        return $toolId === self::REPOST ? $this->repostValues($user, $args, $said) : $this->adValues($user, $toolId, (string) ($args['ad'] ?? ''), $said);
    }

    private function repostValues(User $user, array $args, string $said): array
    {
        if (! $this->archive->ready() || ! $this->reposts->ready()) {
            return ['problem' => 'ready'];
        }
        [$owner, $name, $rest] = $this->who($user, self::unlead(self::REPOST, trim($said.' '.self::plain((string) ($args['owner'] ?? '')))));
        $places = self::plain((string) ($args['places'] ?? ''));
        $words = self::plain((string) ($args['post'] ?? ''));
        // The accounts of the owner whose service or name the words hold. A post is needed to ask for them, so the newest one stands in.
        $newest = $this->find($user, $owner, '');
        $accounts = $newest !== null ? ($this->reposts->preview($user, 'archive', (string) $newest['id'])['targets'] ?? []) : [];
        $picked = [];
        foreach ($accounts as $a) {
            foreach ([(string) $a['platform_name'], (string) $a['platform'], (string) $a['label']] as $called) {
                $called = self::plain($called);
                if ($called !== '' && str_contains(' '.($places !== '' ? $places : $rest).' ', ' '.$called.' ')) {
                    $picked[$a['account_kind'].':'.$a['account_ref']] ??= $a;
                    $rest = trim(str_replace(' '.$called.' ', ' ', ' '.$rest.' '));
                }
            }
        }
        $words = $words !== '' ? $words : $rest;
        $lex = CommandWords::current();
        $words = implode(' ', array_filter(explode(' ', $words), fn (string $w): bool => $w !== '' && ! $lex->isEither('social_small', $w)));
        $post = $this->find($user, $owner, $words);
        if ($post === null) {
            return ['problem' => $newest === null ? 'empty' : 'post', 'words' => $words];
        }
        if ($picked === []) {
            return ['problem' => 'places', 'places' => implode(', ', array_unique(array_column($accounts, 'platform_name')))];
        }

        return array_filter(['post' => Str::limit($post['text'] !== '' ? $post['text'] : (string) $post['title'], 160), 'from' => $this->rules->name($post['platform']).', '.self::day($post['posted_at']),
            'places' => implode(', ', array_map(fn ($a) => $a['platform_name'].' ('.$a['label'].')', $picked)), 'for' => $name, 'sending' => __('Only drafts are made. You approve each one on the page Outside posts.'),
            'post_id' => (string) $post['id'], 'accounts' => implode(' ', array_keys($picked))], fn ($v) => $v !== null && $v !== '');
    }

    /** The newest own post of the archive that holds the words. */
    private function find(User $user, string $owner, string $words): ?array
    {
        foreach ($this->archive->listing($user, $owner, ['q' => $words])['data'] ?? [] as $p) {
            if ($p['kind'] !== 'message' && ! $p['by_other']) {
                return $p;
            }
        }

        return null;
    }

    private function adValues(User $user, string $toolId, string $named, string $said): array
    {
        $can = $toolId === self::AD_START ? 'start' : 'stop';
        $said = ' '.trim(self::plain($named).' '.$said).' ';
        $all = array_values(array_filter($this->allAds($user), fn (array $a) => $a['can'][$can]));
        $hits = array_values(array_filter($all, fn (array $a) => ($n = self::plain($a['name'])) !== '' && str_contains($said, ' '.$n.' ')));
        // One ad needs no name. With more of them, only a name picks one: the wrong ad would spend the money.
        $ad = count($hits) === 1 ? $hits[0] : ($hits === [] && count($all) === 1 && $named === '' ? $all[0] : null);
        if ($ad === null) {
            return ['problem' => $all === [] ? 'no_ad' : 'which_ad', 'ads' => implode(', ', array_slice(array_column($all, 'name'), 0, self::NAMED))];
        }

        return array_filter(['ad' => $ad['name'], 'place' => $ad['platform_name'], 'account' => $ad['ad_account_name'], 'most_it_costs' => $ad['total_label'],
            'pays' => $can === 'start' ? __(':service bills your own ad account.', ['service' => $ad['platform_name']]) : null,
            'total' => $ad['total'], 'currency' => $ad['currency'], 'ad_id' => $ad['id']], fn ($v) => $v !== null && $v !== '');
    }

    /** What is missing before the card, or null. */
    public function missing(string $toolId, array $args): ?string
    {
        return match ($args['problem'] ?? null) {
            null => null,
            'ready' => __('The archive is not set up on this box yet.'),
            'empty' => __('Your archive is empty. Bring in an export file first. Page: :page', ['page' => self::ARCHIVE_PAGE]),
            'post' => __('No post in the archive holds the words ":words".', ['words' => $args['words'] ?? '']),
            'places' => ($args['places'] ?? '') === '' ? __('No connected account can take a post. Connect one on the page Connected services.')
                : __('Say where the post goes. You can choose: :places.', ['places' => $args['places']]),
            'which_ad' => __('Say the name of the ad: :ads.', ['ads' => $args['ads'] ?? '']),
            default => $toolId === self::AD_START ? __('No ad is ready to start. Plan one and make it at the service first. Page: :page', ['page' => self::ADS_PAGE])
                : __('No ad is running.'),
        };
    }

    // ── The answers and the acts ─────────────────────────────────────────────────────────────

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        $user = User::query()->find($userId);
        if ($user === null) {
            return self::said(__('That is not available yet.'), null);
        }
        $said = self::plain((string) ($args['text'] ?? ''));

        return match ($toolId) {
            self::ARCHIVE => $this->archived($user, $said),
            self::FIGURES => $this->numbers($user, $said),
            self::ADS => $this->adList($user),
            self::PROFILE => $this->profile($user, $said),
            self::ROOMS => $this->roomList($user, $said),
            self::REPOST => $this->repost($user, $args),
            self::AD_START => $this->startAd($user, $args),
            self::AD_STOP => $this->stopAd($user, $args),
            default => self::said(__('That tool is not built yet.'), null),
        };
    }

    private function archived(User $user, string $said): array
    {
        [$owner, , $rest] = $this->who($user, self::unlead(self::ARCHIVE, $said));
        $lex = CommandWords::current();
        $words = implode(' ', array_filter(explode(' ', $rest), fn (string $w): bool => $w !== '' && ! $lex->isEither('social_small', $w)));
        $list = $this->archive->listing($user, $owner, ['q' => $words]);
        if (($list['have'] ?? []) === []) {
            return self::said($list === null ? __('The archive is not set up on this box yet.') : __('Your archive is empty. Bring in an export file first. Page: :page', ['page' => self::ARCHIVE_PAGE]), self::ARCHIVE_PAGE);
        }
        $have = [];
        foreach ($list['have'] as $platform => $n) {
            $have[] = $this->rules->name((string) $platform).': '.$n;
        }
        $lines = [__('Posts in the archive: :have.', ['have' => implode(', ', $have)])];
        // The titles of private messages and the texts of other people stay on the page.
        $mine = array_values(array_filter($list['data'], fn (array $p) => $p['kind'] !== 'message' && ! $p['by_other']));
        if ($words !== '' && $mine === []) {
            $lines[] = __('No post in the archive holds the words ":words".', ['words' => $words]);
        }
        foreach (array_slice($mine, 0, self::NAMED) as $p) {
            $lines[] = '- '.$this->rules->name($p['platform']).', '.self::day($p['posted_at']).': '.self::short($p['text'] !== '' ? $p['text'] : (string) $p['title']);
        }

        return self::said(implode("\n", $lines), self::ARCHIVE_PAGE);
    }

    private function numbers(User $user, string $said): array
    {
        [$owner] = $this->who($user, $said);
        $rows = array_slice($this->figures->listing($user, $owner) ?? [], 0, self::NAMED);
        if ($rows === []) {
            return self::said(__('No post went out from this box yet.'), self::FIGURES_PAGE);
        }
        $lines = [];
        foreach ($rows as $r) {
            $parts = [];
            foreach (['seen' => __('seen'), 'liked' => __('liked'), 'answered' => __('answered'), 'shared' => __('shared')] as $k => $word) {
                isset($r['there'][$k]) && $parts[] = $word.' '.$r['there'][$k];
            }
            $line = '- '.$r['platform_name'].', '.self::short($r['text']).': '.($parts !== [] ? implode(', ', $parts) : __('no numbers yet')).'.';
            if ($r['site'] !== null) {
                $line .= ' '.__('On this site: liked :liked, answered :answered.', $r['site']);
            }
            $lines[] = $line;
        }

        return self::said(implode("\n", $lines), self::FIGURES_PAGE);
    }

    private function adList(User $user): array
    {
        $ads = array_slice($this->allAds($user), 0, self::NAMED * 2);
        if ($ads === []) {
            return self::said(__('You have no paid ad.'), self::ADS_PAGE);
        }

        return self::said(implode("\n", array_map(fn (array $a) => '- '.$a['name'].' ('.$a['platform_name'].'): '.rtrim($a['state_label'], '.').'. '.__('Total: :total.', ['total' => $a['total_label']])
            .($a['results'] !== null ? ' '.__('Spent: :spent.', ['spent' => $a['results']['spent_label']]) : ''), $ads)), self::ADS_PAGE);
    }

    private function profile(User $user, string $said): array
    {
        [$owner] = $this->who($user, $said);
        $s = $this->open->state($user, $owner);
        if (empty($s['on'])) {
            return self::said(__('The open profile is off. Switch it on here: :page', ['page' => self::PROFILE_PAGE]), self::PROFILE_PAGE);
        }

        return self::said(__('People follow you as :name. Followers: :n.', ['name' => $s['name'], 'n' => $s['followers']])
            .($s['asked'] > 0 ? ' '.__('People who ask to follow: :n.', ['n' => $s['asked']]) : ''), self::PROFILE_PAGE);
    }

    private function roomList(User $user, string $said): array
    {
        $ids = array_slice($this->orgs->orgsOf((string) $user->getKey()), 0, self::NAMED * 2);
        $lines = [];
        $first = null;
        $rows = $ids === [] ? collect() : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
        $named = $rows->filter(fn ($o) => str_contains(' '.$said.' ', ' '.self::plain((string) $o->name).' '));
        foreach ($named->isEmpty() ? $rows : $named as $o) {
            $rooms = array_column($this->rooms->listed($user, (string) $o->id), 'name');
            if ($rooms !== []) {
                $first ??= '/organizations/'.$o->id.'/groups-rooms';
                $lines[] = $o->name.': '.implode(', ', array_slice($rooms, 0, 20)).'.';
            }
        }

        return self::said($lines === [] ? __('Your organizations have no rooms yet.') : implode("\n", $lines), $first);
    }

    /** One approved card. The post and the accounts are checked again by the service. */
    private function repost(User $user, array $args): array
    {
        $targets = array_map(function (string $a): array {
            [$kind, $ref] = array_pad(explode(':', $a, 2), 2, '');

            return ['account_kind' => $kind, 'account_ref' => $ref];
        }, array_filter(explode(' ', (string) ($args['accounts'] ?? ''))));
        $r = $this->reposts->make($user, 'archive', (string) ($args['post_id'] ?? ''), $targets);

        return self::said($r['ok'] ? trans_choice('{1} One draft is made. Approve it on the page Outside posts: :page|[0,*] :count drafts are made. Approve each one on the page Outside posts: :page', count($targets), ['count' => count($targets), 'page' => PublishTools::PAGE])
            : (string) $r['message'], $r['ok'] ? PublishTools::PAGE : self::ARCHIVE_PAGE);
    }

    private function startAd(User $user, array $args): array
    {
        // The total the card showed goes with the call. When the plan changed since, nothing starts.
        $r = $this->ads->start($user, (string) ($args['ad_id'] ?? ''), (string) ($args['total'] ?? ''), (string) ($args['currency'] ?? ''));

        return self::said($r['ok'] ? __('The ad :name starts now. It costs :total at the most.', ['name' => $r['ad']['name'], 'total' => $r['ad']['total_label']]) : (string) $r['message'], self::ADS_PAGE);
    }

    private function stopAd(User $user, array $args): array
    {
        $r = $this->ads->stop($user, (string) ($args['ad_id'] ?? ''));

        return self::said($r['ok'] ? $r['ad']['name'].': '.$r['ad']['state_label'] : (string) $r['message'], self::ADS_PAGE);
    }

    // ── Small parts ──────────────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the ads of the person and of the organizations the person prepares posts for */
    private function allAds(User $user): array
    {
        if (! AdCampaigns::ready()) {
            return [];
        }
        $out = $this->ads->listing($user, 'me')['ads'] ?? [];
        foreach ($this->managed($user) as $o) {
            $out = [...$out, ...($this->ads->listing($user, (string) $o['id'])['ads'] ?? [])];
        }

        return $out;
    }

    /** @return list<array{type: string, id: string, label: string}> */
    private function managed(User $user): array
    {
        return array_slice(rescue(fn () => $this->owners->managed($user, ['organization']), [], false), 0, 20);
    }

    /** Whose posts the words mean: an organization that is named, or the person. @return array{0: string, 1: ?string, 2: string} the owner, its name, and the words without it */
    private function who(User $user, string $said): array
    {
        foreach ($this->managed($user) as $o) {
            $n = self::plain((string) $o['label']);
            if ($n !== '' && str_contains(' '.$said.' ', ' '.$n.' ')) {
                return [(string) $o['id'], (string) $o['label'], trim(str_replace(' '.$n.' ', ' ', ' '.$said.' '))];
            }
        }

        return ['me', null, $said];
    }

    /** The words after the start phrase of a tool. */
    private static function unlead(string $toolId, string $said): string
    {
        $phrases = array_map(self::plain(...), CommandWords::current()->said('tool_'.$toolId));
        usort($phrases, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($phrases as $p) {
            if ($p !== '' && ($at = strpos(' '.$said.' ', ' '.$p.' ')) !== false) {
                return trim(substr(' '.$said.' ', $at + strlen($p) + 1));
            }
        }

        return $said;
    }

    private static function plain(string $v): string
    {
        return trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $v)));
    }

    private static function short(string $v): string
    {
        return '"'.Str::limit(trim((string) preg_replace('/\s+/u', ' ', $v)), 80).'"';
    }

    private static function day(string $at): string
    {
        return Carbon::parse($at)->toDateString();
    }

    private static function said(string $text, ?string $page): array
    {
        return ['text' => $text, 'data' => $page === null ? [] : ['href' => $page]];
    }
}
