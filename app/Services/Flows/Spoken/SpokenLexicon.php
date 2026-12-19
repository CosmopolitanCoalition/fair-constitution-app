<?php

namespace App\Services\Flows\Spoken;

/**
 * Lane F29-W4: the spoken words of a guided flow in one language. ONE SOURCE: the keys
 * spoken_words_<kind> of the catalogue c_flow (resources/js/i18n/locales/<locale>/c_flow.json).
 * The node reads them here, and serves them to the room voice loop with the list of guides
 * (GET /api/v1/assistant/flows, "words"), so the loop routes by the same words. No word list
 * is written in code, on either side.
 *
 * THE FORM OF A LIST. Entries are split by a semicolon. In an entry:
 *   word words         said as they are
 *   (a|b c)            one of these is said
 *   [a|b c]            one of these may be said, or none
 *   {name}             the name of a guide (only in start_practice, start_real and loose)
 * Words are read in lower case with no marks, as SpokenAnswers::norm reads what was said.
 * numbers and ordinals: entry n is the number n. number_sounds: "word=n" for words speech to
 * text writes for a number said alone.
 *
 * A LANGUAGE WITH NO LIST. A key the language does not hold reads English, and digits are always
 * a number. So a person in a language with no list of its own runs a flow by English control
 * words and digits. Option labels and names are read in the person's own language: they come
 * from the catalogue of the flow (SpokenWords).
 */
final class SpokenLexicon
{
    /** The control words of a spoken run, in the order they are tried. */
    public const CONTROLS = ['next', 'back', 'repeat', 'stop', 'skip', 'help', 'screen', 'restart', 'why'];

    /** Kinds read as one pattern. */
    private const PLAIN = ['next', 'back', 'repeat', 'stop', 'skip', 'help', 'screen', 'restart', 'why', 'yes', 'no', 'act_yes', 'noise', 'list', 'resume'];

    /** Kinds whose entries hold {name}, with the run mode they open. */
    private const NAMED = ['start_practice' => 'practice', 'start_real' => 'real', 'loose' => 'practice'];

    /** @var array<string, self> */
    private static array $made = [];

    /** @var array<string, string> kind => anchored pattern, no delimiters */
    private array $re = [];

    /** @var array<string, list<array{0: string, 1: string}>> kind => [pattern, mode] */
    private array $named = [];

    /**
     * Lane N1 (rulings of 2026-12-19): the civic acts a person asks for in a free sentence, with the guide
     * that does each one by voice: "I want to vote", "vote on the referendum", "endorse a candidate".
     * The sentences are the lists spoken_words_act_<kind> of the person's language, whole sentences with
     * no {name}. They are read by the node only; the lists the room loop reads (served()) do not change.
     */
    public const ACTS = ['referendum' => 'vote-referendum', 'endorse' => 'endorse-candidate', 'ballot' => 'ranked-ballot'];

    /** @var array<string, string> flow id => anchored pattern of the sentences that ask for its act */
    private array $acts = [];

    /** @var array<string, int> word => number */
    private array $numbers = [];

    /** @var array<string, int> the counting words only ("two"), not "second" or a sound like "to" */
    private array $cardinals = [];

    /** @var list<string> the kinds this language holds itself */
    private array $own = [];

    /** @var array<string, string> kind => the first word of its list */
    private array $first = [];

    private string $lead = '';

    private string $tail = '';

    /** @var array<string, string> the sentences the loop says by itself in a flow */
    private array $say = [];

