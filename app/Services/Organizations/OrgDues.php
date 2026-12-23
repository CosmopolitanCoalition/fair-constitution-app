<?php

namespace App\Services\Organizations;

use App\Models\User;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentReports;
use App\Services\Payments\PaymentSubscriptions;
use App\Services\Sites\SiteRefused;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1104: the price of a membership level, what a member pays, and until when it is paid.
 *
 * The price of a level is a row of the pay buttons (kind "dues"), so it goes through the same
 * checkout and the same payment report as every other payment. It is a fixed amount, or an amount
 * the member chooses from a lowest amount up. It may differ by place: the price of the smallest
 * place the member lives in counts, then the larger places around it, then the price for everyone.
 *
 * A person joins first and pays after the organization accepts them, so nobody pays for a request
 * that is declined. The money goes to the organization's own provider account. A payment changes no
 * right: the node shows what is paid, and an officer decides on members.
 */
class OrgDues
{
    /** A yearly or monthly charge may reach the owner some days late. The dues count as paid until then. */
    public const LATE_DAYS = 3;

    public function __construct(
        private readonly OrgMemberLevels $levels,
        private readonly PaymentButtons $buttons,
        private readonly OrgSeatGroups $seats,
    ) {}

    public function ready(): bool
    {
        return PaymentReports::kindsReady() && Schema::hasTable('org_membership_dues') && Schema::hasTable('payment_prices') && $this->levels->ready();
    }

    /**
     * The people who act for the money of the organization set the price of a level.
     *
     * @param  array<string, mixed>  $in  provider, currency, interval, amount (empty: the member chooses), minimum, suggested, places
     */
    public function setPrice(User $by, string $orgId, string $levelId, array $in): void
    {
        $name = $this->ready() ? $this->levels->levelName($orgId, $levelId) : null;
        if ($name === null) {
            throw new SiteRefused(__('That level was not found.'));
        }
        $problem = $this->buttons->saveLevelPrice($by, $orgId, strtolower($levelId), $name, $in);
        if ($problem !== null) {
            throw new SiteRefused($problem);
        }
    }

    public function clearPrice(User $by, string $orgId, string $levelId): void
    {
        $problem = $this->ready() ? $this->buttons->removeLevelPrice($by, $orgId, strtolower($levelId)) : null;
        if ($problem !== null) {
            throw new SiteRefused($problem);
        }
    }

    /**
     * The price of each level that has one, as this person pays it.
     *
     * @return array<string, array{amount: ?string, minimum: ?string, suggested: list<string>, currency: string, interval: string, place: ?string}> by level id
     */
    public function prices(string $orgId, ?string $userId): array
    {
        $out = [];
        foreach ($this->rows($orgId, $userId) as $levelId => $p) {
            $out[$levelId] = [
                'amount' => $p['amount'] !== null ? Money::decimal($p['amount'], $p['currency']) : null,
                'minimum' => $p['minimum'] !== null ? Money::decimal($p['minimum'], $p['currency']) : null,
                'suggested' => array_values(array_map(fn (int $n) => Money::decimal($n, $p['currency']), array_filter($p['suggested'], fn (int $n) => $n >= (int) $p['minimum']))),
                'currency' => $p['currency'], 'interval' => $p['interval'], 'place' => $p['place'],
            ];
        }

        return $out;
    }

    /**
     * The dues of the person who is signed in. Null when they have no active membership.
     *
     * "renews" is true when the last payment repeats at the provider and its next one is not here yet.
     *
     * @return array{level_id: ?string, paid_at: ?string, paid_until: ?string, paid: bool, renews: bool, repeats: bool, on_seat: bool, factor: int}|null
     */
    public function mine(User $u, string $orgId): ?array
    {
        $m = $this->ready() ? $this->membership((string) $u->getKey(), $orgId) : null;
        if ($m === null || (string) $m->status !== 'active') {
            return null;
        }
        $d = $this->paidRow($m);

        return [
            'level_id' => $m->level_id !== null ? (string) $m->level_id : null,
            'paid_at' => $d !== null ? Carbon::parse($d->paid_at)->toIso8601String() : null,
            'paid_until' => $d !== null && $d->paid_until !== null ? Carbon::parse($d->paid_until)->toIso8601String() : null,
            'paid' => $d !== null && $this->current($d),
            'renews' => $d !== null && $d->paid_until !== null && ! $this->current($d),
            // The provider charges the next month or year by itself until the member stops it.
            'repeats' => app(PaymentSubscriptions::class)->runs((string) $m->id),
            'on_seat' => $this->seats->seatOf((string) $u->getKey(), $orgId) !== null,
            'factor' => $this->seats->duesFactor((string) $u->getKey(), $orgId),
        ];
    }

