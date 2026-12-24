<?php

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * Finds the English a spoken or written answer of the assistant is built from, where it does not go
 * through __() or trans_choice(). ServerText finds whole sentences. An answer is often built from
 * parts it leaves alone: 'Rejected.', 'Added ', ', every time', Str::plural('task'), 'g:i A'.
 * This scan reads the folders whose text the assistant says, and reports each such part.
 *
 * The kinds of a finding:
 *   text    a word or a sentence in a string, outside the call
 *   plural  Str::plural(), or 'timer' : 'timers'. Use trans_choice() with a whole sentence.
 *   date    format('g:i A'), format('D j M'). Use App\Support\SpokenTime, which reads the language.
 *
 * rawReads() reads the other side of a constant: the code that takes its text. compares() finds a text
 * that is compared with an English sentence.
 *
 * Reads files only. Used by tests/Unit/SpokenAnswerTextTest.php.
 */
final class SpokenText
{
    /** The folders and files whose text the assistant says or writes. */
    public const PLACES = ['app/Services/Assistant/', 'app/Services/Timers/', 'app/Services/Watches/', 'app/Services/Display/', 'app/Services/Routines/',
        'app/Services/Music/', 'app/Services/Workouts/', 'app/Services/Flows/Spoken/', 'app/Services/Media/SoundTools.php', 'app/Services/Personal/CalendarBooking.php',
        'app/Services/Integrations/DeviceActions.php'];

    /** Calls that take no text for a person. */
    private const FUNCTIONS = ['str_contains', 'str_starts_with', 'str_ends_with', 'strpos', 'stripos', 'in_array', 'array_search', 'explode', 'trim', 'ltrim', 'rtrim', 'config', 'env', 'app', 'str_replace', 'strtr', 'hash', 'substr_count', 'array_key_exists', 'data_get', 'array_intersect', 'array_diff', 'similar_text', 'levenshtein', 'report', 'fwrite', 'hash_hmac', 'array_column', 'pack', 'unpack', 'route', 'url'];

    private const CLASSES = ['DB', 'Log', 'Schema', 'Cache', 'Process', 'Http', 'Route', 'Gate'];

    private const METHODS = ['select', 'selectRaw', 'where', 'whereRaw', 'orWhere', 'orWhereRaw', 'whereIn', 'whereNotIn', 'whereNull', 'whereNotNull', 'orderBy', 'orderByRaw', 'orderByDesc', 'groupBy', 'join', 'leftJoin', 'get', 'first', 'value', 'pluck', 'table', 'on', 'raw', 'header', 'withHeaders', 'modify', 'has', 'startsWith', 'is', 'contains', 'before', 'after', 'replace', 'isoFormat', 'translatedFormat', 'load', 'input'];

    /** A date format that prints an English word: a day, a month, AM or PM. */
    private const LETTERED = '/(?<!\\\\)[DlMFAa]/';

    /** @var list<array{line: int, fn: string, kind: string, text: string}> */
    private array $found = [];

    private bool $value = false;

