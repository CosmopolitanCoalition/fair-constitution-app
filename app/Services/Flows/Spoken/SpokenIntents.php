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
 *
 * The room voice loop holds the same patterns (voice-assistant/statecraft_voice/flows.py), so it
 * knows which words to send here. This class decides; the loop only routes.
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

    /** Words of a name that tell no flow from another. */
    private const SMALL = ['a', 'an', 'the', 'my', 'your', 'to', 'in', 'of', 'for', 'and', 'with', 'how', 'it', 'on', 'by', 'sample', 'guide', 'practice', 'practise', 'lesson'];

    /**
     * The intent of words said outside a flow, or null.
     *
     * @return array{kind: 'list'|'resume'|'start', name?: string, mode?: string}|null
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
     * @return array{0: 'one'|'none'|'many', 1: list<string>} the ids that fit
     */
    public static function resolve(string $name, array $defs, SpokenWords $words): array
    {
        $t = trim((string) preg_replace('/^(a|an|the|my|how to|to) /', '', SpokenAnswers::norm($name)));
        if ($t === '') {
            return ['none', []];
        }
        $names = [];
        foreach ($defs as $id => $def) {
            $list = [str_replace('-', ' ', (string) $id), $words->t($def, $def['title'] ?? null)];
            foreach ((array) ($def['launch'] ?? []) as $l) {
                $list[] = $words->t($def, is_array($l) ? ($l['label'] ?? null) : null);
            }
            foreach ((array) ($def['spoken_names'] ?? []) as $n) {
                $list[] = (string) $n;
            }
            $names[$id] = array_values(array_unique(array_filter(array_map(fn ($n) => SpokenAnswers::norm((string) $n), $list))));
        }
        // The whole name.
        $hit = array_keys(array_filter($names, fn ($list) => in_array($t, $list, true)));
        if (count($hit) === 1) {
            return ['one', array_map('strval', $hit)];
        }
        if (count($hit) > 1) {
            return ['many', array_map('strval', $hit)];
        }
        // Every word of the name that carries meaning is a word of the flow's names.
        $said = self::words($t);
        if ($said === []) {
            return ['none', []];
        }
        $hit = [];
        foreach ($names as $id => $list) {
            if (array_diff($said, self::words(implode(' ', $list))) === []) {
                $hit[] = (string) $id;
            }
        }

        return count($hit) === 1 ? ['one', $hit] : ($hit === [] ? ['none', []] : ['many', $hit]);
    }

    /** @return list<string> */
    private static function words(string $norm): array
    {
        $out = [];
        foreach (explode(' ', $norm) as $w) {
            if ($w === '' || in_array($w, self::SMALL, true)) {
                continue;
            }
            $out[] = self::stem($w);
        }

        return array_values(array_unique($out));
    }

    /** One form for "add" and "adding", "task" and "tasks", "vote" and "voting". Both sides of a match are read this way. */
    private static function stem(string $w): string
    {
        if (preg_match('/[^a-z]/', $w)) {
            return $w;
        }
        if (strlen($w) > 5 && str_ends_with($w, 'ing')) {
            $w = substr($w, 0, -3);
        } elseif (strlen($w) > 3 && str_ends_with($w, 's') && ! str_ends_with($w, 'ss')) {
            $w = substr($w, 0, -1);
        }

        return strlen($w) > 3 && str_ends_with($w, 'e') ? substr($w, 0, -1) : $w;
    }
}