    /**
     * A member pays the dues of their level. A member with no level names the level they pay for,
     * and the payment puts them on it. Returns the address of the provider's own page.
     */
    public function pay(User $u, string $orgId, ?string $levelId, ?string $amount): string
    {
        $uid = (string) $u->getKey();
        $m = $this->ready() ? $this->membership($uid, $orgId) : null;
        if ($m === null) {
            throw new SiteRefused(__('You are not a member of that organization.'));
        }
        if ((string) $m->status !== 'active') {
            throw new SiteRefused(__('You pay after the organization accepts you as a member.'));
        }
        if ($this->seats->seatOf($uid, $orgId) !== null) {
            throw new SiteRefused(__('Another member holds your seat and pays its dues.'));
        }
        $has = $m->level_id !== null ? (string) $m->level_id : null;
        $level = $has ?? ($levelId !== null ? strtolower($levelId) : null);
        if ($has !== null && $levelId !== null && strtolower($levelId) !== $has) {
            throw new SiteRefused(__('An officer moves a member to another level.'));
        }
        $price = $level !== null ? ($this->rows($orgId, $uid)[$level] ?? null) : null;
        if ($price === null) {
            throw new SiteRefused(__('That level has no price to pay here.'));
        }
        if ($has === null && $this->levels->isLocked($level)) {
            throw new SiteRefused(__('That level is locked. It takes no new member.'));
        }
        $paid = $this->paidRow($m);
        if ($paid !== null && $this->current($paid)) {
            throw new SiteRefused(__('Your dues are paid.'));
        }
        // One payment covers the member and each seat they hold for others.
        $factor = $this->seats->duesFactor($uid, $orgId);
        if ($price['amount'] !== null) {
            $minor = $price['amount'] * $factor;
        } else {
            $minor = Money::minor((string) $amount, $price['currency']);
            $least = (int) ($price['minimum'] ?? 0) * $factor;
            if ($minor === null) {
                throw new SiteRefused(__('Enter an amount from :from to :to.', ['from' => Money::MIN_UNITS, 'to' => Money::MAX_UNITS]));
            }
            if ($minor < $least) {
                throw new SiteRefused(__('The lowest amount is :amount.', ['amount' => Money::show($least, $price['currency'])]));
            }
        }
        $out = $this->buttons->checkoutDues($price['button'], $minor, (string) $m->id);
        if (! $out['ok']) {
            throw new SiteRefused((string) $out['message']);
        }

        return (string) $out['url'];
    }

    /**
     * The provider reported a dues payment (PaymentReports). The membership is paid for one month,
     * one year, or with no end. A member with no level comes onto the level they paid for.
     */
    public function paid(string $orgId, string $membershipId, string $levelId, string $interval, int $minor, string $currency, Carbon $paidAt): void
    {
        $m = $this->ready() ? DB::table('org_memberships')->where('id', $membershipId)->where('organization_id', $orgId)->where('kind', 'member')
            ->where('status', 'active')->whereNull('deleted_at')->first(['id', 'level_id', 'user_id']) : null;
        if ($m === null) {
            return; // the report stays with the organization; there is no membership to mark
        }
        $now = now();
        $row = ['organization_id' => $orgId, 'level_id' => $levelId, 'amount_minor' => $minor, 'currency' => $currency, 'interval' => $interval, 'paid_at' => $paidAt,
            'paid_until' => match ($interval) {
                'month' => $paidAt->copy()->addMonthNoOverflow(), 'year' => $paidAt->copy()->addYearNoOverflow(), default => null
            }, 'updated_at' => $now];
        $have = DB::table('org_membership_dues')->where('membership_id', $m->id)->first(['paid_at']);
        if ($have === null) {
            DB::table('org_membership_dues')->insert(['membership_id' => $m->id, 'created_at' => $now] + $row);
        } elseif (! Carbon::parse($have->paid_at)->isAfter($paidAt)) {
            DB::table('org_membership_dues')->where('membership_id', $m->id)->update($row);
        }
        app(OrgReferrals::class)->paid((string) $m->id, $paidAt); // W-1105
        if ($m->level_id === null) {
            DB::table('org_memberships')->where('id', $m->id)->update(['level_id' => $levelId, 'updated_at' => $now]);
            app(OrgMemberReport::class)->moved($orgId, null, $levelId);
            Discord\DiscordRoleSignal::changed($orgId, (string) $m->user_id); // W-1106: the level gives its role at once
        }
    }

