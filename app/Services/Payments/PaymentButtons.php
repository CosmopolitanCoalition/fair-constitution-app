<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane pay-connections (W-0750): the pay buttons an owner defines, and the hosted checkout.
 *
 * A button names an amount (or lets the payer choose one), a currency, and whether it charges once,
 * every month or every year. When a payer uses it, the node asks the owner's provider for a checkout
 * page with the owner's own key and sends the payer there. The payer pays on the provider's page.
 * The money goes to the owner's provider account. The node never sees a card number.
 *
 * This is the one place that holds a price. A plain button, a donation (kind "gift", W-1046) and the
 * price of a membership level (kind "dues", W-1104, App\Services\Organizations\OrgDues) are rows of
 * the same table and go through the same checkout. A dues row is never in a list of buttons.
 */
class PaymentButtons
{
    public const INTERVALS = ['once', 'month', 'year'];

    public const GIFT = 'gift';

    public const DUES = 'dues';

    /** The most amounts a button offers when the payer chooses the amount. */
    public const MAX_SUGGESTED = 6;

    /** The most places with their own price for one membership level. */
    public const MAX_PLACES = 40;

    /** The most buttons one holder keeps. Every read of a holder's buttons is bounded by this. */
    public const PER_HOLDER = 50;

    public function __construct(
        private readonly AssetOwners $owners,
        private readonly PaymentAccounts $accounts,
        private readonly PaymentReports $reports,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('payment_buttons') && $this->accounts->ready();
    }

    /**
     * Define a button. $amount is the amount as text, or null for an amount the payer chooses.
     *
     * @param  array{kind?: ?string, minimum?: ?string, suggested?: list<string>}  $open  for an amount the payer chooses: the
     *                                                                                 lowest amount and the amounts offered; kind "gift" makes it a donation
     * @return string|array{id: string} a plain sentence when it was not made
     */
    public function add(User $by, string $ownerType, string $ownerId, string $provider, string $name, ?string $amount, string $currency, string $interval, bool $listed, array $open = []): string|array
    {
        if (! $this->ready()) {
            return __('Pay buttons are not set up on this box yet.');
        }
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return __('You do not manage that holder.');
        }
        $account = $this->accounts->account($ownerType, $ownerId, $provider);
        $adapter = PaymentProviders::get($provider);
        if ($account === null || $adapter === null) {
            return __('Connect the payment provider first.');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            return __('Give the button a name of 80 characters or fewer.');
        }
        $currency = strtoupper(trim($currency));
        if (! Money::known($currency)) {
            return __('Choose a currency from the list.');
        }
        if (! in_array($interval, self::INTERVALS, true)) {
            return __('Choose once, every month or every year.');
        }
        if ($interval !== 'once' && ! $adapter->recurring()) {
            return __('This provider takes one-time payments only here.');
        }
        $minor = null;
        if ($amount !== null && trim($amount) !== '') {
            $minor = Money::minor($amount, $currency);
            if ($minor === null) {
                return __('Enter an amount from :min_units to :max_units.', ['min_units' => Money::MIN_UNITS, 'max_units' => Money::MAX_UNITS]);
            }
        }
        $gift = ($open['kind'] ?? null) === self::GIFT;
        if ($gift && $minor !== null) {
            return __('The giver chooses the amount of a donation. Leave the amount empty.');
        }
        $terms = $this->openTerms($open['minimum'] ?? null, $open['suggested'] ?? [], $currency, $minor === null);
        if (is_string($terms)) {
            return $terms;
        }
        if (($gift || $terms['minimum_minor'] !== null || $terms['suggested'] !== null) && ! PaymentReports::kindsReady()) {
            return __('Pay buttons are not set up on this box yet.');
        }
        if ($this->rows($ownerType, $ownerId)->count() >= self::PER_HOLDER) {
            return __('Remove a button before you add another one.');
        }
        $id = (string) Str::uuid();
        DB::table('payment_buttons')->insert([
            'id' => $id, 'account_id' => $account->id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'name' => $name,
            'amount_minor' => $minor, 'currency' => $currency, 'interval' => $interval, 'listed' => $listed, 'active' => true,
            'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
        ] + (PaymentReports::kindsReady() ? ['kind' => $gift ? self::GIFT : null] + $terms : []));