    private function __construct(public readonly string $locale, SpokenWords $words)
    {
        $read = function (string $kind) use ($words): string {
            $text = $words->raw($this->locale, 'spoken_words_'.$kind);
            if ($text !== null) {
                $this->own[] = $kind;

                return $text;
            }

            return (string) $words->raw('en', 'spoken_words_'.$kind);
        };
        foreach (self::PLAIN as $kind) {
            $listed = self::entries($read($kind));
            $this->first[$kind] = $listed !== [] ? (self::alternatives($listed[0])[0] ?? '') : '';
            $entries = array_values(array_filter(array_map(fn ($e) => self::compile($e, false), $listed)));
            // A list with no entry matches nothing.
            $this->re[$kind] = $entries === [] ? '^(?!)$' : '^(?:'.implode('|', $entries).')$';
        }
        foreach (self::NAMED as $kind => $mode) {
            $this->named[$kind] = [];
            foreach (self::entries($read($kind)) as $e) {
                if (($p = self::compile($e, true)) !== null) {
                    $this->named[$kind][] = ['^'.$p.'$', $mode];
                }
            }
        }
        foreach (self::ACTS as $kind => $flow) {
            // Read apart from $read: these lists are no part of what the loop is served.
            $text = (string) ($words->raw($this->locale, 'spoken_words_act_'.$kind) ?? $words->raw('en', 'spoken_words_act_'.$kind) ?? '');
            $entries = array_values(array_filter(array_map(fn ($e) => self::compile($e, false), self::entries($text))));
            $this->acts[$flow] = $entries === [] ? '^(?!)$' : '^(?:'.implode('|', $entries).')$';
        }
        foreach (['numbers', 'ordinals'] as $kind) {
            foreach (self::entries($read($kind)) as $i => $e) {
                foreach (self::alternatives($e) as $w) {
                    $this->numbers[$w] ??= $i + 1;
                    if ($kind === 'numbers') {
                        $this->cardinals[$w] ??= $i + 1;
                    }
                }
            }
        }
        foreach (self::entries($read('number_sounds')) as $e) {
            if (preg_match('/^(.+?)\s*=\s*(\d{1,3})$/u', $e, $m) && ($w = self::plain($m[1])) !== '') {
                $this->numbers[$w] ??= (int) $m[2];
            }
        }
        $lead = array_values(array_filter(array_map([self::class, 'plain'], self::entries($read('lead')))));
        $tail = array_values(array_filter(array_map([self::class, 'plain'], self::entries($read('tail')))));
        $this->lead = $lead === [] ? '' : '^(?:'.implode('|', $lead).') (?=\S)';
        $this->tail = $tail === [] ? '' : ' (?:'.implode('|', $tail).')$';
        foreach (['reprompt' => 'spoken_still_there', 'parked' => 'spoken_parked', 'act_yes_or_no' => 'spoken_act_yes_or_no'] as $name => $key) {
            $this->say[$name] = (string) ($words->raw($this->locale, $key) ?? $words->raw('en', $key) ?? '');
        }
    }

    /** The words of a language. Each language is read once for each catalogue folder. */
    public static function for(?string $locale = null, ?SpokenWords $words = null): self
    {
        $locale = self::valid($locale ?? (string) app()->getLocale());
        if ($words === null) {
            // The catalogues of the box. Read on every spoken word, so kept by language (forget() clears it).
            return self::$made[$locale.'|box'] ??= new self($locale, app(SpokenWords::class));
        }

        return self::$made[$locale.'|'.$words->dir()] ??= new self($locale, $words);
    }

    /** The words of the language of this request (SpokenFlows sets the person's language for a turn). */
    public static function current(): self
    {
        return self::for();
    }

    public static function forget(): void
    {
        self::$made = [];
    }

    /** The language a person speaks to the box: their own language, else English. */
    public static function localeOf(?object $user): string
    {
        $locale = $user !== null ? ($user->locale ?? null) : null;

        return is_string($locale) && $locale !== '' ? self::valid($locale) : 'en';
    }

    /** True when the language holds its own list of this kind (no English in its place). */
    public function owns(string $kind): bool
    {
        return in_array($kind, $this->own, true);
    }

    // ------------------------------------------------------------------ reading what was said

    /** The said words with the words around an answer taken off ("please", "okay", "thanks"). */
    public function trim(string $norm): string
    {
        if ($this->lead !== '') {
            $norm = (string) preg_replace('/'.$this->lead.'/u', '', $norm);
        }
        if ($this->tail !== '') {
            $norm = (string) preg_replace('/'.$this->tail.'/u', '', $norm);
        }

        return trim($norm);
    }

    /** True when the normalized words are a whole entry of the list of this kind. */
    public function is(string $kind, string $norm): bool
    {
        return isset($this->re[$kind]) && preg_match('/'.$this->re[$kind].'/u', $norm) === 1;
    }

    /** The control word of the normalized words, or null. */
    public function control(string $norm): ?string
    {
        foreach (self::CONTROLS as $kind) {
            if ($this->is($kind, $norm)) {
                return $kind;
            }
        }

        return null;
    }

