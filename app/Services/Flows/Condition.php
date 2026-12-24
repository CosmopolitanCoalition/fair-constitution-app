<?php

namespace App\Services\Flows;

/**
 * Lane GF1: the condition language of a flow file, the server twin of
 * resources/js/flows/condition.js. Both give the same answer for the same input.
 *
 *   true | false
 *   {"eq": [ref, value]}   {"ne": [ref, value]}   {"in": [ref, [values]]}   {"has": [ref, value]}
 *   {"set": ref}   {"unset": ref}   {"all": [cond, ...]}   {"any": [cond, ...]}   {"not": cond}
 * A ref: "answers.<step id>.<key>..." or "facts.<name>...". Equality is strict.
 */
final class Condition
{
    public const OPS = ['eq', 'ne', 'in', 'has', 'set', 'unset', 'all', 'any', 'not'];

    private const REF = '/^(answers|facts)(\.[A-Za-z0-9_-]+)+$/';

    public static function isRef(mixed $ref): bool
    {
        return is_string($ref) && preg_match(self::REF, $ref) === 1;
    }

    /** The value at a ref, or null when it is not there. A list is never walked into. */
    public static function read(mixed $ref, array $scope): mixed
    {
        if (! self::isRef($ref)) {
            return null;
        }
        $v = $scope;
        foreach (explode('.', $ref) as $part) {
            if (! is_array($v) || (array_is_list($v) && $v !== [])) {
                return null;
            }
            if (! array_key_exists($part, $v)) {
                return null;
            }
            $v = $v[$part];
        }

        return $v;
    }

    private static function present(mixed $v): bool
    {
        return ! ($v === null || $v === false || $v === '' || $v === []);
    }

    /**
     * The answer of a condition over ['answers' => ..., 'facts' => ...].
     *
     * @throws \InvalidArgumentException for a malformed condition (the linter refuses it first)
     */
    public static function evaluate(mixed $cond, array $scope): bool
    {
        if ($cond === true || $cond === false) {
            return $cond;
        }
        if ($cond === null) {
            return true;
        }
        if (! is_array($cond) || count($cond) !== 1 || array_is_list($cond) || ! in_array(array_key_first($cond), self::OPS, true)) {
            throw new \InvalidArgumentException(__('A condition has one operator: :ops.', ['ops' => implode(', ', self::OPS)]));
        }
        $op = array_key_first($cond);
        $arg = $cond[$op];

        return match ($op) {
            'eq' => self::read($arg[0] ?? null, $scope) === ($arg[1] ?? null),
            'ne' => self::read($arg[0] ?? null, $scope) !== ($arg[1] ?? null),
            'in' => is_array($arg[1] ?? null) && in_array(self::read($arg[0] ?? null, $scope), $arg[1], true),
            'has' => self::isList($v = self::read($arg[0] ?? null, $scope)) && in_array($arg[1] ?? null, $v, true),
            'set' => self::present(self::read($arg, $scope)),
            'unset' => ! self::present(self::read($arg, $scope)),
            'all' => array_reduce((array) $arg, fn (bool $c, $x) => $c && self::evaluate($x, $scope), true),
            'any' => array_reduce((array) $arg, fn (bool $c, $x) => $c || self::evaluate($x, $scope), false),
            'not' => ! self::evaluate($arg, $scope),
        };
    }

    private static function isList(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    /**
     * The faults of a condition, as sentences. $known: ['answers' => list of names, 'facts' => list of names].
     *
     * @return list<string>
     */
    public static function check(mixed $cond, array $known, string $where = 'condition'): array
    {
        $out = [];
        $ref = function ($r) use (&$out, $known, $where) {
            if (! self::isRef($r)) {
                $out[] = $where.': "'.(is_scalar($r) ? $r : json_encode($r)).'" is not a ref (answers.<step>... or facts.<name>...).';

                return;
            }
            [$root, $head] = explode('.', $r);
            if (! in_array($head, $known[$root] ?? [], true)) {
                $out[] = $root === 'answers'
                    ? __(':where: :value names no known answer.', ['where' => $where, 'value' => $r])
                    : __(':where: :value names no known fact.', ['where' => $where, 'value' => $r]);
            }
        };
        $walk = function ($c) use (&$walk, &$out, $ref, $where) {
            if ($c === true || $c === false) {
                return;
            }
            if (! is_array($c) || array_is_list($c) || count($c) !== 1 || ! in_array(array_key_first($c), self::OPS, true)) {
                $out[] = __(':where: one operator of :ops.', ['where' => $where, 'ops' => implode(', ', self::OPS)]);

                return;
            }
            $op = array_key_first($c);
            $arg = $c[$op];
            if (in_array($op, ['eq', 'ne', 'has'], true)) {
                if (! is_array($arg) || ! array_is_list($arg) || count($arg) !== 2) {
                    $out[] = __(':where: :op takes [ref, value].', ['where' => $where, 'op' => $op]);

                    return;
                }
                $ref($arg[0]);
            } elseif ($op === 'in') {
                if (! is_array($arg) || ! array_is_list($arg) || count($arg) !== 2 || ! is_array($arg[1])) {
                    $out[] = __(':where: in takes [ref, [values]].', ['where' => $where]);

                    return;
                }
                $ref($arg[0]);
            } elseif ($op === 'set' || $op === 'unset') {
                $ref($arg);
            } elseif ($op === 'all' || $op === 'any') {
                if (! is_array($arg) || ! array_is_list($arg)) {
                    $out[] = __(':where: :op takes a list.', ['where' => $where, 'op' => $op]);

                    return;
                }
                foreach ($arg as $x) {
                    $walk($x);
                }
            } else {
                $walk($arg);
            }
        };
        $walk($cond);

        return $out;
    }

    /** @return list<string> every ref a condition reads */
    public static function refs(mixed $cond): array
    {
        if (! is_array($cond) || array_is_list($cond) || count($cond) !== 1) {
            return [];
        }
        $op = array_key_first($cond);
        $arg = $cond[$op];

        return match (true) {
            in_array($op, ['eq', 'ne', 'has', 'in'], true) => is_array($arg) && is_string($arg[0] ?? null) ? [$arg[0]] : [],
            in_array($op, ['set', 'unset'], true) => is_string($arg) ? [$arg] : [],
            in_array($op, ['all', 'any'], true) => is_array($arg) ? array_merge([], ...array_map([self::class, 'refs'], $arg)) : [],
            $op === 'not' => self::refs($arg),
            default => [],
        };
    }
}
