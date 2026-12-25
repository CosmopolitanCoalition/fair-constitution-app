<?php

namespace App\Services\Ads;

use App\Models\User;
use App\Services\Integrations\Integrations;
use App\Services\OutsideArchive\Connected\ReadRefused;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Payments\Money;
use App\Services\Publishing\OutsidePosts;
use App\Services\Publishing\PostAccounts;
use App\Services\Publishing\PostDraft;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1114. Paid ads for own posts. The platform charges the ad account of the owner; this box moves no money
 * and keeps no card data.
 *
 *   draft     prepared here. Nothing is at the platform.
 *   making    the box makes the ad at the platform, paused. The platform holds the hard total and the end date.
 *   paused    it is there and spends nothing.
 *   starting  a named person confirmed the exact total. The box compares the total at the platform and starts it.
 *   running   it spends. The results are read a few times an hour.
 *   stopping  a stop was asked. The box asks the platform each minute until the platform says yes.
 *   stopped   the platform said that it stopped. It starts again only with a new confirmation.
 *   failed    the platform did not take it.
 *
 * NOTHING IS SPENT WITHOUT A CONFIRMATION: only begin() turns an ad on, and only from "starting", which only
 * start() sets, for the exact total, by a person who may confirm for the owner at that moment and at the start.
 *
 * THE STOP ALWAYS WORKS: it waits for no lease, no switched use and no running step. It writes "stopping"
 * first, over any other state, and then calls the platform. A start that was on its way sees that and stops
 * the ad again, and the box looks once more some minutes later.
 *
 * Methods answer ['ok' => true, 'ad' => ...] or ['ok' => false, 'status', 'message'].
 */
class AdCampaigns
{
    public const TABLE = 'outside_ad_campaigns';

    public const CATEGORIES = ['none', 'politics', 'jobs', 'housing', 'credit'];

    /** Where the post of an ad comes from: one this box sent, one of the archive, or the address of a pin. */
    public const SOURCES = ['sent', 'archive', 'link'];

    /** The states in which the platform may hold an ad that is on, or that comes on. */
    private const LIVE = ['starting', 'running', 'stopping'];

    /** The ages a platform can choose by. */
    public const AGES = [18, 65];

    private const LEASE_SECONDS = 300;

    private const MOST = 200;

    public function __construct(private readonly AdAccounts $accounts) {}

    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** True while an ad is due. The scheduler asks this before it starts a run. */
    public static function waits(): bool
    {
        return self::ready() && DB::table(self::TABLE)->where('next_at', '<=', now())->exists();
    }

    // ── What a page shows ────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null the ads and the accounts of an owner, or null when the person does not prepare ads there */
    public function listing(User $user, ?string $owner): ?array
    {
        $who = $this->accounts->managed($user, $owner);
        if ($who === null || ! self::ready()) {
            return null;
        }
        $rows = DB::table(self::TABLE)->where('owner_type', $who[0])->where('owner_id', $who[1])->orderByDesc('created_at')->limit(self::MOST)->get()->all();

        return [
            'ads' => $this->present($user, $rows), 'accounts' => $this->accounts->listing(...$who), 'can_confirm' => $this->accounts->confirms($user, ...$who),
            'currencies' => Money::CURRENCIES, 'most_days' => self::mostDays(), 'ages' => self::AGES,
            'categories' => array_map(fn (string $c) => ['key' => $c, 'label' => self::categoryLabel($c)], self::CATEGORIES),
        ];
    }

    public function show(User $user, string $id): ?array
    {
        $row = $this->mine($user, $id);

        return $row === null ? null : $this->present($user, [$row])[0];
    }

    /** The ad accounts at the platform behind one connected account, asked now. */
    public function choices(User $user, ?string $owner, string $accountId): array
    {
        $who = $this->accounts->managed($user, $owner);
        $a = $who !== null ? $this->accounts->find($who[0], $who[1], $accountId) : null;
        if ($a === null || ! AdSenders::has($a->platform)) {
            return self::no(404, __('That account is not here.'));
        }
        try {
            [$client, $config] = $this->accounts->open($a->platform, $a->org ? null : $a->id, $a->org ? $a->id : null, $user);
            $found = AdSenders::make($a->platform)->accounts($client, $config);
        } catch (ReadRefused $e) {
            return self::no(422, AdAccounts::words($a->platform, self::code($e)));
        }

        return ['ok' => true, 'ad_accounts' => array_map(fn (array $x) => $x + ['usable' => Money::known($x['currency'])], $found)];
    }