    /** The member stops their repeat dues. The time that is paid stays paid. */
    public function stop(User $u, string $orgId): void
    {
        $m = $this->ready() ? $this->membership((string) $u->getKey(), $orgId) : null;
        $problem = $m === null ? __('You are not a member of that organization.') : app(PaymentSubscriptions::class)->stopAfterPaidTime((string) $m->id);
        if ($problem !== null) {
            throw new SiteRefused($problem);
        }
    }

    /** W-1046: a dues payment was given back whole. When it was the last one, the dues are not paid any more. */
    public function refunded(string $membershipId, Carbon $paidAt): void
    {
        if ($this->ready()) {
            $d = DB::table('org_membership_dues')->where('membership_id', $membershipId)->first(['paid_at']);
            if ($d !== null && Carbon::parse($d->paid_at)->equalTo($paidAt)) {
                DB::table('org_membership_dues')->where('membership_id', $membershipId)->delete();
            }
        }
    }

    /** The price rows of the organization with the price of the person's own place worked in. */
    private function rows(string $orgId, ?string $userId): array
    {
        if (! $this->ready() || ! Str::isUuid($orgId)) {
            return [];
        }
        $out = [];
        $byButton = [];
        foreach ($this->buttons->levelPrices($orgId) as $b) {
            $out[(string) $b->level_id] = ['button' => (string) $b->id, 'amount' => $b->amount_minor !== null ? (int) $b->amount_minor : null,
                'minimum' => $b->minimum_minor !== null ? (int) $b->minimum_minor : null, 'suggested' => json_decode((string) ($b->suggested ?? ''), true) ?: [],
                'currency' => (string) $b->currency, 'interval' => (string) $b->interval, 'place' => null];
            $byButton[(string) $b->id] = (string) $b->level_id;
        }
        if ($byButton === [] || $userId === null || ! Schema::hasTable('residency_confirmations')) {
            return $out;
        }
        // A resident of a place is a resident of each place around it, so one read finds every price that fits.
        $fits = DB::table('payment_prices as p')->join('residency_confirmations as r', 'r.jurisdiction_id', '=', 'p.jurisdiction_id')
            ->join('jurisdictions as j', 'j.id', '=', 'p.jurisdiction_id')
            ->where('r.user_id', $userId)->where('r.is_active', true)->whereIn('p.button_id', array_keys($byButton))
            ->get(['p.button_id', 'p.amount_minor', 'j.name', 'r.depth'])->sortBy(fn ($r) => $r->depth === null ? PHP_INT_MAX : (int) $r->depth);
        foreach ($fits as $f) {
            $row = &$out[$byButton[(string) $f->button_id]];
            if ($row['place'] === null) {
                $row[$row['amount'] !== null ? 'amount' : 'minimum'] = (int) $f->amount_minor;
                $row['place'] = (string) $f->name;
            }
            unset($row);
        }

        return $out;
    }

    /** The open membership of the person: the active one, else the one that waits. */
    private function membership(string $userId, string $orgId): ?object
    {
        return Str::isUuid($orgId) ? DB::table('org_memberships')->where('organization_id', $orgId)->where('user_id', $userId)->where('kind', 'member')
            ->whereIn('status', ['active', 'applied'])->whereNull('deleted_at')->orderBy('status')->first(['id', 'status', 'level_id']) : null;
    }

    /** What the membership paid for the level it has now. A payment for another level does not count. */
    private function paidRow(object $m): ?object
    {
        $d = DB::table('org_membership_dues')->where('membership_id', $m->id)->first(['level_id', 'paid_at', 'paid_until']);

        return $d !== null && (string) $d->level_id === (string) $m->level_id ? $d : null;
    }

    private function current(object $d): bool
    {
        return $d->paid_until === null || Carbon::parse($d->paid_until)->addDays(self::LATE_DAYS)->isFuture();
    }
}
