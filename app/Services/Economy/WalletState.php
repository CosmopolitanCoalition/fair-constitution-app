<?php

namespace App\Services\Economy;

use App\Models\ResidencyClaim;
use App\Models\User;
use App\Services\ResidencyService;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow S8.4a, person step P10 (W-0787): the state of a person's community wallet.
 *
 * A wallet opens only with a currency at the root place and an active residency there
 * (ResidentWalletService). The card of P10 needs a state for each missing part:
 *   ready     the box has community money and the person's home is confirmed (open says whether
 *             the wallet exists already);
 *   waiting   the box has community money and the home is not confirmed yet. With an open home
 *             claim, days_left is the confirmation window of the place (ResidencyService
 *             thresholdDays: the setting residency_confirmation_days, or 0 with instant
 *             residency) minus the check-in days the claim holds;
 *   no_money  the box has no community money yet.
 * Every read is one bounded query and never throws. This is the game economy inside the app.
 * Nothing here moves real money.
 */
class WalletState
{
    public const READY = 'ready';

    public const WAITING = 'waiting';

    public const NO_MONEY = 'no_money';

    public function __construct(
        private readonly ResidentWalletService $wallets,
        private readonly AccountService $accounts,
    ) {}

    /**
     * @return array{state: string, open: bool, currency: ?string, declared: bool, days_left: ?int, window_days: ?int, instant: bool}
     */
    public function read(User $user): array
    {
        $out = ['state' => self::NO_MONEY, 'open' => false, 'currency' => null, 'declared' => false, 'days_left' => null, 'window_days' => null,
            'instant' => (bool) config('cga.residency_instant', false)];
        $currency = rescue(fn () => Schema::hasTable('currencies') ? $this->wallets->currency() : null, null, false);
        if ($currency === null) {
            return $out;
        }
        $out['currency'] = (string) $currency->code;
        $out['open'] = (bool) rescue(fn () => $this->accounts->accountIdFor('users', (string) $user->id, (string) $currency->id) !== null, false, false);
        if ((bool) rescue(fn () => $this->wallets->eligible((string) $user->id, $currency), false, false)) {
            $out['state'] = self::READY;

            return $out;
        }

        $out['state'] = self::WAITING;
        $claim = rescue(fn () => Schema::hasTable('residency_claims')
            ? ResidencyClaim::query()->where('user_id', (string) $user->id)->open()->orderByDesc('declared_at')->first()
            : null, null, false);
        if ($claim !== null) {
            $window = (int) rescue(fn () => app(ResidencyService::class)->thresholdDays($claim), ResidencyService::DEFAULT_THRESHOLD_DAYS, false);
            $out['declared'] = true;
            $out['window_days'] = $window;
            $out['days_left'] = max(0, $window - (int) $claim->qualifying_days);
        }

        return $out;
    }

    /** The plain sentence that says why the wallet cannot open now, or null when it can. */
    public static function refusal(array $state): ?string
    {
        return match ($state['state'] ?? self::NO_MONEY) {
            self::READY => null,
            self::WAITING => $state['days_left'] !== null
                ? trans_choice('Your community wallet opens when your home is confirmed. :n day of check-ins is left.|Your community wallet opens when your home is confirmed. :n days of check-ins are left.', (int) $state['days_left'], ['n' => (int) $state['days_left']])
                : __('Your community wallet opens when your home is confirmed. Say where you live first.'),
            default => __('This box has no community money yet.'),
        };
    }
}
