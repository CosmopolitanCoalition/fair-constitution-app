<?php

namespace App\Services\Setup\Steps;

use App\Http\Controllers\Personal\PaymentsController;
use App\Models\User;
use App\Services\Economy\AccountService;
use App\Services\Economy\Mesh\SharedLedger;
use App\Services\Economy\ResidentWalletService;
use App\Services\Economy\WalletState;
use App\Services\Payments\Money;
use App\Services\Payments\PaymentButtons;
use App\Services\Payments\PaymentHandles;
use App\Support\SetupRun;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Setup flow S8.4a, person step P10 (W-0787): money and the market.
 *
 * The page is Personal/Payments, part 'money': one page, four cards.
 *   1 'Get paid in the outside world': the payment handles of the person, with who sees each one.
 *     'Statecraft takes no money. Payments go straight to you.'
 *   2 'Your community wallet': open it, or 'Opens when your home is confirmed' with the days left,
 *     or 'This box has no community money yet' (WalletState).
 *   3 'Look at the market': offers, work, help requests, the exchange. Readable now.
 *   4 'Agreements': make an agreement with another resident.
 * A link 'Take card payments' opens the full Payments page. A line 'Pay someone on <box name>'
 * shows for each linked box whose payments switch is on.
 *
 * The save takes open_wallet. With it, the wallet opens only for a person who may hold one; any
 * other person gets a plain sentence. This is the game economy inside the app. Nothing here moves
 * real money.
 */
class S8_4a extends BaseStepPage
{
    /** The market links of card 3: a text key and the page. All of them are public reads. */
    public const MARKET = [
        ['key' => 'c_setuppersonal.money_market_offers', 'href' => '/economy/market'],
        ['key' => 'c_setuppersonal.money_market_work', 'href' => '/economy/work'],
        ['key' => 'c_setuppersonal.money_market_help', 'href' => '/economy/help'],
        ['key' => 'c_setuppersonal.money_market_exchange', 'href' => '/economy/exchange'],
    ];

    public function component(): string
    {
        return 'Personal/Payments';
    }

    public function part(): string
    {
        return 'money';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();

        return app(PaymentsController::class)->pageProps($request) + [
            'money' => self::money(app(WalletState::class)->read($user), $this->payLines($user)),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'holders' => [['type' => 'user', 'id' => 'sample', 'label' => \App\Services\Setup\Rehearsal\SampleAnswers::person()['name']]],
            'view' => [
                'holder' => ['type' => 'user', 'id' => 'sample', 'label' => \App\Services\Setup\Rehearsal\SampleAnswers::person()['name']],
                'handles' => [], 'accounts' => [], 'buttons' => [], 'reports' => [],
                'kinds' => PaymentHandles::KINDS, 'audiences' => PaymentHandles::PERSON_START, 'providers' => [],
                'currencies' => Money::CURRENCIES, 'intervals' => PaymentButtons::INTERVALS,
            ],
            'money' => self::money(['state' => WalletState::WAITING, 'open' => false, 'currency' => null, 'declared' => true,
                'days_left' => null, 'window_days' => null, 'instant' => false], []),
        ];
    }

    /** The money prop: the wallet card, the market links, the agreements link and the pay lines. */
    public static function money(array $wallet, array $payLines): array
    {
        return [
            'wallet' => $wallet,
            'wallet_href' => '/economy/wallet',
            'home_href' => '/residency',
            'market' => self::MARKET,
            'agreements_href' => '/economy/resident-agreements',
            'card_payments_href' => '/connections/payments',
            'pay_lines' => $payLines,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['open_wallet' => ['nullable', 'boolean']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if (! empty($data['open_wallet'])) {
            $user = $request->user();
            $state = app(WalletState::class)->read($user);
            $refusal = WalletState::refusal($state);
            if ($refusal !== null) {
                throw new HttpResponseException(response()->json(['error' => $refusal], 422));
            }
            if (app(ResidentWalletService::class)->ensure((string) $user->id) === null) {
                throw new HttpResponseException(response()->json(['error' => __('The wallet did not open. Try again later.')], 422));
            }

            // The page opens again and shows the open wallet.
            return ['next' => SetupRun::STEP_PATH.$this->id(), 'summary' => __('Wallet open'), 'reload' => false];
        }

        return ['next' => null, 'summary' => null, 'reload' => false];
    }

    /** Done when the person holds a community wallet. Otherwise the stored row decides. */
    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        $currency = rescue(fn () => app(ResidentWalletService::class)->currency(), null, false);
        if ($currency === null) {
            return null;
        }
        $open = rescue(fn () => app(AccountService::class)->accountIdFor('users', (string) $user->id, (string) $currency->id) !== null, false, false);

        return $open ? 'done' : null;
    }

    /** One line for each linked box whose payments switch is on: 'Pay someone on <box name>'. */
    private function payLines(User $user): array
    {
        $nodes = rescue(fn () => app(SharedLedger::class)->view($user)['nodes'] ?? [], [], false);
        $out = [];
        foreach ((array) $nodes as $node) {
            if (! empty($node['on'])) {
                $out[] = ['node' => (string) $node['node'], 'href' => '/economy/linked'];
            }
        }

        return $out;
    }
}
