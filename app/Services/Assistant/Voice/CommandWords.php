<?php

namespace App\Services\Assistant\Voice;

use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Wave R, lane voice-commands: the words a person SAYS for a command outside a guided flow, in one
 * language. ONE SOURCE: the keys spoken_words_<list> of the catalogue c_spoken
 * (resources/js/i18n/locales/<locale>/c_spoken.json). The code names a list and matches against
 * it. No word of a command is written in code.
 *
 * THE FORM OF A LIST is the form of the guided flows (SpokenLexicon). Entries are split by a
 * semicolon. In an entry:
 *   word words         said as they are
 *   (a|b c)            one of these is said
 *   [a|b c]            one of these may be said, or none
 *   {name}             the free words of the command (a name, a title), in lists that take them
 *   {value}            a second place for free words, in lists that take two ("{name} volume to {value}")
 *   words=value        in a table list: the words on the left mean the value on the right. The
 *                      value is a code or a number of the program and is the same in every language.
 *
 * A LANGUAGE WITH NO LIST. A list the language does not hold reads English, as in SpokenLexicon.
 * A language that holds a list reads its own list only.
 *
 * The language is the language of the request (app()->getLocale()) unless one is named.
 */
final class CommandWords
{
    /** The catalogue of the lists. */
    public const CATALOGUE = 'c_spoken';

    /** The start of every list key. The translation run reads its list rule from this start. */
    public const PREFIX = 'spoken_words_';

    /** The most ways one entry is written out (said()). An entry with more groups than this holds is cut. */
    private const MAX_FORMS = 256;

    /** @var array<string, self> */
    private static array $made = [];

    /** @var array<string, list<string>> */
    private array $entries = [];

    /** @var array<string, bool> */
    private array $own = [];

    /** @var array<string, list<string>> */
    private array $said = [];

    /** @var array<string, list<string>> */
    private array $plain = [];

    /** @var array<string, string> */
    private array $part = [];

    /** @var array<string, list<string>> */
    private array $named = [];

    /** @var array<string, array<string, string>> */
    private array $table = [];

    /** @var array<string, list<string>> */
    private array $pairs = [];

    private function __construct(public readonly string $locale, private readonly SpokenWords $words) {}

    /** The lists of a language. Each language is read once for each catalogue folder. */
    public static function for(?string $locale = null, ?SpokenWords $words = null): self
    {
        $locale = self::valid($locale ?? (string) app()->getLocale());
        $words ??= app(SpokenWords::class);

        return self::$made[$locale.'|'.$words->dir()] ??= new self($locale, $words);
    }

    /** The lists of the language of this request. */
    public static function current(): self
    {
        return self::for();
    }

    public static function forget(): void
    {
        self::$made = [];
    }

    /** The key of a list in the catalogue. */
    public static function key(string $list): string
    {
        return self::PREFIX.$list;
    }

    // ------------------------------------------------------------------ the lists

    /**
     * The entries of a list as they are written: the list of the language, else the English list.
     *
     * @return list<string>
     */
    public function entries(string $list): array
    {
        if (! isset($this->entries[$list])) {
            $text = $this->words->raw($this->locale, self::key($list), self::CATALOGUE);
            $this->own[$list] = $text !== null;
            $this->entries[$list] = SpokenLexicon::entries((string) ($text ?? $this->words->raw('en', self::key($list), self::CATALOGUE) ?? ''));
        }

        return $this->entries[$list];
    }

    /** True when the language holds this list itself (no English in its place). */
    public function owns(string $list): bool
    {
        $this->entries($list);

        return $this->own[$list];
    }

    /**
     * Every way the list is said, written out with its spelling kept: "(a|b) c [d]" is
     * "a c d", "a c", "b c d", "b c". An entry with {name} or with "=" is left out.
     *
     * @return list<string>
     */
    public function said(string $list): array
    {
        if (! isset($this->said[$list])) {
            $out = [];
            foreach ($this->entries($list) as $entry) {
                if (! str_contains($entry, '{name}') && ! str_contains($entry, '=')) {
                    array_push($out, ...self::expand($entry));
                }
            }
            $this->said[$list] = array_values(array_unique($out));
        }

        return $this->said[$list];
    }

    /**
     * Every way the list is said in the plain form: lower case, no marks, single spaces.
     *
     * @return list<string>
     */
    public function words(string $list): array
    {
        return $this->plain[$list] ??= array_values(array_unique(array_filter(array_map([SpokenLexicon::class, 'plain'], $this->said($list)), fn ($w) => $w !== '')));
    }

