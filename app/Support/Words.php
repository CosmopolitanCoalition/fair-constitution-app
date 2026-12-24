<?php

namespace App\Support;

/**
 * W-0983: translates text that stands in a constant or in a config file. PHP allows no call to
 * __() there, so the code that reads the text passes it through here on its way to a person.
 *
 *     Words::of(self::TOOLS, ['does', 'reads', 'writes'])
 *
 * With a list of keys, only the text under those keys changes, at any depth. A key keeps its
 * name in the list when its value is a list of texts. Without a list, every text changes. A
 * value that is no text (a code, a path, a number) stays as it is.
 */
final class Words
{
    /**
     * @template T
     *
     * @param  T  $value
     * @param  ?list<string>  $keys
     * @return T
     */
    public static function of(mixed $value, ?array $keys = null): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = self::of($item, $keys === null || in_array($key, $keys, true) ? null : $keys);
                } elseif ($keys === null || in_array($key, $keys, true)) {
                    $value[$key] = self::of($item);
                }
            }

            return $value;
        }
        // A code (calendar.read, not_ready) is no text, and __() would look for a file of that name.
        if (! is_string($value) || ! preg_match('/^[^a-z]*[A-Z]|\s/', $value)) {
            return $value;
        }
        $line = __($value);

        return is_string($line) ? $line : $value;
    }

    /**
     * One plain word or phrase from a list of words for a person ('filed', 'under appeal'). of()
     * takes a single lower-case word for a code and leaves it. Use this where the list holds
     * words only.
     */
    public static function word(string $text): string
    {
        if (trim($text) === '') {
            return $text;
        }
        $line = __($text);

        return is_string($line) ? $line : $text;
    }
}
