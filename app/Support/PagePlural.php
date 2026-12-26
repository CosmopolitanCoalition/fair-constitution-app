<?php

namespace App\Support;

/**
 * A counted text of the PAGE catalogues (resources/js/i18n/locales) for a server that reads it: the
 * spoken path of the guided flows. The forms stand as the pages write them, 'one seat | {n} seats'.
 *
 * The form follows the rules of resources/js/i18n/locales.generated.js, and the count follows the rule of
 * resources/js/i18n/countOf.js: n or count, or the only number among the values, or the whole of a part. A text of the
 * server itself has its own forms ('{1} ...|[2,*] ...', trans_choice()).
 */
final class PagePlural
{
    private const GENERAL = 100.0;

    /** The names of a whole, in their order: '{done} of {total} steps'. The same list as countOf.js. */
    public const WHOLES = ['total', 'threshold', 'window', 'serving', 'size', 'max', 'limit'];

    /** The one form of the text that fits its values. A text with one form comes back as it is. */
    public static function pick(string $text, array $values, ?string $locale = null): string
    {
        if (! str_contains($text, ' | ')) {
            return $text;
        }
        $forms = explode(' | ', $text);

        return trim($forms[min(self::form(self::countOf($values) ?? self::GENERAL, $locale), count($forms) - 1)]);
    }

    public static function countOf(array $values): ?float
    {
        foreach (['count', 'n'] as $name) {
            if (array_key_exists($name, $values)) {
                return self::numberOf($values[$name]) ?? self::GENERAL;
            }
        }
        $numbers = array_values(array_filter(array_map(self::numberOf(...), $values), fn ($v) => $v !== null));
        if (count($numbers) > 1) {
            foreach (self::WHOLES as $name) {
                if (array_key_exists($name, $values)) {
                    return self::numberOf($values[$name]) ?? self::GENERAL;
                }
            }
        }

        return count($numbers) === 1 ? $numbers[0] : null;
    }

    /** The number of a value, also of one that is written for a reader ("1,234"). */
    public static function numberOf(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return abs((float) $value);
        }
        if (! is_string($value)) {
            return null;
        }
        $text = trim((string) preg_replace('/[\x{200e}\x{200f}\x{061c}]/u', '', $value));
        if (! preg_match("/^[-−+]?\\p{Nd}[\\p{Nd}\\s.,'’٫٬\\x{00a0}\\x{202f}]*$/u", $text)) {
            return null;
        }
        $text = (string) preg_replace_callback('/\p{Nd}/u', fn ($m) => (string) \IntlChar::charDigitValue(mb_ord($m[0])), $text);
        $groups = preg_split('/[^0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $fraction = count($groups) > 1 && strlen(end($groups)) !== 3 ? array_pop($groups) : '0';

        return (float) (implode('', $groups).'.'.$fraction);
    }

    /** The place of the form for a number, by the plural family of the language (config/locales.php). */
    public static function form(float $n, ?string $locale = null): int
    {
        $locale ??= app()->getLocale();
        $m10 = fmod($n, 10);
        $m100 = fmod($n, 100);
        $few = $m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14);

        return match (self::family($locale)) {
            'other' => 0,
            'zero_one_other' => $n == 0 || $n == 1 ? 0 : 1,
            'one_two_other' => $n == 1 ? 0 : ($n == 2 ? 1 : 2),
            'slavic' => $m10 == 1 && $m100 != 11 ? 0 : ($few ? 1 : 2),
            'polish' => $n == 1 ? 0 : ($few ? 1 : 2),
            'czech' => $n == 1 ? 0 : ($n >= 2 && $n <= 4 ? 1 : 2),
            'slovenian' => $m100 == 1 ? 0 : ($m100 == 2 ? 1 : ($m100 == 3 || $m100 == 4 ? 2 : 3)),
            'lithuanian' => ($m100 >= 11 && $m100 <= 19) ? 2 : ($m10 == 1 ? 0 : ($m10 >= 2 && $m10 <= 9 ? 1 : 2)),
            'latvian' => $m10 == 0 || ($m100 >= 11 && $m100 <= 19) ? 0 : ($m10 == 1 && $m100 != 11 ? 1 : 2),
            'romanian' => $n == 1 ? 0 : ($n == 0 || ($m100 >= 1 && $m100 <= 19) ? 1 : 2),
            'maltese' => $n == 1 ? 0 : ($n == 0 || ($m100 >= 2 && $m100 <= 10) ? 1 : ($m100 >= 11 && $m100 <= 19 ? 2 : 3)),
            'irish' => $n == 1 ? 0 : ($n == 2 ? 1 : ($n >= 3 && $n <= 6 ? 2 : ($n >= 7 && $n <= 10 ? 3 : 4))),
            'welsh' => match (true) { $n == 0 => 0, $n == 1 => 1, $n == 2 => 2, $n == 3 => 3, $n == 6 => 4, default => 5 },
            'arabic' => match (true) { $n == 0 => 0, $n == 1 => 1, $n == 2 => 2, $m100 >= 3 && $m100 <= 10 => 3, $m100 >= 11 && $m100 <= 99 => 4, default => 5 },
            default => $n == 1 ? 0 : 1,
        };
    }

    private static function family(string $locale): string
    {
        return (string) config("locales.locales.{$locale}.plural", 'one_other');
    }
}
