<?php

namespace App\Services\Flows\Spoken;

use App\Services\Flows\Find\FlowMatch;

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
 * The room voice loop reads the same lists (voice-assistant/statecraft_voice/flows.py), so it
 * knows which words to send here. This class decides; the loop only routes. For the loose words the
 * loop reads the names of the guides from GET /api/v1/assistant/flows (names()), so a new flow file
 * with its spoken_names needs no change in the loop.
 *
 *   act      "I want to vote", "vote on the referendum", "endorse a candidate"      (real)
 *            a free sentence that asks for a civic act opens the guide of that act (lane N1). The
 *            guide is the page of the act read aloud: it takes the choice, reads it back in
 *            private and files it once on a spoken yes.
 *
 * A flow is named by its title, by the words of its id ("chamber vote"), by the label of a launch
 * card, or by a name its file lists under `spoken_names`. A name that fits one flow opens it. A
 * name that fits several is asked back as a list. A name that fits none is not a guess.
 */
final class SpokenIntents
{
    /*
     * Lane F29-W4: the words that open a flow are the lists of the person's language in the
     * catalogue (SpokenLexicon: list, resume, start_practice, start_real, loose). The room voice
     * loop reads the same lists from GET /api/v1/assistant/flows.
     */

    /**
     * The intent of words said outside a flow, or null.
     *
     * @return array{kind: 'list'|'resume'|'start'|'act'|'ballot', name?: string, mode?: string, loose?: bool, flow?: string, word?: string}|null
     */
    public static function parse(string $said): ?array
    {
        $t = SpokenAnswers::norm($said);
        $words = SpokenLexicon::current()->intents();
        if (preg_match('/'.$words['list'].'/u', $t)) {
            return ['kind' => 'list'];
        }
        if (preg_match('/'.$words['resume'].'/u', $t)) {
            return ['kind' => 'resume'];
        }
        foreach ($words['start'] as [$pattern, $mode]) {
            if (preg_match('/'.$pattern.'/u', $t, $m) && trim($m[1]) !== '') {
                return ['kind' => 'start', 'name' => trim($m[1]), 'mode' => $mode];
            }
        }
        foreach ($words['loose'] as [$pattern, $mode]) {
            if (preg_match('/'.$pattern.'/u', $t, $m) && trim($m[1]) !== '') {
                return ['kind' => 'start', 'name' => trim($m[1]), 'mode' => $mode, 'loose' => true];
            }
        }
        // Lane N1: a free sentence that asks for a civic act ("I want to vote") opens the guide of that act for real.
        foreach (SpokenLexicon::current()->acts() as $flow => $pattern) {
            if (preg_match('/'.$pattern.'/u', $t)) {
                return ['kind' => 'act', 'flow' => $flow, 'mode' => 'real'];
            }
        }
        // Lane V1 (W-0962): the words of a ballot said outside the guide ("rank Maria first", "read my ballot").
        // They open the ballot guide at its ranking step, so the order is said in a sealed turn.
        if (($ballot = SpokenLexicon::current()->ballot($t)) !== null) {
            return ['kind' => 'ballot', 'word' => $ballot['kind'], 'flow' => SpokenLexicon::ACTS['ballot'], 'mode' => 'real'];
        }

        return null;
    }

    /** True for a flow a person may run by voice: a flow held by a person. */
    public static function spoken(array $def): bool
    {
        return in_array('person', (array) ($def['holders'] ?? []), true);
    }

    /**
     * The flows a said name fits. Lane GF13: the one owner of the matching is Find\FlowMatch; the
     * finder of typed words reads the same owner, so typed and said words reach the same guide.
     *
     * @param  array<string, array>  $defs  the flows, by id
     * @param  bool  $exact  only a whole name counts (the loose words)
     * @return array{0: 'one'|'none'|'many', 1: list<string>} the ids that fit
     */
    public static function resolve(string $name, array $defs, SpokenWords $words, bool $exact = false): array
    {
        return FlowMatch::resolve($name, $defs, $words, $exact);
    }

    /**
     * Every name a flow answers to, as said words (Find\FlowMatch::names). The voice loop reads
     * them (GET /api/v1/assistant/flows).
     *
     * @return list<string>
     */
    public static function names(string $id, array $def, SpokenWords $words): array
    {
        return FlowMatch::names($id, $def, $words);
    }
}
