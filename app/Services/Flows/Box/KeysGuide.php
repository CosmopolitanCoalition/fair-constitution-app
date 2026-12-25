<?php

namespace App\Services\Flows\Box;

use App\Http\Controllers\Personal\PaymentsController;
use App\Services\Broadcast\Broadcasts;
use App\Services\Broadcast\StreamTargets;
use App\Services\Credentials\AssetOwners;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Integrations\ConnectionCheck;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Services\Organizations\Discord\OrgDiscordRoles;
use App\Services\Organizations\OrgMemberLevels;
use App\Services\Organizations\OrgReferrals;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Sites\Sites;
use App\Services\Sites\SiteSearchServices;
use App\Services\Sites\Toolkit\ToolkitPrint;
use App\Services\Sites\Toolkit\TrepStar;
use App\Support\ReaderLanguage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rows W-1106, W-1107, W-0750, W-1046, W-1104, W-1105, W-0543, W-0606: the services of the guides whose one
 * missing part is a key or a sign-in of the person (discord-roles, site-search, toolkit-printing, take-payments,
 * first-broadcast, second-account).
 *
 * A guide never asks for a key. A read says where the page of the job is and whether the job is done.
 * The last act of each guide is the real test: it looks at what the outside service did, and says it.
 *
 * Practice: the reads answer with a made-up sample, and the test reaches no service (sample()).
 */
final class KeysGuide
{
    /** The places a first broadcast can go to: the services with a stream key. */
    public const STREAMS = ['youtube' => 'youtube_key', 'twitch' => 'twitch_key', 'facebook' => 'facebook_key', 'rtmp' => 'rtmp'];

    /** The same place through a sign-in in place of a key. A broadcast can go through either. */
    private const SIGNED_IN = ['youtube_key' => 'youtube', 'twitch_key' => 'twitch', 'facebook_key' => 'facebook'];

    public const USES = ['button', 'gift', 'dues', 'invites'];

    public function run(string $id, FlowHolder $holder, array $p): array
    {
        $a = (array) ($p['answers'] ?? []);

        return match ($id) {
            'keys.orgs' => $this->orgs($holder),
            'keys.bot' => $this->bot($holder, (string) ($a['org']['id'] ?? '')),
            'keys.roles' => $this->roles($holder, (string) ($a['org']['id'] ?? '')),
            'keys.roletest' => $this->rolesCheck($holder, (string) ($p['organization_id'] ?? '')),
            'keys.sites' => $this->sites($holder),
            'keys.mark' => $this->mark($holder, (string) ($a['site']['id'] ?? '')),
            'keys.figures' => $this->account($holder, SiteSearchServices::PROVIDER),
            'keys.pick' => $this->pick($holder, (string) ($a['site']['id'] ?? '')),
            'keys.figuretest' => $this->figuresCheck($holder, (string) ($p['site_id'] ?? '')),
            'keys.printer' => $this->account($holder, TrepStar::PROVIDER),
            'keys.printing' => $this->printing($holder, (string) ($a['site']['id'] ?? '')),
            'keys.printtest' => $this->printCheck($holder, (string) ($p['site_id'] ?? '')),
            'keys.owners' => $this->owners($holder),
            'keys.provider' => $this->provider($holder, (array) ($a['owner'] ?? [])),
            'keys.offer' => $this->offer($holder, (array) ($a['owner'] ?? []), (string) ($a['use']['value'] ?? '')),
            'keys.paytest' => $this->moneyCheck($holder, $p),
            'keys.stream' => $this->place($holder, self::stream($a['which']['value'] ?? null)),
            'keys.room' => $this->room(),
            'keys.streamtest' => $this->streamCheck($holder, self::stream($p['provider'] ?? null)),
            'keys.second' => $this->second($holder, self::kind($a['which']['value'] ?? null)),
            'keys.secondtest' => $this->secondCheck($holder, self::kind($p['provider'] ?? null)),
        };
    }

    private static function stream(mixed $v): string
    {
        return self::STREAMS[is_string($v) ? $v : ''] ?? self::STREAMS['youtube'];
    }

    private static function kind(mixed $v): string
    {
        return in_array($v, AccountGuide::KINDS, true) ? $v : AccountGuide::KINDS[0];
    }