    /** @param  list<object>  $rows */
    private function present(User $user, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $people = array_values(array_unique(array_filter(array_merge(...array_map(fn ($r) => [$r->created_by, $r->confirmed_by, $r->stopped_by], $rows)))));
        $names = [];
        foreach (DB::table('users')->whereIn('id', $people)->get() as $u) {
            $names[(string) $u->id] = (string) (($u->display_name ?? null) ?: ($u->name ?? ''));
        }
        $confirms = $this->accounts->confirms($user, (string) $rows[0]->owner_type, (string) $rows[0]->owner_id);

        return array_map(function (object $r) use ($names, $confirms): array {
            $post = json_decode((string) $r->post, true) ?: [];
            $results = json_decode((string) $r->results, true) ?: null;
            $currency = (string) $r->currency;
            $why = json_decode((string) $r->message, true);
            $made = isset((json_decode((string) $r->outside, true) ?: [])['ad']);

            return [
                'id' => (string) $r->id, 'is_ad' => true, // a page shows an ad apart from a normal post
                'owner' => $r->owner_type === 'user' ? 'me' : (string) $r->owner_id, 'platform' => (string) $r->platform, 'platform_name' => (string) (Integrations::provider((string) $r->platform)['name'] ?? $r->platform),
                'account_id' => (string) ($r->connection_id ?? $r->org_account_id), 'ad_account' => (string) $r->ad_account, 'ad_account_name' => $r->ad_account_name, 'name' => (string) $r->name,
                'post' => ['kind' => (string) $r->source_kind, 'id' => $r->source_id, 'text' => $post['text'] ?? '', 'url' => $post['url'] ?? null],
                'audience' => json_decode((string) $r->audience, true), 'category' => (string) $r->category, 'category_label' => self::categoryLabel((string) $r->category), 'advertiser' => (string) $r->advertiser,
                'total' => Money::decimal((int) $r->total_minor, $currency), 'currency' => $currency, 'total_label' => Money::show((int) $r->total_minor, $currency),
                'starts_at' => PostDraft::time($r->starts_at), 'ends_at' => PostDraft::time($r->ends_at),
                'state' => (string) $r->state, 'state_label' => self::stateLabel((string) $r->state), 'end_reason' => $r->end_reason, 'end_label' => $r->end_reason !== null ? self::endLabel((string) $r->end_reason) : null,
                'message' => is_array($why) ? AdAccounts::words((string) $r->platform, $why) : null,
                'results' => $results === null ? null : ['spent_label' => Money::show((int) $results['spent'], $currency), 'left_label' => Money::show(max(0, (int) $r->total_minor - (int) $results['spent']), $currency)] + $results,
                'read_at' => PostDraft::time($r->read_at),
                'made_by' => $names[(string) $r->created_by] ?? null, 'confirmed_by' => $names[(string) $r->confirmed_by] ?? null, 'confirmed_at' => PostDraft::time($r->confirmed_at),
                'started_at' => PostDraft::time($r->started_at), 'stopped_by' => $names[(string) $r->stopped_by] ?? null, 'stop_asked_at' => PostDraft::time($r->stop_asked_at), 'stopped_at' => PostDraft::time($r->stopped_at),
                'manage' => AdAccounts::part((string) $r->platform)['manage'] ?? null,
                'can' => [
                    'change' => $r->state === 'draft', 'make' => in_array($r->state, ['draft', 'failed'], true),
                    'start' => $confirms && $made && in_array($r->state, ['paused', 'stopped'], true) && $r->end_reason !== 'lost' && Carbon::parse((string) $r->ends_at)->isFuture(),
                    'stop' => in_array($r->state, ['making', 'starting', 'running', 'stopping'], true), 'remove' => self::removable($r),
                ],
            ];
        }, $rows);
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'draft' => __('Prepared here'),
            'making' => __('Being made at the service, paused'),
            'paused' => __('Paused. It spends nothing.'),
            'starting' => __('Starting'),
            'running' => __('Running'),
            'stopping' => __('Stopping. The box asks the service until it says yes.'),
            'stopped' => __('Stopped'),
            default => __('Not made'),
        };
    }

    private static function endLabel(string $reason): string
    {
        return match ($reason) {
            'ended' => __('The end date came.'),
            'limit' => __('The total was spent.'),
            'account' => __('The account was disconnected or its ads were switched off.'),
            'owner' => __('The organization or the person is no longer active here.'),
            'outside' => __('It was paused at the service.'),
            'lost' => __('The box can no longer reach the account.'),
            default => __('A person stopped it.'),
        };
    }

    private static function categoryLabel(string $category): string
    {
        return match ($category) {
            'politics' => __('Elections, politics or a public question'),
            'jobs' => __('A job'),
            'housing' => __('Housing'),
            'credit' => __('Credit, insurance or another money service'),
            default => __('None of these. It is not political advertising.'),
        };
    }

    // ── Preparing one ────────────────────────────────────────────────────────────────────────

    /**
     * Saves a new ad, or a change of one that is still a draft. Nothing goes to the platform. The ad account
     * is asked for now, so its currency is the currency of the platform and never a typed one.
     *
     * @param  array<string, mixed>  $in
     */
    public function save(User $user, array $in, ?string $id = null): array
    {
        $old = null;
        if ($id !== null) {
            $old = $this->mine($user, $id);
            if ($old === null) {
                return self::no(404, __('That ad was not found.'));
            }
            if ($old->state !== 'draft') {
                return self::no(409, __('This ad is at the service already. Make a new one to change it.'));
            }
        }
        $who = $old !== null ? [(string) $old->owner_type, (string) $old->owner_id] : (self::ready() ? $this->accounts->managed($user, $in['owner'] ?? null) : null);
        if ($who === null) {
            return self::no(403, __('You may not prepare ads there.'));
        }
        $a = $this->accounts->find($who[0], $who[1], (string) $in['account_id']);
        if ($a === null) {
            return self::no(422, __('That account is not here.'));
        }
        if (! AdSenders::has($a->platform)) {
            return self::no(422, AdAccounts::part($a->platform)['none'] ?? __('This service has no ads here.'));
        }
        $post = $this->post($user, $who, $a->platform, (string) $in['post']['kind'], (string) $in['post']['id']);
        if (is_string($post)) {
            return self::no(422, $post);
        }
        $offer = $this->choices($user, $who[0] === 'user' ? 'me' : $who[1], $a->id);
        if (! $offer['ok']) {
            return $offer;
        }
        $pay = collect($offer['ad_accounts'])->firstWhere('id', (string) $in['ad_account']);
        if ($pay === null) {
            return self::no(422, __('Choose one of the ad accounts the service named.'));
        }
        if (! $pay['usable']) {
            return self::no(422, __('This box cannot count in the currency of that ad account: :currency.', ['currency' => $pay['currency']]));
        }
        $currency = strtoupper($pay['currency']);
        $total = Money::minor((string) $in['total'], $currency);
        if ($total === null) {
            return self::no(422, __('Give the total as a plain number, for example 25 or 25.50. The most is :most.', ['most' => Money::show(Money::MAX_UNITS * 10 ** Money::digits($currency), $currency)]));
        }
        $row = [
            'connection_id' => $a->org ? null : $a->id, 'org_account_id' => $a->org ? $a->id : null, 'platform' => $a->platform,
            'ad_account' => mb_substr($pay['id'], 0, 80), 'ad_account_name' => mb_substr($pay['name'], 0, 200), 'currency' => $currency, 'name' => mb_substr(trim((string) $in['name']), 0, 80),
            'source_kind' => (string) $in['post']['kind'], 'source_id' => $post['source'], 'post' => json_encode(array_diff_key($post, ['source' => 1]), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'audience' => json_encode(['countries' => array_values(array_unique(array_map('strtoupper', $in['countries'])))] + array_filter(['age_min' => $in['age_min'] ?? null, 'age_max' => $in['age_max'] ?? null], fn ($v) => $v !== null)),
            'category' => (string) $in['category'], 'advertiser' => mb_substr(trim((string) ($in['advertiser'] ?? '')) ?: $this->ownerName(...$who), 0, 100),
            'total_minor' => $total, 'starts_at' => Carbon::parse((string) ($in['starts_at'] ?? null ?: 'now'))->utc(), 'ends_at' => Carbon::parse((string) $in['ends_at'])->utc(), 'updated_at' => now(),
        ];
        $problems = $this->problems((object) ($row + ['outside' => null]));
        if ($problems !== []) {
            return self::no(422, $problems[0]) + ['problems' => $problems];
        }
        if ($old !== null) {
            if (DB::table(self::TABLE)->where('id', $old->id)->where('state', 'draft')->update($row) === 0) {
                return self::no(409, __('This ad is at the service already. Make a new one to change it.'));
            }

            return ['ok' => true, 'ad' => $this->show($user, (string) $old->id)];
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert($row + ['id' => $id, 'owner_type' => $who[0], 'owner_id' => $who[1], 'state' => 'draft', 'created_by' => (string) $user->getKey(), 'created_at' => now()]);

        return ['ok' => true, 'ad' => $this->show($user, $id)];
    }

    /** @return list<string> what stands in the way of an ad, each as one sentence */
    private function problems(object $row): array
    {
        $plan = AdPlan::of($row);
        $out = [];
        if ($plan->ends->lt($plan->start()->copy()->addDay())) {
            $out[] = __('An ad runs for one day at least. Choose a later end.');
        }
        if ($plan->ends->gt($plan->start()->copy()->addDays(self::mostDays()))) {
            $out[] = trans_choice('{1} An ad runs for :days day at most.|[2,*] An ad runs for :days days at most.', self::mostDays(), ['days' => self::mostDays()]);
        }
        if ($plan->ageMin !== null && $plan->ageMax !== null && $plan->ageMin > $plan->ageMax) {
            $out[] = __('The youngest age is above the oldest age.');
        }
        if (in_array($plan->category, ['jobs', 'housing', 'credit'], true) && ($plan->ageMin !== null || $plan->ageMax !== null)) {
            $out[] = __('An ad for a job, housing or credit is for all adults. Leave the ages empty.');
        }

        return [...$out, ...AdSenders::make((string) $row->platform)->problems($plan)];
    }

    /** What the platform calls the post, or one sentence. Only an own post is promoted. @return array<string, mixed>|string */
    private function post(User $user, array $who, string $platform, string $kind, string $id): array|string
    {
        $none = __('That post was not found.');
        if ($kind === 'link') {
            if ($platform !== 'pinterest') {
                return __('Choose a post that went out from this box, or one of your archive.');
            }

            return preg_match('#^(?:https://(?:[a-z]+\.)*pinterest\.[a-z.]+/pin/(?:[^/]*--)?)?(\d{6,25})/?$#i', trim($id), $m) === 1
                ? ['source' => null, 'id' => $m[1], 'url' => 'https://www.pinterest.com/pin/'.$m[1].'/', 'text' => ''] : __('Give the address of your pin. It has the word "pin" and a long number.');
        }
        if (! Str::isUuid($id)) {
            return $none;
        }
        $place = ['facebook' => 'page_id', 'instagram' => 'ig_user_id', 'linkedin' => 'page_id'][$platform] ?? null;
        if ($kind === 'sent') {
            $p = Schema::hasTable(OutsidePosts::TABLE) ? DB::table(OutsidePosts::TABLE)->where('id', $id)->where('owner_type', $who[0])->where('owner_id', $who[1])->whereNull('deleted_at')->first() : null;
            if ($p === null) {
                return $none;
            }
            if ($p->state !== 'sent' || (string) $p->outside_id === '') {
                return __('This post is not out yet. Send it first.');
            }
            if ($p->platform !== $platform) {
                return __('This post is on another service than the account.');
            }
            $from = $place !== null ? app(PostAccounts::class)->find($who[0], $who[1], $p->account_kind, $p->account_ref) : null;

            return ['source' => $id, 'id' => (string) $p->outside_id, 'url' => $p->outside_url, 'text' => Str::limit((string) $p->body, 200), 'page' => (string) ($from['config'][$place ?? ''] ?? '')];
        }
        $p = app(OutsideArchive::class)->own($user, strtolower($id));
        if ($p === null || [(string) $p->owner_type, (string) $p->owner_id] !== $who) {
            return $none;
        }
        if (! OutsideArchive::mayOpen($p)) {
            return $p->kind === 'message' ? __('A private message is never promoted.') : __('Another person wrote this. It cannot be promoted.');
        }
        if ($p->platform !== $platform) {
            return __('This post is on another service than the account.');
        }

        return (string) $p->outside_id === '' ? __('The box does not know the number of this post at the service, so it cannot promote it.')
            : ['source' => strtolower($id), 'id' => (string) $p->outside_id, 'url' => $p->link, 'text' => Str::limit(OutsideArchive::wholeText($p), 200), 'page' => ''];
    }

    /** The word to make the ad at the platform. It is made paused. */
    public function make(User $user, string $id): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::no(404, __('That ad was not found.'));
        }
        if (! in_array($row->state, ['draft', 'failed'], true)) {
            return self::no(409, __('This ad is at the service already.'));
        }
        $problems = $this->problems($row);
        if ($problems !== []) {
            return self::no(422, $problems[0]) + ['problems' => $problems];
        }
        $set = DB::table(self::TABLE)->where('id', $row->id)->whereIn('state', ['draft', 'failed'])->update(['state' => 'making', 'created_by' => (string) $user->getKey(), 'tries' => 0, 'message' => null, 'next_at' => now(), 'updated_at' => now()]);

        return $set === 0 ? self::no(409, __('This ad is at the service already.')) : ['ok' => true, 'ad' => $this->show($user, $id)];
    }

    // ── The confirmation and the stop ────────────────────────────────────────────────────────

    /**
     * A named person confirms the exact total. Only then the ad starts. The typed total and its currency must be
     * the ones of the ad, so nobody starts an ad with a number they did not read.
     */
    public function start(User $user, string $id, string $total, string $currency): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::no(404, __('That ad was not found.'));
        }
        if (! $this->accounts->confirms($user, (string) $row->owner_type, (string) $row->owner_id)) {
            return self::no(403, __('Only an officer of the organization confirms the total of an ad.'));
        }
        if (! in_array($row->state, ['paused', 'stopped'], true) || $row->end_reason === 'lost' || ! isset(AdPlan::of($row)->ids['ad'])) { // the ad itself is the last part that is made
            return self::no(409, __('This ad cannot start now.'));
        }
        if (! Carbon::parse((string) $row->ends_at)->isFuture()) {
            return self::no(409, __('The end date of this ad has passed. Make a new one.'));
        }
        if (self::spent($row) >= (int) $row->total_minor) {
            return self::no(409, __('The total of this ad is spent. Make a new one.'));
        }
        if (strtoupper($currency) !== $row->currency || Money::minor($total, (string) $row->currency) !== (int) $row->total_minor) {
            return self::no(422, __('The total you confirmed is not the total of this ad: :total.', ['total' => Money::show((int) $row->total_minor, (string) $row->currency)]));
        }
        $set = DB::table(self::TABLE)->where('id', $row->id)->where('state', $row->state)->update([
            'state' => 'starting', 'confirmed_by' => (string) $user->getKey(), 'confirmed_at' => now(), 'confirmed_minor' => (int) $row->total_minor, 'end_reason' => null, 'stopped_by' => null,
            'stop_asked_at' => null, 'stopped_at' => null, 'message' => null, 'tries' => 0, 'next_at' => now(), 'updated_at' => now(),
        ]);

        return $set === 0 ? self::no(409, __('This ad cannot start now.')) : ['ok' => true, 'ad' => $this->show($user, $id)];
    }

    /** Stops an ad now. Who prepares ads for the owner may stop each of them. */
    public function stop(User $user, string $id): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::no(404, __('That ad was not found.'));
        }
        if (in_array($row->state, ['draft', 'failed'], true)) {
            return ['ok' => true, 'ad' => $this->show($user, $id)]; // nothing is at the platform
        }
        $this->askStop($row, 'person', (string) $user->getKey());
        $this->halt((string) $row->id);

        return ['ok' => true, 'ad' => $this->show($user, $id)];
    }

    /** Takes an ad out of the list. An ad that may spend is stopped first. */
    public function remove(User $user, string $id): array
    {
        $row = $this->mine($user, $id);
        if ($row === null) {
            return self::no(404, __('That ad was not found.'));
        }

        return DB::table(self::TABLE)->where('id', $row->id)->where('state', $row->state)->whereNotIn('state', ['making', ...self::LIVE])->delete() === 0
            ? self::no(409, __('Stop this ad first.')) : ['ok' => true];
    }

    /** "stopping" is written over every state, whoever works on the ad now. */
    private function askStop(object $row, string $reason, ?string $by = null): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->where('state', '!=', 'stopping')->update([
            'state' => 'stopping', 'end_reason' => $reason, 'stopped_by' => $by, 'stop_asked_at' => now(), 'stopped_at' => null, 'message' => null, 'tries' => 0, 'next_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Asks the platform to stop the ad. True when the platform said yes. Until then the clock asks again. */
    private function halt(string $id): bool
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null || $row->state !== 'stopping') {
            return true;
        }
        $plan = AdPlan::of($row);
        $why = null;
        if (isset($plan->ids['campaign'])) {
            try {
                [$client] = $this->accounts->open((string) $row->platform, $row->connection_id, $row->org_account_id, null, true);
                $sender = AdSenders::make((string) $row->platform);
                try {
                    $sender->turn($client, $plan, false);
                } catch (ReadRefused $e) {
                    if ($e->reason === 'no_answer' || $sender->state($client, $plan)['on']) { // one that is off already needs no yes
                        throw $e;
                    }
                }
            } catch (ReadRefused $e) {
                $why = self::code($e);
            } catch (\Throwable $e) {
                Log::warning('ads: a stop did not work', ['ad' => $id, 'error' => get_class($e)]); // the message may hold an address
                $why = ['code' => 'no_answer'];
            }
        }
        if ($why !== null) {
            // A day after its end the platform ended it by itself, so the box asks no more.
            $gone = $why['code'] === 'account_gone' || Carbon::parse((string) $row->ends_at)->addDay()->isPast();
            DB::table(self::TABLE)->where('id', $id)->where('state', 'stopping')->update(($gone ? ['state' => 'stopped', 'end_reason' => 'lost'] : [])
                + ['message' => json_encode($gone ? ['code' => 'lost'] : $why, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'tries' => DB::raw('tries + 1'), 'next_at' => $gone ? null : now()->addMinutes($row->tries < 10 ? 1 : 5), 'updated_at' => now()]);

            return false;
        }
        // One that was ever confirmed is looked at once more: a start on its way at that moment may land later.
        DB::table(self::TABLE)->where('id', $id)->where('state', 'stopping')->update(['state' => 'stopped', 'stopped_at' => now(), 'message' => null, 'tries' => 0,
            'next_at' => $row->confirmed_at !== null && isset($plan->ids['campaign']) ? now()->addMinutes(5) : null, 'updated_at' => now()]);

        return true;
    }

    // ── When something goes ──────────────────────────────────────────────────────────────────

    /**
     * An account goes, or its ads are switched off. With $gone the sign-in is about to be deleted, so the ads
     * stop now, while the platform can still be reached. One the platform did not answer for is marked "lost".
     * It never holds the change back: the platform itself ends the ad at its total and its end date.
     */
    public static function accountGoes(string $column, string $id, bool $gone): void
    {
        rescue(function () use ($column, $id, $gone): void {
            if (self::ready()) {
                app(self::class)->stopAll(DB::table(self::TABLE)->where($column, $id)->whereIn('state', ['making', ...self::LIVE])->limit(self::MOST)->get()->all(), 'account', $gone);
            }
        });
    }

    /** The same for a person's own connection, named by its service. */
    public static function connectionGoes(string $userId, string $provider): void
    {
        $id = self::ready() ? DB::table('user_integrations')->where('user_id', $userId)->where('provider', $provider)->value('id') : null;
        $id === null || self::accountGoes('connection_id', (string) $id, true);
    }

    /** The account of a person ends: their own ads stop. */
    public static function ownerClosed(string $userId): void
    {
        rescue(function () use ($userId): void {
            if (self::ready()) {
                app(self::class)->stopAll(DB::table(self::TABLE)->where('owner_type', 'user')->where('owner_id', $userId)->whereIn('state', ['making', ...self::LIVE])->limit(self::MOST)->get()->all(), 'owner', true);
            }
        });
    }

    /** @param  list<object>  $rows */
    private function stopAll(array $rows, string $reason, bool $now): void
    {
        foreach ($rows as $row) {
            $this->askStop($row, $reason);
            if ($now && ! $this->halt((string) $row->id)) {
                DB::table(self::TABLE)->where('id', $row->id)->where('state', 'stopping')->update(['state' => 'stopped', 'end_reason' => 'lost', 'message' => json_encode(['code' => 'lost']), 'next_at' => null, 'updated_at' => now()]);
            }
        }
    }

    // ── The clock ────────────────────────────────────────────────────────────────────────────

    /** Works on the ads that are due until the time is up; stops first. Returns how many steps were made. */
    public function due(float $seconds): int
    {
        if (! self::ready()) {
            return 0;
        }
        $until = microtime(true) + $seconds;
        $n = 0;
        while (microtime(true) < $until) {
            $row = DB::table(self::TABLE)->where('next_at', '<=', now())->where(fn ($q) => $q->where('state', 'stopping')->orWhereNull('lease_until')->orWhere('lease_until', '<', now()))
                ->orderByRaw("case when state = 'stopping' then 0 else 1 end")->orderBy('next_at')->first(['id']);
            if ($row === null) {
                break;
            }
            $this->work((string) $row->id);
            $n++;
        }

        return $n;
    }

    /** One step for one ad. */
    public function work(string $id): void
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null || $row->next_at === null) {
            return;
        }
        if ($row->state === 'stopping') { // no lease holds a stop back
            $this->halt($id);

            return;
        }
        // The next time is written before the work. A step that dies waits for it and never runs in a circle.
        $claimed = DB::table(self::TABLE)->where('id', $id)->where('state', $row->state)->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<', now()))
            ->update(['lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'next_at' => now()->addSeconds(self::LEASE_SECONDS)]);
        if ($claimed === 0) {
            return;
        }
        try {
            match ($row->state) {
                'making' => $this->build($row),
                'starting' => $this->begin($row),
                'running' => $this->watch($row),
                'stopped' => $this->lookAgain($row),
                default => $this->set($row, ['next_at' => null]),
            };
        } catch (ReadRefused $e) {
            $this->refused($row, $e);
        } catch (\Throwable $e) {
            Log::warning('ads: a step did not work', ['ad' => $id, 'state' => $row->state, 'error' => get_class($e)]);
            $this->refused($row, new ReadRefused('refused', 'odd_answer'));
        } finally {
            DB::table(self::TABLE)->where('id', $id)->update(['lease_until' => null]);
        }
    }

    /** Writes only while the ad is still in the state the step began with. */
    private function set(object $row, array $change): bool
    {
        return DB::table(self::TABLE)->where('id', $row->id)->where('state', $row->state)->update($change + ['updated_at' => now()]) === 1;
    }

    private function build(object $row): void
    {
        $person = User::query()->find($row->created_by);
        if ($person === null || ! $this->accounts->manages($person, (string) $row->owner_type, (string) $row->owner_id)) {
            throw new ReadRefused('refused', 'use_off');
        }
        $plan = AdPlan::of($row, fn (array $ids) => DB::table(self::TABLE)->where('id', $row->id)->update(['outside' => json_encode($ids), 'lease_until' => now()->addSeconds(self::LEASE_SECONDS), 'updated_at' => now()]));
        [$client, $config] = $this->accounts->open((string) $row->platform, $row->connection_id, $row->org_account_id, $person);
        $sender = AdSenders::make((string) $row->platform);
        $sender->make($client, $plan, $config);
        $there = $sender->state($client, $plan);
        if ($there['on']) { // the platform did not keep it paused
            $this->askStop($row, 'person');
            DB::table(self::TABLE)->where('id', $row->id)->where('state', 'stopping')->update(['message' => json_encode(['code' => 'is_on'])]);

            return;
        }
        if ($there['total'] !== $plan->total) {
            throw new ReadRefused('refused', 'other_total');
        }
        $this->set($row, ['state' => 'paused', 'message' => null, 'tries' => 0, 'next_at' => null]);
    }

    /** Starts a confirmed ad. Everything is checked again at this moment. */
    private function begin(object $row): void
    {
        $officer = User::query()->find($row->confirmed_by);
        if ($officer === null || ! $this->accounts->confirms($officer, (string) $row->owner_type, (string) $row->owner_id) || ! $this->stands($row)) {
            throw new ReadRefused('refused', 'no_confirm');
        }
        if ((int) $row->confirmed_minor !== (int) $row->total_minor || Carbon::parse((string) $row->confirmed_at)->lt(now()->subDay()) || Carbon::parse((string) $row->ends_at)->isPast()) {
            throw new ReadRefused('refused', 'too_late');
        }
        $plan = AdPlan::of($row);
        [$client] = $this->accounts->open((string) $row->platform, $row->connection_id, $row->org_account_id, $officer);
        $sender = AdSenders::make((string) $row->platform);
        $there = $sender->state($client, $plan);
        if ($there['total'] !== $plan->total) {
            throw new ReadRefused('refused', 'other_total');
        }
        // A stop that came while the checks ran: the ad is not turned on.
        if (! $this->set($row, ['tries' => (int) $row->tries + 1])) {
            return;
        }
        $there['on'] || $sender->turn($client, $plan, true);
        if (! $this->set($row, ['state' => 'running', 'started_at' => now(), 'message' => null, 'tries' => 0, 'next_at' => now()->addMinutes(5)])) {
            // A stop came while the platform turned it on. Its call may have been first, so the ad is stopped again.
            $now = DB::table(self::TABLE)->where('id', $row->id)->first();
            if ($now === null) {
                rescue(fn () => $sender->turn($client, $plan, false));

                return;
            }
            $this->askStop($now, (string) ($now->end_reason ?? 'person'), $now->stopped_by);
            $this->halt((string) $row->id);
        }
    }

    /** Reads the results of a running ad, and stops it at its total, at its end, or when its owner is gone. */
    private function watch(object $row): void
    {
        if (! $this->stands($row)) {
            $this->askStop($row, 'owner');

            return;
        }
        $ended = Carbon::parse((string) $row->ends_at)->isPast();
        $plan = AdPlan::of($row);
        try {
            [$client] = $this->accounts->open((string) $row->platform, $row->connection_id, $row->org_account_id, null);
            $sender = AdSenders::make((string) $row->platform);
            $got = $sender->figures($client, $plan);
            $this->set($row, ['results' => json_encode($got), 'read_at' => now(), 'message' => null, 'tries' => 0, 'next_at' => now()->addMinutes(max(5, (int) config('outside_ads.read_minutes', 30)))]);
            if ($got['spent'] >= $plan->total) {
                $this->askStop($row, 'limit');
            } elseif (! $ended && ! $sender->state($client, $plan)['on']) {
                $this->set($row, ['state' => 'stopped', 'end_reason' => 'outside', 'stopped_at' => now(), 'next_at' => null]);
            }
        } finally {
            $ended && $this->askStop($row, 'ended');
        }
    }

    /** Some minutes after a stop, and one day after it for the last numbers. An ad that is on again is stopped again. */
    private function lookAgain(object $row): void
    {
        $plan = AdPlan::of($row);
        $last = $row->stopped_at === null || Carbon::parse((string) $row->stopped_at)->addHours(23)->isPast();
        [$client] = $this->accounts->open((string) $row->platform, $row->connection_id, $row->org_account_id, null, true);
        $sender = AdSenders::make((string) $row->platform);
        if ($sender->state($client, $plan)['on'] && ! Carbon::parse((string) $row->ends_at)->isPast()) {
            $this->askStop($row, (string) ($row->end_reason ?? 'person'), $row->stopped_by);

            return;
        }
        $got = $sender->figures($client, $plan);
        $this->set($row, ['results' => json_encode($got), 'read_at' => now(), 'message' => null, 'next_at' => $last ? null : Carbon::parse((string) $row->stopped_at)->addDay()]);
    }

    private function refused(object $row, ReadRefused $e): void
    {
        $why = ['message' => json_encode(self::code($e), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
        $tries = (int) $row->tries + 1;
        $again = in_array($e->reason, ['no_answer', 'limit'], true) && $tries < max(1, (int) config('outside_ads.tries', 5));
        $wait = now()->addMinutes($e->reason === 'limit' ? 15 : 2);
        match (true) {
            $row->state === 'making' => $this->set($row, $why + ($again ? ['tries' => $tries, 'next_at' => $wait] : ['state' => 'failed', 'next_at' => null])),
            $row->state === 'starting' && $again => $this->set($row, $why + ['tries' => $tries, 'next_at' => $wait]),
            // No answer to a start can mean that it started, so the ad is stopped. A clear no leaves it paused.
            $row->state === 'starting' && in_array($e->reason, ['no_answer', 'odd_answer'], true) => $this->askStop($row, 'person'),
            $row->state === 'starting' => $this->set($row, $why + ['state' => 'paused', 'next_at' => null]),
            $row->state === 'stopped' => $this->set($row, $why + ['tries' => $tries, 'next_at' => $tries < 10 ? now()->addMinutes(30) : null]),
            default => $this->set($row, $why + ['next_at' => now()->addMinutes(max(5, (int) config('outside_ads.read_minutes', 30)))]),
        };
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    private function mine(User $user, string $id): ?object
    {
        $row = Str::isUuid($id) && self::ready() ? DB::table(self::TABLE)->where('id', $id)->first() : null;

        return $row !== null && $this->accounts->manages($user, (string) $row->owner_type, (string) $row->owner_id) ? $row : null;
    }

    /** Is the owner of the ad still active here? */
    private function stands(object $row): bool
    {
        $table = $row->owner_type === 'user' ? 'users' : 'organizations';

        return DB::table($table)->where('id', $row->owner_id)->when(Schema::hasColumn($table, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->when($table === 'organizations', fn ($q) => $q->where('status', '!=', 'dissolved'))->exists();
    }

    private function ownerName(string $type, string $id): string
    {
        $r = DB::table($type === 'user' ? 'users' : 'organizations')->where('id', $id)->first();

        return (string) (($r->display_name ?? null) ?: ($r->name ?? ''));
    }

    private static function removable(object $row): bool
    {
        return ! in_array($row->state, ['making', ...self::LIVE], true);
    }

    private static function spent(object $row): int
    {
        return (int) ((json_decode((string) $row->results, true) ?: [])['spent'] ?? 0);
    }

    private static function mostDays(): int
    {
        return max(1, min(365, (int) config('outside_ads.most_days', 90)));
    }

    /** @return array<string, string> */
    private static function code(ReadRefused $e): array
    {
        return array_filter(['code' => $e->reason, 'value' => $e->value, 'said' => $e->said], fn ($v) => $v !== null && $v !== '');
    }

    private static function no(int $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message];
    }
}
