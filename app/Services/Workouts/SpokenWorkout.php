<?php

namespace App\Services\Workouts;

/**
 * Lane workout-mode (W-0629): the spoken words of a live workout.
 *
 * "done", "next" and "pause" (and a few words of the same kind) act only while the speaker has a
 * live workout, and only on the speaker's own workout. With no live workout this class returns
 * null, so the same words go on to the commands that took them before (the player, for example).
 * "resume" acts only while the workout is paused; otherwise it goes on as well.
 *
 * Nothing the person said is kept. The step is written to the workout like a press on a screen.
 */
class SpokenWorkout
{
    public function __construct(private readonly WorkoutLive $live) {}

    /**
     * What to say back, or null when these words are not for a live workout of this person.
     * $t is lower case with no punctuation, as VoiceCommands gives it.
     */
    public function handle(string $uid, string $t): ?string
    {
        $act = self::act($t);
        if ($act === null) {
            return null;
        }
        $row = $this->live->liveRow($uid);
        if ($row === null) {
            return null;
        }
        if ($act === 'resume' && $row->paused_at === null) {
            return null;
        }
        $out = $this->live->act($uid, $act);

        return $out['error'] ?? $out['said'];
    }

    /** The workout step these words name, or null. */
    public static function act(string $t): ?string
    {
        $t = trim((string) preg_replace('/^(?:hey |ok |okay )/', '', trim($t)));

        return match (true) {
            (bool) preg_match('/^(?:done|set done|im done|i am done|finished|finished (?:the |that |this )?set|done with (?:the |that |this )?set)$/', $t) => 'done',
            (bool) preg_match('/^(?:next|next one|next exercise|skip|skip it|skip this|skip this one|skip (?:this|the) exercise)$/', $t) => 'next',
            (bool) preg_match('/^(?:pause|pause (?:the |my )?workout)$/', $t) => 'pause',
            (bool) preg_match('/^(?:resume|continue|unpause|go on|(?:resume|continue) (?:the |my )?workout)$/', $t) => 'resume',
            (bool) preg_match('/^(?:previous exercise|back one exercise|go back one exercise)$/', $t) => 'back',
            (bool) preg_match('/^(?:end|finish|stop) (?:the |my )?workout$/', $t) => 'end',
            default => null,
        };
    }
}