    private static function state(bool $done, string $words, ?string $page): array
    {
        return ['status' => 'read', 'done' => $done, 'words' => $words, 'page' => $page];
    }

    private static function no(string $reason): array
    {
        return ['status' => 'refused', 'reason' => $reason];
    }

    /** @param  list<array{id: string, name: string, keep?: array<string, string>}>  $items */
    private static function items(array $items, string $none): array
    {
        return ['status' => 'read', 'lines' => $items === [] ? [['key' => $none]] : [],
            'items' => array_map(fn ($i) => $i + ['line' => ['key' => 'ke_item', 'args' => ['name' => $i['name']]]], $items)];
    }

    // ── Discord roles (W-1106) ───────────────────────────────────────────────────────────────

    private function orgs(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::items([['id' => 'sample', 'name' => __('Sample garden club')]], 'ke_no_org');
        }
        $items = [];
        foreach (app(AssetOwners::class)->managed($holder->user, ['organization']) as $o) {
            $items[] = ['id' => (string) $o['id'], 'name' => (string) $o['label']];
        }

        return self::items(array_slice($items, 0, 50), 'ke_no_org');
    }

    private function manages(FlowHolder $holder, string $org): bool
    {
        return app(OrgMemberLevels::class)->ready() && app(OrgMemberLevels::class)->mayManage($holder->user, $org);
    }

    private function bot(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample club has a bot account that may give and take roles.'), null);
        }
        $page = '/organizations/'.rawurlencode($org).'?section=accounts#org-accounts';
        if (! OrgDiscordRoles::ready() || ! $this->manages($holder, $org)) {
            return self::state(false, __('Only an officer of the organization does this.'), null);
        }
        $bots = app(OrgDiscordRoles::class)->botAccounts($org);
        if ($bots === []) {
            return self::state(false, __('The organization has no Discord bot account yet. Add one under "Outside accounts of the organization", with the token of the bot.'), $page);
        }

        return array_filter($bots, fn ($b) => $b['roles_on']) !== []
            ? self::state(true, __('The bot account is there, and it may give and take roles.'), $page)
            : self::state(false, __('The bot account is there. Switch on "Give and take roles" for it.'), $page);
    }

    private function roles(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the level Friend of the sample club has a role on its server.'), null);
        }
        if (! OrgDiscordRoles::ready() || ! $this->manages($holder, $org)) {
            return self::state(false, __('Only an officer of the organization does this.'), null);
        }
        $n = DB::table('org_member_levels')->where('organization_id', $org)->whereNotNull('discord_role_id')->count();

        return self::state($n > 0, $n > 0 ? trans_choice('{1} One level has a role.|[2,*] :count levels have a role.', $n, ['count' => $n])
            : __('No level has a role yet. Open the organization in the list, then "The role of each level".'), '/organizations/mine');
    }

    private function rolesCheck(FlowHolder $holder, string $org): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the bot gave one sample member the role of the level. Discord was not asked.')];
        }
        if (! OrgDiscordRoles::ready() || ! $this->manages($holder, $org)) {
            return self::no(__('Only an officer of the organization does this.'));
        }
        $r = app(OrgDiscordRoles::class)->sweep(25, $org);
        if ($r['problems'] > 0) {
            $first = app(OrgDiscordRoles::class)->view($holder->user, $org)['problems'][0]['message'] ?? __('Discord refused a change.');

            return self::no($first);
        }
        $held = DB::table('org_discord_grants')->where('organization_id', $org)->count();

        return $held > 0 ? ['status' => 'accepted', 'words' => trans_choice('{1} One member has a role now. Look at the server to see it.|[2,*] :count members have a role now. Look at the server to see them.', $held, ['count' => $held])]
            : self::no(__('No member has a role yet. A member writes their Discord user ID on the page "My organizations". Then test again.'));
    }

    // ── Search figures (W-1107) ──────────────────────────────────────────────────────────────

    private function sites(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::items([['id' => 'sample', 'name' => __('Sample garden club')]], 'ke_no_site');
        }
        $items = [];
        foreach (app(Sites::class)->ready() ? app(Sites::class)->mine($holder->user) : [] as $row) {
            if ($row['site'] !== null) {
                $items[] = ['id' => $row['site']['id'], 'name' => $row['site']['title']];
            }
        }

        return self::items(array_slice($items, 0, 50), 'ke_no_site');
    }

    /** The site when this person edits it, or null. */
    private function site(FlowHolder $holder, string $id): ?object
    {
        return SiteSearchServices::ready() ? rescue(fn () => app(Sites::class)->site($holder->user, $id), null, false) : null;
    }

    private function mark(FlowHolder $holder, string $id): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the mark of the search service is on the front page of the sample site.'), null);
        }
        $site = $this->site($holder, $id);
        if ($site === null) {
            return self::state(false, __('You do not edit this site.'), null);
        }
        $page = '/settings/sites/'.$site->id;
        $view = app(SiteSearchServices::class)->view($holder->user, $site);

        return match (true) {
            $view['live'] !== [] => self::state(true, __('The mark is on the front page now. Press "Verify" at the search service.'), $page),
            array_filter($view['marks']) !== [] => self::state(false, __('The mark is saved. Publish the site, so the search service can see it.'), $page),
            default => self::state(false, __('The site has no mark yet. Paste the mark under "Search services" on the page of the site, save it, and publish.'), $page),
        };
    }

    private function pick(FlowHolder $holder, string $id): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample site reads the figures of the sample account.'), null);
        }
        $site = $this->site($holder, $id);
        if ($site === null) {
            return self::state(false, __('You do not edit this site.'), null);
        }
        $on = ($site->search_integration_id ?? null) !== null;

        return self::state($on, $on ? __('The site has a search data connection.') : __('Choose your search account under "Search services" on the page of the site, and save.'), '/settings/sites/'.$site->id);
    }

    private function figuresCheck(FlowHolder $holder, string $id): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: 12 clicks and 340 views in the last 28 days. The numbers are made up.')];
        }
        $site = $this->site($holder, $id);
        if ($site === null) {
            return self::no(__('You do not edit this site.'));
        }
        $r = app(SiteSearchServices::class)->refresh($site);
        if (! $r['ok']) {
            return self::no($r['message']);
        }
        $f = DB::table('site_search_figures')->where('site_id', $site->id)->first();

        return ['status' => 'accepted', 'words' => trans_choice('{1} :clicks click and :views views in the last 28 days.|[2,*] :clicks clicks and :views views in the last 28 days.', (int) $f->clicks, ['clicks' => (int) $f->clicks, 'views' => (int) $f->views])];
    }

    // ── Toolkits (W-1050) ────────────────────────────────────────────────────────────────────

    private function printing(FlowHolder $holder, string $id): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample site has a print service and one product. It sends test orders.'), null);
        }
        $site = $this->toolkitSite($holder, $id);
        if ($site === null) {
            return self::state(false, __('You do not edit this site.'), null);
        }
        $print = app(ToolkitPrint::class);
        $page = '/settings/toolkits?site='.$site->id;
        if ($print->serviceName((string) $site->id) === null) {
            return self::state(false, __('Choose your account and write the number of your product under "Making and sending" on the page Toolkits, and save.'), $page);
        }

        return self::state(true, $print->settings((string) $site->id)['mode'] === 'prod' ? __('The site has a print service. It makes real orders.') : __('The site has a print service. It sends test orders.'), $page);
    }

    /** Asks the print service for the state of an order that does not exist. This guide orders nothing. */
    private function printCheck(FlowHolder $holder, string $id): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the print service takes the key. Nothing was ordered.')];
        }
        $site = $this->toolkitSite($holder, $id);
        if ($site === null) {
            return self::no(__('You do not edit this site.'));
        }
        $r = app(ToolkitPrint::class)->check($site);

        return $r['ok'] ? ['status' => 'accepted', 'words' => $r['message']] : self::no($r['message']);
    }

    /** The site when this person edits it, or null. */
    private function toolkitSite(FlowHolder $holder, string $id): ?object
    {
        return ToolkitPrint::ready() ? rescue(fn () => app(Sites::class)->site($holder->user, $id), null, false) : null;
    }

    // ── Payments (W-0750, W-1046, W-1104, W-1105) ────────────────────────────────────────────

    private function owners(FlowHolder $holder): array
    {
        if (Rehearsal::open()) {
            return self::items([['id' => 'sample', 'name' => __('Sample garden club'), 'keep' => ['type' => 'organization']]], 'ke_no_owner');
        }
        $items = [];
        foreach (app(AssetOwners::class)->managed($holder->user, AssetOwners::TYPES, 'spending') as $o) {
            $items[] = ['id' => (string) $o['id'], 'name' => (string) $o['label'], 'keep' => ['type' => (string) $o['type']]];
        }

        return self::items(array_slice($items, 0, 50), 'ke_no_owner');
    }

    private function mayMoney(FlowHolder $holder, string $type, string $id): bool
    {
        return app(PaymentAccounts::class)->ready() && in_array($type, AssetOwners::TYPES, true) && app(AssetOwners::class)->manages($holder->user, $type, $id, 'spending');
    }

    private function provider(FlowHolder $holder, array $owner): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample club has a payment provider in its test mode.'), null);
        }
        [$type, $id] = [(string) ($owner['type'] ?? ''), (string) ($owner['id'] ?? '')];
        if (! $this->mayMoney($holder, $type, $id)) {
            return self::state(false, __('You do not manage that holder.'), null);
        }
        $names = ReaderLanguage::list(DB::table('payment_accounts')->where('owner_type', $type)->where('owner_id', $id)
            ->whereIn('provider', PaymentProviders::ids(PaymentProviders::RECEIVE))->limit(10)->pluck('provider')->map(fn ($p) => (string) PaymentProviders::find((string) $p)?->name()));

        return $names !== '' ? self::state(true, __('Connected: :names.', ['names' => $names]), PaymentsController::hrefFor($type, $id))
            : self::state(false, __('No payment provider is connected yet. Choose the holder on the page, then follow the steps of the provider. The provider needs a key and the address for its notices.'), PaymentsController::hrefFor($type, $id));
    }

    /** The thing people pay for: a button, a gift button on the site, the price of a level, or the links of the members. */
    private function offer(FlowHolder $holder, array $owner, string $use): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample club has it already.'), null);
        }
        [$type, $id] = [(string) ($owner['type'] ?? ''), (string) ($owner['id'] ?? '')];
        if (! $this->mayMoney($holder, $type, $id)) {
            return self::state(false, __('You do not manage that holder.'), null);
        }
        if (in_array($use, ['dues', 'invites'], true) && $type !== 'organization') {
            return self::state(false, __('Only an organization has members with levels. Go back and choose an organization.'), null);
        }
        $n = $this->buttons($type, $id, $use)->count();
        if ($use === 'invites') {
            $links = app(OrgReferrals::class);
            $mine = $links->isOn($id) ? $links->mine($holder->user, $id) : null;

            return self::state(($mine['link'] ?? null) !== null, match (true) {
                $mine === null => __('Allow links on the page "My organizations", then make your own link.'),
                $mine['link'] === null => __('Links are allowed. Make your own link on the page "My organizations".'),
                default => __('Your link is there. Send it to one person to test it.'),
            }, '/organizations/mine');
        }

        return match ($use) {
            'gift' => self::state($n > 0, $n > 0 ? __('The gift button is there. Put the donation block on the site and publish it.') : __('Add a pay button first. Select "This is a donation. The giver chooses the amount." Then put the donation block on the site.'), $n > 0 ? '/settings/sites' : PaymentsController::hrefFor($type, $id)),
            'dues' => self::state($n > 0, $n > 0 ? __('A level has a price.') : __('No level has a price yet. Make a level and give it a price under "Prices of the levels".'), '/organizations/mine'),
            default => self::state($n > 0, $n > 0 ? __('The pay button is there. Share its link or its QR code.') : __('Make a pay button on the page of the payments.'), PaymentsController::hrefFor($type, $id)),
        };
    }

    private function buttons(string $type, string $id, string $use): Builder
    {
        $q = DB::table('payment_buttons as b')->join('payment_accounts as a', 'a.id', '=', 'b.account_id')->where('a.owner_type', $type)->where('a.owner_id', $id);
        if (! Schema::hasColumn('payment_buttons', 'kind')) {
            return $use === 'button' ? $q : $q->whereRaw('1 = 0');
        }

        return match ($use) {
            'gift' => $q->where('b.kind', 'gift'),
            'dues', 'invites' => $q->where('b.kind', 'dues'),
            default => $q->whereNull('b.kind'),
        };
    }

    private function moneyCheck(FlowHolder $holder, array $p): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: a sample payment of 5.00 USD arrived. No money moved.')];
        }
        [$type, $id] = [(string) ($p['owner_type'] ?? ''), (string) ($p['owner_id'] ?? '')];
        if (! $this->mayMoney($holder, $type, $id)) {
            return self::no(__('You do not manage that holder.'));
        }
        $use = in_array($p['use'] ?? null, self::USES, true) ? $p['use'] : 'button';
        $last = $this->buttons($type, $id, $use)->join('payment_reports as r', 'r.button_id', '=', 'b.id')->orderByDesc('r.paid_at')->first(array_merge(['r.amount_minor', 'r.currency'], Schema::hasColumn('payment_accounts', 'notice_at') ? ['a.notice_at'] : []));

        if ($last !== null) {
            $words = __('A payment of :amount arrived. It is on the list of the payment reports.', ['amount' => Money::show((int) $last->amount_minor, (string) $last->currency)]);
            // The return of the payer makes a report too. Later payments and refunds need the signed notices.
            if (Schema::hasColumn('payment_accounts', 'notice_at') && $last->notice_at === null) {
                $words .= ' '.__('But no payment notice of the provider arrived yet. Without it, repeat payments and refunds do not show. Compare the address for notices and its events at the provider with the payments page.');
            }

            return ['status' => 'accepted', 'words' => $words];
        }

        return self::no(__('No payment has arrived yet. Pay a small amount yourself. When you paid and nothing arrives, compare the address for notices and its events at the provider with the payments page.'));
    }

    // ── The first broadcast (W-0543) ─────────────────────────────────────────────────────────

    /** Whether the person saved a connection of one service, and where its setup page is. */
    private function account(FlowHolder $holder, string $provider): array
    {
        $p = Integrations::provider($provider);
        $name = (string) ($p['name'] ?? $provider);
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: :name is connected with a made-up key.', ['name' => $name]), null);
        }
        $page = '/connections/services/'.$provider.'/setup';
        $row = $this->rows($holder, $provider)->first(fn ($r) => (bool) $r->enabled);
        if ($row === null) {
            return self::state(false, __('Your :name is not connected yet. Open its setup page, finish it there, then come back here.', ['name' => $name]), $page);
        }
        $done = ! isset($p['oauth']) || app(OAuthAccounts::class)->connected(json_decode((string) $row->config, true) ?: []);

        return self::state($done, $done ? __('Your :name is saved on this box.', ['name' => $name]) : __('The settings of :name are saved. Sign in there now.', ['name' => $name]), $page);
    }

    /** @return list<string> every service that reaches the place of one stream key */
    private static function services(string $provider): array
    {
        return array_values(array_filter([$provider, self::SIGNED_IN[$provider] ?? null]));
    }

    /** The place of a first broadcast: the stream key of the person, the signed-in account, or an account of an organization. */
    private function place(FlowHolder $holder, string $provider): array
    {
        $open = null;
        foreach (self::services($provider) as $service) {
            $state = $this->account($holder, $service);
            if ($state['done']) {
                return $state;
            }
            // Settings that wait for the sign-in come before "not connected".
            $open = $open === null || $this->rows($holder, $service)->contains(fn ($r) => (bool) $r->enabled) ? $state : $open;
        }
        foreach (app(StreamTargets::class)->accounts((string) $holder->userId()) as $a) {
            if (isset($a['organization']) && in_array(StreamTargets::serviceOf($a), self::services($provider), true)) {
                return self::state(true, __('You can use the account :name.', ['name' => $a['name']]), null);
            }
        }
        // The setup page shows "Back to the guide" when it knows the guide.
        $open['page'] = $open['page'] === null ? null : $open['page'].'?back='.rawurlencode('/flows/first-broadcast');

        return $open;
    }

    private function room(): array
    {
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: the sample room is live for one minute. Nothing was sent out.'), null);
        }

        return Broadcasts::ready()
            ? self::state(false, __('Open your room and join the call. Press "Broadcast this room", choose the place, and press "Go live".'), '/civic/rooms/mine')
            : self::state(false, __('Broadcasting is not set up on this box. The owner of the box sets up the stream server first.'), '/connections/setup/stream_server');
    }

    private function streamCheck(FlowHolder $holder, string $provider): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: the service took the sample stream.')];
        }
        $rows = Schema::hasColumn('room_broadcasts', 'place_states')
            ? DB::table('room_broadcasts')->where('user_id', (string) $holder->userId())->orderByDesc('started_at')->limit(5)->get() : collect();
        foreach ($rows as $b) {
            foreach (json_decode((string) $b->targets, true) ?: [] as $i => $target) {
                if (! in_array(StreamTargets::serviceOf((array) $target), self::services($provider), true)) {
                    continue;
                }

                return match (Broadcasts::statesOf($b)[$i] ?? null) {
                    Broadcasts::ACCEPTED => ['status' => 'accepted', 'words' => __(':name took the stream. Look at the page of the service to see your room.', ['name' => (string) $target['name']])],
                    Broadcasts::REFUSED_STREAM => self::no(__(':name did not take the stream. Copy the stream key again at the service, save it here, and start the broadcast again.', ['name' => (string) $target['name']])),
                    default => self::no(__('The box has not sent a picture to :name yet. Stay in the room for a moment, then test again.', ['name' => (string) $target['name']])),
                };
            }
        }

        return self::no(__('You have not sent a room to this place yet. Start a broadcast in your room, then test again.'));
    }

    // ── A second account (W-0606) ────────────────────────────────────────────────────────────

    private function rows(FlowHolder $holder, string $provider): Collection
    {
        return Schema::hasTable('user_integrations') ? DB::table('user_integrations')->where('user_id', (string) $holder->userId())
            ->where(fn ($q) => $q->where('provider', $provider)->orWhere('provider', 'like', $provider.'.%'))->orderBy('created_at')->limit(20)->get() : collect();
    }

    private function signedIn(FlowHolder $holder, string $kind): Collection
    {
        return $this->rows($holder, $kind)->filter(fn ($r) => $r->enabled && app(OAuthAccounts::class)->connected(json_decode((string) $r->config, true) ?: []))->values();
    }

    private function second(FlowHolder $holder, string $kind): array
    {
        $name = (string) Integrations::provider($kind)['name'];
        if (Rehearsal::open()) {
            return self::state(true, __('Practice: two sample accounts are here, Home and Work.'), null);
        }
        $n = $this->signedIn($holder, $kind)->count();

        return self::state($n > 1, match (true) {
            $n > 1 => trans_choice('{1} You have :n account of this service.|[2,*] You have :n accounts of this service.', $n, ['n' => $n]),
            $n === 1 => __('You have one account. Open the card ":name", type a name such as Work under "Add another account", and sign in with the other account.', ['name' => $name]),
            default => __('You have no account of this service yet. Connect the first one, then add the second one.'),
        }, $n > 0 ? '/connections/services' : '/connections/services/'.$kind.'/setup');
    }

    private function secondCheck(FlowHolder $holder, string $kind): array
    {
        if (Rehearsal::open()) {
            return ['status' => 'accepted', 'words' => __('Practice: both sample accounts answered.')];
        }
        $rows = $this->signedIn($holder, $kind);
        if ($rows->count() < 2) {
            return self::no(__('Only one account of this service is signed in.'));
        }
        foreach ($rows as $r) {
            $answer = app(ConnectionCheck::class)->run((string) $holder->userId(), (string) $r->provider);
            if (! $answer['ok']) {
                return self::no((string) ((json_decode((string) $r->config, true) ?: [])['_label'] ?? $r->provider).': '.$answer['message']);
            }
        }

        return ['status' => 'accepted', 'words' => trans_choice('{1} All :n account answered.|[2,*] All :n accounts answered.', (int) $rows->count(), ['n' => $rows->count()])];
    }
}
