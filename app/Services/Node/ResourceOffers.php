<?php

namespace App\Services\Node;

use App\Models\User;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Resource offers (W-0506, W-0507, W-0529).
 *
 * The owner of a node offers part of the box to others: storage for encrypted copies, backup
 * space, a shared model, or a relay for boxes behind routers. Each offer has an amount, an
 * audience and an on/off switch.
 *
 * The amount is never a fixed number. Storage and backup space come out of the free disk that
 * `node:measure` reports. A shared model and a relay come out of the memory the measured
 * services leave free. The node keeps a share of each for itself (config/resource_offers.php).
 * The offers that are switched on never add up to more than that.
 *
 * A person takes an offer through an approved link (JoinLinks). The link must be active, it must
 * be in the audience of the offer, and it must allow lending. The person asks for an amount. The
 * node owner accepts or refuses. An accepted use counts against the offer.
 *
 * On a community node the owner sets a share per member. The shares of one resource never add up
 * to more than the pool, which is the sum of the offers to the community that are switched on.
 *
 * Nothing here moves data. An accepted use is a record. Code that copies or relays data asks
 * granted() how much one link may use.
 *
 * Methods that change something return null when they succeed, or one plain sentence that says
 * why they did not.
 */
class ResourceOffers
{
    public const OFFERS = 'resource_offers';

    public const USES = 'resource_offer_uses';

    public const ALLOTMENTS = 'resource_allotments';

    /** What can be offered. "base" is what the amount is taken from. "scope" is what the link must allow. */
    public const RESOURCES = [
        'storage' => ['base' => 'disk', 'scope' => 'storage'],
        'backup' => ['base' => 'disk', 'scope' => 'storage'],
        'model' => ['base' => 'memory', 'scope' => 'compute'],
        'relay' => ['base' => 'memory', 'scope' => 'compute'],
    ];

    public const AUDIENCES = ['community', 'household', 'organization', 'links'];

    /** How many rows each list on the page holds. */
    private const LIST_LIMIT = 100;

    private const NOT_OWNER = 'Only the owner of this box can change what it offers.';

    private const NOT_LINKED = 'Only an approved link can use this offer.';

    public function __construct(private readonly NodeMeasure $measure, private readonly JoinLinks $links) {}

