<?php

namespace App\Services\Flows\Find;

use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Offers\OfferFacts;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Lane GF13: find the right guide from free text, in the person's language. No external service
 * and no model: plain words and the start of words.
 *
 *   find(text, user, places, locale)   the guides that fit, best first, at most MAX
 *
 * THE SCORING RULE. The text is read as the spoken path reads it (FlowMatch, the one owner):
 *   1. The spoken matcher first. When the words open a guide by voice ("how do I sign a petition",
 *      "practice a chamber vote") or name a guide whole ("sign a petition"), each guide it names
 *      scores SAID. So typed and spoken words give the same first guide.
 *   2. Then each word of the text that carries meaning (FlowMatch::words, less the question words
 *      of STOP) scores once, the best of:
 *        NAME_WORD   3  the word is a word of a name of the guide (FlowMatch::names) or of its `keywords`
 *        NAME_START  2  the word starts a word of those names (three letters at least)
 *        TEXT_WORD   1  the word, or the start of a word, is in the line on what the guide teaches
 *   3. A guide that fits every word gets ALL_WORDS more.
 *   4. A guide no word fits, and the spoken matcher did not name, is not listed.
 *   5. A guide placed on the page the person is on (its `launch` names a place of the page) gets
 *      PLACE more. A guide whose `audience` names a role the person holds gets MINE more.
 *   Ties: the shorter guide first, then the id.
 *
 * LANGUAGE. The title and the learn line are read in the person's language (SpokenWords), and in
 * English too, so English words find a guide in every language. A language with no catalogue of
 * its own reads English (SpokenWords falls back by key).
 *
 * PRIVACY. Only the guides a person may see are listed (visible()): a listed flow a person holds
 * runs of, whose audience names a person or a role (a flow only for the box is never listed). Each
 * result is the flow file's own data. No run, answer or progress row is read, of anybody.
 */
final class FlowFind
{
    public const MAX = 8;

    public const SAID = 100;

    public const NAME_WORD = 3;

    public const NAME_START = 2;

    public const TEXT_WORD = 1;

    public const ALL_WORDS = 2;

    public const PLACE = 4;

    public const MINE = 1;

