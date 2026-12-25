<?php

namespace App\Services\Flows\Find;

use App\Services\Assistant\Voice\CommandWords;
use App\Services\Flows\Spoken\SpokenAnswers;
use App\Services\Flows\Spoken\SpokenScript;
use App\Services\Flows\Spoken\SpokenWords;

/**
 * Lane GF13: the ONE owner of matching words to a guided flow. Two callers read it:
 *
 *   the spoken path   SpokenIntents::resolve and ::names (the voice loop, "practice a chamber vote")
 *   the finder        FlowFind (the Learn menu, the Learn page, typed words)
 *
 * So "how do I sign a petition" typed and said reach the same guide. The rules of the spoken path
 * moved here unchanged (lane F29-W1): a flow is named by the words of its id, its title, the labels
 * of its launch cards and its spoken_names. A name that fits one flow is that flow; a name that fits
 * several is "many"; a name that fits none is not a guess.
 *
 * The finder adds a ranking on top (FlowFind). It reads the same words through words() and names().
 */
final class FlowMatch
{
    /**
     * The flows a said name fits.
     *
     * @param  array<string, array>  $defs  the flows, by id
     * @param  bool  $exact  only a whole name counts (the loose words)
     * @return array{0: 'one'|'none'|'many', 1: list<string>} the ids that fit
     */
    public static function resolve(string $name, array $defs, SpokenWords $words, bool $exact = false): array
    {
        $t = CommandWords::for(null, $words)->withoutLead('guide_lead', SpokenAnswers::norm($name));
        if ($t === '') {
            return ['none', []];
        }
        $names = [];
        foreach ($defs as $id => $def) {
            $names[$id] = self::names((string) $id, $def, $words);
        }
        // The whole name.
        $hit = array_keys(array_filter($names, fn ($list) => in_array($t, $list, true)));
        if (count($hit) === 1) {
            return ['one', array_map('strval', $hit)];
        }
        if (count($hit) > 1) {
            return ['many', array_map('strval', $hit)];
        }
        if ($exact) {
            // Loose words ("help me ...") name a guide only by a whole name: "help me with my calendar" is not a guide.
            return ['none', []];
        }
        // Every word of the name that carries meaning is a word of the flow's names. First the words as
        // they were said; when that fits no flow, "adding" is read as "add".
        foreach ([false, true] as $ing) {
            $said = self::words($t, $ing);
            if ($said === []) {
                return ['none', []];
            }
            $hit = [];
            foreach ($names as $id => $list) {
                if (array_diff($said, self::words(implode(' ', $list))) === []) {
                    $hit[] = (string) $id;
                }
            }
            if ($hit !== []) {
                return count($hit) === 1 ? ['one', $hit] : ['many', $hit];
            }
        }

        return ['none', []];
    }

    /**
     * Every name a flow answers to, as said words: the words of its id, its title, the labels of its
     * launch cards and its spoken_names. The voice loop reads them (GET /api/v1/assistant/flows).
     *
     * @return list<string>
     */
    public static function names(string $id, array $def, SpokenWords $words): array
    {
        $list = [str_replace('-', ' ', $id), $words->t($def, $def['title'] ?? null)];
        foreach ((array) ($def['launch'] ?? []) as $l) {
            $list[] = $words->t($def, is_array($l) ? ($l['label'] ?? null) : null);
        }
        foreach (self::listed($id, $def, 'names', $words) as $n) {
            $list[] = $n;
        }

        return array_values(array_unique(array_filter(array_map(fn ($n) => SpokenAnswers::norm((string) $n), $list))));
    }

    /**
     * Wave R: a word list of a guide in the language of the request. $kind is "names" (the names a
     * person says for the guide, `spoken_names` of its file) or "keywords" (the words the finder
     * reads, `keywords` of its file). English reads the guide file. Another language reads its own
     * list spoken_words_<kind>_<id> of the catalogue c_spoken (CommandWords) when it holds one, and
     * the guide file when it does not. The English catalogue holds a copy of the lists of the guide
     * files for the translation run (scripts/i18n/spoken_lists.mjs writes it).
     *
     * @return list<string>
     */
    public static function listed(string $id, array $def, string $kind, SpokenWords $words): array
    {
        $lists = CommandWords::for(null, $words);
        $list = $kind.'_'.str_replace('-', '_', $id);
        if ($lists->locale !== 'en' && $lists->owns($list)) {
            return $lists->words($list);
        }

        return array_values(array_map('strval', (array) ($def[$kind === 'names' ? 'spoken_names' : 'keywords'] ?? [])));
    }

    /**
     * The words that carry meaning, each once. A plural reads as its singular. With $ing, "adding"
     * reads as "add".
     *
     * @return list<string>
     */
    public static function words(string $norm, bool $ing = false): array
    {
        $out = [];
        // Words of a name that tell no flow from another, in the person's language and in English: the id of a flow is English.
        $small = array_flip(array_merge(CommandWords::current()->words('guide_small'), CommandWords::for('en')->words('guide_small')));
        // A script with no spaces: the small words go out where they stand, and the rest gives its pairs of letters.
        if (SpokenScript::unspaced($norm)) {
            $cut = array_filter(array_map('strval', array_keys($small)), [SpokenScript::class, 'unspaced']);
            usort($cut, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $norm = $cut === [] ? $norm : (string) preg_replace('/'.implode('|', array_map(fn ($x) => preg_quote($x, '/'), $cut)).'/u', ' ', $norm);
        }
        foreach (SpokenScript::pieces($norm) as $w) {
            if ($w === '' || isset($small[$w])) {
                continue;
            }
            if ($ing && preg_match('/^[a-z]{3,}ing$/', $w)) {
                $w = substr($w, 0, -3);
            }
            $out[] = mb_strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w;
        }

        return array_values(array_unique($out));
    }
}
