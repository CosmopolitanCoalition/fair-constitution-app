<?php

namespace App\Services\Routines;

/**
 * W-0755 - the small expression form a routine step uses to read the values of earlier steps.
 *
 * An expression holds only paths, plain values and comparisons. Nothing in it is run as code.
 * There is no eval, no function call, no method call and no template.
 *
 *   path        steps.<step id>.<field>...   values.<name>...   trigger.<field>...
 *   plain value a number, "text" or 'text', true, false, null
 *   comparison  ==  !=  <  <=  >  >=  contains
 *   joining     a list of comparisons joined by "and", or a list joined by "or" (not both)
 *
 * A path alone is true when its value is not empty. A path that does not exist reads as null.
 * Any other sign or word is refused with a sentence: brackets, $, ->, ::, {{ and so on.
 */
final class FlowExpression
{
    /** The first part of every path. */
    public const ROOTS = ['steps', 'values', 'trigger'];

    public const OPERATORS = ['==', '!=', '<', '<=', '>', '>=', 'contains'];

    public const MAX_LENGTH = 300;

    /** The most parts after the first in one path. */
    private const MAX_DEPTH = 8;

    /** The most comparisons in one expression. */
    private const MAX_TERMS = 6;

    /** Returns null when the expression is in the allowed form, or a sentence that says what is wrong. */
    public static function check(string $text): ?string
    {
        $parsed = self::parse($text);

        return is_string($parsed) ? $parsed : null;
    }

