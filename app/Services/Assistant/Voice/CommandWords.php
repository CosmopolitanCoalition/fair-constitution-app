<?php

namespace App\Services\Assistant\Voice;

use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenScript;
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
 *   {day}, {list}      any other place. The code says which words fit it (match(), $slots)
 *   a(b|c), {name}a    two parts with no space between them are said with or without one, for a
 *                      language that writes no space between words ("{name}をつけて")
 *   {name}timer        in match(): a place that touches a word: the words before it may be empty or grown
 *                      together with it ("timer", "egg timer", "eggtimer")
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

    /** Before a whole word: no letter, or a letter of a script that writes no space between words stands on one of the two sides. */
    public const BEFORE = '(?:(?<![\p{L}\p{M}\p{N}])|(?=['.SpokenLexicon::NO_SPACE.'])|(?<=['.SpokenLexicon::NO_SPACE.']))';

    /** After a whole word, the same. */
    public const AFTER = '(?:(?![\p{L}\p{M}\p{N}])|(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))';

    /** The space after an entry at the start of the words, and before an entry at their end. */
    public const SPACE_AFTER = '(?: |(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))';

    /** Between two parts of words as they were typed: spaces, or a letter of such a script on one of the two sides. */
    public const TYPED_SPACE = '(?:\s+|(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))';

    /** After the words of a typed command: any mark or space, or a letter of such a script. */
    public const TYPED_END = '(?:[^\p{L}\p{M}\p{N}_]+|(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))';

    public const SPACE_BEFORE = '(?: |(?=['.SpokenLexicon::NO_SPACE.'])|(?<=['.SpokenLexicon::NO_SPACE.']))';

    /** Between two words as they were typed: a space, or the apostrophe that joins them ("sull'orto"). For a pattern beside rawPart(). */
    public const TYPED_GAP = "(?:\\s+|['’ʼ]\\s?|(?<=[".SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))';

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

    /** @var array<string, list<string>> */
    private array $matchers = [];

    /** @var array<string, string> */
    private array $parts = [];

    /** @var array<string, array<string, string>> the rows of a table by the folded words */
    private array $folded = [];

    /** @var array<string, array{0: string, 1: string}> the tens and the ones of a table of numbers, as patterns */
    private array $tensOnes = [];

    /** @var array<string, list<array{0: string, 1: int}>> */
    private array $measures = [];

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
     * The plain words with a space where a word ends in a script that writes none: the entries of the list are
     * taken out where they stand, the longest first, and a letter of another script stands apart. With the small
     * word "的" in the list, "我的nas的硬盘" is "我 nas 硬盘". Words of every other script are not changed.
     */
    public function without(string $list, string $norm): string
    {
        if (! SpokenScript::unspaced($norm)) {
            return $norm;
        }
        $small = array_map(fn ($w) => preg_quote($w, '/'), array_filter(self::longest($this->words($list)), [SpokenScript::class, 'unspaced']));
        $t = $small === [] ? $norm : (string) preg_replace('/'.implode('|', $small).'/u', ' ', $norm);
        $all = '['.SpokenLexicon::NO_SPACE.']';
        $t = (string) preg_replace('/(?<='.$all.')(?!'.$all.')(?=[\p{L}\p{N}])|(?<=[\p{L}\p{N}])(?<!'.$all.')(?='.$all.')/u', ' ', $t);

        return trim((string) preg_replace('/ +/', ' ', $t));
    }

    /**
     * The list as one group for a pattern, with no anchors: "(?:a|b c)". A list with no entry
     * matches nothing. The words are in the plain form, so the pattern is read with the u mark.
     */
    public function part(string $list): string
    {
        if (! isset($this->part[$list])) {
            $made = [];
            foreach ($this->longFirst($list) as $entry) {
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

    /** is(), also when the speech program wrote a number of the entry with figures: "forward 30 seconds". */
    public function isWithNumber(string $list, string $norm): bool
    {
        if ($this->is($list, $norm)) {
            return true;
        }
        if (preg_match('/(?<!\d)\d{1,3}(?!\d)/', $norm) !== 1) {
            return false;
        }
        $words = [];
        foreach ($this->longFirst('command_numbers') as $entry) {
            if (preg_match('/^([\p{L}\p{M} \'-]+)=(\d+)$/u', $entry, $m) === 1) {
                $words[(int) $m[2]] ??= trim($m[1]);
            }
        }

        return $this->is($list, (string) preg_replace_callback('/(?<!\d)\d{1,3}(?!\d)/', fn ($m) => $words[(int) $m[0]] ?? $m[0], $norm));
    }

    /** is() in this language or in English: a word a model or an old record may give in English. */
    public function isEither(string $list, string $norm): bool
    {
        return $this->is($list, $norm) || self::for('en', $this->words)->is($list, $norm);
    }

    /** True when the plain words begin with an entry of the list, as whole words. */
    public function starts(string $list, string $norm): bool
    {
        return preg_match('/^'.$this->part($list).'(?:$|'.self::SPACE_AFTER.')/u', $norm) === 1;
    }

    /** True when the plain words begin with an entry of the list. The entry may end inside a word ("skip this question" in "skip this questions"). */
    public function begins(string $list, string $norm): bool
    {
        return preg_match('/^'.$this->part($list).'/u', $norm) === 1;
    }

    /** True when the plain words end with an entry of the list, as whole words. */
    public function ends(string $list, string $norm): bool
    {
        return preg_match('/(?:^|'.self::SPACE_BEFORE.')'.$this->part($list).'$/u', $norm) === 1;
    }

    /** Where the words of an entry stand in the heard words as whole words, in bytes, or null. */
    public static function foundAt(string $words, string $norm): ?int
    {
        return preg_match('/'.self::BEFORE.SpokenScript::loose(preg_quote($words, '/')).self::AFTER.'/u', $norm, $m, PREG_OFFSET_CAPTURE) === 1 ? (int) $m[0][1] : null;
    }

    /** True when the plain words hold an entry of the list, as whole words. */
    public function holds(string $list, string $norm): bool
    {
        return preg_match('/'.self::BEFORE.$this->part($list).self::AFTER.'/u', $norm) === 1;
    }

    /**
     * What was heard, as the commands read it: lower case, no apostrophe, every other mark a space,
     * letters and digits of any language. Then the polite words of the end and of the start are
     * taken off ("please", "can you", "for me"). $lead and $tail name the two lists.
     */
    public function heard(string $said, string $lead, string $tail): string
    {
        return $this->withoutLead($lead, $this->withoutTail($tail, self::norm($said)));
    }

    /** The plain words with an entry of the list taken off the start ("please open it" with "please"). $all takes off every one that follows. */
    public function withoutLead(string $list, string $norm, bool $all = false): string
    {
        return trim((string) preg_replace('/^(?:'.$this->part($list).self::SPACE_AFTER.')'.($all ? '+' : '').'(?=\S)/u', '', $norm));
    }

    /** The plain words with an entry of the list taken off the end ("open it please"). $all takes off every one before it. */
    public function withoutTail(string $list, string $norm, bool $all = false): string
    {
        return trim((string) preg_replace('/(?<=\S)(?:'.self::SPACE_BEFORE.$this->part($list).')'.($all ? '+' : '').'$/u', '', $norm));
    }

    /**
     * The words said in the place of {name}, for the first entry with {name} that the plain words
     * are. Null when no entry fits. A translated list comes in any order, so there the entry that says the
     * most itself is the right one: "bật đèn lên" is "bật {name} lên", not "bật {name}" with the name "đèn lên".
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
        $best = null;
        foreach ($this->named[$list] as $pattern) {
            if (preg_match($pattern, $norm, $m) && ($name = trim((string) ($m[1] ?? ''))) !== '') {
                if ($this->ordered($list)) {
                    return $name;
                }
                $best = $best === null || mb_strlen($name) < mb_strlen($best) ? $name : $best;
            }
        }

        return $best;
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
        $best = null;
        foreach ($this->pairs[$list] as $pattern) {
            if (preg_match($pattern, $norm, $m) && ($name = trim((string) $m['name'])) !== '' && ($value = trim((string) $m['value'])) !== '') {
                if ($this->ordered($list)) {
                    return ['name' => $name, 'value' => $value];
                }
                $best = $best === null || mb_strlen($name.$value) < mb_strlen(implode('', $best)) ? ['name' => $name, 'value' => $value] : $best;
            }
        }

        return $best;
    }

    /**
     * The words said in the places of the first entry that the words are, by the name of the place.
     * An entry with no place gives an empty array. Null when no entry fits.
     *
     * $slots says what fits a place: the name of a list or a table ("day" => "task_days"), or a list
     * name and a pattern of the program for digits (["approve_numbers", "[1-6]"]). A place that is not
     * named takes any words.
     *
     * $raw reads the words as a person typed or said them, with capital letters, marks and spaces kept:
     * a comma or a colon may stand beside a place, and an apostrophe may stand in a word ("don't" is
     * "dont" in the list). $greedy lets the first free place take as many words as it can. $anywhere
     * lets other words stand before the entry.
     *
     * @param  array<string, string|array{0: ?string, 1: string}>  $slots
     * @return array<string, string>|null
     */
    public function match(string $list, string $said, array $slots = [], bool $raw = false, bool $greedy = false, bool $anywhere = false): ?array
    {
        $said = $raw ? SpokenScript::composed($said) : $said;
        foreach ($this->patterns($list, $slots, $raw, $greedy, $anywhere, false) as $pattern) {
            if (preg_match($pattern, $said, $m)) {
                return self::heardIn($m);
            }
        }

        return null;
    }

    /**
     * match() on a sentence as it was said, for a list of whole sentences. The code reads such a sentence
     * in the English order of the words (the command, the name, the text). A language with another order
     * gives its own whole sentences: "{name}に{text}とメッセージを送って". Null in English and for a
     * language with no list, which keep the usual reading.
     *
     * @return array<string, string>|null
     */
    public function whole(string $list, string $said): ?array
    {
        return $this->locale === 'en' || ! $this->owns($list) ? null
            : $this->match($list, trim((string) preg_replace('/[。｡।۔]+$/u', '', trim($said))), raw: true, anywhere: true);
    }

    /**
     * match() for every entry that fits, in the order of the list. For words whose first fit can be
     * refused by the caller ("pasta" in "set a pasta timer" is not a length of time).
     *
     * @param  array<string, string|array{0: ?string, 1: string}>  $slots
     * @return list<array<string, string>>
     */
    public function matches(string $list, string $said, array $slots = []): array
    {
        $out = [];
        foreach ($this->patterns($list, $slots, false, false, false, false) as $pattern) {
            if (preg_match($pattern, $said, $m)) {
                $out[] = self::heardIn($m);
            }
        }

        return $out;
    }

    /**
     * An entry at the start of the plain words, with its places, and under "rest" the words after
     * it (empty when there are none). Null when no entry stands there.
     *
     * @param  array<string, string|array{0: ?string, 1: string}>  $slots
     * @return array<string, string>|null
     */
    public function after(string $list, string $norm, array $slots = []): ?array
    {
        foreach ($this->patterns($list, $slots, false, false, false, true) as $pattern) {
            if (preg_match($pattern, $norm, $m)) {
                return self::heardIn($m) + ['rest' => ''];
            }
        }

        return null;
    }

    /** The plain words with every entry of the list replaced ("7 in the morning" with "#am"). An empty string takes them out. */
    public function swap(string $list, string $norm, string $with = ''): string
    {
        // An entry of one letter with no space ("点", "时") is a part of other words and stands beside anything.
        $t = (string) preg_replace('/(?:(?<![^ ])|(?=['.SpokenLexicon::NO_SPACE.'])|(?<=['.SpokenLexicon::NO_SPACE.']))'.$this->part($list).'(?:(?![^ ])|(?<=['.SpokenLexicon::NO_SPACE.'])|(?=['.SpokenLexicon::NO_SPACE.']))/u', $with, $norm);

        return trim((string) preg_replace('/ +/', ' ', $t));
    }

    /**
     * The entries of a list for words that are taken off a sentence. The English lists stand in the
     * order they are tried. A translated list comes in any order, so its longest entry is tried
     * first: "por favor puedes" is taken off whole, not "por favor" alone.
     *
     * @return list<string>
     */
    private function longFirst(string $list): array
    {
        return $this->ordered($list) ? $this->entries($list) : self::longest($this->entries($list));
    }

    /** True for a list whose entries stand in the order they are tried: the English one. */
    private function ordered(string $list): bool
    {
        return $this->locale === 'en' || ! $this->owns($list);
    }

    /** @return list<string> the patterns of the entries of a list, read once */
    private function patterns(string $list, array $slots, bool $raw, bool $greedy, bool $anywhere, bool $open): array
    {
        $id = $list.'|'.json_encode([$slots, $raw, $greedy, $anywhere, $open]);
        if (! isset($this->matchers[$id])) {
            $this->matchers[$id] = [];
            foreach ($open ? $this->longFirst($list) : $this->entries($list) as $entry) {
                if (! str_contains($entry, '=') && ($p = $this->places($entry, $slots, $raw, $greedy)) !== null) {
                    $p = SpokenScript::spelling($p);
                    $this->matchers[$id][] = '/'.($anywhere ? self::BEFORE : ($raw ? '^[¿¡]*' : '^')).$p.($open ? '(?:'.self::SPACE_AFTER.'(?<rest>.*))?' : '').'$/u'.($raw ? 'is' : '');
                }
            }
        }

        return $this->matchers[$id];
    }

    /** @return array<string, string> the words of the named places of a match */
    private static function heardIn(array $m): array
    {
        return array_map(fn ($v) => trim((string) $v), array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY));
    }

    /** One entry with its places, as a pattern with no anchors. Null for an entry that holds nothing. */
    private function places(string $entry, array $slots, bool $raw, bool $greedy): ?string
    {
        preg_match_all('/(\s*)(\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{[a-z]+\}|[^\s()\[\]{}]+)/u', trim($entry), $tokens, PREG_SET_ORDER);
        // Plain words are a pattern already. Raw words keep their marks, so each letter may be followed by an apostrophe.
        $form = $raw ? [SpokenLexicon::class, 'plain'] : [SpokenLexicon::class, 'pattern'];
        $word = fn (string $w): string => $raw ? self::typed($w) : $w;
        $out = '';
        $started = false;
        $before = '';
        $elided = false;
        $seen = [];
        $last = '';
        $slotBefore = false;
        foreach ($tokens as [, $space, $tok]) {
            $optional = false;
            $place = $tok[0] === '{';
            // "l'{name}" is said as "l {name}": the place does not grow together with the word.
            $space = $elided ? ' ' : $space;
            $elided = SpokenLexicon::elided($tok);
            $glued = $space === '' && $before !== '' && ($place || $before === '{') && $tok[0] !== '[';
            if ($place) {
                $key = trim($tok, '{}');
                if (isset($seen[$key])) {
                    return null;
                }
                $any = '.+'.($greedy && ! array_diff_key($seen, $slots) ? '' : '?');
                $fit = $slots[$key] ?? null;
                if ($fit !== null) {
                    [$list, $digits] = is_array($fit) ? $fit : [$fit, null];
                    $of = $list === null ? [] : ($this->table($list) !== []
                        ? self::longest(array_map('strval', array_keys($this->table($list))))
                        : null);
                    // A table gives its words. A list gives its entries, groups included.
                    $alts = $of ?? array_values(array_filter(array_map(
                        fn ($e) => str_contains($e, '=') ? null : $this->places($e, [], $raw, false), $this->entries((string) $list))));
                    if ($of !== null) {
                        $alts = array_map($raw ? $word : [SpokenScript::class, 'loose'], $alts);
                    }
                    if ($digits !== null) {
                        $alts[] = $digits;
                    }
                    $any = $alts === [] ? '(?!)' : '(?:'.implode('|', $alts).')';
                }
                $part = '(?<'.$key.'>'.$any.')';
                $seen[$key] = true;
            } elseif ($tok[0] === '(' || $tok[0] === '[') {
                $alts = SpokenLexicon::longestFirst(array_values(array_unique(array_filter(array_map($form, explode('|', substr($tok, 1, -1))), fn ($a) => $a !== ''))));
                if ($alts === []) {
                    continue;
                }
                $part = '(?:'.implode('|', array_map($word, $alts)).')';
                $optional = $tok[0] === '[';
            } else {
                $part = $form($tok);
                if ($part === '') {
                    continue;
                }
                $part = $word($part);
            }
            // Between two words stands a space. In raw words a comma or a colon may stand beside a place.
            // A script with no spaces is heard without one, also when the list was written with one.
            $sep = SpokenLexicon::touches($last, $tok) ? ($raw ? '\s*[,:，：、]?\s*' : ' ?') : (! $raw ? ($space === '' ? ' ?' : ' ') : ($space === '' ? '\s*' : ($place || $before === '{' ? "(?:\\s*[,:]?\\s+|['’ʼ]\\s?)" : self::TYPED_GAP)));
            $slot = $place && isset($slots[trim($tok, '{}')]);
            if ($glued) {
                // The place before the word may be empty, or end with its space.
                $out = $place ? $out : (string) preg_replace('/\.\+\??\)$/', '.*?)', $out);
                // A place with words of its own holds no space, so the space may stand beside it: "7 点", "و نصف".
                $out .= $slot || $slotBefore ? ($raw ? '\s*' : ' ?') : '';
                $out .= $place && ! $slot ? str_replace(['.+?', '.+'], '.*?', $part) : $part;
                $started = true;
            } elseif ($optional) {
                // At the start the space stands after the words, before the part that follows them.
                $end = SpokenScript::unspaced($tok) ? ($raw ? '\s*' : ' ?') : ($raw ? self::TYPED_GAP : ' ');
                $out .= $started ? '(?:'.$sep.$part.')?' : '(?:'.$part.$end.')?';
            } else {
                $out .= ($started ? $sep : '').$part;
                $started = true;
            }
            if (! $optional) {
                [$before, $slotBefore] = [$tok[0], $slot];
            }
            $last = $tok;
        }

        return $started ? $out : null;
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
                    // A word with an apostrophe is heard with and without a space at the mark.
                    foreach (array_unique([SpokenLexicon::plain($form), SpokenLexicon::plain((string) preg_replace("/['’ʼ]/u", ' ', $form)), SpokenLexicon::plain((string) preg_replace("/['’ʼ]/u", '', $form))]) as $w) {
                        if ($w !== '') {
                            $out[$w] ??= $value;
                        }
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
        if (isset($this->table($list)[$norm]) || ($this->locale === 'en' && ! preg_match('/[^\x00-\x7F]/', $norm))) {
            return $this->table($list)[$norm] ?? null;
        }
        // The other spelling of a letter ("الثانيه"), and a space beside a letter of a script that writes none ("午後 7時").
        if (! isset($this->folded[$list])) {
            $this->folded[$list] = [];
            foreach ($this->table($list) as $words => $value) {
                $this->folded[$list][SpokenScript::fold((string) $words)] ??= $value;
            }
        }

        return $this->folded[$list][SpokenScript::fold($norm)] ?? null;
    }

    /**
     * The whole number of the plain words in a table list of numbers ("twenty five=25"), or null. A
     * number of tens and ones that the table does not hold as a whole is put together in the way of
     * the language (joined()).
     */
    public function number(string $list, string $norm): ?int
    {
        $v = $this->value($list, $norm);
        if ($v !== null) {
            return preg_match('/^-?\d{1,9}$/', $v) ? (int) $v : null;
        }

        return $this->joined($list, $norm);
    }

    /**
     * A number from 21 to 99 said as its tens and its ones, in the order and with the word between them
     * that the list number_tens_ones gives: "{tens} {ones}" in English, "{ones}und{tens}" in German,
     * "{tens}{ones}" in Chinese, "{ones} و{tens}" in Arabic. The tens and the ones are rows of the table,
     * or of length_tens and length_ones. A language that has not said its order joins nothing.
     */
    private function joined(string $list, string $norm): ?int
    {
        // A table of units, of lengths or of hours is no table of numbers.
        if (($this->locale !== 'en' && ! $this->owns('number_tens_ones')) || (! str_ends_with($list, '_numbers') && $list !== 'length_ones')) {
            return null;
        }
        [$tens, $ones] = $this->tensAndOnes($list);
        if ($tens === '' || $ones === '') {
            return null;
        }
        foreach ($this->matches('number_tens_ones', $norm, ['tens' => [null, $tens], 'ones' => [null, $ones]]) as $m) {
            $ten = $this->value($list, $m['tens'] ?? '') ?? $this->value('length_tens', $m['tens'] ?? '');
            $one = $this->value($list, $m['ones'] ?? '') ?? $this->value('length_ones', $m['ones'] ?? '');
            if ($ten !== null && $one !== null) {
                return (int) $ten + (int) $one;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} the tens and the ones a table of numbers holds, as patterns */
    private function tensAndOnes(string $list): array
    {
        if (! isset($this->tensOnes[$list])) {
            $of = fn (array $lists, callable $fits): string => implode('|', array_map([SpokenScript::class, 'loose'], self::longest(array_map('strval', array_unique(array_merge(...array_map(
                fn ($l) => array_keys(array_filter($this->table($l), fn ($v) => ctype_digit($v) && $fits((int) $v))), $lists)))))));
            $this->tensOnes[$list] = [
                $of([$list, 'length_tens'], fn (int $n) => $n >= 20 && $n <= 90 && $n % 10 === 0),
                $of([$list, 'length_ones'], fn (int $n) => $n >= 1 && $n <= 9),
            ];
        }

        return $this->tensOnes[$list];
    }

    /**
     * The rows of a table whose words hold places ("half past {hour}=30"), for the words that are such a
     * row: the value of the row and the words said in its places, in the order of the list.
     *
     * @param  array<string, string|array{0: ?string, 1: string}>  $slots
     * @return list<array{0: int, 1: array<string, string>}>
     */
    public function measures(string $list, string $norm, array $slots = []): array
    {
        $id = $list.'|'.json_encode($slots);
        if (! isset($this->measures[$id])) {
            $this->measures[$id] = [];
            foreach ($this->entries($list) as $entry) {
                if (preg_match('/^(.+?)\s*=\s*(-?\d{1,4})$/u', $entry, $m) && ($p = $this->places($m[1], $slots, false, false)) !== null) {
                    $this->measures[$id][] = ['/^'.SpokenScript::spelling($p).'$/u', (int) $m[2]];
                }
            }
        }
        $out = [];
        foreach ($this->measures[$id] as [$pattern, $value]) {
            if (preg_match($pattern, $norm, $m)) {
                $out[] = [$value, self::heardIn($m)];
            }
        }

        return $out;
    }

    /** The words of a table as one group for a place: "seven|eight", the longest first. Empty for a table with no row. */
    public function anyOf(string ...$lists): string
    {
        return implode('|', array_map([SpokenScript::class, 'loose'], self::longest(array_map('strval', array_unique(array_merge(...array_map(fn ($l) => array_keys($this->table($l)), $lists)))))));
    }

    /** The value of the first row of a table whose words stand in the plain words, as whole words. */
    public function heldValue(string $list, string $norm): ?string
    {
        $words = self::longest(array_map('strval', array_keys($this->table($list))));

        return $words !== [] && preg_match('/'.self::BEFORE.'(?:'.SpokenScript::spelling(implode('|', array_map([SpokenScript::class, 'loose'], $words))).')'.self::AFTER.'/u', $norm, $m) ? $this->value($list, $m[0]) : null;
    }

    /**
     * The words after the small words at the start ("of the bill parks" is "parks"), with their
     * letters kept. The small words are entries of one word, in this language or in English.
     */
    public function afterSmall(string $list, string $said): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($said)) ?: [], fn ($w) => $w !== ''));
        while ($words !== [] && $this->isEither($list, mb_strtolower($words[0]))) {
            array_shift($words);
        }
        $rest = implode(' ', $words);

        // A script with no spaces: the small words touch the word after them.
        return SpokenScript::unspaced($rest) ? trim((string) preg_replace('/^(?:'.$this->rawPart($list).self::TYPED_SPACE.')+(?=\S)/iu', '', $rest)) : $rest;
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

    /**
     * The list as one group for a pattern over words as they were typed: marks and capital letters
     * are kept in them, so the pattern is read with the marks i and u. For the few commands that
     * read a name in quotation marks beside the words.
     */
    public function rawPart(string $list): string
    {
        return $this->parts['raw|'.$list] ??= self::group(array_map(
            fn ($e) => str_contains($e, '=') || ($p = $this->places($e, [], true, false)) === null ? null : SpokenScript::spelling($p), $this->entries($list)));
    }

    /** True when words as they were typed hold an entry of the list, as whole words. */
    public function holdsRaw(string $list, string $said): bool
    {
        return preg_match('/'.self::BEFORE.$this->rawPart($list).self::AFTER.'/iu', $said) === 1;
    }

    /** The value of the words in a table list, in this language or in English: a model gives its words in English. */
    public function valueEither(string $list, string $norm): ?string
    {
        return $this->value($list, $norm) ?? self::for('en', $this->words)->value($list, $norm);
    }

    /** canonical() in this language and then in English, for words a person said or a model gave. */
    public function canonicalEither(string $list, string $said): string
    {
        $said = $this->canonical($list, $said);

        return $this->locale === 'en' || ! $this->owns($list) ? $said : self::for('en', $this->words)->canonical($list, $said);
    }

    /**
     * The words of a table list written as their values, everything else kept as it stands:
     * "mañana a las 9" is "tomorrow a las 9" with the row "mañana=tomorrow". The reader after it
     * knows the values only, which are the same in every language. A value "-" takes the words out.
     */
    public function canonical(string $list, string $said): string
    {
        $words = self::longest(array_map('strval', array_keys($this->table($list))));
        if ($words === []) {
            return $said;
        }
        $said = SpokenScript::digits(SpokenScript::composed($said));
        // A number of tens and ones that the table does not hold as a whole goes first: "三十五" is 35, not 30 and 5.
        foreach ($this->joinedPatterns($list) as $pattern) {
            $said = (string) preg_replace_callback($pattern, function (array $m) use ($list): string {
                $n = $this->number($list, SpokenLexicon::plain($m[0]));

                return $n === null ? $m[0] : (SpokenScript::unspaced($m[0]) ? ' '.$n.' ' : (string) $n);
            }, $said);
        }

        return (string) preg_replace_callback('/'.self::BEFORE.'(?:'.SpokenScript::spelling(implode('|', array_map(self::typed(...), $words))).')'.self::AFTER.'/iu', function (array $m) use ($list): string {
            $value = $this->value($list, SpokenLexicon::plain($m[0]));

            return $value === null ? $m[0] : ($value === '-' ? ' ' : (SpokenScript::unspaced($m[0]) ? ' '.$value.' ' : $value));
        }, $said);
    }

    /**
     * The patterns of a number of tens and ones inside other words, for a table of numbers. None for any other table.
     *
     * @return list<string>
     */
    private function joinedPatterns(string $list): array
    {
        if ($this->locale === 'en' || ! $this->owns('number_tens_ones') || array_filter($this->table($list), fn ($v) => ! is_numeric($v)) !== []) {
            return [];
        }
        [$tens, $ones] = $this->tensAndOnes($list);

        return $tens === '' || $ones === '' ? [] : array_values(array_filter(array_map(function (string $entry) use ($tens, $ones): ?string {
            $p = $this->places($entry, ['tens' => [null, $tens], 'ones' => [null, $ones]], false, false);

            return $p === null ? null : '/'.self::BEFORE.SpokenScript::spelling($p).self::AFTER.'/iu';
        }, $this->entries('number_tens_ones'))));
    }

    /** Plain words as a pattern over words as they were typed: an apostrophe may stand in a word or between two, a hyphen between two. */
    private static function typed(string $words): string
    {
        $gap = "(?:\\s+|-|['’ʼ]\\s?)";
        $out = '';
        $before = null;
        $space = false;
        foreach (mb_str_split($words) as $letter) {
            if ($letter === ' ') {
                $space = true;

                continue;
            }
            if ($before !== null) {
                // Beside a letter of a script with no spaces a space may stand or not.
                [$a, $b] = [SpokenScript::unspaced($before), SpokenScript::unspaced($letter)];
                $out .= ($space && ($a || $b)) || $a !== $b ? '\s*' : ($space ? $gap : (SpokenScript::toned($before.$letter) ? '' : "['’ʼ]?"));
            }
            $out .= $letter;
            [$before, $space] = [$letter, false];
        }

        return $out;
    }

    /** @param list<?string> $patterns */
    private static function group(array $patterns): string
    {
        $patterns = array_filter($patterns, fn ($p) => $p !== null && $p !== '');

        return $patterns === [] ? '(?!)' : '(?:'.implode('|', $patterns).')';
    }

    // ------------------------------------------------------------------ the form of a list

    /**
     * One entry written out in every way it is said, with its spelling kept.
     *
     * @return list<string>
     */
    public static function expand(string $entry): array
    {
        preg_match_all('/(\s*)(\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{[a-z]+\}|[^\s()\[\]{}]+)/u', $entry, $m, PREG_SET_ORDER);
        $out = [''];
        foreach ($m as [, $space, $tok]) {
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
                    $next[] = $a === '' ? $head : ($head === '' ? $a : $head.($space === '' ? '' : ' ').$a);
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
        preg_match_all('/(\s*)(\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{name\}|\{value\}|[^\s()\[\]{}]+)/u', $entry, $m, PREG_SET_ORDER);
        $out = '';
        $started = false;
        $elided = false;
        $last = '';
        $seen = [];
        foreach ($m as [, $space, $tok]) {
            $optional = false;
            $sep = ($space === '' && ! $elided) || SpokenLexicon::touches($last, $tok) ? ' ?' : ' ';
            $elided = SpokenLexicon::elided($tok);
            $last = $tok;
            if ($tok === '{name}' || $tok === '{value}') {
                $key = trim($tok, '{}');
                if (isset($seen[$key])) {
                    return null;
                }
                $seen[$key] = true;
                $part = '(?<'.$key.'>.+?)';
            } elseif ($tok[0] === '(' || $tok[0] === '[') {
                $alts = SpokenLexicon::patterns($tok);
                if ($alts === []) {
                    continue;
                }
                $part = '(?:'.implode('|', $alts).')';
                $optional = $tok[0] === '[';
            } else {
                $part = SpokenLexicon::pattern($tok);
                if ($part === '') {
                    continue;
                }
            }
            if ($optional) {
                $out .= $started ? '(?:'.$sep.$part.')?' : '(?:'.$part.(SpokenScript::unspaced($tok) ? ' ?' : ' ').')?';
            } else {
                $out .= ($started ? $sep : '').$part;
                $started = true;
            }
        }

        return $started && count($seen) === 2 ? SpokenScript::spelling($out) : null;
    }

    /** @return list<string> the words, the longest first, so "twenty five" is read before "twenty" */
    private static function longest(array $words): array
    {
        usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $words;
    }

    /**
     * The words in the plain form the spoken commands use (SpokenLexicon::plain): lower case, no apostrophe
     * inside a word, every other mark a space, letters and digits of any language.
     */
    public static function norm(string $said): string
    {
        return SpokenLexicon::plain($said);
    }

    private static function valid(string $locale): string
    {
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }
}
