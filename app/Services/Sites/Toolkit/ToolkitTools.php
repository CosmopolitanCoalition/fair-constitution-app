<?php

namespace App\Services\Sites\Toolkit;

use App\Models\User;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use App\Services\Sites\SiteToolkits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W-1050: the toolkit requests by voice and through the assistant.
 *
 *   tkr_queue  how many requests wait, and the next ones by place and day. It names no person and no
 *              address: the answer can go to a model of another company.
 *   tkr_act    approve or refuse one request, order it, or mark it as sent or received. It always files
 *              a card. The card shows the person, the place and, for an order, if it is a real one
 *              that costs money. Nothing happens before the person approves the card.
 */
class ToolkitTools
{
    public const TOOLS = [self::QUEUE, self::ACT];

    public const QUEUE = 'tkr_queue';

    public const ACT = 'tkr_act';

    public const PAGE = '/settings/toolkits';

    /** Each act: the state a request must be in, and the state it goes to. An order has no new state. */
    public const ACTIONS = ['approve' => ['asked', 'approved'], 'refuse' => ['asked', 'refused'], 'order' => ['approved', null], 'sent' => ['approved', 'sent'], 'received' => ['sent', 'received']];

    private const NAMED = 5;

    /** The most requests a search for a name reads. */
    private const SEARCH = 300;

    public function __construct(private readonly Sites $sites, private readonly SiteToolkits $kits, private readonly ToolkitPrint $print) {}

