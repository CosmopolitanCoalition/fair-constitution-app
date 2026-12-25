<?php

namespace App\Services\Assistant\Community;

use App\Services\Economy\AccountService;
use App\Services\Economy\ResidentWalletService;
use App\Support\ReaderLanguage;
use App\Support\SpokenCodes;
use App\Support\TransactionHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0599 - "my balance and my last entries".
 *
 * It follows the wallet page step by step: the community currency (ResidentWalletService),
 * the person's own account (AccountService::accountIdFor with the person's id), the balance
 * kept on that account row, and the newest entries of that one account (TransactionHistory).
 * The account is found from the asking person's id only, so a person never gets the balance
 * of another person. The tool never opens a wallet and never moves money.
 */
final class MyBalance
{
    /** The address of the wallet page. */
    public const PAGE = '/economy/wallet';

    /** The most entries one answer lists. */
    private const CAP = 5;

    public function __construct(
        private readonly ResidentWalletService $wallets,
        private readonly AccountService $accounts,
        private readonly PersonPlaces $places,
    ) {}

    /** @return array{text: string, data: array<string, mixed>} */
    public function answer(string $userId): array
    {
        $currency = $this->wallets->currency();
        if ($currency === null) {
            return ['text' => __('This community has no currency yet, so there is no balance to show. Page: :page', ['page' => self::PAGE]), 'data' => ['account' => null, 'href' => self::PAGE]];
        }
        $accountId = $this->accounts->accountIdFor('users', $userId, (string) $currency->id);
        $account = $accountId === null ? null : DB::table('economic_accounts')->where('id', $accountId)->whereNull('deleted_at')->first(['id', 'balance', 'status']);
        if ($account === null) {
            // A wallet opens only for a confirmed resident of the place that issues the currency.
            return ['text' => $this->wallets->eligible($userId, $currency)
                ? __('You have no wallet yet. You can open one on the wallet page. Page: :page', ['page' => self::PAGE])
                : __('You have no wallet yet. A wallet needs a confirmed residency, and you have none. Confirm where you live first. Page: :residency_page', ['residency_page' => PersonPlaces::RESIDENCY_PAGE]),
                'data' => ['account' => null, 'missing' => $this->wallets->eligible($userId, $currency) ? 'wallet' : 'residency', 'href' => self::PAGE]];
        }

        $code = (string) $currency->code;
        $digits = (int) $currency->precision;
        $text = __('Your balance is :balance :code.', ['balance' => self::shown((string) $account->balance, $digits), 'code' => $code])
            .((string) $account->status !== 'open' ? ' '.__('The wallet is :status.', ['status' => SpokenCodes::word('account_status', (string) $account->status)]) : '');

        // The newest entries of this one account, read the way the wallet page reads them.
        $entries = array_slice((new TransactionHistory)->page(Request::create(self::PAGE), [(string) $account->id], self::PAGE)['transactions'], 0, self::CAP);
        if ($entries === []) {
            $text .= ' '.__('There are no entries yet.');
        } else {
            $zone = $this->places->zone($userId);
            $text .= "\n".__("Last entries:\n:list", ['list' => implode("\n", array_map(function (array $e) use ($zone, $digits, $code): string {
                $facts = ['when' => PersonPlaces::when($e['at'], $zone) ?? __('No date'), 'amount' => self::shown((string) $e['amount'], $digits), 'code' => $code,
                    'kind' => SpokenCodes::word('entry_kind', (string) $e['kind'])];
                $memo = trim((string) ($e['memo'] ?? ''));

                return '- '.($e['direction'] === 'out' ? __(':when: paid :amount :code, :kind', $facts) : __(':when: received :amount :code, :kind', $facts))
                    .($memo !== '' ? ' ('.Str::limit($memo, 60).')' : '').'.';
            }, $entries))]);
        }

        return ['text' => $text."\n".__('Page: :page', ['page' => self::PAGE]), 'data' => [
            'account' => ['balance' => (string) $account->balance, 'status' => (string) $account->status, 'currency' => $code],
            // The entries carry no account id: the answer names only the person's own side.
            'entries' => array_map(fn (array $e) => ['direction' => $e['direction'], 'amount' => $e['amount'], 'kind' => $e['kind'], 'at' => $e['at']], $entries),
            'href' => self::PAGE,
        ]];
    }

    /** The amount as the person reads and hears it, with the separators of the language in use. */
    private static function shown(string $value, int $digits): string
    {
        return ReaderLanguage::numberText(self::amount($value, $digits), max(0, min(12, $digits)));
    }

    /** An amount cut to the digits of the currency, with no rounding and no floating point. */
    public static function amount(string $value, int $digits): string
    {
        $value = trim($value);
        if (preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            return $value;
        }
        [$whole, $part] = array_pad(explode('.', $value, 2), 2, '');
        $digits = max(0, min(12, $digits));

        return $digits === 0 ? $whole : $whole.'.'.str_pad(substr($part, 0, $digits), $digits, '0');
    }
}
