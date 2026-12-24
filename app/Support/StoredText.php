<?php

namespace App\Support;

/**
 * A sentence that is stored now and read later, by a person whose language is not known yet.
 *
 *     $row->detail = StoredText::of('The other node answered with code :status.', ['status' => 403]);
 *     $shown = StoredText::read($row->detail);   // in the language of the reader
 *
 * of() keeps the English sentence and its values, not a finished text. read() makes the
 * translation call. A stored sentence may stand beside others and beside plain text ("A B"), and a
 * value may be a stored sentence too. A text with no stored sentence in it passes unchanged, so
 * rows of an earlier version stay readable. The scan of the English entries reads of() like __()
 * (tests/Support/ServerText.php).
 */
final class StoredText
{
    /** Two control characters. json_encode writes them as escapes, so a value never holds a raw one. */
    private const OPEN = "\x1e";

    private const CLOSE = "\x1f";

    /** @param array<string, string|int|float> $values */
    public static function of(string $text, array $values = []): string
    {
        return self::OPEN.json_encode($values === [] ? [$text] : [$text, $values], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).self::CLOSE;
    }

    /**
     * A sentence whose words change with a number: '{1} :count row is left.|[2,*] :count rows are left.'.
     * read() picks the form by the rules of the language of the reader, as trans_choice() does.
     *
     * @param array<string, string|int|float> $values
     */
    public static function choice(string $text, int $count, array $values = []): string
    {
        return self::OPEN.json_encode([$text, $values + ['count' => $count], $count], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).self::CLOSE;
    }

    /** The text for a reader: in the language of the app now, or in the named one. */
    public static function read(?string $stored, ?string $locale = null): string
    {
        return (string) preg_replace_callback('/'.self::OPEN.'([^'.self::OPEN.self::CLOSE.']*)'.self::CLOSE.'/', function (array $m) use ($locale): string {
            $kept = json_decode($m[1], true);
            if (! is_array($kept) || ! is_string($kept[0] ?? null)) {
                return '';
            }
            $values = array_map(fn ($v) => is_string($v) ? self::read($v, $locale) : $v, array_filter((array) ($kept[1] ?? []), 'is_scalar'));
            $line = is_int($kept[2] ?? null) ? trans_choice($kept[0], $kept[2], $values, $locale) : __($kept[0], $values, $locale);

            return is_string($line) ? $line : $kept[0];
        }, (string) $stored);
    }

    /** The stored form when it fits a column of this length, else the finished text, cut to the length. */
    public static function fit(string $stored, int $length): string
    {
        return mb_strlen($stored) <= $length ? $stored : mb_substr(self::read($stored), 0, $length);
    }
}
