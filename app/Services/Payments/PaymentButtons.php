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
 */
class PaymentButtons
{
    public const INTERVALS = ['once', 'month', 'year'];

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
     * @return string|array{id: string} a plain sentence when it was not made
     */
    public function add(User $by, string $ownerType, string $ownerId, string $provider, string $name, ?string $amount, string $currency, string $interval, bool $listed): string|array
    {
        if (! $this->ready()) {
            return 'Pay buttons are not set up on this box yet.';
        }
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return 'You do not manage that holder.';
        }
        $account = $this->accounts->account($ownerType, $ownerId, $provider);
        $adapter = PaymentProviders::get($provider);
        if ($account === null || $adapter === null) {
            return 'Connect the payment provider first.';
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            return 'Give the button a name of 80 characters or fewer.';
        }
        $currency = strtoupper(trim($currency));
        if (! Money::known($currency)) {
            return 'Choose a currency from the list.';
        }
        if (! in_array($interval, self::INTERVALS, true)) {
            return 'Choose once, every month or every year.';
        }
        if ($interval !== 'once' && ! $adapter->recurring()) {
            return 'This provider takes one-time payments only here.';
        }
        $minor = null;
        if ($amount !== null && trim($amount) !== '') {
            $minor = Money::minor($amount, $currency);
            if ($minor === null) {
                return 'Enter an amount from '.Money::MIN_UNITS.' to '.Money::MAX_UNITS.'.';
            }
        }
        if (DB::table('payment_buttons')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->whereNull('deleted_at')->count() >= self::PER_HOLDER) {
            return 'Remove a button before you add another one.';
        }
        $id = (string) Str::uuid();
        DB::table('payment_buttons')->insert([
            'id' => $id, 'account_id' => $account->id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'name' => $name,
            'amount_minor' => $minor, 'currency' => $currency, 'interval' => $interval, 'listed' => $listed, 'active' => true,
            'created_by' => (string) $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id];
    }

    /** Turn a button on or off, or show it on the profile or not. */
    public function change(User $by, string $id, ?bool $active, ?bool $listed): ?string
    {
        $row = $this->managed($by, $id);
        if ($row === null) {
            return 'That button was not found.';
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
            return 'That button was not found.';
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
        $rows = DB::table('payment_buttons as b')->join('payment_accounts as a', 'a.id', '=', 'b.account_id')
            ->where('b.owner_type', $ownerType)->where('b.owner_id', $ownerId)->whereNull('b.deleted_at')
            ->when($publicOnly, fn ($q) => $q->where('b.active', true)->where('b.listed', true))
            ->orderBy('b.created_at')->limit(self::PER_HOLDER)
            ->get(['b.id', 'b.name', 'b.amount_minor', 'b.currency', 'b.interval', 'b.listed', 'b.active', 'a.provider']);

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

        return $b === null ? null : $this->card($b) + ['owner' => $this->owners->label((string) $b->owner_type, (string) $b->owner_id)];
    }

    /**
     * Ask the owner's provider for a hosted checkout page for this button.
     *
     * @return array{ok: bool, url?: string, message?: string}
     */
    public function checkout(string $id, ?string $amount): array
    {
        $b = $this->openRow($id);
        if ($b === null) {
            return ['ok' => false, 'message' => 'This pay button is not open.'];
        }
        $minor = $b->amount_minor !== null ? (int) $b->amount_minor : Money::minor((string) $amount, (string) $b->currency);
        if ($minor === null || ! Money::inRange($minor, (string) $b->currency)) {
            return ['ok' => false, 'message' => 'Enter an amount from '.Money::MIN_UNITS.' to '.Money::MAX_UNITS.'.'];
        }
        $account = $this->accounts->find((string) $b->account_id);
        $adapter = PaymentProviders::get((string) ($account->provider ?? ''));
        if ($account === null || $adapter === null) {
            return ['ok' => false, 'message' => 'This pay button is not open.'];
        }
        $key = $this->accounts->secret($account, 'key', null);
        if ($key === null) {
            return ['ok' => false, 'message' => 'The owner has to connect the payment provider again.'];
        }
        $shape = $this->accounts->shape($account);
        $out = $adapter->checkout($shape, $key, [
            'id' => (string) $b->id, 'name' => (string) $b->name, 'currency' => (string) $b->currency, 'interval' => (string) $b->interval,
        ], $minor, url('/pay/'.$b->id.'/back'));
        if (! $out['ok']) {
            return ['ok' => false, 'message' => (string) ($out['message'] ?? 'The payment provider refused the request.')];
        }
        // The payer is sent only to the provider's own checkout host, over https.
        $url = (string) ($out['url'] ?? '');
        $p = parse_url($url);
        if (! is_array($p) || ($p['scheme'] ?? '') !== 'https' || ! in_array(strtolower((string) ($p['host'] ?? '')), $adapter->checkoutHosts($shape), true)) {
            return ['ok' => false, 'message' => 'The payment provider gave an address the box does not send payers to.'];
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

    /** The button as a visitor sees it. The amount is text. The pay address is on this node. */
    private function card(object $b): array
    {
        return [
            'id' => (string) $b->id, 'name' => (string) $b->name, 'provider' => (string) $b->provider,
            'amount' => $b->amount_minor !== null ? Money::decimal((int) $b->amount_minor, (string) $b->currency) : null,
            'currency' => (string) $b->currency, 'interval' => (string) $b->interval, 'pay_url' => '/pay/'.$b->id,
        ];
    }

    private function openRow(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table('payment_buttons as b')->join('payment_accounts as a', 'a.id', '=', 'b.account_id')
            ->where('b.id', $id)->whereNull('b.deleted_at')->where('b.active', true)
            ->first(['b.id', 'b.account_id', 'b.owner_type', 'b.owner_id', 'b.name', 'b.amount_minor', 'b.currency', 'b.interval', 'a.provider']);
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