    /** The values of the person's own words, for the spoken commands. */
    public static function words(string $message): array
    {
        $norm = trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $message)));

        return ['action' => (string) CommandWords::current()->heldValue('toolkit_actions', $norm), 'said' => $norm];
    }

    /** A real order costs money, so its card is a high-risk card: a spoken yes counts only after the card was read out. */
    public static function costsMoney(string $toolId, array $args): bool
    {
        return $toolId === self::ACT && ($args['mode'] ?? '') === 'prod';
    }

    /** Only the values the card shows, with the request the words mean. */
    public function prepared(string $userId, array $args): array
    {
        $action = (string) ($args['action'] ?? '');
        $which = trim((string) ($args['which'] ?? ''));
        // The brain names one person or place in "which": a name that is not there is nobody. The whole words of a person ("said") can also mean the next one.
        $named = $which !== '' && ! CommandWords::current()->is('toolkit_next', mb_strtolower($which));
        $out = ['action' => $action, 'which' => $which];
        if (! isset(self::ACTIONS[$action]) || ($r = $this->find($userId, $action, $named ? $which : (string) ($args['said'] ?? ''), $named)) === null) {
            return $out;
        }
        $parcel = $this->print->about([(string) $r->id])['parcels'][(string) $r->id] ?? $this->kits->parcelGuess($r);
        $out = ['action' => $action, 'request' => implode(', ', array_filter([$parcel['name'], (string) $r->place_name, substr((string) $r->asked_at, 0, 10)])), 'site' => (string) $r->site_title];
        if ($action === 'order') {
            $mode = $this->print->settings((string) $r->site_id)['mode'];
            $out += ['order' => $mode === 'prod' ? __('A real order. It costs money.') : __('A test order. Nothing is made and nothing is billed.'),
                'parcel' => implode(', ', array_filter(array_map(fn ($k) => $parcel[$k], ['name', 'company', 'address', 'city', 'region', 'postcode', 'country']))), 'mode' => $mode];
        }

        return $out + ['request_id' => (string) $r->id];
    }

    /** What is missing before the card, or null. */
    public function missing(string $userId, array $args): ?string
    {
        $action = (string) ($args['action'] ?? '');
        if (! isset(self::ACTIONS[$action])) {
            return __('Say what to do with the request: approve, refuse, order, sent or received. For example: approve the next toolkit.');
        }
        if (! isset($args['request_id'])) {
            return $this->siteRows($userId) === [] ? __('You edit no site with toolkit requests.')
                : __('No toolkit request waits for that. Page: :page', ['page' => self::PAGE]);
        }
        $r = DB::table('site_toolkit_requests')->where('id', $args['request_id'])->first();
        if ($action === 'order' && $r !== null) {
            if ($this->print->serviceName((string) $r->site_id) === null) {
                return __('No print service is connected for this site yet. Page: :page', ['page' => self::PAGE]);
            }
            if ($this->print->isOpen((string) $r->id)) {
                return __('This toolkit is ordered already.');
            }
        }

        return null;
    }

    /** @return array{text: string, data: array<string, mixed>} */
    public function run(string $userId, string $toolId, array $args): array
    {
        return $toolId === self::QUEUE ? $this->queue($userId) : $this->act($userId, $args);
    }

    private function queue(string $userId): array
    {
        $sites = $this->siteRows($userId);
        if ($sites === []) {
            return ['text' => __('You edit no site with toolkit requests.'), 'data' => ['sites' => []]];
        }
        $lines = [];
        $data = [];
        foreach ($sites as $s) {
            $view = $this->kits->view((object) $s);
            $c = $view['counts'];
            $lines[] = __(':site: :asked wait for an answer, :approved are approved, :sent are on their way.', ['site' => $s['title'], 'asked' => $c['asked'], 'approved' => $c['approved'], 'sent' => $c['sent']]);
            foreach (DB::table('site_toolkit_requests')->where('site_id', $s['id'])->where('state', 'asked')->orderBy('asked_at')->orderBy('id')->limit(self::NAMED)->get(['place_name', 'asked_at']) as $r) {
                $lines[] = '- '.__(':place, asked on :day.', ['place' => (string) ($r->place_name ?? __('No place')), 'day' => Carbon::parse($r->asked_at)->toDateString()]);
            }
            $data[] = ['site' => $s['title'], 'counts' => $c];
        }

        return ['text' => implode("\n", $lines)."\n".__('Page: :page', ['page' => self::PAGE]), 'data' => ['sites' => $data, 'href' => self::PAGE]];
    }

    /** One approved act. Reached only from the approval card. */
    private function act(string $userId, array $args): array
    {
        $action = (string) ($args['action'] ?? '');
        $user = User::query()->find($userId);
        $r = isset(self::ACTIONS[$action]) && $user !== null && SiteToolkits::ready() ? DB::table('site_toolkit_requests')->where('id', (string) ($args['request_id'] ?? ''))->first() : null;
        if ($r === null) {
            return ['text' => __('That request was not found.'), 'data' => []];
        }
        try {
            $site = $this->sites->site($user, (string) $r->site_id); // the person must still edit the site now
            [$from, $to] = self::ACTIONS[$action];
            if ((string) $r->state !== $from) {
                return ['text' => __('The request changed in between. Look at it on the page: :page', ['page' => self::PAGE]), 'data' => ['href' => self::PAGE]];
            }
            if ($to === null) {
                // The mode the card showed goes with the call. When the setting changed since, nothing is ordered.
                $text = $this->kits->send($site, $userId, (string) $r->id, ($args['mode'] ?? '') === 'prod' ? 'prod' : 'test');
            } else {
                $this->kits->setState($site, $userId, (string) $r->id, $to);
                $text = match ($to) {
                    'approved' => __('The request is approved.'),
                    'refused' => __('The request is refused.'),
                    'sent' => __('The request is marked as sent.'),
                    default => __('The request is marked as received.'),
                };
            }
        } catch (SiteRefused $e) {
            $text = $e->getMessage();
        }

        return ['text' => $text, 'data' => ['href' => self::PAGE]];
    }

    /** The oldest request in the right state that the words mean: by a place or a name in them, or the next one. */
    private function find(string $userId, string $action, string $which, bool $named): ?object
    {
        $sites = array_column($this->siteRows($userId), 'title', 'id');
        if ($sites === []) {
            return null;
        }
        $rows = DB::table('site_toolkit_requests')->whereIn('site_id', array_keys($sites))->where('state', self::ACTIONS[$action][0])
            ->orderBy('asked_at')->orderBy('id')->limit(self::SEARCH)->get()->all();
        $said = ' '.trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $which))).' ';
        $holds = fn (string $v): bool => ($v = trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $v)))) !== '' && \App\Services\Flows\Spoken\SpokenScript::holds($said, $v);
        $hit = null;
        foreach ($rows as $r) {
            if ($holds($this->kits->parcelGuess($r)['name'])) {
                $hit = $r;
                break;
            }
        }
        foreach ($hit === null ? $rows : [] as $r) {
            if ($holds((string) $r->place_name)) {
                $hit = $r;
                break;
            }
        }
        if ($hit === null && ! $named) {
            // Words that name nobody and no place mean the next one, and the card says who that is. An ordered toolkit stays
            // approved until its parcel leaves, so the next order is the first request with no open order.
            $open = $action === 'order' ? $this->print->openOf(array_map(fn ($r) => (string) $r->id, $rows)) : [];
            $free = array_values(array_filter($rows, fn ($r) => ! isset($open[(string) $r->id])));
            $hit = $free[0] ?? $rows[0] ?? null;
        }
        if ($hit !== null) {
            $hit->site_title = $sites[(string) $hit->site_id];
        }

        return $hit;
    }

    /** @return list<array{id: string, title: string}> the sites of the person that have a request */
    private function siteRows(string $userId): array
    {
        $user = User::query()->find($userId);
        if ($user === null || ! SiteToolkits::ready() || ! $this->sites->ready()) {
            return [];
        }
        $out = [];
        foreach ($this->sites->mine($user) as $row) {
            if ($row['site'] !== null && DB::table('site_toolkit_requests')->where('site_id', $row['site']['id'])->exists()) {
                $out[] = ['id' => $row['site']['id'], 'title' => $row['site']['title']];
            }
        }

        return $out;
    }
}