    /** @return array<string, string> path => full path */
    public static function files(string $root): array
    {
        return array_filter(ServerText::files($root), function ($path) {
            foreach (self::PLACES as $place) {
                if (str_starts_with($path, $place)) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);
    }

    /** @return list<array{line: int, fn: string, kind: string, text: string}> */
    public function scan(string $code): array
    {
        $this->found = [];
        $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? [];
        foreach ((new NodeTraverser(new ParentConnectingVisitor))->traverse($tree) as $node) {
            $this->visit($node, '');
        }

        return $this->found;
    }

    private function visit(Node $n, string $fn): void
    {
        if ($n instanceof Node\Stmt\ClassMethod || $n instanceof Node\Stmt\Function_) {
            $fn = $n->name->name;
        }
        // A constant and a property default take no call. ServerText checks the code that reads them.
        if ($n instanceof Node\Stmt\ClassConst || $n instanceof Node\Stmt\Property || $n instanceof Node\Attribute || $n instanceof Node\Param) {
            return;
        }
        if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name) {
            $name = strtolower($n->name->getLast());
            if ($name === '__' || $name === 'trans_choice') {
                // A value put into a sentence is said too, also when it is one word: 'today', 'open '.
                $was = $this->value;
                $this->value = true;
                foreach (array_slice($n->args, 1) as $arg) {
                    $this->visit($arg, $fn);
                }
                $this->value = $was;

                return;
            }
            if ($name === 'date' && ($n->args[0]->value ?? null) instanceof Scalar\String_ && preg_match(self::LETTERED, $n->args[0]->value->value)) {
                $this->add($n, $fn, 'date', $n->args[0]->value->value);

                return;
            }
            if (str_starts_with($name, 'preg_') || str_starts_with($name, 'array_key') || in_array($name, self::FUNCTIONS, true)) {
                // The text of a pattern or a needle is not said. A call inside it may be.
                $this->calls($n->args, $fn);

                return;
            }
        }
        if ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->name instanceof Node\Identifier) {
            if (in_array($n->class->getLast(), ['Str', 'Pluralizer'], true) && in_array($n->name->name, ['plural', 'pluralStudly'], true)) {
                $this->add($n, $fn, 'plural', ($n->args[0]->value ?? null) instanceof Scalar\String_ ? $n->args[0]->value->value : 'Str::plural');

                return;
            }
            if (in_array($n->class->getLast(), self::CLASSES, true)) {
                $this->calls($n->args, $fn);

                return;
            }
        }
        if (($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall) && $n->name instanceof Node\Identifier) {
            if ($n->name->name === 'format') {
                $format = $n->args[0]->value ?? null;
                if ($format instanceof Scalar\String_ && preg_match(self::LETTERED, $format->value)) {
                    $this->add($n, $fn, 'date', $format->value);
                }
                $this->visit($n->var, $fn);

                return;
            }
            if (in_array($n->name->name, self::METHODS, true)) {
                $this->visit($n->var, $fn);
                $this->calls($n->args, $fn);

                return;
            }
        }
        if ($n instanceof BinaryOp\Identical || $n instanceof BinaryOp\NotIdentical || $n instanceof BinaryOp\Equal || $n instanceof BinaryOp\NotEqual) {
            $this->calls([$n->left, $n->right], $fn);

            return;
        }
        if ($n instanceof Expr\ArrayDimFetch) {
            $this->visit($n->var, $fn);

            return;
        }
        if ($n instanceof Node\ArrayItem) {
            $this->visit($n->value, $fn);

            return;
        }
        if ($n instanceof Node\MatchArm) {
            $this->visit($n->body, $fn);

            return;
        }
        if ($n instanceof Expr\Ternary && $n->if instanceof Scalar\String_ && $n->else instanceof Scalar\String_ && $n->if->value !== ''
            && ($n->else->value === $n->if->value.'s' || $n->if->value === $n->else->value.'s')) {
            $this->add($n, $fn, 'plural', $n->if->value.'|'.$n->else->value);

            return;
        }
        if ($n instanceof Expr\Throw_) {
            $new = $n->expr;
            if ($new instanceof Expr\New_ && $new->class instanceof Node\Name && in_array($new->class->getLast(), ['LogicException', 'BadMethodCallException', 'JsonException', 'InvalidArgumentException', 'RuntimeException'], true)) {
                return;
            }
        }
        if ($n instanceof Scalar\String_ || $n instanceof Node\InterpolatedStringPart) {
            if ($this->spoken($n)) {
                $this->add($n, $fn, 'text', $n->value);
            }

            return;
        }
        $this->children($n, $fn);
    }

    /** @param array<int, Node> $nodes reads the calls and the closures inside, not the plain text */
    private function calls(array $nodes, string $fn): void
    {
        foreach ($nodes as $n) {
            $v = $n instanceof Node\Arg ? $n->value : $n;
            if (! $v instanceof Scalar\String_ && ! $v instanceof Scalar\InterpolatedString && ! $v instanceof BinaryOp\Concat && ! $v instanceof Expr\Array_) {
                $this->visit($v, $fn);
            }
        }
    }

    private function children(Node $n, string $fn): void
    {
        foreach ($n->getSubNodeNames() as $name) {
            foreach (is_array($n->$name) ? $n->$name : [$n->$name] as $child) {
                if ($child instanceof Node) {
                    $this->visit($child, $fn);
                }
            }
        }
    }

    private function add(Node $n, string $fn, string $kind, string $text): void
    {
        $this->found[] = ['line' => $n->getStartLine(), 'fn' => $fn, 'kind' => $kind, 'text' => $text];
    }