    /** Returns null when the text is one allowed path, or a sentence. */
    public static function checkPath(string $text): ?string
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > self::MAX_LENGTH) {
            return __('A value to read needs a path, for example steps.s1.text.');
        }

        return self::pathProblem($text);
    }

    /**
     * Is the expression true for these values? An expression that is not in the allowed form is false.
     *
     * @param  array<string, mixed>  $values  steps, values and trigger
     */
    public static function test(string $text, array $values): bool
    {
        $parsed = self::parse($text);
        if (is_string($parsed)) {
            return false;
        }
        $results = array_map(fn ($term) => self::term($term, $values), $parsed['terms']);

        return $parsed['join'] === 'or' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    /**
     * The value at one path, or null when the path does not exist or is not allowed.
     *
     * @param  array<string, mixed>  $values
     */
    public static function read(string $path, array $values): mixed
    {
        if (self::pathProblem($path) !== null) {
            return null;
        }
        $here = $values;
        foreach (explode('.', $path) as $part) {
            if (is_array($here) && array_key_exists($part, $here)) {
                $here = $here[$part];
            } else {
                return null;
            }
        }

        return $here;
    }

    /**
     * The expression as a list of comparisons and the word that joins them, or a sentence.
     *
     * @return array{join: string, terms: list<array{left: array, op: ?string, right: ?array}>}|string
     */
    private static function parse(string $text): array|string
    {
        $text = trim($text);
        if ($text === '') {
            return __('The test is empty. Write a test, for example steps.s1.count > 0.');
        }
        if (strlen($text) > self::MAX_LENGTH) {
            return __('The test is too long.');
        }
        $tokens = self::tokens($text);
        if (is_string($tokens)) {
            return $tokens;
        }
        $terms = [];
        $join = null;
        $i = 0;
        $n = count($tokens);
        while ($i < $n) {
            $left = $tokens[$i] ?? null;
            if ($left === null || $left['t'] !== 'value') {
                return __('The test needs a path or a value where it has ":value".', ['value' => $left['v'] ?? '']);
            }
            $term = ['left' => $left, 'op' => null, 'right' => null];
            $i++;
            if (isset($tokens[$i]) && $tokens[$i]['t'] === 'op') {
                $term['op'] = $tokens[$i]['v'];
                $right = $tokens[$i + 1] ?? null;
                if ($right === null || $right['t'] !== 'value') {
                    return __('A comparison needs a value on both sides.');
                }
                $term['right'] = $right;
                $i += 2;
            }
            $terms[] = $term;
            if (count($terms) > self::MAX_TERMS) {
                return __('The test has too many comparisons.');
            }
            if ($i >= $n) {
                break;
            }
            if ($tokens[$i]['t'] !== 'join') {
                return __('Join two comparisons with "and" or "or".');
            }
            if ($join !== null && $join !== $tokens[$i]['v']) {
                return __('Use only "and" or only "or" in one test.');
            }
            $join = $tokens[$i]['v'];
            $i++;
            if ($i >= $n) {
                return __('The test ends with ":list". Add a comparison after it.', ['list' => $join]);
            }
        }

        return ['join' => $join ?? 'and', 'terms' => $terms];
    }

    /**
     * The tokens of the expression. Each is a value (a path or a plain value), an operator or a joining word.
     *
     * @return list<array<string, mixed>>|string
     */
    private static function tokens(string $text): array|string
    {
        $out = [];
        $pos = 0;
        $len = strlen($text);
        while ($pos < $len) {
            $rest = substr($text, $pos);
            if (preg_match('/^\s+/', $rest, $m)) {
                $pos += strlen($m[0]);

                continue;
            }
            if (preg_match('/^"((?:[^"\\\\]|\\\\["\\\\])*)"/', $rest, $m) || preg_match("/^'((?:[^'\\\\]|\\\\['\\\\])*)'/", $rest, $m)) {
                $out[] = ['t' => 'value', 'kind' => 'plain', 'v' => stripslashes($m[1])];
                $pos += strlen($m[0]);

                continue;
            }
            if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?(?![A-Za-z0-9_.])/', $rest, $m)) {
                $out[] = ['t' => 'value', 'kind' => 'plain', 'v' => str_contains($m[0], '.') ? (float) $m[0] : (int) $m[0]];
                $pos += strlen($m[0]);

                continue;
            }
            if (preg_match('/^(==|!=|<=|>=|<|>)/', $rest, $m)) {
                $out[] = ['t' => 'op', 'v' => $m[0]];
                $pos += strlen($m[0]);

                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)*/', $rest, $m)) {
                $word = $m[0];
                $pos += strlen($word);
                // A word followed by a bracket is a call. Calls are never allowed.
                if (preg_match('/^\s*\(/', substr($text, $pos))) {
                    return __('A test cannot call anything. Use paths and comparisons only.');
                }
                $lower = strtolower($word);
                if (in_array($lower, ['and', 'or'], true)) {
                    $out[] = ['t' => 'join', 'v' => $lower];
                } elseif ($lower === 'contains') {
                    $out[] = ['t' => 'op', 'v' => 'contains'];
                } elseif (in_array($lower, ['true', 'false', 'null'], true)) {
                    $out[] = ['t' => 'value', 'kind' => 'plain', 'v' => ['true' => true, 'false' => false, 'null' => null][$lower]];
                } else {
                    if (($problem = self::pathProblem($word)) !== null) {
                        return $problem;
                    }
                    $out[] = ['t' => 'value', 'kind' => 'path', 'v' => $word];
                }

                continue;
            }

            return __('The test has a sign that is not allowed: ":rest". Use paths, plain values and comparisons only.', ['rest' => mb_substr($rest, 0, 1)]);
        }

        return $out;
    }

    private static function pathProblem(string $path): ?string
    {
        if (! preg_match('/^[a-z][a-z0-9_]*(?:\.[A-Za-z0-9_]{1,40})+$/', $path)) {
            return __('A path is words joined by dots, for example steps.s1.text. ":path" is not one.', ['path' => mb_substr($path, 0, 40)]);
        }
        $parts = explode('.', $path);
        if (! in_array($parts[0], self::ROOTS, true)) {
            return __('A path starts with steps, values or trigger. ":path" does not.', ['path' => mb_substr($path, 0, 40)]);
        }
        if (count($parts) - 1 > self::MAX_DEPTH) {
            return trans_choice('{1} A path has at most :max_depth part after its first word.|[2,*] A path has at most :max_depth parts after its first word.', self::MAX_DEPTH, ['max_depth' => self::MAX_DEPTH]);
        }

        return null;
    }

    /** @param  array<string, mixed>  $values */
    private static function term(array $term, array $values): bool
    {
        $left = self::value($term['left'], $values);
        if ($term['op'] === null) {
            return ! self::isEmpty($left);
        }
        $right = self::value($term['right'], $values);

        return match ($term['op']) {
            '==' => self::equal($left, $right),
            '!=' => ! self::equal($left, $right),
            '<' => self::order($left, $right) < 0,
            '<=' => self::order($left, $right) <= 0,
            '>' => self::order($left, $right) > 0,
            '>=' => self::order($left, $right) >= 0,
            'contains' => self::contains($left, $right),
            default => false,
        };
    }

    /** @param  array<string, mixed>  $values */
    private static function value(array $token, array $values): mixed
    {
        return $token['kind'] === 'path' ? self::read((string) $token['v'], $values) : $token['v'];
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === false || $v === '' || $v === [] || $v === 0 || $v === '0';
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        if (is_scalar($a) && is_scalar($b)) {
            return mb_strtolower((string) $a) === mb_strtolower((string) $b);
        }

        return $a === $b;
    }

    /** Below zero, zero or above zero. Numbers compare as numbers, other plain values as text. */
    private static function order(mixed $a, mixed $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }
        if (is_array($a) && is_numeric($b)) {
            return count($a) <=> (float) $b;
        }
        if (! is_scalar($a) || ! is_scalar($b)) {
            return 0;
        }

        return strcmp(mb_strtolower((string) $a), mb_strtolower((string) $b));
    }

    private static function contains(mixed $hay, mixed $needle): bool
    {
        if (! is_scalar($needle)) {
            return false;
        }
        if (is_array($hay)) {
            foreach ($hay as $item) {
                if (is_scalar($item) && self::equal($item, $needle)) {
                    return true;
                }
            }

            return false;
        }

        return is_scalar($hay) && (string) $needle !== '' && str_contains(mb_strtolower((string) $hay), mb_strtolower((string) $needle));
    }
}