    /** True when this node holds the tables for offers and for links. */
    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::OFFERS) && Schema::hasTable(self::USES) && Schema::hasTable(self::ALLOTMENTS) && $this->links->ready();
        } catch (\Throwable) {
            return false;
        }
    }

    // ── What the host can spare ──────────────────────────────────────────────────────────────

    /**
     * What this node can spare, in bytes, from the last stored measurement. A value is null when
     * it was not measured. Disk: the free space of the disk with the most room, less the share
     * the node keeps. Memory: the host memory, less what the measured services use, less the
     * share the node keeps.
     *
     * @return array{measured_at: ?string, disk: ?int, memory: ?int}
     */
    public function spare(): array
    {
        $out = ['measured_at' => null, 'disk' => null, 'memory' => null];
        try {
            $report = $this->measure->report();
        } catch (\Throwable) {
            $report = null;
        }
        if ($report === null) {
            return $out;
        }
        $out['measured_at'] = $report['measured_at'] ?? null;

        $best = null;
        foreach ($report['host']['disks'] ?? [] as $disk) {
            if ($best === null || $disk['free'] > $best['free']) {
                $best = $disk;
            }
        }
        if ($best !== null) {
            $keep = (int) ceil($best['total'] * $this->share('disk_reserve'));
            $out['disk'] = max(0, (int) $best['free'] - $keep);
        }

        $host = (int) ($report['host']['memory_bytes'] ?? 0);
        if ($host > 0) {
            $used = 0;
            foreach ($report['services'] ?? [] as $service) {
                $used += (int) ($service['memory_bytes'] ?? 0);
            }
            $out['memory'] = max(0, $host - $used - (int) ceil($host * $this->share('memory_reserve')));
        }

        // resource-offers lane (W-0506): the owner's own limits lower the measured ceiling, never raise it.
        $capped = app(ResourceSettings::class)->cap(['disk' => $out['disk'], 'memory' => $out['memory']]);
        $out['disk'] = $capped['disk'];
        $out['memory'] = $capped['memory'];

        return $out;
    }

    // ── The node owner: offers ───────────────────────────────────────────────────────────────

    /**
     * Makes a new offer. $audienceId names the household or the organization. $linkIds names
     * the links when the audience is "links".
     *
     * @param  list<string>  $linkIds
     */
    public function offer(User $by, string $resource, int $amount, string $audienceKind, ?string $audienceId, array $linkIds, bool $on, array $terms = []): ?string
    {
        $terms = $this->terms($resource, $terms);
        if (is_string($terms)) {
            return $terms;
        }
        if (! $this->ready()) {
            return __('This box is not ready for offers yet.');
        }
        if (! $this->isOwner($by)) {
            return __(self::NOT_OWNER);
        }
        if (! isset(self::RESOURCES[$resource])) {
            return __('Choose what you want to offer.');
        }
        if ($amount < 1) {
            return __('Enter how much you want to offer.');
        }
        $audience = $this->audience($audienceKind, $audienceId, $linkIds);
        if (is_string($audience)) {
            return $audience;
        }
        if ($on && ($problem = $this->fits($resource, $amount, null)) !== null) {
            return $problem;
        }

        DB::table(self::OFFERS)->insert([
            'id' => (string) Str::uuid(), 'resource' => $resource, 'amount' => $amount,
            'audience_kind' => $audienceKind, 'audience_id' => $audience['id'], 'audience_label' => $audience['label'],
            'audience_links' => $audience['links'] === null ? null : json_encode($audience['links']),
            'is_on' => $on, 'owner_user_id' => (string) $by->id, 'owner_name' => $this->nameOf($by),
            'created_at' => now(), 'updated_at' => now(),
        ] + $terms);

        return null;
    }

    /**
     * W-0506: the hours and the bandwidth ceiling of an offer, checked. Hours are hours of the day
     * on the clock of the box, both given or both empty. The ceiling is only for a relay offer.
     * Returns the columns to write, or one plain sentence.
     *
     * @param  array{hours_from?: ?int, hours_to?: ?int, rate_kbps?: ?int}  $terms
     * @return array<string, ?int>|string
     */
    private function terms(string $resource, array $terms): array|string
    {
        if (! Schema::hasColumn(self::OFFERS, 'hours_from')) {
            return array_filter($terms, fn ($v) => $v !== null) === [] ? [] : __('This box needs its database update before an offer can have hours or a speed limit.');
        }
        $from = $terms['hours_from'] ?? null;
        $to = $terms['hours_to'] ?? null;
        if (($from === null) !== ($to === null)) {
            return __('Give the first hour and the last hour, or leave both empty.');
        }
        if ($from !== null && ($from < 0 || $from > 23 || $to < 0 || $to > 23 || $from === $to)) {
            return __('Choose two different hours between 0 and 23.');
        }
        $rate = $terms['rate_kbps'] ?? null;
        if ($rate !== null && $resource !== 'relay') {
            return __('Only a relay offer has a speed limit.');
        }
        if ($rate !== null && $rate < 1) {
            return __('Enter a speed limit of more than zero, or leave it empty.');
        }

        return ['hours_from' => $from, 'hours_to' => $to, 'rate_kbps' => $rate];
    }

    /**
     * W-0506: is this offer inside its hours now? An offer with no hours is open at every hour.
     * Hours that pass midnight (22 to 6) are open in the evening and in the early morning.
     */
    public function openNow(object $offer): bool
    {
        $from = $offer->hours_from ?? null;
        $to = $offer->hours_to ?? null;
        if ($from === null || $to === null) {
            return true;
        }
        $hour = (int) now()->setTimezone((string) config('app.timezone', 'UTC'))->format('G');

        return (int) $from < (int) $to ? ($hour >= (int) $from && $hour < (int) $to) : ($hour >= (int) $from || $hour < (int) $to);
    }

    /**
     * W-0506: true when this link has an accepted use of this resource and every offer behind it
     * is switched off or outside its hours now. The code that serves a shared model asks here.
     */
    public function closedNow(string $linkId, string $resource): bool
    {
        if (! isset(self::RESOURCES[$resource]) || ! Str::isUuid($linkId) || ! $this->ready()) {
            return false;
        }
        $rows = $this->acceptedOn($linkId, $resource);

        return $rows->isNotEmpty() && $rows->every(fn ($r) => ! (bool) $r->is_on || ! $this->openNow($r));
    }

    /**
     * W-0506: the most data each second this link may pass through the relay of this node now, in
     * kilobits. Null when no ceiling stands. Zero when the relay offer is closed now.
     */
    public function rateNow(string $linkId): ?int
    {
        if (! Str::isUuid($linkId) || ! $this->ready() || ! $this->links->allows($linkId, self::RESOURCES['relay']['scope'])) {
            return 0;
        }
        $open = $this->acceptedOn($linkId, 'relay')->filter(fn ($r) => (bool) $r->is_on && $this->openNow($r));
        if ($open->isEmpty()) {
            return 0;
        }
        $rates = $open->map(fn ($r) => $r->rate_kbps ?? null)->filter(fn ($v) => $v !== null);

        return $rates->isEmpty() ? null : (int) $rates->sum();
    }

    /**
     * W-0506: the ceiling the stream passer of the relay sets for one link, in kilobits each second.
     * Null when no ceiling stands, zero when nothing may pass now. A relay that the owner gave to one
     * box by hand, with no use of a relay offer on its link, has no ceiling. As soon as the link took
     * a relay offer, the offer is the rule, also after the use ended.
     */
    public function relayCeiling(string $linkId): ?int
    {
        if (! Str::isUuid($linkId) || ! $this->ready()
            || ! DB::table(self::USES)->where('link_id', $linkId)->where('resource', 'relay')->whereIn('status', ['accepted', 'ended'])->exists()) {
            return null;
        }

        return $this->rateNow($linkId);
    }

    /** The accepted uses of one resource on one link, each with the switch, the hours and the ceiling of its offer. */
    private function acceptedOn(string $linkId, string $resource): \Illuminate\Support\Collection
    {
        $extra = Schema::hasColumn(self::OFFERS, 'hours_from') ? ['o.hours_from', 'o.hours_to', 'o.rate_kbps'] : [];

        return DB::table(self::USES.' as u')->join(self::OFFERS.' as o', 'o.id', '=', 'u.offer_id')
            ->where('u.link_id', $linkId)->where('u.resource', $resource)->where('u.status', 'accepted')
            ->limit(self::LIST_LIMIT)->get(array_merge(['u.amount', 'o.is_on'], $extra));
    }

    /**
     * Changes the amount of an offer, switches it on or off, or both. Switching off always works.
     * An offer that is on is checked against what the node can spare when it is switched on or raised.
     */
    public function change(User $by, string $offerId, ?int $amount, ?bool $on, ?array $terms = null): ?string
    {
        $row = $this->ready() && Str::isUuid($offerId) ? DB::table(self::OFFERS)->where('id', $offerId)->first() : null;
        if ($row === null) {
            return __('This offer was not found.');
        }
        if (! $this->isOwner($by)) {
            return __(self::NOT_OWNER);
        }
        // W-0506: new hours or a new speed limit replace the old ones. Null keeps what the offer has.
        $termColumns = [];
        if ($terms !== null) {
            $termColumns = $this->terms((string) $row->resource, $terms);
            if (is_string($termColumns)) {
                return $termColumns;
            }
        }
        $wasOn = (bool) $row->is_on;
        $old = (int) $row->amount;
        $newOn = $on ?? $wasOn;
        $new = $amount ?? $old;
        if ($new < 1) {
            return __('Enter how much you want to offer.');
        }
        if ($new < $old) {
            $used = $this->used((string) $row->id);
            if ($new < $used) {
                return __('People already use :used of this offer. End a use first, or keep the amount.', ['used' => NodeMeasure::size($used)]);
            }
        }
        if ($newOn && (! $wasOn || $new > $old) && ($problem = $this->fits((string) $row->resource, $new, (string) $row->id)) !== null) {
            return $problem;
        }

        DB::table(self::OFFERS)->where('id', $row->id)->update(['amount' => $new, 'is_on' => $newOn, 'updated_at' => now()] + $termColumns);
        // The pool of the community may be smaller now. The shares follow it.
        $this->trimAllotments((string) $row->resource);

        return null;
    }

    /**
     * Sets the share of the community pool for one member link. Zero removes the share.
     * The shares of one resource never add up to more than the pool.
     */
    public function allot(User $by, string $resource, string $linkId, int $amount): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for offers yet.');
        }
        if (! $this->isOwner($by)) {
            return __(self::NOT_OWNER);
        }
        if (! isset(self::RESOURCES[$resource]) || $amount < 0) {
            return __('Choose what to share out, and how much.');
        }
        if ($amount === 0) {
            // Removing a share always works, also for a link that has ended.
            if (Str::isUuid($linkId)) {
                DB::table(self::ALLOTMENTS)->where('resource', $resource)->where('link_id', $linkId)->delete();
            }

            return null;
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        if ($link === null || $link->status !== 'active' || $link->kind !== 'community' || ! in_array($link->direction, ['local', 'incoming'], true)) {
            return __('Choose a member with an active link to this community.');
        }
        $existing = DB::table(self::ALLOTMENTS)->where('resource', $resource)->where('link_id', $linkId)->first();
        $pool = $this->pool($resource);
        $others = (int) $this->liveShares()->where('a.resource', $resource)->where('a.link_id', '!=', $linkId)->sum('a.amount');
        if ($others + $amount > $pool) {
            return __('The pool has :value left to share out. Set that much or less.', ['value' => NodeMeasure::size(max(0, $pool - $others))]);
        }
        // resource-offers lane (W-0506): the community quota per member bounds a share of storage.
        $quota = self::RESOURCES[$resource]['base'] === 'disk' ? app(ResourceSettings::class)->memberQuota() : null;
        if ($quota !== null && $amount > $quota) {
            return __('This community gives each member at most :quota. Set that much or less.', ['quota' => NodeMeasure::size($quota)]);
        }
        $inUse = $this->usedOfPool($linkId, $resource);
        if ($amount < $inUse) {
            return __('This member already uses :in_use. Set that much or more.', ['in_use' => NodeMeasure::size($inUse)]);
        }

        if ($existing !== null) {
            DB::table(self::ALLOTMENTS)->where('id', $existing->id)->update(['amount' => $amount, 'set_by_user_id' => (string) $by->id, 'updated_at' => now()]);
        } else {
            DB::table(self::ALLOTMENTS)->insert([
                'id' => (string) Str::uuid(), 'resource' => $resource, 'link_id' => $linkId, 'amount' => $amount,
                'set_by_user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return null;
    }

    // ── The taker: asking for an offer ───────────────────────────────────────────────────────

    /** A person asks for part of an offer through one of their approved links. */
    public function ask(User $by, string $offerId, string $linkId, int $amount): ?string
    {
        $offer = $this->ready() && Str::isUuid($offerId) ? DB::table(self::OFFERS)->where('id', $offerId)->first() : null;
        if ($offer === null) {
            return __('This offer was not found.');
        }
        $link = Str::isUuid($linkId) ? DB::table('peer_links')->where('id', $linkId)->first() : null;
        // The taker is the person who asked for the link on this node.
        if ($link === null || $link->direction !== 'local' || $link->requester_user_id === null || (string) $link->requester_user_id !== (string) $by->id) {
            return __(self::NOT_LINKED);
        }
        if ($amount < 1) {
            return __('Enter how much you want to use.');
        }
        if (($problem = $this->mayUse($offer, $link, $amount)) !== null) {
            return $problem;
        }
        if (DB::table(self::USES)->where('offer_id', $offer->id)->where('link_id', $link->id)->where('status', 'asked')->exists()) {
            return __('You already asked for this offer. Wait for the answer.');
        }

        DB::table(self::USES)->insert([
            'id' => (string) Str::uuid(), 'offer_id' => $offer->id, 'resource' => $offer->resource, 'link_id' => $link->id,
            'taker_user_id' => (string) $by->id, 'taker_name' => $this->nameOf($by), 'amount' => $amount, 'status' => 'asked',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /** The node owner accepts or refuses a waiting request. Accepting checks the offer and the link again. */
    public function decide(User $by, string $useId, bool $accept): ?string
    {
        $use = $this->ready() && Str::isUuid($useId) ? DB::table(self::USES)->where('id', $useId)->first() : null;
        if ($use === null) {
            return __('This request was not found.');
        }
        if (! $this->isOwner($by)) {
            return __(self::NOT_OWNER);
        }
        if ($use->status !== 'asked') {
            return __('This request is already answered.');
        }

        return DB::transaction(function () use ($by, $use, $accept) {
            if ($accept) {
                $offer = DB::table(self::OFFERS)->where('id', $use->offer_id)->lockForUpdate()->first();
                $link = DB::table('peer_links')->where('id', $use->link_id)->first();
                if ($offer === null || $link === null) {
                    return __(self::NOT_LINKED);
                }
                if (($problem = $this->mayUse($offer, $link, (int) $use->amount)) !== null) {
                    return $problem;
                }
                // W-0503: the accepted amount is a signed grant in the consent ledger, before the use counts.
                if (($problem = $this->settleGrant($by, $link, (string) $use->resource, (int) $use->amount)) !== null) {
                    return $problem;
                }
            }
            // The status check is part of the update, so two answers at the same moment make one decision.
            $changed = DB::table(self::USES)->where('id', $use->id)->where('status', 'asked')->update([
                'status' => $accept ? 'accepted' : 'refused',
                'decided_by_user_id' => (string) $by->id, 'decided_by_name' => $this->nameOf($by),
                'decided_at' => now(), 'updated_at' => now(),
            ]);

            return $changed === 1 ? null : __('This request is already answered.');
        });
    }

    /** The taker or the node owner ends a use, or takes back a request that still waits. */
    public function end(User $by, string $useId): ?string
    {
        $use = $this->ready() && Str::isUuid($useId) ? DB::table(self::USES)->where('id', $useId)->first() : null;
        $mine = $use !== null && $use->taker_user_id !== null && (string) $use->taker_user_id === (string) $by->id;
        if ($use === null || (! $mine && ! $this->isOwner($by))) {
            return __('This is not yours to end.');
        }
        $changed = DB::table(self::USES)->where('id', $use->id)->whereIn('status', ['asked', 'accepted'])
            ->update(['status' => 'ended', 'ended_at' => now(), 'updated_at' => now()]);
        if ($changed === 1 && $use->status === 'accepted') {
            $link = DB::table('peer_links')->where('id', $use->link_id)->first();
            if ($link !== null) {
                $this->settleGrant(null, $link, (string) $use->resource, 0);
            }
        }

        return $changed === 1 ? null : __('This has already ended.');
    }

    /**
     * W-0503: the grant of this node's resource on a link on this box holds the amount the
     * accepted uses of that kind add up to, $more included. The consent ledger signs it. Links
     * to other nodes are kept by ResourceOfferWire, which grants the amount it offers there.
     */
    private function settleGrant(?User $by, object $link, string $resource, int $more): ?string
    {
        if ($link->direction !== 'local' || ! isset(self::RESOURCES[$resource])) {
            return null;
        }
        $scope = self::RESOURCES[$resource]['scope'];
        $ledger = app(\App\Services\Consent\ConsentLedger::class);
        if (! $ledger->ready()) {
            return null;
        }
        $kinds = array_keys(array_filter(self::RESOURCES, fn ($r) => $r['scope'] === $scope));
        $amount = (int) DB::table(self::USES)->where('link_id', $link->id)->whereIn('resource', $kinds)->where('status', 'accepted')->sum('amount') + $more;

        return $ledger->settleNodeGrant($by, (string) $link->id, $scope, $amount);
    }

    // resource-offers lane (W-0506): a take that arrives from a linked node (ResourceOfferWire).
    /**
     * A linked node takes part of an offer that this node sent to it. Sending the offer over
     * that link was the owner's consent, so a take inside the offer is accepted at once. The
     * same rules as a local ask apply: the offer is on, the link is in the audience and allows
     * the resource, and the amount is left in the offer and inside a member share.
     *
     * @return array{0: ?string, 1: ?string} the sentence that says why not, and the id of the new use
     */
    public function takeOverWire(string $offerId, string $linkId, int $amount, string $takerName): array
    {
        if (! $this->ready() || ! Str::isUuid($offerId) || ! Str::isUuid($linkId)) {
            return [__('This offer was not found.'), null];
        }
        if ($amount < 1) {
            return [__('Enter how much you want to use.'), null];
        }

        return DB::transaction(function () use ($offerId, $linkId, $amount, $takerName) {
            $offer = DB::table(self::OFFERS)->where('id', $offerId)->lockForUpdate()->first();
            $link = DB::table('peer_links')->where('id', $linkId)->first();
            if ($offer === null || $link === null || $link->direction !== 'incoming') {
                return [__(self::NOT_LINKED), null];
            }
            if (($problem = $this->mayUse($offer, $link, $amount)) !== null) {
                return [$problem, null];
            }
            $id = (string) Str::uuid();
            DB::table(self::USES)->insert([
                'id' => $id, 'offer_id' => $offer->id, 'resource' => $offer->resource, 'link_id' => $link->id,
                'taker_user_id' => null, 'taker_name' => mb_substr($takerName, 0, 160), 'amount' => $amount, 'status' => 'accepted',
                'decided_by_user_id' => $offer->owner_user_id, 'decided_by_name' => $offer->owner_name, 'decided_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [null, $id];
        });
    }

    /** Ends one use without a person, when the linked node that took it says so. */
    public function endUse(string $useId): bool
    {
        if (! $this->ready() || ! Str::isUuid($useId)) {
            return false;
        }

        return DB::table(self::USES)->where('id', $useId)->whereIn('status', ['asked', 'accepted'])
            ->update(['status' => 'ended', 'ended_at' => now(), 'updated_at' => now()]) === 1;
    }

    /**
     * How much of one resource a link may use right now, in bytes. Code that copies or relays
     * data asks here. The answer is zero when the link has ended, when it no longer allows
     * lending, when the offer is switched off, or when the offer is outside its hours.
     */
    public function granted(string $linkId, string $resource): int
    {
        if (! isset(self::RESOURCES[$resource]) || ! Str::isUuid($linkId) || ! $this->ready()) {
            return 0;
        }
        if (! $this->links->allows($linkId, self::RESOURCES[$resource]['scope'])) {
            return 0;
        }

        // W-0506: an offer outside its hours gives nothing now.
        return (int) $this->acceptedOn($linkId, $resource)->filter(fn ($r) => (bool) $r->is_on && $this->openNow($r))->sum('amount');
    }

    // ── What the Sharing page shows ──────────────────────────────────────────────────────────

    /** What this node offers, what this person uses from others, the community shares and the chart. */
    public function view(User $by): array
    {
        $owner = $this->isOwner($by);
        $out = [
            'ready' => $this->ready(), 'owner' => $owner,
            'resources' => array_map(fn ($id) => ['id' => $id, 'base' => self::RESOURCES[$id]['base']], array_keys(self::RESOURCES)),
            'audience_kinds' => self::AUDIENCES,
            'measured_at' => null, 'spare' => [], 'offers' => [], 'available' => [], 'uses' => [],
            'pools' => [], 'allotments' => [], 'members' => [], 'audiences' => ['households' => [], 'organizations' => [], 'links' => []],
            'chart' => ['center' => $this->nodeName(), 'nodes' => []],
        ];
        if (! $out['ready']) {
            return $out;
        }
        $me = (string) $by->id;

        $spare = $this->spare();
        $out['measured_at'] = $spare['measured_at'];
        foreach (['disk', 'memory'] as $base) {
            $offered = $this->offered($base, null);
            $out['spare'][$base] = [
                'spare' => $spare[$base], 'offered' => $offered,
                'left' => $spare[$base] === null ? null : max(0, $spare[$base] - $offered),
            ];
        }

        // What this node offers. Everyone reads it. Only the owner sees who asked.
        $offers = DB::table(self::OFFERS)->orderBy('resource')->orderBy('created_at')->limit(self::LIST_LIMIT)->get();
        $offerIds = $offers->pluck('id')->all();
        // A use through a link that has ended holds nothing, so it is left out.
        $allUses = $offerIds === [] ? collect() : DB::table(self::USES.' as u')->join('peer_links as l', 'l.id', '=', 'u.link_id')
            ->whereIn('u.offer_id', $offerIds)->whereIn('u.status', ['asked', 'accepted'])->where('l.status', 'active')
            ->orderBy('u.created_at')->limit(self::LIST_LIMIT * 5)
            ->get(['u.id', 'u.offer_id', 'u.taker_name', 'u.amount', 'u.status', 'u.created_at']);
        $myLinks = DB::table('peer_links')->where('status', 'active')->where('direction', 'local')->where('requester_user_id', $me)
            ->orderBy('created_at')->limit(self::LIST_LIMIT)->get();
        $usedBy = [];
        foreach ($allUses as $u) {
            if ($u->status === 'accepted') {
                $usedBy[$u->offer_id] = ($usedBy[$u->offer_id] ?? 0) + (int) $u->amount;
            }
        }
        foreach ($offers as $o) {
            $used = $usedBy[$o->id] ?? 0;
            // The name of a household or an organization is shown to the owner and to the people the offer is for.
            $named = $owner || $myLinks->contains(fn ($l) => $this->linkFits($l, $o));
            $out['offers'][] = [
                'id' => $o->id, 'resource' => $o->resource, 'base' => self::RESOURCES[$o->resource]['base'] ?? 'disk',
                'amount' => (int) $o->amount, 'used' => $used, 'left' => max(0, (int) $o->amount - $used),
                'audience_kind' => $o->audience_kind, 'audience_label' => $named ? $o->audience_label : null,
                'audience_links' => count($this->listOf($o->audience_links)), 'on' => (bool) $o->is_on,
                // W-0506: the hours, whether the offer is inside them now, and the bandwidth ceiling of a relay offer.
                'hours_from' => ($o->hours_from ?? null) !== null ? (int) $o->hours_from : null, 'hours_to' => ($o->hours_to ?? null) !== null ? (int) $o->hours_to : null,
                'open_now' => $this->openNow($o), 'rate_kbps' => ($o->rate_kbps ?? null) !== null ? (int) $o->rate_kbps : null,
                'requests' => $owner ? $allUses->where('offer_id', $o->id)->map(fn ($u) => [
                    'id' => $u->id, 'who' => $u->taker_name, 'amount' => (int) $u->amount, 'status' => $u->status, 'at' => $u->created_at,
                ])->values()->all() : [],
            ];
        }

        // The offers this person may take: one line per offer and link of theirs that fits.
        $allowed = []; // link and scope -> the answer of JoinLinks, asked once each
        foreach ($offers as $o) {
            if (! (bool) $o->is_on || ! isset(self::RESOURCES[$o->resource])) {
                continue;
            }
            $scope = self::RESOURCES[$o->resource]['scope'];
            foreach ($myLinks as $l) {
                if (! $this->linkFits($l, $o)) {
                    continue;
                }
                if (! ($allowed[$l->id.' '.$scope] ??= $this->links->allows((string) $l->id, $scope))) {
                    continue;
                }
                $share = $o->audience_kind === 'community' ? $this->allotment((string) $l->id, (string) $o->resource) : null;
                $left = max(0, (int) $o->amount - ($usedBy[$o->id] ?? 0));
                if ($share !== null) {
                    $left = min($left, max(0, $share - $this->usedOfPool((string) $l->id, (string) $o->resource)));
                }
                $out['available'][] = [
                    'offer_id' => $o->id, 'resource' => $o->resource, 'base' => self::RESOURCES[$o->resource]['base'],
                    'link_id' => $l->id, 'through' => $l->target_label, 'kind' => $l->kind, 'left' => $left, 'share' => $share,
                ];
            }
        }

        // What this person uses from others, and what they asked for.
        $out['uses'] = DB::table(self::USES.' as u')->leftJoin('peer_links as l', 'l.id', '=', 'u.link_id')
            ->where('u.taker_user_id', $me)->orderByDesc('u.created_at')->limit(self::LIST_LIMIT)
            ->get(['u.id', 'u.resource', 'u.amount', 'u.status', 'u.created_at', 'l.target_label'])
            ->map(fn ($u) => [
                'id' => $u->id, 'resource' => $u->resource, 'base' => self::RESOURCES[$u->resource]['base'] ?? 'disk',
                'amount' => (int) $u->amount, 'status' => $u->status, 'through' => $u->target_label, 'at' => $u->created_at,
                'can_end' => in_array($u->status, ['asked', 'accepted'], true),
            ])->values()->all();

        // The community pool and the share of each member.
        $shares = $this->liveShares()->orderBy('a.resource')->orderBy('a.created_at')->limit(self::LIST_LIMIT * 4)->get(['a.resource', 'a.link_id', 'a.amount']);
        foreach (array_keys(self::RESOURCES) as $resource) {
            $pool = $this->pool($resource);
            $allotted = (int) $shares->where('resource', $resource)->sum('amount');
            $out['pools'][] = ['resource' => $resource, 'base' => self::RESOURCES[$resource]['base'], 'pool' => $pool, 'allotted' => $allotted, 'left' => max(0, $pool - $allotted)];
        }
        if ($owner) {
            $out['allotments'] = $shares->map(fn ($s) => ['resource' => $s->resource, 'link_id' => $s->link_id, 'amount' => (int) $s->amount])->values()->all();
            $here = DB::table('peer_links')->where('status', 'active')->whereIn('direction', ['local', 'incoming'])
                ->orderBy('created_at')->limit(self::LIST_LIMIT * 2)->get();
            foreach ($here as $l) {
                $who = $l->peer_name !== null && $l->direction === 'incoming' ? $l->requester_name.' ('.$l->peer_name.')' : $l->requester_name;
                $out['audiences']['links'][] = ['id' => $l->id, 'label' => $who.' - '.$l->target_label, 'kind' => $l->kind];
                if ($l->kind === 'community') {
                    $out['members'][] = ['link_id' => $l->id, 'who' => $who];
                }
                if (in_array($l->kind, ['household', 'organization'], true) && $l->target_id !== null) {
                    $key = $l->kind === 'household' ? 'households' : 'organizations';
                    $out['audiences'][$key][(string) $l->target_id] = ['id' => (string) $l->target_id, 'label' => $l->target_label];
                }
            }
            $out['audiences']['households'] = array_values($out['audiences']['households']);
            $out['audiences']['organizations'] = array_values($out['audiences']['organizations']);
        }

        $out['chart']['nodes'] = $this->chart($by);
        $out['copies'] = $this->copies($by, $owner, $out['chart']['nodes']);

        return $out;
    }

    /**
     * W-0506: which box holds each copy and why.
     *
     * "elsewhere" is each sealed copy of this person's data that another box holds. "here" is each
     * sealed copy this box holds for another box (the owner of the box reads it). The reason of a
     * line is the signed grant of storage in the consent ledger under the link of the copy: its
     * id, who gave it, to whom and how much. A line with no grant says so: no new part is
     * accepted for it. The lines are read by key, bounded.
     *
     * @param  list<array<string, mixed>>  $nodes  the chart, which holds the ledger grants of each link
     * @return array{elsewhere: list<array<string, mixed>>, here: list<array<string, mixed>>}
     */
    private function copies(User $by, bool $owner, array $nodes): array
    {
        $out = ['elsewhere' => [], 'here' => []];
        if (! Schema::hasTable('replication_copies') || ! Schema::hasTable('replication_holdings')) {
            return $out;
        }
        // The grant of storage on each link, from the ledger: [given by this side, received by this side].
        $why = [];
        foreach ($nodes as $n) {
            foreach ($n['grants'] as $g) {
                if ($g['what']['type'] === 'kind' && $g['what']['id'] === 'storage') {
                    $why[$n['id']][$g['given'] ? 'given' : 'received'] = ['id' => $g['id'], 'from' => $g['from'], 'to' => $g['to'], 'amount' => $g['amount'], 'expires_at' => $g['expires_at']];
                }
            }
        }
        $mine = DB::table('replication_copies')->where('created_by_user_id', (string) $by->id)->where('status', 'active')
            ->orderBy('created_at')->limit(self::LIST_LIMIT)->get(['id', 'store', 'link_id', 'holder_name', 'bytes_held', 'parts_held', 'parts_total', 'synced_at']);
        foreach ($mine as $c) {
            $out['elsewhere'][] = [
                'id' => (string) $c->id, 'store' => (string) $c->store, 'link_id' => (string) $c->link_id, 'box' => (string) ($c->holder_name ?? ''),
                'bytes' => (int) $c->bytes_held, 'parts_held' => (int) $c->parts_held, 'parts_total' => (int) $c->parts_total, 'synced_at' => $c->synced_at,
                'grant' => $why[(string) $c->link_id]['received'] ?? null,
            ];
        }
        if ($owner) {
            $held = DB::table('replication_holdings')->where('status', 'holding')->orderBy('created_at')->limit(self::LIST_LIMIT)
                ->get(['id', 'link_id', 'owner_name', 'parts', 'bytes']);
            foreach ($held as $h) {
                $out['here'][] = [
                    'id' => (string) $h->id, 'link_id' => (string) $h->link_id, 'box' => (string) ($h->owner_name ?? ''),
                    'bytes' => (int) $h->bytes, 'parts' => (int) $h->parts,
                    'allowed' => $this->granted((string) $h->link_id, 'storage') + $this->granted((string) $h->link_id, 'backup'),
                    'grant' => $why[(string) $h->link_id]['given'] ?? null,
                ];
            }
        }

        return $out;
    }

    /**
     * The relationship chart: one entry per active link this person stands on, with what the
     * link allows and what is shared through it. The link list comes from JoinLinks. What is
     * shared, lent and how much comes from the consent ledger only (W-0503): the signed grants
     * this person gives or receives on the link. A grant of storage or compute with an amount is
     * what is lent through the link.
     *
     * @return list<array<string, mixed>>
     */
    private function chart(User $by): array
    {
        $active = array_values(array_filter($this->links->view($by)['links'] ?? [], fn ($l) => ($l['status'] ?? '') === 'active'));
        if ($active === []) {
            return [];
        }
        $ledger = app(\App\Services\Consent\ConsentLedger::class);
        $grants = [];
        if ($ledger->ready()) {
            $view = $ledger->view($by);
            foreach (['given' => true, 'received' => false] as $key => $given) {
                foreach ($view[$key] ?? [] as $g) {
                    if (($g['status'] ?? '') === 'active' && isset($g['link_id'])) {
                        $grants[$g['link_id']][$g['id']] = [
                            'id' => $g['id'], 'given' => $given, 'what' => $g['what'], 'verbs' => $g['verbs'], 'amount' => $g['amount'] ?? null,
                            'expires_at' => $g['expires_at'], 'from' => $g['from'], 'to' => $g['to'],
                        ];
                    }
                }
            }
        }
        $bases = ['storage' => 'disk', 'compute' => 'memory'];
        $nodes = [];
        foreach ($active as $l) {
            $shared = array_values($grants[$l['id']] ?? []);
            $uses = [];
            foreach ($shared as $g) {
                if ($g['what']['type'] === 'kind' && isset($bases[$g['what']['id']]) && $g['amount'] !== null) {
                    $uses[] = ['resource' => $g['what']['id'], 'base' => $bases[$g['what']['id']], 'amount' => (int) $g['amount'], 'given' => $g['given']];
                }
            }
            $nodes[] = [
                'id' => $l['id'], 'kind' => $l['kind'], 'my_side' => $l['my_side'],
                // The name of the other side of the link.
                'label' => $l['my_side'] === 'requester' ? $l['target'] : $l['who'],
                'who' => $l['who'], 'target' => $l['target'], 'node' => $l['node'],
                'scopes' => $l['scopes'], 'since' => $l['since'], 'can_end' => $l['can_end'], 'uses' => $uses, 'grants' => $shared,
            ];
        }

        return $nodes;
    }

    // ── The rules ────────────────────────────────────────────────────────────────────────────

    /**
     * May this link use this much of this offer right now? The offer must be on. The link must
     * be active, in the audience, and allow lending. The amount must be left in the offer, and
     * inside the share of a community member when one is set.
     */
    private function mayUse(object $offer, object $link, int $amount): ?string
    {
        if (! (bool) $offer->is_on) {
            return __('This offer is switched off.');
        }
        $scope = self::RESOURCES[$offer->resource]['scope'] ?? null;
        if ($scope === null || ! $this->linkFits($link, $offer) || ! $this->links->allows((string) $link->id, $scope)) {
            return __(self::NOT_LINKED);
        }
        $left = max(0, (int) $offer->amount - $this->used((string) $offer->id));
        if ($amount > $left) {
            return __('Only :left is left in this offer.', ['left' => NodeMeasure::size($left)]);
        }
        if ($offer->audience_kind === 'community') {
            $share = $this->allotment((string) $link->id, (string) $offer->resource);
            if ($share !== null) {
                $free = max(0, $share - $this->usedOfPool((string) $link->id, (string) $offer->resource));
                if ($amount > $free) {
                    return __('This is more than the share set for this member. :free is left.', ['free' => NodeMeasure::size($free)]);
                }
            }
        }

        return null;
    }

    /** Is this link active on this node and in the audience of this offer? */
    private function linkFits(object $link, object $offer): bool
    {
        if ($link->status !== 'active' || ! in_array($link->direction, ['local', 'incoming'], true)) {
            return false;
        }

        return match ((string) $offer->audience_kind) {
            'community' => $link->kind === 'community',
            'household', 'organization' => $link->kind === $offer->audience_kind && $link->target_id !== null
                && (string) $link->target_id === (string) $offer->audience_id,
            'links' => in_array((string) $link->id, $this->listOf($offer->audience_links), true),
            default => false,
        };
    }

    /** Does this amount fit in what the node can spare, next to the other offers that are on? */
    private function fits(string $resource, int $amount, ?string $exceptOfferId): ?string
    {
        $base = self::RESOURCES[$resource]['base'];
        $spare = $this->spare()[$base];
        if ($spare === null) {
            return __('This box has not been measured yet. Run the measurement first, then switch the offer on.');
        }
        $others = $this->offered($base, $exceptOfferId);
        if ($others + $amount > $spare) {
            return __('This box can spare :value for this. Offer that much or less.', ['value' => NodeMeasure::size(max(0, $spare - $others))]);
        }

        return null;
    }

    /**
     * Checks the audience of a new offer. Returns the stored values, or a sentence.
     *
     * @param  list<string>  $linkIds
     * @return array{id: ?string, label: ?string, links: ?list<string>}|string
     */
    private function audience(string $kind, ?string $audienceId, array $linkIds): array|string
    {
        if ($kind === 'community') {
            return ['id' => null, 'label' => null, 'links' => null];
        }
        $here = fn () => DB::table('peer_links')->where('status', 'active')->whereIn('direction', ['local', 'incoming']);
        if ($kind === 'household' || $kind === 'organization') {
            $link = $audienceId !== null && Str::isUuid($audienceId) ? $here()->where('kind', $kind)->where('target_id', $audienceId)->first() : null;
            if ($link === null) {
                return $kind === 'household' ? __('Choose a household that has a link on this box.') : __('Choose an organization that has a link on this box.');
            }

            return ['id' => $audienceId, 'label' => (string) $link->target_label, 'links' => null];
        }
        if ($kind === 'links') {
            $ids = array_values(array_unique(array_filter($linkIds, fn ($id) => is_string($id) && Str::isUuid($id))));
            if ($ids === [] || count($ids) > self::LIST_LIMIT || $here()->whereIn('id', $ids)->count() !== count($ids)) {
                return __('Choose at least one active link.');
            }

            return ['id' => null, 'label' => null, 'links' => $ids];
        }

        return __('Choose who may use the offer.');
    }

    /**
     * The shares of one resource are cut until they fit in the pool again. The part of a share
     * that the member does not use is cut first, newest share first. Only when that is not
     * enough is a share cut below what the member uses.
     */
    private function trimAllotments(string $resource): void
    {
        $rows = $this->liveShares()->where('a.resource', $resource)->orderByDesc('a.updated_at')->orderByDesc('a.id')->get(['a.id', 'a.link_id', 'a.amount']);
        $excess = (int) $rows->sum('amount') - $this->pool($resource);
        if ($excess <= 0) {
            return;
        }
        $keep = [];
        foreach ($rows as $row) {
            $keep[$row->id] = (int) $row->amount;
        }
        foreach ([true, false] as $unusedOnly) {
            foreach ($rows as $row) {
                if ($excess <= 0) {
                    break 2;
                }
                $floor = $unusedOnly ? min($keep[$row->id], $this->usedOfPool((string) $row->link_id, $resource)) : 0;
                $cut = min($excess, $keep[$row->id] - $floor);
                $keep[$row->id] -= $cut;
                $excess -= $cut;
            }
        }
        foreach ($rows as $row) {
            if ($keep[$row->id] === (int) $row->amount) {
                continue;
            }
            if ($keep[$row->id] === 0) {
                DB::table(self::ALLOTMENTS)->where('id', $row->id)->delete();
            } else {
                DB::table(self::ALLOTMENTS)->where('id', $row->id)->update(['amount' => $keep[$row->id], 'updated_at' => now()]);
            }
        }
    }

    // ── Sums ─────────────────────────────────────────────────────────────────────────────────

    /** The sum of the offers that are on and take from this base, without one offer when it is named. */
    private function offered(string $base, ?string $exceptOfferId): int
    {
        $resources = array_keys(array_filter(self::RESOURCES, fn ($r) => $r['base'] === $base));

        return (int) DB::table(self::OFFERS)->where('is_on', true)->whereIn('resource', $resources)
            ->when($exceptOfferId !== null, fn ($q) => $q->where('id', '!=', $exceptOfferId))->sum('amount');
    }

    /** The community pool of one resource: the offers to the community that are on. */
    public function pool(string $resource): int
    {
        return (int) DB::table(self::OFFERS)->where('is_on', true)->where('resource', $resource)->where('audience_kind', 'community')->sum('amount');
    }

    /** How much of one offer is in use. A use through a link that has ended holds nothing. */
    private function used(string $offerId): int
    {
        return (int) DB::table(self::USES.' as u')->join('peer_links as l', 'l.id', '=', 'u.link_id')
            ->where('u.offer_id', $offerId)->where('u.status', 'accepted')->where('l.status', 'active')->sum('u.amount');
    }

    /** The shares of member links that are still active. The share of an ended link takes nothing from the pool. */
    private function liveShares(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::ALLOTMENTS.' as a')->join('peer_links as l', 'l.id', '=', 'a.link_id')->where('l.status', 'active');
    }

    /** How much of the community pool of one resource this link uses. */
    private function usedOfPool(string $linkId, string $resource): int
    {
        return (int) DB::table(self::USES.' as u')->join(self::OFFERS.' as o', 'o.id', '=', 'u.offer_id')
            ->where('u.link_id', $linkId)->where('u.resource', $resource)->where('u.status', 'accepted')->where('o.audience_kind', 'community')
            ->sum('u.amount');
    }

    /** The share set for this member link, or null when none is set. */
    private function allotment(string $linkId, string $resource): ?int
    {
        $amount = DB::table(self::ALLOTMENTS)->where('resource', $resource)->where('link_id', $linkId)->value('amount');

        return $amount === null ? null : (int) $amount;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** A share from the settings, kept between nothing and almost all. */
    private function share(string $key): float
    {
        return min(0.95, max(0.0, (float) config('resource_offers.'.$key, 0.2)));
    }

    private function isOwner(User $by): bool
    {
        return (bool) ($by->is_operator ?? false);
    }

    private function nameOf(User $by): string
    {
        return mb_substr((string) (($by->display_name ?? null) ?: $by->name), 0, 160);
    }

    private function nodeName(): ?string
    {
        try {
            $name = Schema::hasTable('instance_settings') ? trim((string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name')) : '';
        } catch (\Throwable) {
            $name = '';
        }

        return $name !== '' ? mb_substr($name, 0, 160) : null;
    }

    /** Reads a stored list. The database returns it as text or as a list. */
    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
