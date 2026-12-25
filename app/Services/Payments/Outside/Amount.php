<?php

namespace App\Services\Payments\Outside;

/**
 * Work row W-1117: an amount of an outside account: a whole number written as text and a count of
 * decimals. Every step works on the text, so nothing is rounded.
 */
final class Amount
{
    /** The most decimals that are kept. A coin with 18 decimals fits. */
    public const MOST_DECIMALS = 30;

    /**
     * A decimal text of a provider ("-12.50") as a whole number and a count of decimals, or null.
     *
     * @return array{amount: string, decimals: int}|null
     */
    public static function of(mixed $text): ?array
    {
        $text = is_int($text) ? (string) $text : (is_string($text) ? trim($text) : '');
        if (! preg_match('/^([+-]?)(\d{1,40})(?:\.(\d{0,'.self::MOST_DECIMALS.'}))?$/D', $text, $m)) {
            return null;
        }
        $part = $m[3] ?? '';
        $whole = ltrim($m[2].$part, '0');

        return ['amount' => $whole === '' ? '0' : ($m[1] === '-' ? '-' : '').$whole, 'decimals' => strlen($part)];
    }

    /**
     * One amount less another one of the same currency.
     *
     * @param  array{amount: string, decimals: int}  $a
     * @param  array{amount: string, decimals: int}  $b
     * @return array{amount: string, decimals: int}
     */
    public static function minus(array $a, array $b): array
    {
        $decimals = max($a['decimals'], $b['decimals']);
        $whole = fn (array $m) => $m['amount'].str_repeat('0', $decimals - $m['decimals']);

        return ['amount' => bcsub($whole($a), $whole($b), 0), 'decimals' => $decimals];
    }

    /** The amount as decimal text with a point: "-12.50". */
    public static function decimal(string $amount, int $decimals): string
    {
        $minus = str_starts_with($amount, '-') ? '-' : '';
        $digits = str_pad(ltrim($amount, '-'), $decimals + 1, '0', STR_PAD_LEFT);

        return $minus.($decimals === 0 ? $digits : substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals));
    }

    /** The code of a currency as it is kept: "USD", "BTC". A provider can name a currency by an address; then the last part counts. */
    public static function currency(mixed $code): string
    {
        $code = is_string($code) ? trim($code) : '';
        if (str_contains($code, '/')) {
            $code = basename(rtrim((string) parse_url($code, PHP_URL_PATH), '/'));
        }
        $code = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $code), 0, 24));

        return $code === '' ? '?' : $code;
    }

    /** One line of text of a provider: no control signs, one space between words, and not too long. */
    public static function line(mixed $text, int $most): string
    {
        $text = is_scalar($text) ? mb_scrub((string) $text) : '';

        return mb_substr(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $text)), 0, $most);
    }
}