    /** A number word of the language ("two", "second", "to" said alone), or null. Digits are read by the caller. */
    public function number(string $word): ?int
    {
        return $this->numbers[$word] ?? null;
    }

    /**
     * A counting word of the language ("two"), or null. Inside a longer answer (a spoken order of
     * names, an amount) only these are numbers: "first" and "to" there are words of the sentence.
     */
    public function cardinal(string $word): ?int
    {
        return $this->cardinals[$word] ?? null;
    }

    /** The first entry of the yes list or the no list: the word an option labelled yes or no is read as. */
    public function canonical(string $kind): string
    {
        return $this->first[$kind] ?? '';
    }

    /**
     * The words that open a flow, in the order they are tried.
     *
     * @return array{list: string, resume: string, start: list<array{0: string, 1: string}>, loose: list<array{0: string, 1: string}>}
     */
    public function intents(): array
    {
        return ['list' => $this->re['list'], 'resume' => $this->re['resume'],
            'start' => array_merge($this->named['start_practice'], $this->named['start_real']), 'loose' => $this->named['loose']];
    }

    /** @return array<string, string> flow id => the anchored pattern of the free sentences that ask for its act */
    public function acts(): array
    {
        return $this->acts;
    }

    /**
     * What the room voice loop reads (GET /api/v1/assistant/flows, "words"). Each pattern is anchored
     * and holds only words, spaces and groups, so it reads the same in PHP and in Python.
     *
     * @return array<string, mixed>
     */
    public function served(): array
    {
        $numbers = array_keys($this->numbers);
        sort($numbers, SORT_STRING);

        return [
            'language' => $this->locale,
            'own' => array_values(array_unique($this->own)),
            'control' => array_intersect_key($this->re, array_flip(self::CONTROLS)),
            'yes' => $this->re['yes'], 'no' => $this->re['no'], 'act_yes' => $this->re['act_yes'], 'noise' => $this->re['noise'],
            'number' => '^(?:'.implode('|', array_merge($numbers, ['\d{1,3}'])).')$',
            'lead' => $this->lead, 'tail' => $this->tail,
        ] + $this->intents() + ['say' => $this->say];
    }

    /** A sentence the loop says by itself in a flow: reprompt, parked, act_yes_or_no. */
    public function sentence(string $name): string
    {
        return $this->say[$name] ?? '';
    }

    // ------------------------------------------------------------------ the form of a list

    /** @return list<string> */
    public static function entries(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $text)), fn ($e) => $e !== ''));
    }

    /**
     * One entry as a pattern with no anchors, or null when it holds nothing, or holds {name} where
     * none is wanted (or the reverse).
     */
    public static function compile(string $entry, bool $capture): ?string
    {
        preg_match_all('/\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{name\}|[^\s()\[\]{}]+/u', $entry, $m);
        $out = '';
        $started = false;
        $named = false;
        foreach ($m[0] as $tok) {
            $optional = false;
            if ($tok === '{name}') {
                $part = '(.+?)';
                $named = true;
            } elseif ($tok[0] === '(' || $tok[0] === '[') {
                $alts = self::alternatives($tok);
                if ($alts === []) {
                    continue;
                }
                $part = '(?:'.implode('|', $alts).')';
                $optional = $tok[0] === '[';
            } else {
                $part = self::plain($tok);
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

        return $started && $named === $capture ? $out : null;
    }

    /**
     * The words of "(a|b c)", "[a|b]" or a plain entry, each in the plain form.
     *
     * @return list<string>
     */
    private static function alternatives(string $tok): array
    {
        $tok = trim($tok);
        if ($tok !== '' && ($tok[0] === '(' || $tok[0] === '[')) {
            $tok = substr($tok, 1, -1);
        }

        return array_values(array_unique(array_filter(array_map([self::class, 'plain'], explode('|', $tok)), fn ($a) => $a !== '')));
    }

    /** Lower case, no apostrophe, every other mark a space: the words only. */
    public static function plain(string $text): string
    {
        $t = mb_strtolower(str_replace(['’', "'"], '', $text));
        $t = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $t);

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    private static function valid(string $locale): string
    {
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }
}