    /**
     * The list as one group for a pattern, with no anchors: "(?:a|b c)". A list with no entry
     * matches nothing. The words are in the plain form, so the pattern is read with the u mark.
     */
    public function part(string $list): string
    {
        if (! isset($this->part[$list])) {
            $made = [];
            foreach ($this->entries($list) as $entry) {
                if (! str_contains($entry, '=') && ($p = SpokenLexicon::compile($entry, false)) !== null) {
                    $made[] = $p;
                }
            }
            $this->part[$list] = $made === [] ? '(?!)' : '(?:'.implode('|', $made).')';
        }

        return $this->part[$list];
    }

    /** True when the plain words are a whole entry of the list. */
    public function is(string $list, string $norm): bool
    {
        return preg_match('/^'.$this->part($list).'$/u', $norm) === 1;
    }

    /** True when the plain words begin with an entry of the list, as whole words. */
    public function starts(string $list, string $norm): bool
    {
        return preg_match('/^'.$this->part($list).'(?: |$)/u', $norm) === 1;
    }

    /** True when the plain words begin with an entry of the list. The entry may end inside a word ("skip this question" in "skip this questions"). */
    public function begins(string $list, string $norm): bool
    {
        return preg_match('/^'.$this->part($list).'/u', $norm) === 1;
    }

    /** True when the plain words end with an entry of the list, as whole words. */
    public function ends(string $list, string $norm): bool
    {
        return preg_match('/(?:^| )'.$this->part($list).'$/u', $norm) === 1;
    }

    /** True when the plain words hold an entry of the list, as whole words. */
    public function holds(string $list, string $norm): bool
    {
        return preg_match('/(?<![\p{L}\p{M}\p{N}])'.$this->part($list).'(?![\p{L}\p{M}\p{N}])/u', $norm) === 1;
    }

