<?php

namespace Tests\Support;

/**
 * The rule for an English value in lang/en.json.
 *
 * The key is the stable id of a sentence: the literal the code passes to __(). The English value
 * may reword it. Commit 1dd7ace16 moved the values to plain punctuation (no long dashes) and commit
 * 847c53c2a made person-facing values say box, not node, without changing the keys in the code.
 * So a value fits its key when it is a non-empty string that keeps every placeholder of the key.
 */
final class CatalogueValue
{
    public static function fits(string $key, mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        return self::placeholders($key) === self::placeholders($value);
    }

    /** @return list<string> the :name placeholders, sorted and unique */
    private static function placeholders(string $text): array
    {
        preg_match_all('/(?<![A-Za-z0-9:\/]):[A-Za-z_][A-Za-z0-9_]*/', $text, $m);
        $found = array_values(array_unique($m[0]));
        sort($found);

        return $found;
    }
}