    /** Question words that name no guide. Only the finder skips them; the spoken path is unchanged. */
    public const STOP = ['what', 'can', 'do', 'does', 'i', 'me', 'is', 'are', 'where', 'when', 'who', 'why', 'which',
        'help', 'want', 'need', 'show', 'find', 'should', 'would', 'could', 'about', 'this', 'that', 'there', 'get', 'please'];

    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly SpokenWords $words,
    ) {}

    /**
     * @param  list<string>  $places  the launch places of the page the person is on (FlowLaunchCards)
     * @param  list<string>|null  $roles  the person's roles; null reads them (OfferFacts)
     * @return list<array<string, mixed>>
     */
    public function find(string $text, ?User $user, array $places = [], ?string $locale = null, ?array $roles = null): array
    {
        $text = mb_substr(trim($text), 0, 200);
        if ($text === '') {
            return [];
        }
        $roles ??= $user !== null ? $this->roles($user) : [];
        $before = (string) app()->getLocale();
        app()->setLocale($locale !== null && $locale !== '' ? $locale : $before);
        try {
            return $this->rank($text, $this->visible(), $places, $roles);
        } finally {
            app()->setLocale($before);
        }
    }

    /**
     * The guides a person may see, by id: listed, held by a person, for a person or a role.
     *
     * @return array<string, array>
     */
    public function visible(): array
    {
        return array_filter($this->flows->all(), fn ($def) => self::maySee($def));
    }

    public static function maySee(array $def): bool
    {
        if (($def['listed'] ?? true) === false || ! in_array('person', (array) ($def['holders'] ?? []), true)) {
            return false;
        }
        foreach ((array) ($def['audience'] ?? []) as $a) {
            if ($a === 'anyone' || $a === 'person' || (is_string($a) && preg_match('/^R-\d{2}$/', $a))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids the spoken matcher names for the text: by the words that open a guide, else as a name.
     *
     * @param  array<string, array>  $defs
     * @return list<string>
     */
    public function said(string $text, array $defs): array
    {
        $intent = SpokenIntents::parse($text);
        if (($intent['kind'] ?? null) === 'start') {
            [$kind, $ids] = FlowMatch::resolve($intent['name'], $defs, $this->words, ! empty($intent['loose']));
            if ($kind !== 'none') {
                return $ids;
            }
        }
        [$kind, $ids] = FlowMatch::resolve($text, $defs, $this->words);

        return $kind === 'none' ? [] : $ids;
    }

    /** @return list<array<string, mixed>> */
    private function rank(string $text, array $defs, array $places, array $roles): array
    {
        $said = array_flip($this->said($text, $defs));
        $norm = SpokenAnswers::norm($text);
        $terms = array_values(array_diff(FlowMatch::words($norm), self::STOP));
        $out = [];
        foreach ($defs as $id => $def) {
            $id = (string) $id;
            [$names, $text2] = $this->fields($id, $def);
            $score = 0;
            $fit = 0;
            foreach ($terms as $term) {
                // "adding" reads as "add" too, as on the spoken path.
                $bare = preg_match('/^[a-z]{3,}ing$/', $term) ? substr($term, 0, -3) : $term;
                $s = max(self::termScore($term, $names, $text2), self::termScore($bare, $names, $text2));
                $score += $s;
                $fit += $s > 0 ? 1 : 0;
            }
            if ($fit === 0 && ! isset($said[$id])) {
                continue;
            }
            if ($terms !== [] && $fit === count($terms)) {
                $score += self::ALL_WORDS;
            }
            if (isset($said[$id])) {
                $score += self::SAID;
            }
            foreach ((array) ($def['launch'] ?? []) as $l) {
                if (is_array($l) && in_array($l['surface'] ?? null, $places, true)) {
                    $score += self::PLACE;
                    break;
                }
            }
            $mine = array_intersect((array) ($def['audience'] ?? []), $roles) !== [];
            if ($mine) {
                $score += self::MINE;
            }
            $out[] = self::result($def, $score, $mine);
        }
        usort($out, fn ($a, $b) => [$b['score'], $a['minutes'] ?? 0, $a['id']] <=> [$a['score'], $b['minutes'] ?? 0, $b['id']]);

        return array_slice($out, 0, self::MAX);
    }

    /**
     * The best score of one word against a guide's names and its learn line.
     *
     * @param  list<string>  $names  the words of the names and keywords
     * @param  list<string>  $text  the words of the learn line
     */
    public static function termScore(string $term, array $names, array $text): int
    {
        if ($term === '') {
            return 0;
        }
        if (in_array($term, $names, true)) {
            return self::NAME_WORD;
        }
        $long = mb_strlen($term) >= 3;
        if ($long && self::starts($term, $names)) {
            return self::NAME_START;
        }
        if (in_array($term, $text, true) || ($long && self::starts($term, $text))) {
            return self::TEXT_WORD;
        }

        return 0;
    }

    /** @param list<string> $words */
    private static function starts(string $term, array $words): bool
    {
        foreach ($words as $w) {
            if (str_starts_with($w, $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of a guide: its names and keywords, and its learn line, in the person's language
     * and in English.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function fields(string $id, array $def): array
    {
        $names = FlowMatch::names($id, $def, $this->words);
        // Wave R: the keywords of the person's language (FlowMatch::listed), else the keywords of the guide file.
        foreach (FlowMatch::listed($id, $def, 'keywords', $this->words) as $k) {
            $names[] = SpokenAnswers::norm($k);
        }
        $locale = (string) app()->getLocale();
        $learn = [];
        if (is_string($def['learn'] ?? null)) {
            $learn[] = $this->words->t($def, $def['learn']);
            if ($locale !== 'en') {
                $learn[] = $this->words->t($def, $def['learn'], [], 'en');
            }
        }
        if ($locale !== 'en' && is_string($def['title'] ?? null)) {
            $names[] = SpokenAnswers::norm($this->words->t($def, $def['title'], [], 'en'));
        }
        if ($locale !== 'en') {
            // Wave R: English words find a guide in every language, so the English lists of the guide file stay read.
            foreach (array_merge((array) ($def['spoken_names'] ?? []), (array) ($def['keywords'] ?? [])) as $k) {
                $names[] = SpokenAnswers::norm((string) $k);
            }
        }
        $nameWords = [];
        foreach ($names as $n) {
            array_push($nameWords, ...FlowMatch::words($n), ...FlowMatch::words($n, true));
        }
        $textWords = [];
        foreach ($learn as $l) {
            array_push($textWords, ...FlowMatch::words(SpokenLexicon::plain($l)));
        }

        return [array_values(array_unique($nameWords)), array_values(array_unique($textWords))];
    }

    /** One result: the flow file's own data, no row of any person. */
    public static function result(array $def, int $score, bool $mine): array
    {
        $id = (string) $def['id'];
        $modes = (array) ($def['modes'] ?? ['real']);

        return [
            'id' => $id,
            'catalogue' => (string) $def['catalogue'],
            'title' => (string) $def['title'],
            'learn' => is_string($def['learn'] ?? null) ? $def['learn'] : null,
            'minutes' => is_int($def['minutes'] ?? null) ? $def['minutes'] : null,
            'group' => is_string($def['group'] ?? null) ? $def['group'] : 'everyone',
            'mine' => $mine,
            'starter' => ($def['starter'] ?? false) === true,
            'score' => $score,
            'real' => in_array('real', $modes, true),
            'practice' => in_array('practice', $modes, true),
            'href' => '/flows/'.$id,
            'practice_href' => '/flows/'.$id.'?mode=practice',
        ];
    }

    /** @return list<string> */
    private function roles(User $user): array
    {
        try {
            return app(OfferFacts::class)->roles($user);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }
}
