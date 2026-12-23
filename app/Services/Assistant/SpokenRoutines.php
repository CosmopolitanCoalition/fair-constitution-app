<?php

namespace App\Services\Assistant;

use App\Services\Routines\Routines;
use Illuminate\Database\QueryException;

/**
 * Spoken routine commands: "run my morning routine", "what are my routines", and the words a person
 * mapped to a routine, such as "good morning". Only the speaker's own routines are looked at.
 */
class SpokenRoutines
{
    public function __construct(private readonly Routines $routines) {}

    /** What to say back, or null when the words do not ask for a routine by name. $t is lower case with no punctuation. */
    public function handle(string $uid, string $t, string $tz): ?string
    {
        if (preg_match('/^(?:what are|list|read|read me|tell me) my routines$|^what routines do i have$/', $t)) {
            $names = $this->routines->names($uid);

            return $names === [] ? __('You have no routines. You can make one on the Routines page.') : __('Your routines are: :names.', ['names' => implode(', ', $names)]);
        }
        if (! preg_match('/^(?:run|start|do|play|begin) (?:my |the )?(.+?) routine$/', $t, $m) && ! preg_match('/^(?:run|start|begin) (?:my |the )?routine (.+)$/', $t, $m)) {
            return null;
        }
        $r = $this->routines->byName($uid, $m[1]);
        if (! $r) {
            return __('You have no routine called :value. You can make one on the Routines page.', ['value' => $m[1]]);
        }

        return $this->routines->run($uid, (string) $r->id, 'voice', $tz) ?? __('That routine is gone.');
    }

    /**
     * The words a person mapped to a routine, said alone. Asked last, after every built-in command,
     * so a mapped phrase never takes the place of one. Null when no routine starts with these words.
     */
    public function phrase(string $uid, string $t, string $tz): ?string
    {
        try {
            $r = $this->routines->byPhrase($uid, $t);
        } catch (QueryException) {
            // A node that has not made the routines table yet has no routines.
            return null;
        }

        if ($r) {
            return $this->routines->run($uid, (string) $r->id, 'voice', $tz);
        }
        // Work row W-0525: a published drafted tool of the person starts its routine with its own phrases.
        // A tool that is drafted, waits for the owner's approval or was withdrawn starts nothing.
        $routineId = rescue(fn () => app(ToolDrafts::class)->match($uid, $t), null, false);

        return $routineId !== null ? $this->routines->run($uid, $routineId, 'voice', $tz) : null;
    }
}
