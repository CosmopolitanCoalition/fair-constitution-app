<?php

namespace App\Services\Flows;

/**
 * Lane Q1: the linter of the WORDS of a guided flow, the server twin of resources/js/flows/flowText.js.
 * Both read one rules file (resources/js/flows/flowTextRules.json) and one table of cases
 * (tests/js/fixtures_flow_text.json), so the two sides give the same answer.
 *
 * THE RULES
 *   dash        no long dash (en or em) in any text.
 *   jargon      no word a person who is not technical does not use ("node", "jurisdiction").
 *   form        no form id ("F-IND-007") in any text.
 *   term        one name for one thing: a word of a `not` list is said with its `use` word.
 *   screen      a spoken line does not lean on a screen ("click", "the button", "shown above").
 *   say         an assistant line (a step's `say`) holds at most say_max_words words.
 *   sentence    a sentence of a spoken line holds at most sentence_max_words words.
 *   repeat      an info step's say holds no sentence of its lede (the voice loop says both).
 *   minutes     the minutes of a listed flow follow minutesFor().
 * A spoken line: a step's say; the lede of an info step; an option, a field, a question and its
 * options; an act's button words (Spoken\SpokenFlows::ask says all of them).
 */
final class FlowText
{
    /** @var array<string, mixed>|null */
    private static ?array $rules = null;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return self::$rules ??= json_decode((string) file_get_contents(resource_path('js/flows/flowTextRules.json')), true);
    }

    private static function bare(?string $text): string
    {
        // A counted text is read in its last form: a person gets one form only.
        $forms = explode(' | ', (string) $text);

        return (string) preg_replace('/\{[a-z_][a-z0-9_]*\}/i', ' ', end($forms));
    }

    public static function wordCount(?string $text): int
    {
        $t = trim(self::bare($text));
        if ($t === '') {
            return 0;
        }

        return count(array_filter(preg_split('/\s+/u', $t), fn ($w) => preg_match('/[A-Za-z0-9]/', $w)));
    }

    /** @return list<string> */
    public static function sentences(?string $text): array
    {
        $parts = preg_split('/(?<=[.?!])\s+/u', self::bare($text));

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    /** The minutes a flow takes: each step half a minute, an act a minute, a check question a quarter. */
    public static function minutesFor(array $def): int
    {
        $m = self::rules()['minutes'];
        $total = 0.0;
        foreach ((array) ($def['steps'] ?? []) as $s) {
            $kind = $s['kind'] ?? null;
            if ($kind === 'act') {
                $total += $m['act'];
            } elseif ($kind === 'check') {
                $total += $m['question'] * count((array) ($s['questions'] ?? []));
            } else {
                $total += $m['step'];
            }
        }

        return max((int) $m['floor'], (int) round($total));
    }

    /** @return list<array{key: string, where: string, spoken: bool, say: bool}> */
    public static function keysOf(array $def): array
    {
        $out = [];
        $add = function ($key, string $where, bool $spoken = false, bool $say = false) use (&$out) {
            if (is_string($key) && $key !== '') {
                $out[] = ['key' => $key, 'where' => $where, 'spoken' => $spoken, 'say' => $say];
            }
        };
        $add($def['title'] ?? null, 'title');
        $add($def['learn'] ?? null, 'learn');
        foreach ((array) ($def['launch'] ?? []) as $i => $l) {
            $add($l['label'] ?? null, 'launch '.($i + 1));
        }
        foreach ((array) ($def['offer'] ?? []) as $i => $o) {
            $add($o['reason'] ?? null, 'offer '.($i + 1));
        }
        foreach ((array) ($def['steps'] ?? []) as $s) {
            $w = 'step '.($s['id'] ?? '');
            $add($s['title'] ?? null, $w.' title');
            $add($s['say'] ?? null, $w.' say', true, true);
            $add($s['lede'] ?? null, $w.' lede', ($s['kind'] ?? null) === 'info');
            $add($s['source']['line'] ?? null, $w.' source', true);
            $add($s['next'] ?? null, $w.' next');
            $add($s['act']['label'] ?? null, $w.' act', true);
            foreach ((array) ($s['options'] ?? []) as $o) {
                $add($o['label'] ?? null, $w.' option '.($o['value'] ?? ''), true);
            }
            foreach ((array) ($s['fields'] ?? []) as $f) {
                $add($f['label'] ?? null, $w.' field '.($f['name'] ?? ''), true);
            }
            foreach ((array) ($s['questions'] ?? []) as $q) {
                $add($q['q'] ?? null, $w.' question '.($q['id'] ?? ''), true);
                foreach ((array) ($q['options'] ?? []) as $o) {
                    $add($o['label'] ?? null, $w.' question '.($q['id'] ?? '').' option '.($o['value'] ?? ''), true);
                }
            }
        }

        return $out;
    }

    public static function isWordList(string $key): bool
    {
        return str_starts_with($key, 'spoken_words_');
    }

    private static function word(string $w, bool $caseless = true): string
    {
        return '/(?<![A-Za-z0-9_-])'.preg_quote($w, '/').'(?![A-Za-z0-9_-])/u'.($caseless ? 'i' : '');
    }

    /** @return list<array{rule: string, why: string}> */
    public static function lineFaults(?string $text, bool $spoken = false, bool $say = false): array
    {
        $r = self::rules();
        $out = [];
        $t = self::bare($text);
        if (preg_match('/[\x{2013}\x{2014}]/u', $t)) {
            $out[] = ['rule' => 'dash', 'why' => 'a long dash'];
        }
        foreach ($r['jargon'] as $j) {
            if (preg_match(self::word($j), $t)) {
                $out[] = ['rule' => 'jargon', 'why' => 'the word "'.$j.'"'];
            }
        }
        if (preg_match('/'.$r['form_id'].'/', $t)) {
            $out[] = ['rule' => 'form', 'why' => 'a form id'];
        }
        foreach ($r['terms'] as $term) {
            foreach ($term['not'] as $n) {
                if (preg_match(self::word($n, empty($term['case'])), $t)) {
                    $out[] = ['rule' => 'term', 'why' => __('":count": say ":use"', ['count' => $n, 'use' => $term['use']])];
                }
            }
        }
        if ($spoken) {
            foreach ($r['screen_only'] as $p) {
                if (preg_match('/'.$p.'/iu', $t)) {
                    $out[] = ['rule' => 'screen', 'why' => 'a spoken line leans on a screen ('.$p.')'];
                }
            }
            foreach (self::sentences($t) as $s) {
                if (($n = self::wordCount($s)) > $r['sentence_max_words']) {
                    $out[] = ['rule' => 'sentence', 'why' => 'a sentence of '.$n.' words'];
                }
            }
        }
        if ($say && ($n = self::wordCount($t)) > $r['say_max_words']) {
            $out[] = ['rule' => 'say', 'why' => 'an assistant line of '.$n.' words'];
        }

        return $out;
    }

    /**
     * The text faults of a flow. $cat: the English words the flow reads (its own catalogue over c_flow).
     *
     * @return list<array{rule: string, key: string, where: string, why: string}>
     */
    public static function textFaults(array $def, array $cat): array
    {
        $out = [];
        $seen = [];
        foreach (self::keysOf($def) as $k) {
            $id = $k['key'].'|'.(int) $k['spoken'].'|'.(int) $k['say'];
            if (isset($seen[$id]) || ! is_string($cat[$k['key']] ?? null)) {
                continue;
            }
            $seen[$id] = true;
            foreach (self::lineFaults($cat[$k['key']], $k['spoken'], $k['say']) as $f) {
                $out[] = $f + ['key' => $k['key'], 'where' => $k['where']];
            }
        }
        foreach ((array) ($def['steps'] ?? []) as $s) {
            $say = $cat[$s['say'] ?? ''] ?? null;
            $lede = $cat[$s['lede'] ?? ''] ?? null;
            if (($s['kind'] ?? null) !== 'info' || ! is_string($say) || ! is_string($lede)) {
                continue;
            }
            $ledeSet = array_map('strtolower', self::sentences($lede));
            foreach (self::sentences($say) as $x) {
                if (in_array(strtolower($x), $ledeSet, true)) {
                    $out[] = ['rule' => 'repeat', 'key' => $s['say'], 'where' => 'step '.$s['id'].' say', 'why' => 'the lede says it again: "'.$x.'"'];
                }
            }
        }
        if (($def['listed'] ?? true) !== false && is_int($def['minutes'] ?? null) && $def['minutes'] !== self::minutesFor($def)) {
            $out[] = ['rule' => 'minutes', 'key' => '', 'where' => 'minutes', 'why' => 'minutes is '.$def['minutes'].'; the steps make '.self::minutesFor($def)];
        }

        return $out;
    }

    /** @return list<array{rule: string, key: string, where: string, why: string}> */
    public static function catalogueFaults(array $catalogue, array $named = []): array
    {
        $out = [];
        foreach ($catalogue as $key => $text) {
            if (isset($named[$key]) || self::isWordList((string) $key) || ! is_string($text)) {
                continue;
            }
            foreach (self::lineFaults($text) as $f) {
                $out[] = $f + ['key' => (string) $key, 'where' => 'catalogue'];
            }
        }

        return $out;
    }
}
