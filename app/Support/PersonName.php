<?php

namespace App\Support;

/**
 * The name of a person. One owner for the order of its parts and for its letters.
 *
 * The app keeps one full name as the person writes it. Parts come only from outside (a card from an
 * address book). full() puts them in the order of the name: a name in Chinese, Japanese or Korean
 * writing has the family name first and no space; any other name takes the order of the language.
 * The twin on a page is resources/js/lib/textFormats.js (joinPersonName, personInitials).
 */
final class PersonName
{
    /** Languages that write the family name first. */
    public const FAMILY_FIRST = ['hu', 'ja', 'km', 'ko', 'vi', 'zh'];

    private const EAST_ASIAN = '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\s・·]+$/u';

    /** The full name from its parts. $before and $after are titles ("Dr.", "Jr."). */
    public static function full(string $given, string $family, string $middle = '', string $before = '', string $after = '', ?string $locale = null): string
    {
        [$given, $family, $middle, $before, $after] = array_map('trim', [$given, $family, $middle, $before, $after]);
        if ($given !== '' && $family !== '' && preg_match(self::EAST_ASIAN, $given.$middle.$family) === 1) {
            return trim($before.' '.$family.$given.$middle.' '.$after);
        }
        $order = self::familyFirst($locale) ? [$before, $family, $middle, $given, $after] : [$before, $given, $middle, $family, $after];

        return implode(' ', array_filter($order, fn (string $p) => $p !== ''));
    }

    /**
     * The family name and the given names of a full name, for a card that needs them apart.
     *
     * @return array{family: string, given: string}
     */
    public static function parts(string $name, ?string $locale = null): array
    {
        $name = trim($name);
        $first = preg_match(self::EAST_ASIAN, $name) === 1 || self::familyFirst($locale);
        $cut = $first ? strpos($name, ' ') : strrpos($name, ' ');
        if ($cut === false) {
            return ['family' => $name, 'given' => ''];
        }
        $head = trim(substr($name, 0, $cut));
        $tail = trim(substr($name, $cut + 1));

        return $first ? ['family' => $head, 'given' => $tail] : ['family' => $tail, 'given' => $head];
    }

    /** Up to two letters for the picture of a person. An accent or a vowel sign stays with its letter. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', ltrim(trim($name), '@'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_map(fn (string $w) => mb_strtoupper(preg_match('/^\X/u', $w, $m) === 1 ? $m[0] : mb_substr($w, 0, 1)), array_slice($words, 0, 2)));
    }

    private static function familyFirst(?string $locale): bool
    {
        return in_array(ReaderLanguage::speechCode($locale), self::FAMILY_FIRST, true);
    }
}