    /**
     * The text a class keeps in a constant, where PHP allows no call. scan() leaves a constant alone,
     * so this reads the other side: each place where the code READS such a constant. A read is in
     * order when it stands in the first argument of __() or trans_choice(), in App\Support\Words::of(),
     * or where no text leaves it (isset, a comparison, in_array, a pattern, a count).
     *
     * @param  array<string, string>  $files  path => full path
     * @return list<array{path: string, line: int, fn: string, const: string, text: string}> the other reads
     */
    public function rawReads(array $files): array
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $trees = [];
        $held = [];   // class => constant => the first text of it a person could be told
        foreach ($files as $path => $file) {
            $trees[$path] = (new NodeTraverser(new ParentConnectingVisitor))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            $this->walk($trees[$path], function (Node $n) use (&$held) {
                if (! $n instanceof Node\Const_ || ! $n->getAttribute('parent') instanceof Node\Stmt\ClassConst) {
                    return;
                }
                $class = $n->getAttribute('parent')->getAttribute('parent');
                $text = $this->firstSentence($n->value);
                if ($text !== null && $class instanceof Node\Stmt\ClassLike && $class->name !== null) {
                    $held[$class->name->name][$n->name->name] = $text;
                }
            });
        }
        $out = [];
        foreach ($trees as $path => $tree) {
            $this->walk($tree, function (Node $n) use (&$out, $held, $path) {
                if (! $n instanceof Expr\ClassConstFetch || ! $n->class instanceof Node\Name || ! $n->name instanceof Node\Identifier) {
                    return;
                }
                $class = $n->class->getLast();
                $fn = '';
                for ($p = $n->getAttribute('parent'); $p !== null; $p = $p->getAttribute('parent')) {
                    if ($fn === '' && ($p instanceof Node\Stmt\ClassMethod || $p instanceof Node\Stmt\Function_)) {
                        $fn = $p->name->name;
                    }
                    if (in_array($class, ['self', 'static'], true) && $p instanceof Node\Stmt\ClassLike && $p->name !== null) {
                        $class = $p->name->name;
                    }
                }
                $text = $held[$class][$n->name->name] ?? null;
                if ($text !== null && $fn !== '' && ! $this->readInOrder($n)) {
                    $out[] = ['path' => $path, 'line' => $n->getStartLine(), 'fn' => $fn, 'const' => $class.'::'.$n->name->name, 'text' => $text];
                }
            });
        }