    /**
     * What was heard, as the commands read it: lower case, no apostrophe, every other mark a space,
     * letters and digits of any language. Then the polite words of the end and of the start are
     * taken off ("please", "can you", "for me"). $lead and $tail name the two lists.
     */
    public function heard(string $said, string $lead, string $tail): string
    {
        $t = (string) preg_replace('/[^\p{L}\p{M}\p{N} ]+/u', ' ', mb_strtolower(str_replace("'", '', $said)));
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));

        return $this->withoutLead($lead, $this->withoutTail($tail, $t));
    }

    /** The plain words with an entry of the list taken off the start ("please open it" with "please"). */
    public function withoutLead(string $list, string $norm): string
    {
        return trim((string) preg_replace('/^'.$this->part($list).' (?=\S)/u', '', $norm));
    }

    /** The plain words with an entry of the list taken off the end ("open it please"). */
    public function withoutTail(string $list, string $norm): string
    {
        return trim((string) preg_replace('/(?<=\S) '.$this->part($list).'$/u', '', $norm));
    }

    /**
     * The words said in the place of {name}, for the first entry with {name} that the plain words
     * are. Null when no entry fits.
     */
    public function name(string $list, string $norm): ?string
    {
        if (! isset($this->named[$list])) {
            $this->named[$list] = [];
            foreach ($this->entries($list) as $entry) {
                if (($p = SpokenLexicon::compile($entry, true)) !== null) {
                    $this->named[$list][] = '/^'.$p.'$/u';
                }
            }
        }
        foreach ($this->named[$list] as $pattern) {
            if (preg_match($pattern, $norm, $m) && ($name = trim((string) ($m[1] ?? ''))) !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * The words said in the places of {name} and {value}, for the first entry that holds both and
     * that the plain words are ("set the {name} volume to {value}"). Each language puts the two
     * places in its own order. Null when no entry fits.
     *
     * @return array{name: string, value: string}|null
     */
    public function pair(string $list, string $norm): ?array
    {
        if (! isset($this->pairs[$list])) {
            $this->pairs[$list] = [];
            foreach ($this->entries($list) as $entry) {
                if (($p = self::compilePair($entry)) !== null) {
                    $this->pairs[$list][] = '/^'.$p.'$/u';
                }
            }
        }
        foreach ($this->pairs[$list] as $pattern) {
            if (preg_match($pattern, $norm, $m) && ($name = trim((string) $m['name'])) !== '' && ($value = trim((string) $m['value'])) !== '') {
                return ['name' => $name, 'value' => $value];
            }
        }

        return null;
    }

    /**
     * A sentence the box makes from a list: the first entry, written out in its first way, in the
     * plain form, with the given words in the places of {name} and {value}. An empty string when
     * the list holds no entry. SpokenUndo makes the sentence that takes an act back this way.
     *
     * @param  array<string, string>  $fill
     */
    public function sentence(string $list, array $fill = []): string
    {
        $form = self::expand($this->entries($list)[0] ?? '')[0] ?? '';
        $out = (string) preg_replace_callback('/\{(name|value)\}|[^{}]+/u', fn (array $m): string => isset($m[1]) && $m[1] !== ''
            ? ' '.trim((string) ($fill[$m[1]] ?? '')).' '
            : ' '.SpokenLexicon::plain($m[0]).' ', $form);

        return trim((string) preg_replace('/\s+/u', ' ', $out));
    }

    /**
     * A table list: the plain words of each entry "words=value" with the value. The left side may
     * hold groups: "(mail|email)=inbox" gives both words. The first entry for a word wins.
     *
     * @return array<string, string> plain words => value
     */
    public function table(string $list): array
    {
        if (! isset($this->table[$list])) {
            $out = [];
            foreach ($this->entries($list) as $entry) {
                $at = strrpos($entry, '=');
                if ($at === false || ($value = trim(substr($entry, $at + 1))) === '') {
                    continue;
                }
                foreach (self::expand(substr($entry, 0, $at)) as $form) {
                    if (($w = SpokenLexicon::plain($form)) !== '') {
                        $out[$w] ??= $value;
                    }
                }
            }
            $this->table[$list] = $out;
        }

        return $this->table[$list];
    }

    /** The value of the plain words in a table list, or null. */
    public function value(string $list, string $norm): ?string
    {
        return $this->table($list)[$norm] ?? null;
    }

    /** The whole number of the plain words in a table list of numbers ("twenty five=25"), or null. */
    public function number(string $list, string $norm): ?int
    {
        $v = $this->table($list)[$norm] ?? null;

        return $v !== null && preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : null;
    }

    /**
     * The words of a table list that mean one value, the longest first.
     *
     * @return list<string>
     */
    public function wordsFor(string $list, string $value): array
    {
        $out = array_keys(array_filter($this->table($list), fn ($v) => $v === $value));
        usort($out, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $out;
    }

    // ------------------------------------------------------------------ the form of a list

    /**
     * One entry written out in every way it is said, with its spelling kept.
     *
     * @return list<string>
     */
    public static function expand(string $entry): array
    {
        preg_match_all('/\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{name\}|[^\s()\[\]{}]+/u', $entry, $m);
        $out = [''];
        foreach ($m[0] as $tok) {
            if ($tok[0] === '(' || $tok[0] === '[') {
                $alts = array_values(array_filter(array_map(fn ($a) => trim((string) preg_replace('/\s+/u', ' ', $a)), explode('|', substr($tok, 1, -1))), fn ($a) => $a !== ''));
                if ($alts === []) {
                    continue;
                }
                if ($tok[0] === '[') {
                    $alts[] = '';
                }
            } else {
                $alts = [$tok];
            }
            $next = [];
            foreach ($out as $head) {
                foreach ($alts as $a) {
                    $next[] = $a === '' ? $head : ($head === '' ? $a : $head.' '.$a);
                    if (count($next) >= self::MAX_FORMS) {
                        break 2;
                    }
                }
            }
            $out = $next;
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    /** One entry with {name} and {value}, each once, as a pattern with no anchors. Null for any other entry. */
    private static function compilePair(string $entry): ?string
    {
        preg_match_all('/\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{name\}|\{value\}|[^\s()\[\]{}]+/u', $entry, $m);
        $out = '';
        $started = false;
        $seen = [];
        foreach ($m[0] as $tok) {
            $optional = false;
            if ($tok === '{name}' || $tok === '{value}') {
                $key = trim($tok, '{}');
                if (isset($seen[$key])) {
                    return null;
                }
                $seen[$key] = true;
                $part = '(?<'.$key.'>.+?)';
            } elseif ($tok[0] === '(' || $tok[0] === '[') {
                $alts = array_values(array_unique(array_filter(array_map([SpokenLexicon::class, 'plain'], explode('|', substr($tok, 1, -1))), fn ($a) => $a !== '')));
                if ($alts === []) {
                    continue;
                }
                $part = '(?:'.implode('|', $alts).')';
                $optional = $tok[0] === '[';
            } else {
                $part = SpokenLexicon::plain($tok);
                if ($part === '') {
                    continue;
                }
            }
            if ($optional) {
                $out .= $started ? '(?: '.$part.')?' : '(?:'.$part.' )?';
            } else {
                $out .= ($started ? ' ' : '').$part;
                $started = true;
            }
        }

        return $started && count($seen) === 2 ? $out : null;
    }

    private static function valid(string $locale): string
    {
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }
}
