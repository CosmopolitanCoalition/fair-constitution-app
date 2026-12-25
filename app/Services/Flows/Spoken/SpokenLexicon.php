<?php

namespace App\Services\Flows\Spoken;

use App\Services\Assistant\Voice\VoiceFailures;
use Illuminate\Support\Carbon;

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
 *   a(b|c), {name}a    two parts with no space between them are said with or without one, for a
 *                      language that writes no space between words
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
    /**
     * The letters of the scripts that write no space between two words. A list entry in such a
     * script is written without spaces ("{name}をつけて"), and no space is asked for around it.
     */
    public const NO_SPACE = '\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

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
     * no {name}. Lane V1 (W-0993): the room loop is served them too (served(), "acts"), so it routes
     * "I want to vote" to the flow address from its own lists.
     */
    public const ACTS = ['referendum' => 'vote-referendum', 'endorse' => 'endorse-candidate', 'ballot' => 'ranked-ballot'];

    /** @var array<string, string> flow id => anchored pattern of the sentences that ask for its act */
    private array $acts = [];

    /**
     * Lane V1 (W-0973): the words for the page in front, lists spoken_words_page_<kind>. A kind with
     * {name} names a control of the page ("press {name}"); a kind without is a whole sentence. The
     * node reads them (Assistant\Voice\PageVoice) and the room loop is served them ("page").
     */
    public const PAGE = ['help' => false, 'next' => false, 'tab' => true, 'press' => true, 'open' => true, 'set' => true, 'focus' => true];

    /**
     * Lane V1 (W-0962): the words of a ballot said outside the ballot guide, lists
     * spoken_words_ballot_<kind>: "rank {name}", "read my ballot", "cast my ballot". They open the
     * ballot guide at its ranking step, so the order is said in a sealed turn. Served as "ballot".
     */
    public const BALLOT = ['rank' => true, 'read' => false, 'cast' => false];

    /**
     * Work row W-0962: the words that mark or clear an approval on the open ballot page, lists
     * spoken_words_mark_<kind>: "approve {name}", "clear {name}". They are read only for a turn
     * of the drawer on the open ballot page (Assistant\Voice\BallotPageVoice). The loop is not served them.
     */
    public const MARKS = ['approve', 'clear'];

    /** @var list<array{0: string, 1: string}> [anchored pattern, kind] */
    private array $marks = [];

    /**
     * The words the room voice loop answers by itself, with no request to the node: the lists
     * spoken_words_loop_<kind> of c_flow. dictate_end is read at the end of a sentence. Served as "loop".
     */
    public const LOOP_WORDS = ['cancel', 'learn', 'dictate', 'dictate_end', 'time', 'date'];

    /** The steps of a live workout that need no wake word: the lists SpokenWorkout reads, in c_spoken. Served as "loop", "workout". */
    private const WORKOUT = ['workout_done', 'workout_next', 'workout_pause', 'workout_resume'];

    /** @var array<string, string> kind => anchored pattern of the words of the loop itself */
    private array $loop = [];

    /** @var list<array{0: string, 1: string}> [anchored pattern, kind], in the order they are tried */
    private array $page = [];

    /** @var list<array{0: string, 1: string}> [anchored pattern, kind] */
    private array $ballot = [];

    /** @var list<string> the words between a field and its value, the longest first (list spoken_words_page_to) */
    private array $joins = [];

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

    /** The polite words of a script with no spaces, which touch the answer ("请下一步", "下一步吧"). Empty for every other language. */
    private string $leadJoined = '';

    private string $tailJoined = '';

    /** The small words after which a sentence goes on, at the end of the words (list spoken_words_loop_carry). Empty when the language has no list. */
    private string $carry = '';

    /** The sentences the voice loop says outside a flow: the keys spoken_loop_* of the catalogue, and ENGLISH in lines.py. */
    public const LOOP = ['miss', 'time', 'date', 'dictate_start', 'dictate_empty', 'dictate_message', 'dictate_notes', 'dictate_failed', 
        'learn_no_model', 'learn_no_node', 'learn_press', 'learn_say', 'learn_unheard', 'learn_failed', 'learn_done', 'phrase_1', 'phrase_2', 'phrase_3'];

    /** @var array<string, string> the sentences the loop says by itself */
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
        foreach (['page' => self::PAGE, 'ballot' => self::BALLOT] as $group => $kinds) {
            foreach ($kinds as $kind => $named) {
                foreach (self::entries($read($group.'_'.$kind)) as $e) {
                    if (($p = self::compile($e, $named)) !== null) {
                        $this->{$group}[] = ['^'.$p.'$', $kind];
                    }
                }
            }
        }
        foreach (self::MARKS as $kind) {
            // Read apart from $read: these lists are no part of what the loop is served.
            $text = (string) ($words->raw($this->locale, 'spoken_words_mark_'.$kind) ?? $words->raw('en', 'spoken_words_mark_'.$kind) ?? '');
            foreach (self::entries($text) as $e) {
                if (($p = self::compile($e, true)) !== null) {
                    $this->marks[] = ['^'.$p.'$', $kind];
                }
            }
        }
        $workout = array_map(fn ($list) => $words->raw($this->locale, 'spoken_words_'.$list, 'c_spoken') ?? $words->raw('en', 'spoken_words_'.$list, 'c_spoken') ?? '', self::WORKOUT);
        $loop = ['workout' => implode(';', $workout)];
        foreach (self::LOOP_WORDS as $kind) {
            $loop[$kind] = (string) ($words->raw($this->locale, 'spoken_words_loop_'.$kind) ?? $words->raw('en', 'spoken_words_loop_'.$kind) ?? '');
        }
        foreach ($loop as $kind => $text) {
            $entries = array_values(array_filter(array_map(fn ($e) => self::compile($e, false), self::entries($text))));
            $this->loop[$kind] = $entries === [] ? '^(?!)$' : '^(?:'.implode('|', $entries).')$';
        }
        // A language with no list of its own is not served the English one: the loop then keeps its own words.
        $carry = array_values(array_unique(array_merge([], ...array_map([self::class, 'alternatives'], self::entries((string) $words->raw($this->locale, 'spoken_words_loop_carry'))))));
        if ($carry !== []) {
            $free = array_filter($carry, [SpokenScript::class, 'unspaced']);
            $this->carry = '(?:(?:^| )(?:'.SpokenScript::spelling(implode('|', $carry)).')'.($free === [] ? '' : '|(?:'.implode('|', $free).')').')$';
        }
        $this->joins = array_values(array_filter(array_map([self::class, 'plain'], self::entries($read('page_to')))));
        usort($this->joins, fn ($a, $b) => strlen($b) <=> strlen($a));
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
        $this->lead = $lead === [] ? '' : '^(?:'.SpokenScript::spelling(implode('|', $lead)).') (?=\S)';
        $this->tail = $tail === [] ? '' : ' (?:'.SpokenScript::spelling(implode('|', $tail)).')$';
        // Written with letters only (no \p), so the loop reads the same pattern.
        $joined = function (array $words): string {
            $words = array_values(array_filter($words, [SpokenScript::class, 'unspaced']));
            usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));

            return implode('|', $words);
        };
        $this->leadJoined = ($words = $joined($lead)) === '' ? '' : '^(?:'.$words.') ?(?=\S)';
        $this->tailJoined = ($words = $joined($tail)) === '' ? '' : '(?<=\S) ?(?:'.$words.')$';
        foreach (['reprompt' => 'spoken_still_there', 'parked' => 'spoken_parked', 'act_yes_or_no' => 'spoken_act_yes_or_no'] as $name => $key) {
            $this->say[$name] = (string) ($words->raw($this->locale, $key) ?? $words->raw('en', $key) ?? '');
        }
        // The sentences the voice loop says by itself outside a flow (lines.py and failures.py hold the English in case the node is not reached).
        foreach (self::LOOP as $name) {
            $this->say[$name] = (string) ($words->raw($this->locale, 'spoken_loop_'.$name) ?? $words->raw('en', 'spoken_loop_'.$name) ?? '');
        }
        foreach (array_keys(VoiceFailures::SENTENCES) as $code) {
            $this->say['fault_'.$code] = VoiceFailures::sentence($code, $this->locale);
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
        // In a script with no spaces "好的" is a yes and not "好" with more words: words that are a whole entry stay whole.
        foreach ([$this->leadJoined, $this->tailJoined] as $joined) {
            if ($joined !== '' && ! $this->isEntry($norm)) {
                $norm = (string) preg_replace('/'.$joined.'/u', '', $norm);
            }
        }

        return trim($norm);
    }

    /** True when the words are a whole entry of a list of the guides. */
    private function isEntry(string $norm): bool
    {
        foreach ($this->re as $pattern) {
            if (preg_match('/'.$pattern.'/u', $norm) === 1) {
                return true;
            }
        }

        return isset($this->numbers[$norm]);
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
        return $this->numbers[$word] ?? self::folded($this->numbers, $word);
    }

    /**
     * A counting word of the language ("two"), or null. Inside a longer answer (a spoken order of
     * names, an amount) only these are numbers: "first" and "to" there are words of the sentence.
     */
    public function cardinal(string $word): ?int
    {
        return $this->cardinals[$word] ?? self::folded($this->cardinals, $word);
    }

    /** The number of a word that speech to text wrote in another spelling ("الثانيه" for "الثانية"). */
    private static function folded(array $numbers, string $word): ?int
    {
        $want = SpokenScript::fold($word);
        if (! preg_match('/[^\x00-\x7F]/', $word)) {
            return null;
        }
        foreach ($numbers as $w => $n) {
            if (SpokenScript::fold((string) $w) === $want) {
                return $n;
            }
        }

        return null;
    }

    /** @return list<string> the counting words, the longest first, for words that are written with no space between them */
    public function numberWords(): array
    {
        $words = array_map('strval', array_keys($this->cardinals));
        usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $words;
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
     * Lane V1: every page command the normalized words may be, in the order the kinds are tried:
     * the kind and, for a kind with a name, the words said in the place of {name}. "Open the
     * members tab" is a tab named members and also a thing named "members tab": the caller takes
     * the first that names a control of the page.
     *
     * @return list<array{kind: string, name: string}>
     */
    public function pages(string $norm): array
    {
        return self::allOf($this->page, $norm);
    }

    /** @return array{kind: string, name: string}|null the ballot words the normalized words are, or null */
    public function ballot(string $norm): ?array
    {
        return self::allOf($this->ballot, $norm)[0] ?? null;
    }

    /**
     * Work row W-0962: the words that mark or clear an approval, with the name said.
     *
     * @return array{kind: string, name: string}|null
     */
    public function mark(string $norm): ?array
    {
        return self::allOf($this->marks, $norm)[0] ?? null;
    }

    /** @return list<string> the words between a field and its value ("to", "as"), list spoken_words_page_to */
    public function joins(): array
    {
        return $this->joins;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return list<array{kind: string, name: string}>
     */
    private static function allOf(array $pairs, string $norm): array
    {
        $out = [];
        foreach ($pairs as [$pattern, $kind]) {
            if (preg_match('/'.$pattern.'/u', $norm, $m)) {
                $name = trim((string) ($m[1] ?? ''));
                if (! isset($m[1]) || $name !== '') {
                    $out[] = ['kind' => $kind, 'name' => $name];
                }
            }
        }

        return $out;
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
            'number' => '^(?:'.SpokenScript::spelling(implode('|', array_merge($numbers, ['\d{1,3}']))).')$',
            'lead' => $this->lead, 'tail' => $this->tail,
        ] + array_filter(['lead_joined' => $this->leadJoined, 'tail_joined' => $this->tailJoined, 'carry' => $this->carry]) + $this->intents() + ['say' => $this->say, 'clock' => $this->clock()] + [
            // Lane V1 (W-0993): the free sentences of a civic act, each with the guide it opens for real.
            'acts' => array_map(fn ($flow) => [$this->acts[$flow], $flow], array_values(self::ACTS)),
            // Lane V1 (W-0973, W-0962): the words for the page in front, and the words of a ballot.
            'page' => $this->page, 'ballot' => $this->ballot,
            'loop' => $this->loop,
        ];
    }

    /**
     * How the language says a time and a day: the names of the days (Monday first) and of the
     * months, 12 or 24 hours, and the words for the two halves of the day.
     *
     * @return array{hours: int, am: string, pm: string, days: list<string>, months: list<string>}
     */
    private function clock(): array
    {
        $at = Carbon::parse('2024-01-01 09:00:00', 'UTC')->locale($this->locale);   // a Monday
        $half = fn (int $hour) => $this->locale === 'en' ? ($hour < 12 ? 'A M' : 'P M') : $at->copy()->setTime($hour, 0)->isoFormat('A');

        $form = (string) ($at->getIsoFormats()['LT'] ?? 'H:mm');
        $twelve = str_contains($form, 'h');
        // The part of the day at each hour, for a language with more than two of them ("सुबह", "दोपहर", "शाम", "रात").
        $halves = $twelve ? array_map($half, range(0, 23)) : [];

        return [
            'hours' => $twelve ? 12 : 24,
            'am' => $half(9), 'pm' => $half(21),
        ] + array_filter([
            'halves' => count(array_unique($halves)) > 2 ? $halves : null,
            'half_first' => $twelve && preg_match('/^[^h]*[Aa]/', $form) === 1 ? true : null,
        ]) + [
            'days' => array_map(fn (int $n) => $at->copy()->addDays($n)->translatedFormat('l'), range(0, 6)),
            'months' => array_map(fn (int $n) => $at->copy()->addMonths($n)->translatedFormat('F'), range(0, 11)),
        ];
    }

    /** A sentence the loop says by itself: in a flow (reprompt, parked, act_yes_or_no), a name of LOOP, or fault_ and a failure code. */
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
        preg_match_all('/(\s*)(\([^()\[\]{}]*\)|\[[^()\[\]{}]*\]|\{[a-z]+\}|[^\s()\[\]{}]+)/u', $entry, $m, PREG_SET_ORDER);
        $out = '';
        $started = false;
        $named = false;
        $elided = false;
        $before = '';
        foreach ($m as [, $space, $tok]) {
            $optional = false;
            // Two parts with no space between them in the list are said with or without one. After an apostrophe a space stands.
            // A script with no spaces is heard without one, also when the list was written with one.
            $sep = ($space === '' && ! $elided) || self::touches($before, $tok) ? ' ?' : ' ';
            $elided = self::elided($tok);
            if ($tok === '{name}') {
                $part = '(.+?)';
                $named = true;
            } elseif ($tok[0] === '(' || $tok[0] === '[') {
                $alts = self::patterns($tok);
                if ($alts === []) {
                    continue;
                }
                $part = '(?:'.implode('|', $alts).')';
                $optional = $tok[0] === '[';
            } else {
                $part = self::pattern($tok);
                if ($part === '') {
                    continue;
                }
            }
            if ($optional) {
                // At the start nothing is before it. The part after it says whether a space stands between.
                $out .= $started ? '(?:'.$sep.$part.')?' : '(?:'.$part.(SpokenScript::unspaced($tok) ? ' ?' : ' ').')?';
            } else {
                $out .= ($started ? $sep : '').$part;
                $started = true;
            }
            $before = $tok;
        }

        return $started && $named === $capture ? SpokenScript::spelling($out) : null;
    }

    /** True when no space need stand between two parts of an entry: one of them is of a script that writes none. */
    public static function touches(string $before, string $tok): bool
    {
        return $before !== '' && (SpokenScript::unspaced($before) || SpokenScript::unspaced($tok));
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

    /**
     * The choices of a group ("(a|b c)", "[a|b]"), each as a pattern.
     *
     * @return list<string>
     */
    public static function patterns(string $group): array
    {
        return self::longestFirst(array_values(array_unique(array_filter(array_map([self::class, 'pattern'], explode('|', substr(trim($group), 1, -1))), fn ($a) => $a !== ''))));
    }

    /**
     * The choices of a group with more words before those with fewer: "[o|o meu] {name}" takes "o meu calendário" as "calendário".
     * Choices of the same number of words keep the order of the list.
     *
     * @param  list<string>  $choices
     * @return list<string>
     */
    public static function longestFirst(array $choices): array
    {
        // A script with no spaces has no count of words: there the longer choice comes first ("把那个" before "把").
        usort($choices, fn ($a, $b) => SpokenScript::unspaced($a) && SpokenScript::unspaced($b)
            ? mb_strlen($b) <=> mb_strlen($a) : substr_count($b, ' ') <=> substr_count($a, ' '));

        return $choices;
    }

    /**
     * Words of a list as a pattern: the plain form. At an apostrophe a space may stand, because
     * one reader of what was heard drops the mark and another writes a space for it: "l'écran" is
     * heard as "lécran" and as "l écran". An apostrophe before a place ("l'{name}", "[la|l'] {name}")
     * is read as a space (apart()).
     */
    public static function pattern(string $words): string
    {
        return SpokenScript::loose(implode(' ?', array_filter(array_map([self::class, 'plain'], preg_split("/['’ʼ]/u", $words) ?: []), fn ($w) => $w !== '')));
    }

    /** True when a part of an entry ends with an apostrophe: "l'" in "l'{name}". */
    public static function elided(string $tok): bool
    {
        return preg_match("/['’ʼ]$/u", $tok) === 1;
    }

    /** True when the words end in a letter of a script that writes no space between two words. */
    public static function noSpace(string $words): bool
    {
        return preg_match('/['.self::NO_SPACE.'][^\p{L}\p{M}\p{N}]*$/u', $words) === 1;
    }

    /**
     * Two words that an apostrophe joins are two words: "l'agenda" is "l agenda", "dell'una" is "dell una",
     * "d'accord" is "d accord". So the name in "éteins l'imprimante" is "imprimante". The mark stands after a
     * consonant or "qu" and before a vowel or a number. Every other mark is inside one word ("don't", "o'clock",
     * "c'è") and goes out. The voice loop reads the same rule (flows.py, apart()).
     */
    public static function apart(string $text): string
    {
        return (string) preg_replace("/(?<=[bcdfghjklmnpqrstvwxz]|qu)['’ʼ](?=[aeiouhà-æè-öø-ÿœ][\p{L}\p{M}]|\d)/iu", ' ', $text);
    }

    /** Lower case, every mark a space, no apostrophe inside a word, and the digits of every script as 0 to 9: the words only. */
    public static function plain(string $text): string
    {
        // One written form for each letter and the digits 0 to 9 in every script (SpokenScript). The small letter of "İ" is "i".
        $t = str_replace("i\u{0307}", 'i', mb_strtolower(str_replace(['’', "'", 'ʼ'], '', self::apart(SpokenScript::letters($text)))));
        $t = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $t);

        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    private static function valid(string $locale): string
    {
        return preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale) ? $locale : 'en';
    }
}
