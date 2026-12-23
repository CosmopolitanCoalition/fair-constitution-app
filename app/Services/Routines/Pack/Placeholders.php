<?php

namespace App\Services\Routines\Pack;

use App\Services\Parity\ParityList;

/**
 * Lane routine-pack (W-0677). The placeholders of a routine, and the check that finds personal
 * values in text that came from outside.
 *
 * A placeholder is a word in double square brackets inside a value of a routine, for example
 * "[[room]]" or "[[device_2]]". The part before an ending "_<number>" is its kind. The person fills
 * each placeholder before the routine is used. A placeholder is plain text: it is never run.
 *
 * The kinds, what the person writes for each, and the default a built-in template uses:
 *   time     a time of day, hour:minute
 *   minutes  a number of minutes, 1 to 1440
 *   level    a volume level, 0 to 100
 *   room     the name of a room, a speaker or a speaker group (empty means the usual one)
 *   screen   the name of a paired screen (empty means this screen)
 *   device   the name of a connected device
 *   name     the name of a person
 *   title    a title to play or to look for
 *   text     words of a sentence
 *   address  a web address or the address of a box
 *   secret   a key or a password: it is never kept in a routine, so the only fill is empty
 */
final class Placeholders
{
    public const KINDS = ['time', 'minutes', 'level', 'room', 'screen', 'device', 'name', 'title', 'text', 'address', 'secret'];

    /** A placeholder anywhere in a text. Group 1 is the key, for example "room_2". */
    public const TOKEN = '/\[\[([a-z][a-z0-9_]{0,30})\]\]/';

    /** The longest value the person may fill in for one placeholder. */
    public const MAX_FILL = 300;

    /** The kind of a placeholder key: the key without an ending "_<number>". Null for a key of no known kind. */
    public static function kindOf(string $key): ?string
    {
        $kind = (string) preg_replace('/_\d+$/', '', $key);

        return in_array($kind, self::KINDS, true) ? $kind : null;
    }

    /**
     * Every placeholder key in a value of any depth, each once, in the order they are first found.
     *
     * @return list<string>
     */
    public static function keys(mixed $value): array
    {
        $found = [];
        self::walk($value, function ($v) use (&$found) {
            if (is_string($v) && preg_match_all(self::TOKEN, $v, $m)) {
                foreach ($m[1] as $key) {
                    if (self::kindOf($key) !== null) {
                        $found[$key] = true;
                    }
                }
            }
        });

        return array_keys($found);
    }

    /**
     * Checks one value the person filled in. Returns the value as it is kept, or null when it is
     * refused (refusal() gives the sentence). A value that looks like a key, a password or a token
     * is refused for every kind.
     */
    public static function check(string $kind, mixed $value): string|int|null
    {
        $text = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
        if (mb_strlen($text) > self::MAX_FILL) {
            return null;
        }
        if ($text !== '' && self::looksSecret($text)) {
            return null;
        }
        if ($text !== '' && preg_match(self::TOKEN, $text)) {
            return null;
        }

        return match ($kind) {
            'secret' => $text === '' ? '' : null,
            'time' => preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $text) ? $text : null,
            'minutes' => ctype_digit($text) && (int) $text >= 1 && (int) $text <= 1440 ? (int) $text : null,
            'level' => ctype_digit($text) && (int) $text <= 100 ? (int) $text : null,
            'address' => $text,
            default => ParityList::problems($text) === [] ? $text : null,
        };
    }

    /** The sentence for a fill that cannot be kept. */
    public static function refusal(string $kind): string
    {
        return match ($kind) {
            'secret' => __('A key or a password is never kept in a routine. Leave this empty, and connect the service on the Services page.'),
            'time' => __('Write the time of day as hour:minute, for example 07:30.'),
            'minutes' => __('Write a number of minutes from 1 to 1440.'),
            'level' => __('Write a level from 0 to 100.'),
            default => __('This value cannot be kept. It may not hold a key, a password, an email address, a phone number or a web address.'),
        };
    }

    /**
     * Puts the filled values in place of the placeholders, in a value of any depth.
     * A text that is one placeholder of a number kind becomes the number itself.
     *
     * @param  array<string, string|int>  $fills  the value for each placeholder key
     */
    public static function fill(mixed $value, array $fills): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::fill($v, $fills);
            }

            return $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match('/^\[\[([a-z][a-z0-9_]{0,30})\]\]$/', $value, $m) && array_key_exists($m[1], $fills) && is_int($fills[$m[1]])) {
            return $fills[$m[1]];
        }

        return trim((string) preg_replace_callback(self::TOKEN, fn ($m) => array_key_exists($m[1], $fills) ? (string) $fills[$m[1]] : $m[0], $value));
    }

    /**
     * Does this text look like a key, a password or a token? A long run of letters and numbers with
     * no space, or a text that starts the way a sign-in value starts.
     */
    public static function looksSecret(string $text): bool
    {
        $text = trim($text);
        if (preg_match('/^(bearer|basic|token)\s+\S{8,}/i', $text)) {
            return true;
        }
        if (preg_match('/\beyJ[A-Za-z0-9_\-]{10,}\./', $text)) {
            return true;
        }
        foreach (preg_split('/\s+/', $text) ?: [] as $word) {
            $word = trim($word, '"\'.,;()');
            if (strlen($word) < 20 || ! preg_match('/^[A-Za-z0-9_\-+\/=.:]+$/', $word)) {
                continue;
            }
            // A long word with letters and numbers mixed and many different signs is not a word of a sentence.
            if (preg_match('/[0-9]/', $word) && preg_match('/[A-Za-z]/', $word) && count(array_unique(str_split($word))) >= 10) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does this text look like the address of a box or of a web service: a web address, an IP
     * address, or a host name of a home network?
     */
    public static function looksAddress(string $text): bool
    {
        if (array_intersect(ParityList::problems($text), ['url', 'ipv4', 'ipv6']) !== []) {
            return true;
        }

        return (bool) preg_match('/\b[a-z0-9\-]+(\.[a-z0-9\-]+)*\.(local|lan|home|internal|home\.arpa|localdomain)\b/i', $text);
    }

    /** Does this text hold a way to reach a person: an email address or a phone number? */
    public static function looksContact(string $text): bool
    {
        return array_intersect(ParityList::problems($text), ['email', 'phone']) !== [];
    }

    /** Calls $visit with every leaf of a value of any depth. */
    private static function walk(mixed $value, callable $visit): void
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                self::walk($v, $visit);
            }

            return;
        }
        $visit($value);
    }
}