        return $out;
    }

    /**
     * The places where the code compares a text with an English sentence of the catalogue. The other
     * side is said through the call, so in another language the two are never the same.
     *
     * @param  array<string, mixed>  $entries  lang/en.json
     * @return list<array{line: int, fn: string, text: string}>
     */
    public function compares(string $code, array $entries): array
    {
        $out = [];
        $tree = (new NodeTraverser(new ParentConnectingVisitor))->traverse((new ParserFactory)->createForNewestSupportedVersion()->parse($code) ?? []);
        $this->walk($tree, function (Node $n) use (&$out, $entries) {
            $sides = [];
            if ($n instanceof BinaryOp\Identical || $n instanceof BinaryOp\NotIdentical || $n instanceof BinaryOp\Equal || $n instanceof BinaryOp\NotEqual) {
                $sides = [$n->left, $n->right];
            } elseif ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && in_array(strtolower($n->name->getLast()), ['str_contains', 'str_starts_with', 'str_ends_with'], true)) {
                $sides = [$n->args[1]->value ?? null];
            }
            foreach ($sides as $side) {
                // A sentence starts with a capital letter. The words of a command are compared in small letters.
                if ($side instanceof Scalar\String_ && preg_match('/^[A-Z].* /', $side->value) && array_key_exists($side->value, $entries)) {
                    $fn = '';
                    for ($p = $n->getAttribute('parent'); $p !== null && $fn === ''; $p = $p->getAttribute('parent')) {
                        $fn = $p instanceof Node\Stmt\ClassMethod || $p instanceof Node\Stmt\Function_ ? $p->name->name : '';
                    }
                    $out[] = ['line' => $n->getStartLine(), 'fn' => $fn, 'text' => $side->value];
                }
            }
        });

        return $out;
    }

    /** @param array<int, Node> $nodes */
    private function walk(array $nodes, \Closure $each): void
    {
        foreach ($nodes as $n) {
            $each($n);
            foreach ($n->getSubNodeNames() as $name) {
                $this->walk(array_values(array_filter(is_array($n->$name) ? $n->$name : [$n->$name], fn ($c) => $c instanceof Node)), $each);
            }
        }
    }

    /** The first text of a constant that reads as words for a person: two words or more, and no pattern, query or path. */
    private function firstSentence(Node $value): ?string
    {
        $found = null;
        $this->walk([$value], function (Node $n) use (&$found) {
            if ($found === null && $n instanceof Scalar\String_ && preg_match('/[A-Za-z]{2,}[,;:]? [A-Za-z]{2,}/', $n->value)
                && ! preg_match('~[|^$\\\\<>=_{}\[\]]|\(\?|^\s*/|/\s*$|\b(select|case when|order by) ~i', $n->value)) {
                $found = $n->value;
            }
        });

        return $found;
    }

    private function readInOrder(Node $n): bool
    {
        for ($child = $n, $p = $n->getAttribute('parent'); $p !== null; $child = $p, $p = $p->getAttribute('parent')) {
            if ($p instanceof Node\Arg) {
                continue;
            }
            if ($p instanceof Expr\FuncCall && $p->name instanceof Node\Name) {
                $name = strtolower($p->name->getLast());
                if ($name === '__' || $name === 'trans_choice') {
                    return ($p->args[0] ?? null) === $child;
                }
                if (str_starts_with($name, 'preg_') || in_array($name, ['in_array', 'array_key_exists', 'count', 'array_search', 'str_contains', 'str_starts_with', 'str_ends_with'], true)) {
                    return true;
                }
            }
            if ($p instanceof Expr\StaticCall && $p->class instanceof Node\Name && $p->class->getLast() === 'Words' && $p->name instanceof Node\Identifier && $p->name->name === 'of') {
                return true;
            }
            if ($p instanceof Expr\Isset_ || $p instanceof Expr\Empty_ || $p instanceof BinaryOp\Identical || $p instanceof BinaryOp\NotIdentical || $p instanceof BinaryOp\Equal || $p instanceof BinaryOp\NotEqual) {
                return true;
            }
            if ($p instanceof Node\Stmt || $p instanceof Expr\Closure || $p instanceof Expr\ArrowFunction) {
                return false;
            }
        }

        return false;
    }

    private function spoken(Node $n): bool
    {
        $t = $n->value;
        // No word: marks, a number, a code, a path, an address, a column, a query, a page address.
        if ($this->value && preg_match('/^[a-z]{2,}$/', $t)) {
            return true;
        }
        if (! preg_match('/[A-Za-z]{2,}/', $t) || preg_match('~^[A-Za-z0-9_.:/#?&=%@{}\[\]|,+*-]*$~', trim($t)) && ! preg_match('/^[A-Z][a-z]+[.:!?]?$/', trim($t)) && trim($t) === $t) {
            return false;
        }
        if (preg_match('~^\S*[/_=@]\S*$|::|\\\\|</?[a-z]|^[a-z]+/[a-z]|\b(select|from|where|and|or|is null|order by|asc|desc) .*(\?|=|\()~', trim($t))) {
            return false;
        }
        $p = $n->getAttribute('parent');
        $choice = false;
        while ($p instanceof Expr\Ternary || $p instanceof BinaryOp\Coalesce || $p instanceof Node\MatchArm || $p instanceof Expr\Match_) {
            $choice = true;
            $p = $p->getAttribute('parent');
        }
        $words = preg_match('/[A-Za-z]+[,;:]? [A-Za-z]{2,}/', $t) === 1;
        if ($n instanceof Node\InterpolatedStringPart || $p instanceof BinaryOp\Concat || $this->value) {
            return $words || $this->value || preg_match('/^\s*[,.;:(]?\s*[A-Za-z]+[).:,;!?]?\s*$/', $t) === 1 && ($t !== trim($t) || preg_match('/[.:!?,)]$|^[A-Z]/', $t) === 1);
        }

        return $words || preg_match('/^[A-Z][a-z]+[.:!?]$/', $t) === 1 || ($choice && preg_match('/^[A-Z][a-z]+$/', $t) === 1);
    }
}
