<?php

namespace App\Services\Workouts;

/**
 * Lane workout-mode (W-0629): the spoken words of a live workout.
 *
 * "done", "next" and "pause" (and a few words of the same kind) act only while the speaker has a
 * live workout, and only on the speaker's own workout. With no live workout this class returns
 * null, so the same words go on to the commands that took them before (the player, for example).
 * "resume" acts only while the workout is paused; otherwise it goes on as well.
 * "go" and "start" act only on a timed step that waits for its start (workout routines).
 *
 * During a live workout "done", "next" and "pause" need no wake word (wakeless()). The room voice
 * loop reads live() to know when to hear them. With no live workout words without the wake word
 * do nothing.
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
        // "go" and "start" act only on a timed step that waits for its start. Otherwise the words go on.
        if ($act === 'start' && ! $this->live->waitsForStart($uid)) {
            return null;
        }
        $out = $this->live->act($uid, $act);

        return $out['error'] ?? $out['said'];
    }

    /** The steps that need no wake word while the speaker has a live workout (W-0629). "back" and "end" keep the wake word. */
    public const WAKELESS = ['done', 'next', 'pause', 'resume'];

    /**
     * One short word alone is hard for speech to text. Measured on a box on 2026-12-23: one of two spoken
     * samples of "Pause" was written down as "Pulse", "Paul's" or "Poles" (8 of 8), the other was right (8 of 8);
     * "Done" and "Next" were right. Words without the wake word
     * that are only one of these words count as the step they sound like. The list is read in wakeless() only,
     * so it acts only during the speaker's own live workout. The room voice loop holds the same list (workout.py).
     */
    public const SOUNDS_LIKE = ['pulse' => 'pause', 'pauls' => 'pause', 'poles' => 'pause', 'paws' => 'pause', 'pours' => 'pause',
        'pores' => 'pause', 'polls' => 'pause', 'pose' => 'pause', 'paused' => 'pause'];

    /**
     * Words that came without the wake word. During the speaker's own live workout "done", "next"
     * and "pause" act, and "resume" acts on a paused workout. Returns what to say back. Null when
     * the words name no such step or the speaker has no live workout: the words are then ignored
     * by the caller, so with no workout the same words do nothing.
     */
    public function wakeless(string $uid, string $words): ?string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(str_replace("'", '', $words)))));
        $t = self::SOUNDS_LIKE[$t] ?? $t;
        if ($t === '' || ! in_array(self::act($t), self::WAKELESS, true)) {
            return null;
        }

        return $this->handle($uid, $t);
    }

    /** True while this person has a live workout. The room voice loop asks, so it knows when to hear the workout words. */
    public function live(string $uid): bool
    {
        return $this->live->liveRow($uid) !== null;
    }

    /** The workout step these words name, or null. */
    public static function act(string $t): ?string
    {
        $t = trim((string) preg_replace('/^(?:hey |ok |okay )/', '', trim($t)));

        return match (true) {
            (bool) preg_match('/^(?:done|set done|im done|i am done|finished|finished (?:the |that |this )?set|done with (?:the |that |this )?set)$/', $t) => 'done',
            (bool) preg_match('/^(?:go|start|begin|start (?:the |this |that )?(?:set|step|exercise|interval|timer))$/', $t) => 'start',
            (bool) preg_match('/^(?:next|next one|next exercise|skip|skip it|skip this|skip this one|skip (?:this|the) exercise)$/', $t) => 'next',
            (bool) preg_match('/^(?:pause|pause (?:the |my )?workout)$/', $t) => 'pause',
            (bool) preg_match('/^(?:resume|continue|unpause|go on|(?:resume|continue) (?:the |my )?workout)$/', $t) => 'resume',
            (bool) preg_match('/^(?:previous exercise|back one exercise|go back one exercise)$/', $t) => 'back',
            (bool) preg_match('/^(?:end|finish|stop) (?:the |my )?workout$/', $t) => 'end',
            default => null,
        };
    }
}