        return ['id' => $id];
    }

    /**
     * The lowest amount and the amounts offered, as they are stored, or a plain sentence.
     *
     * @param  list<string>  $suggested
     * @return string|array{minimum_minor: ?int, suggested: ?string}
     */
    public function openTerms(?string $minimum, array $suggested, string $currency, bool $payerChooses): string|array
    {
        $wrong = __('Enter an amount from :from to :to.', ['from' => Money::MIN_UNITS, 'to' => Money::MAX_UNITS]);
        $low = null;
        if ($minimum !== null && trim($minimum) !== '') {
            $low = Money::minor($minimum, $currency);
            if ($low === null) {
                return $wrong;
            }
        }
        $offered = [];
        foreach ($suggested as $text) {
            if (trim((string) $text) === '') {
                continue;
            }
            $n = Money::minor((string) $text, $currency);
            if ($n === null) {
                return $wrong;
            }
            if ($low !== null && $n < $low) {
                return __('An offered amount is not below the lowest amount.');
            }
            $offered[$n] = $n;
        }
        if (count($offered) > self::MAX_SUGGESTED) {
            return trans_choice('{1} Offer up to :n amount.|[2,*] Offer up to :n amounts.', self::MAX_SUGGESTED, ['n' => self::MAX_SUGGESTED]);
        }
        if (! $payerChooses && ($low !== null || $offered !== [])) {
            return __('A fixed amount has no lowest amount and no offered amounts.');
        }
        sort($offered);

        return ['minimum_minor' => $low, 'suggested' => $offered === [] ? null : json_encode($offered)];
    }

    /** The buttons of a holder: every row but the prices of membership levels. */
    private function rows(string $ownerType, string $ownerId): \Illuminate\Database\Query\Builder
    {
        return DB::table('payment_buttons as b')->where('b.owner_type', $ownerType)->where('b.owner_id', $ownerId)->whereNull('b.deleted_at')
            ->when(PaymentReports::kindsReady(), fn ($q) => $q->where(fn ($w) => $w->whereNull('b.kind')->orWhere('b.kind', '!=', self::DUES)));
    }

    /** @return list<string> the columns of W-1046 when this box has them */
    private function terms(): array
    {
        return PaymentReports::kindsReady() ? ['b.kind', 'b.level_id', 'b.minimum_minor', 'b.suggested'] : [];
    }

    /** Turn a button on or off, or show it on the profile or not. */
    public function change(User $by, string $id, ?bool $active, ?bool $listed): ?string
    {
        $row = $this->managed($by, $id);
        if ($row === null) {
            return __('That button was not found.');
        }
        $set = array_filter(['active' => $active, 'listed' => $listed], fn ($v) => $v !== null);
        if ($set !== []) {
            DB::table('payment_buttons')->where('id', $id)->update($set + ['updated_at' => now()]);
        }

        return null;
    }

    public function remove(User $by, string $id): ?string
    {
        $row = $this->managed($by, $id);
        if ($row === null) {
            return __('That button was not found.');
        }
        DB::table('payment_buttons')->where('id', $id)->update(['active' => false, 'deleted_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /**
     * The buttons of a holder. With $publicOnly, the active listed buttons only, in the shape a visitor may see.
     *
     * @return list<array<string, mixed>>
     */
    public function forOwner(string $ownerType, string $ownerId, bool $publicOnly = false): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = $this->rows($ownerType, $ownerId)->join('payment_accounts as a', 'a.id', '=', 'b.account_id')
            ->when($publicOnly, fn ($q) => $q->where('b.active', true)->where('b.listed', true))
            ->orderBy('b.created_at')->limit(self::PER_HOLDER)
            ->get(['b.id', 'b.name', 'b.amount_minor', 'b.currency', 'b.interval', 'b.listed', 'b.active', 'a.provider', ...$this->terms()]);

        return $rows->map(fn ($b) => $this->card($b) + ($publicOnly ? [] : ['listed' => (bool) $b->listed, 'active' => (bool) $b->active]))->values()->all();
    }

    /**
     * One active button, in the shape a visitor may see, with the name of its owner. Null when it is not open.
     *
     * @return array<string, mixed>|null
     */
    public function publicButton(string $id): ?array
    {
        $b = $this->openRow($id);

        // The price of a membership level is paid from the page of the organization, for one membership.
        return $b === null || ($b->kind ?? null) === self::DUES ? null : $this->card($b) + ['owner' => $this->owners->label((string) $b->owner_type, (string) $b->owner_id)];
    }

    /** The open donation button with this id, when it belongs to this owner. */
    public function giftOf(string $ownerType, string $ownerId, string $id): ?array
    {
        $b = $this->openRow($id);

        return $b !== null && ($b->kind ?? null) === self::GIFT && (string) $b->owner_type === $ownerType && (string) $b->owner_id === $ownerId ? $this->card($b) : null;
    }

    /** The amount a payer typed for this button, when the button takes it. */
    public function takes(array $card, string $amount): ?string
    {
        $minor = $card['amount'] === null ? Money::minor($amount, $card['currency']) : null;

        return $minor === null || ($card['minimum'] !== null && $minor < (int) Money::parse($card['minimum'], $card['currency'])) ? null : Money::decimal($minor, $card['currency']);
    }

    /**
     * Ask the owner's provider for a hosted checkout page for this button.
     *
     * @return array{ok: bool, url?: string, message?: string}
     */
    public function checkout(string $id, ?string $amount): array
    {
        $b = $this->openRow($id);
        if ($b === null || ($b->kind ?? null) === self::DUES) {
            return ['ok' => false, 'message' => __('This pay button is not open.')];
        }
        $minor = $b->amount_minor !== null ? (int) $b->amount_minor : Money::minor((string) $amount, (string) $b->currency);
        if ($minor === null || ! Money::inRange($minor, (string) $b->currency)) {
            return ['ok' => false, 'message' => __('Enter an amount from :min_units to :max_units.', ['min_units' => Money::MIN_UNITS, 'max_units' => Money::MAX_UNITS])];
        }
        if (($b->minimum_minor ?? null) !== null && $minor < (int) $b->minimum_minor) {
            return ['ok' => false, 'message' => __('The lowest amount is :amount.', ['amount' => Money::show((int) $b->minimum_minor, (string) $b->currency)])];
        }

        return $this->send($b, $minor, null);
    }

    /**
     * Send one payer to the provider's checkout page for this button and this amount.
     *
     * @return array{ok: bool, url?: string, message?: string}
     */
    private function send(object $b, int $minor, ?string $subject): array
    {
        $account = $this->accounts->find((string) $b->account_id);
        $adapter = PaymentProviders::get((string) ($account->provider ?? ''));
        if ($account === null || $adapter === null) {
            return ['ok' => false, 'message' => __('This pay button is not open.')];
        }
        $key = $this->accounts->secret($account, 'key', null);
        if ($key === null) {
            return ['ok' => false, 'message' => __('The owner has to connect the payment provider again.')];
        }
        $shape = $this->accounts->shape($account);
        $out = $adapter->checkout(['notice_url' => $this->accounts->noticeUrl($account)] + $shape, $key, [
            'id' => (string) $b->id, 'name' => (string) $b->name, 'currency' => (string) $b->currency, 'interval' => (string) $b->interval, 'subject' => $subject,
        ], $minor, url('/pay/'.$b->id.'/back'));
        if (! $out['ok']) {
            return ['ok' => false, 'message' => (string) ($out['message'] ?? __('The payment provider refused the request.'))];
        }
        // The payer is sent only to the provider's own checkout host, over https.
        $url = (string) ($out['url'] ?? '');
        $p = parse_url($url);
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || ! in_array(strtolower((string) ($p['host'] ?? '')), $adapter->checkoutHosts($shape), true)) {
            return ['ok' => false, 'message' => __('The payment provider gave an address the box does not send payers to.')];
        }

        return ['ok' => true, 'url' => $url];
    }

    /**
     * The payer came back from the provider. The provider says whether the payment was made, and a
     * payment it confirms is kept now, so a box the provider cannot reach still learns of it. Only a
     * payment of this button counts.
     *
     * @return 'paid'|'waiting'|'failed'
     */
    public function finish(string $id, string $ref): string
    {
        $b = $this->openRow($id);
        $account = $b !== null ? $this->accounts->find((string) $b->account_id) : null;
        $adapter = $account !== null ? PaymentProviders::get((string) $account->provider) : null;
        if ($adapter === null || $ref === '') {
            return 'waiting';
        }
        $key = $this->accounts->secret($account, 'key', null);
        if ($key === null) {
            return 'waiting';
        }
        $out = $adapter->finish($this->accounts->shape($account), $key, $ref);
        if ($out['state'] !== 'paid' || $out['report'] === null || $out['payment'] === null) {
            return $out['state'];
        }
        if ($out['report']['button'] !== (string) $b->id) {
            return 'failed';
        }
        $this->reports->record($account, $out['payment'], null, $out['report']);

        return 'paid';
    }

    /**
     * W-1104: the price of a membership level. A level has one open price; saving again changes it.
     * A place with its own price: places is a list of {id, amount}. For a fixed price the amount is
     * the price there; when the member chooses, it is the lowest amount there.
     *
     * @param  array<string, mixed>  $in
     */
    public function saveLevelPrice(User $by, string $orgId, string $levelId, string $name, array $in): ?string
    {
        if (! $this->ready() || ! PaymentReports::kindsReady()) {
            return __('Pay buttons are not set up on this box yet.');
        }
        if (! $this->owners->manages($by, 'organization', $orgId, 'spending')) {
            return __('Only a person who acts for the money of the organization sets a price.');
        }
        $provider = (string) ($in['provider'] ?? '');
        $account = $this->accounts->account('organization', $orgId, $provider);
        $adapter = PaymentProviders::get($provider);
        if ($account === null || $adapter === null) {
            return __('Connect a payment provider for the organization first.');
        }
        $currency = strtoupper(trim((string) ($in['currency'] ?? '')));
        $interval = (string) ($in['interval'] ?? '');
        if (! Money::known($currency) || ! in_array($interval, self::INTERVALS, true) || ($interval !== 'once' && ! $adapter->recurring())) {
            return __('Choose a currency, and how often the price is paid.');
        }
        $wrong = __('Enter an amount from :from to :to.', ['from' => Money::MIN_UNITS, 'to' => Money::MAX_UNITS]);
        $text = trim((string) ($in['amount'] ?? ''));
        $minor = $text !== '' ? Money::minor($text, $currency) : null;
        if ($text !== '' && $minor === null) {
            return $wrong;
        }
        $terms = $this->openTerms($in['minimum'] ?? null, (array) ($in['suggested'] ?? []), $currency, $minor === null);
        if (is_string($terms)) {
            return $terms;
        }
        $places = [];
        foreach ((array) ($in['places'] ?? []) as $p) {
            $there = Money::minor((string) ($p['amount'] ?? ''), $currency);
            if ($there === null) {
                return $wrong;
            }
            $places[strtolower((string) ($p['id'] ?? ''))] = $there;
        }
        if (count($places) > self::MAX_PLACES) {
            return trans_choice('{1} A level has its own price for up to :n place.|[2,*] A level has its own price for up to :n places.', self::MAX_PLACES, ['n' => self::MAX_PLACES]);
        }
        if ($places !== [] && (array_filter(array_keys($places), fn ($id) => ! Str::isUuid($id)) !== []
            || DB::table('jurisdictions')->whereIn('id', array_keys($places))->whereNull('deleted_at')->count() !== count($places))) {
            return __('Choose a place from the list.');
        }
        DB::transaction(function () use ($by, $orgId, $levelId, $name, $account, $minor, $currency, $interval, $terms, $places) {
            $row = ['account_id' => $account->id, 'name' => mb_substr($name, 0, 80), 'amount_minor' => $minor, 'currency' => $currency, 'interval' => $interval, 'updated_at' => now()] + $terms;
            $id = $this->levelPrices($orgId)->firstWhere('level_id', $levelId)?->id;
            if ($id !== null) {
                DB::table('payment_buttons')->where('id', $id)->update($row);
            } else {
                $id = (string) Str::uuid();
                DB::table('payment_buttons')->insert($row + ['id' => $id, 'owner_type' => 'organization', 'owner_id' => $orgId, 'kind' => self::DUES, 'level_id' => $levelId,
                    'listed' => false, 'active' => true, 'created_by' => (string) $by->id, 'created_at' => now()]);
            }
            DB::table('payment_prices')->where('button_id', $id)->delete();
            foreach ($places as $place => $there) {
                DB::table('payment_prices')->insert(['id' => (string) Str::uuid(), 'button_id' => $id, 'jurisdiction_id' => $place, 'amount_minor' => $there, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        return null;
    }

    /** W-1104: the level has no price any more. The payment reports stay. */
    public function removeLevelPrice(User $by, string $orgId, string $levelId): ?string
    {
        if (! $this->owners->manages($by, 'organization', $orgId, 'spending')) {
            return __('Only a person who acts for the money of the organization sets a price.');
        }
        $ids = DB::table('payment_buttons')->where('owner_type', 'organization')->where('owner_id', $orgId)->where('kind', self::DUES)->where('level_id', $levelId)
            ->whereNull('deleted_at')->pluck('id')->all();
        DB::table('payment_buttons')->whereIn('id', $ids)->update(['active' => false, 'deleted_at' => now(), 'updated_at' => now()]);
        foreach ($ids as $id) {
            app(PaymentSubscriptions::class)->priceRemoved((string) $id); // the members who pay it every month or year pay no more
        }

        return null;
    }

    /** W-1104: the open price rows of the levels of an organization. An organization keeps up to 40 levels. */
    public function levelPrices(string $orgId): \Illuminate\Support\Collection
    {
        return ! PaymentReports::kindsReady() ? collect() : DB::table('payment_buttons as b')->join('payment_accounts as a', 'a.id', '=', 'b.account_id')
            ->where('b.owner_type', 'organization')->where('b.owner_id', $orgId)->whereNull('b.deleted_at')->where('b.active', true)->where('b.kind', self::DUES)
            ->limit(\App\Services\Organizations\OrgMemberLevels::MAX_LEVELS)
            ->get(['b.id', 'b.level_id', 'b.amount_minor', 'b.minimum_minor', 'b.suggested', 'b.currency', 'b.interval', 'a.provider']);
    }

    /**
     * W-1104: the prices of the levels as the people who set them read them, by level id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function levelPriceForms(string $orgId): array
    {
        $rows = $this->levelPrices($orgId);
        $places = $rows->isEmpty() ? collect() : DB::table('payment_prices as p')->join('jurisdictions as j', 'j.id', '=', 'p.jurisdiction_id')
            ->whereIn('p.button_id', $rows->pluck('id')->all())->orderBy('j.name')->get(['p.button_id', 'j.id', 'j.name', 'p.amount_minor'])->groupBy('button_id');

        return $rows->mapWithKeys(fn ($b) => [(string) $b->level_id => \Illuminate\Support\Arr::only($this->card($b), ['amount', 'minimum', 'suggested', 'currency', 'interval', 'provider'])
            + ['places' => collect($places[$b->id] ?? [])->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) $p->name, 'amount' => Money::decimal((int) $p->amount_minor, (string) $b->currency)])->values()->all()]])->all();
    }

    /** W-1104: send a member to the provider's checkout page for the dues of one membership. OrgDues worked out the amount. */
    public function checkoutDues(string $id, int $minor, string $membershipId): array
    {
        $b = $this->openRow($id);
        if ($b === null || ($b->kind ?? null) !== self::DUES) {
            return ['ok' => false, 'message' => __('That level has no price to pay here.')];
        }
        if (! Money::inRange($minor, (string) $b->currency)) {
            return ['ok' => false, 'message' => __('Enter an amount from :from to :to.', ['from' => Money::MIN_UNITS, 'to' => Money::MAX_UNITS])];
        }

        return $this->send($b, $minor, $membershipId);
    }

    /** The button on the page a payer comes back to. The price of a level leads back to its organization. */
    public function returnCard(string $id): ?array
    {
        $b = $this->openRow($id);

        return $b === null ? null : ['home' => ($b->kind ?? null) === self::DUES ? '/organizations/'.$b->owner_id : null, 'owner' => $this->owners->label((string) $b->owner_type, (string) $b->owner_id)] + $this->card($b);
    }

    /** The button as a visitor sees it. Each amount is text. The pay address is on this node. */
    private function card(object $b): array
    {
        return [
            'id' => (string) $b->id, 'name' => (string) ($b->name ?? ''), 'provider' => (string) $b->provider,
            'provider_name' => PaymentProviders::find((string) $b->provider)?->name() ?? (string) $b->provider,
            'amount' => $b->amount_minor !== null ? Money::decimal((int) $b->amount_minor, (string) $b->currency) : null,
            'currency' => (string) $b->currency, 'interval' => (string) $b->interval, 'pay_url' => '/pay/'.$b->id, 'kind' => $b->kind ?? null,
            'minimum' => ($b->minimum_minor ?? null) !== null ? Money::decimal((int) $b->minimum_minor, (string) $b->currency) : null,
            'suggested' => array_map(fn ($n) => Money::decimal((int) $n, (string) $b->currency), json_decode((string) ($b->suggested ?? ''), true) ?: []),
        ];
    }

    private function openRow(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('payment_buttons as b')->join('payment_accounts as a', 'a.id', '=', 'b.account_id')
            ->where('b.id', $id)->whereNull('b.deleted_at')->where('b.active', true)
            ->first(['b.id', 'b.account_id', 'b.owner_type', 'b.owner_id', 'b.name', 'b.amount_minor', 'b.currency', 'b.interval', 'a.provider', ...$this->terms()]);
    }

    private function managed(User $by, string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }
        $row = DB::table('payment_buttons')->where('id', $id)->whereNull('deleted_at')->first();

        return $row !== null && $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id, 'spending') ? $row : null;
    }
}
