<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\CryptoAddress;

/**
 * Work row W-1117. THE RULE OF THE OUTSIDE MONEY CONNECTIONS, in one place:
 *
 *   The app never holds money. It never sends or withdraws money. It never trades or converts.
 *   It never asks for a bank password, a card number, a wallet seed or the private key of a wallet.
 *   It never gives investment advice.
 *
 * It is held in three places. MoneyCalls stops a call at the moment it is made. PaymentAccounts refuses a
 * value that is one of these secrets, and a reading key with a right that moves money. The test
 * tests/Feature/MoneyRuleTest.php reads every adapter and fails when one has such a method, names such an
 * address, or makes a call another way than with MoneyCalls.
 *
 * The community economy (App\Services\Economy) is separate. It moves no real money, and nothing here touches it.
 */
final class MoneyRule
{
    /** Words that no method name of an adapter may hold. */
    public const METHOD_WORDS = ['send', 'withdraw', 'withdrawal', 'transfer', 'payout', 'trade', 'buy', 'sell', 'swap', 'convert', 'exchange', 'invest', 'advise', 'advice', 'recommend', 'stake', 'lend', 'borrow'];

    /** Parts of an address that moves money out, trades or converts. */
    private const PATH = '#withdraw|transfer|payout|trade|swap|convert|refund|add-?_?order|cancel-?_?order|brokerage/orders|(?:^|[/_-])(?:send|buy|sell|stake|unstake|lend|borrow)(?:$|[/_-])#i';

    /** Why this path may not be called, or null when the rule has nothing against it. */
    public static function movesMoney(string $path): bool
    {
        return preg_match(self::PATH, rawurldecode($path)) === 1;
    }

    /**
     * Did the owner paste a secret that this app must never have? Then a plain sentence, and nothing is saved.
     *
     * @param  array<string, mixed>  $in  the values as they were typed
     */
    public static function secretNotWanted(array $in): ?string
    {
        foreach ($in as $field => $value) {
            $v = is_string($value) ? trim($value) : '';
            // The secret of a notice can be 64 random signs too, so the form of a wallet key counts only in the box of the key.
            if (self::isSeed($v) || ($field === 'key' && CryptoAddress::isSecret($v)) || preg_match('/^[xyzt]prv[1-9A-HJ-NP-Za-km-z]{80,120}$/i', $v)) {
                return __('This looks like the secret of a wallet. Nothing was saved. Never give it to an app or to a person: whoever has it can take the money.');
            }
            if (self::isCard($v)) {
                return __('This looks like a card number. Nothing was saved. This box never needs a card number.');
            }
        }

        return null;
    }

    /** The word list of a wallet: 12 to 24 short words, a multiple of three. */
    private static function isSeed(string $v): bool
    {
        $words = preg_split('/[\s,]+/u', mb_strtolower($v), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return in_array(count($words), [12, 15, 18, 21, 24], true)
            && array_filter($words, fn ($w) => preg_match('/^\p{L}{2,12}$/u', $w) !== 1) === [];
    }

    /** 13 to 19 digits with a good check digit. */
    private static function isCard(string $v): bool
    {
        $d = str_replace([' ', '-'], '', $v);
        if (! preg_match('/^\d{13,19}$/', $d)) {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev($d)) as $i => $n) {
            $n = $i % 2 === 1 ? 2 * (int) $n : (int) $n;
            $sum += $n > 9 ? $n - 9 : $n;
        }

        return $sum % 10 === 0;
    }

    /** The rule in plain words, for the first page of every guide of an outside money connection. */
    public static function words(): string
    {
        return __('This box never holds your money and never moves it. It never asks for the password of your bank, a card number or the secret words of a wallet.');
    }
}
