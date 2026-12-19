<?php

namespace App\Services\Flows\Spoken;

use App\Services\Flows\FlowRuns;

/**
 * Lane F29-W1: the words that open a guided flow by voice. No model.
 *
 *   list     "what can I practice", "what can I learn", "list the guides"
 *   resume   "continue the guide", "resume the practice"
 *   start    "practice a chamber vote", "teach me to vote", "learn to add a task"  (practice)
 *            "start the hearing guide", "guide me through a chamber vote"          (real)
 *   loose    "how do I pair a screen", "help me make a routine"                    (practice)
 *            words a person also says for other things: they open a guide only when the name
 *            after them is the name of a guide; else the words go to the assistant
 *
 * The room voice loop holds the same patterns (voice-assistant/statecraft_voice/flows.py), so it
 * knows which words to send here. This class decides; the loop only routes. For the loose words the
 * loop reads the names of the guides from GET /api/v1/assistant/flows (names()), so a new flow file
 * with its spoken_names needs no change in the loop.
 *
 * A flow is named by its title, by the words of its id ("chamber vote"), by the label of a launch
 * card, or by a name its file lists under `spoken_names`. A name that fits one flow opens it. A
 * name that fits several is asked back as a list. A name that fits none is not a guess.
 */
final class SpokenIntents
{
    private const LIST = '/^(what can i (practice|practise|learn|try|rehearse)( here| now)?|what (guides|lessons|practices) (are there|do you have|can i (do|start|try))|(list|name|tell me|read me) (the |my |all the )?(guides|lessons|practices)|which (guides|lessons|practices) (are there|do you have)|what can you teach me)$/';

    private const RESUME = '/^((continue|resume|go on with|carry on with|back to|pick up|open) (the |my )?(guide|practice|practise|lesson)( again)?|(continue|resume) where i (was|left off|stopped))$/';

    /** @var list<array{0: string, 1: string}> a pattern whose first group is the name, and the run mode */
    private const START = [
        ['/^(?:lets |let us |i want to |i would like to |can i |help me )?(?:practice|practise|rehearse)(?: how to| to| how i)? (.+)$/', 'practice'],
        ['/^(?:teach me|show me how|learn|i want to learn|let me learn)(?: how)?(?: to)? (.+)$/', 'practice'],
        ['/^(?:start|open|begin|run|do) (?:the |a |an |my )?(.+?) (?:practice|practise|lesson)$/', 'practice'],
        ['/^(?:start|open|begin|run) (?:the |a |an |my )?(?:practice|practise|lesson) (?:for|of|on|to) (.+)$/', 'practice'],
        ['/^(?:start|open|begin|run) (?:the |a |an |my )?(.+?) (?:guide|flow)$/', 'real'],
        ['/^(?:start|open|begin|run) (?:the |a |an |my )?guide (?:for|to|on|of) (.+)$/', 'real'],
        ['/^(?:guide|walk|take) me through (.+)$/', 'real'],
    ];

    /** @var list<array{0: string, 1: string}> loose words: a start only when the name is the name of a guide */
    private const LOOSE = [
        ['/^(?:how do i|how can i|how would i|how to) (.+)$/', 'practice'],
        ['/^(?:help me|can you help me|please help me)(?: to)? (.+)$/', 'practice'],
    ];

    /** Words of a name that tell no flow from another. */
    private const SMALL = ['a', 'an', 'the', 'my', 'your', 'to', 'in', 'of', 'for', 'and', 'with', 'how', 'it', 'on', 'by', 'sample', 'guide', 'practice', 'practise', 'lesson'];

    /**
     * The intent of words said outside a flow, or null.
     *
     * @return array{kind: 'list'|'resume'|'start', name?: string, mode?: string, loose?: bool}|null
     */
    public static function parse(string $said): ?array
    {
        $t = SpokenAnswers::norm($said);
        if (preg_match(self::LIST, $t)) {
            return ['kind' => 'list'];
        }
        if (preg_match(self::RESUME, $t)) {
            return ['kind' => 'resume'];
        }
        foreach (self::START as [$pattern, $mode]) {
            if (preg_match($pattern, $t, $m) && trim($m[1]) !== '') {
                return ['kind' => 'start', 'name' => trim($m[1]), 'mode' => $mode];
            }
        }
        foreach (self::LOOSE as [$pattern, $mode]) {
            if (preg_match($pattern, $t, $m) && trim($m[1]) !== '') {
                return ['kind' => 'start', 'name' => trim($m[1]), 'mode' => $mode, 'loose' => true];
            }
        }

        return null;
    }

    /** True for a flow a person may run by voice: a flow of the flow page, held by a person. */
    public static function spoken(array $def): bool
    {
        return ($def['runs'] ?? FlowRuns::TABLE) === FlowRuns::TABLE && in_array('person', (array) ($def['holders'] ?? []), true);
    }

    /**
     * The flows a said name fits.
     *
     * @param  array<string, array>  $defs  the flows, by id
     * @param  bool  $exact  only a whole name counts (the loose words)
     * @return array{0: 'one'|'none'|'many', 1: list<string>} the ids that fit
     */
    public static function resolve(string $name, array $defs, SpokenWords $words, bool $exact = false): array
    {
        $t = trim((string) preg_replace('/^(a|an|the|my|how to|to) /', '', SpokenAnswers::norm($name)));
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
        foreach ((array) ($def['spoken_names'] ?? []) as $n) {
            $list[] = (string) $n;
        }

        return array_values(array_unique(array_filter(array_map(fn ($n) => SpokenAnswers::norm((string) $n), $list))));
    }

    /**
     * The words that carry meaning, each once. A plural reads as its singular.
     *
     * @return list<string>
     */
    private static function words(string $norm, bool $ing = false): array
    {
        $out = [];
        foreach (explode(' ', $norm) as $w) {
            if ($w === '' || in_array($w, self::SMALL, true)) {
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
