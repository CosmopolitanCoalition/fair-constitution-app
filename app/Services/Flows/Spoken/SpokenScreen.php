<?php

namespace App\Services\Flows\Spoken;

/**
 * Lane F29-W1: THE SPOKEN CONTRACT of an `own` step.
 *
 * An `own` step shows its own screen (resources/js/Pages/Flows/screens). A person with no screen
 * cannot use it. So every `own` step of a flow on the flow page names one of two things in its
 * flow file (the linter checks it, FlowValidator and definition.js):
 *
 *   "spoken": "screen"          the step needs a screen. The spoken runner says so in plain words
 *                               and opens the flow on the person's paired screen.
 *   "spoken": "<contract id>"   the server side of the screen implements this interface. The id is
 *                               a key of SpokenScreens::MAP.
 *
 * A contract does by voice what its screen does by touch, with the same read service, the same
 * catalogue keys and the same answer in the run:
 *
 *   ask(step)        the lines to say for the step and the kind of answer wanted. It may also
 *                    give the answer the screen keeps the moment it shows (the race it found).
 *   hear(step, said) reads one spoken answer. It gives the lines to say back and what changes.
 *
 * ask() answers:  say     list<string>  the lines after the step's caption
 *                 wants   'next' | 'names' | 'option' | 'yes' | 'text'
 *                 screen  bool          this run of the step needs a screen after all (a search
 *                                       over the real map): the runner opens the flow there
 *                 answer  array|null    kept as the step's answer now (as the screen's flow.answer)
 *                 sealed  bool          the next spoken answer is a sealed value (a ballot's order)
 * hear() answers: say     list<string>
 *                 screen  bool          as ask(): the runner opens the flow on a screen
 *                 answer  array|null    kept as the step's answer
 *                 pending array|null    what waits for the next turn (an order read back); it
 *                                       travels in the closed token (SpokenCarry), never in a table
 *                 hold    array|null    sealed values for a later act, by sealed key; they travel
 *                                       in the closed token only and go to the act request once
 *                 hold_say list<string> the lines that read the held values back before that act
 *                 wants   string        the kind of answer wanted next, when the step is not done
 *                 next    bool          the step is done: go on
 *                 sealed  bool          the next spoken answer is a sealed value
 *                 private bool          the lines hold a sealed value: said aloud, shown nowhere
 *
 * The runner owns the control words (next, back, repeat, stop), the position and every write. A
 * contract writes nothing itself.
 */
interface SpokenScreen
{
    /** @return array{say: list<string>, wants: string, answer?: ?array, sealed?: bool, private?: bool} */
    public function ask(SpokenStep $step): array;

    /** @return array{say: list<string>, answer?: ?array, pending?: ?array, hold?: ?array, next?: bool, sealed?: bool, private?: bool} */
    public function hear(SpokenStep $step, string $said): array;
}
