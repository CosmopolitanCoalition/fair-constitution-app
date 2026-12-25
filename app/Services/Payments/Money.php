<?php

namespace App\Services\Payments;

use App\Support\ReaderLanguage;

/**
 * Lane pay-connections (W-0750): amounts and currencies of a pay button.
 *
 * An amount is kept as a whole number of the currency's smallest unit (cents for USD). Text is
 * turned into that number with string arithmetic, so no rounding of a decimal fraction happens.
 */
final class Money
{
    /** The currencies a button may use. Stripe and PayPal accept each of them. Another provider says no to one it does not take. */
    public const CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'CHF', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'JPY', 'MXN', 'BRL', 'INR', 'SGD', 'HKD', 'ZAR'];

    /** Currencies with no smaller unit. */
    private const ZERO_DECIMAL = ['JPY'];

    /** The smallest and the largest amount of one payment, in whole units of the currency. */
    public const MIN_UNITS = 1;

    public const MAX_UNITS = 100000;

    public static function known(string $currency): bool
    {
        return in_array(strtoupper($currency), self::CURRENCIES, true);
    }

    /** How many digits follow the decimal point in this currency. */
    public static function digits(string $currency): int
    {
        return in_array(strtoupper($currency), self::ZERO_DECIMAL, true) ? 0 : 2;
    }

    /** The amount typed as text ("12", "12.5", "12,50"), in the smallest unit. Null when it is not a lawful amount. */
    public static function minor(string $text, string $currency): ?int
    {
        $minor = self::parse($text, $currency);

        return $minor !== null && self::inRange($minor, $currency) ? $minor : null;
    }

    /** The amount typed as text, in the smallest unit, with no smallest or largest payment (the goal of a collection). */
    public static function parse(string $text, string $currency): ?int
    {
        $digits = self::digits($currency);
        $text = trim($text);
        $pattern = $digits === 0 ? '/^(\d{1,7})$/' : '/^(\d{1,7})(?:[.,](\d{1,2}))?$/';
        if (! preg_match($pattern, $text, $m)) {
            return null;
        }
        $fraction = $digits === 0 ? '' : str_pad($m[2] ?? '', $digits, '0');

        return (int) ($m[1].$fraction);
    }

    /** An amount a provider reports as decimal text ("12.50"), in the smallest unit. It may lie outside the range a button allows. */
    public static function reported(string $value, string $currency): ?int
    {
        $digits = self::digits($currency);
        if (! self::known($currency) || ! preg_match('/^(\d{1,12})(?:\.(\d{0,'.$digits.'})0*)?$/D', $value, $m)) {
            return null;
        }

        return (int) ($m[1].str_pad($m[2] ?? '', $digits, '0'));
    }

    /** Is this amount, in the smallest unit, between the smallest and the largest payment? */
    public static function inRange(int $minor, string $currency): bool
    {
        $unit = 10 ** self::digits($currency);

        return $minor >= self::MIN_UNITS * $unit && $minor <= self::MAX_UNITS * $unit;
    }

    /** The amount as decimal text with a point, for example "12.50". */
    public static function decimal(int $minor, string $currency): string
    {
        $digits = self::digits($currency);
        if ($digits === 0) {
            return (string) $minor;
        }
        $unit = 10 ** $digits;

        return intdiv($minor, $unit).'.'.str_pad((string) ($minor % $unit), $digits, '0', STR_PAD_LEFT);
    }

    /** The amount with its currency code, for a person, in the language in use: "12.50 USD", in German "12,50 USD". */
    public static function show(int $minor, string $currency): string
    {
        return ReaderLanguage::money(self::decimal($minor, $currency), strtoupper($currency), self::digits($currency));
    }
}
