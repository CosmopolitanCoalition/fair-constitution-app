<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\Cache;

/**
 * Lane layouts-undo (W-0734, W-0735) - the spoken words for screen layouts, "back" and "undo that".
 *
 *   "quad layout", "split screen", "six screens"     change the layout of this display
 *   "put the calendar on screen 2"                    fills tile 2 with a page, a connected service or the assistant
 *   "close screen 2"                                  closes tile 2; the other tiles move up
 *   "focus screen 3"                                  moves the focus and the TV remote to tile 3
 *   "previous layout", or "back" soon after a change  returns to the layout before the last change
 *   "undo that"                                       sets back the last device, media or mode action
 *
 * VoiceCommands calls handle() first. Every other command runs inside around(), which records the
 * state a device, media or mode command replaces (SpokenUndo) when the command says it was done.
 *
 * The display is the one the words came from, named by DisplayKey: the screen behind the voice key of
 * the room loop, or the browser session. A voice key with no layout of its own uses the layout the
 * person changed last.
 */
class SpokenLayouts
{
    public function __construct(private readonly DisplayActs $acts, private readonly UndoActions $undo, private readonly SpokenUndo $states) {}

    /**
     * What to say back, or null when the words are not a layout, "back" or "undo" command.
     * $t is lower case with no punctuation, as VoiceCommands gives it.
     * Lane voice-join: the words are read by DisplayActs::words and the acts run in DisplayActs, the
     * same methods the assistant tools of the typed and the model path call.
     */
    public function handle(string $userId, string $t): ?string
    {
        if (UndoActions::replaying()) {
            return null;
        }
        if (self::replyWaits($userId)) {
            return null;
        }
        // "Back" alone returns to the earlier layout only soon after a layout change. Otherwise it goes back a page, as before.
        if (\App\Services\Assistant\Voice\CommandWords::current()->is('nav_back', $t)) {
            $since = $this->acts->sinceLayoutChange($userId);

            return $since !== null && $since <= UndoActions::window() ? ($this->acts->back($userId) ?? '') : null;
        }
        if (($n = DisplayActs::focusWords($t)) !== null) {
            return $this->acts->focus($userId, $n) ?? '';
        }
        $call = DisplayActs::words($t);
        // A mode is changed by ModeVoice before the spoken commands run. Words that name no mode go on.
        if ($call === null || $call[0] === DisplayActs::MODE) {
            return null;
        }
        [$tool, $args] = $call;

        return match ($tool) {
            DisplayActs::UNDO => $this->acts->undo($userId),
            DisplayActs::BACK => $this->acts->back($userId) ?? __('The earlier layout is back.'),
            DisplayActs::LAYOUT => $this->acts->setLayout($userId, (string) $args['layout']) ?? '',
            DisplayActs::PLACE => $this->acts->place($userId, (int) $args['tile'], (string) $args['what']) ?? '',
            DisplayActs::CLOSE => $this->acts->close($userId, (int) $args['tile']) ?? '',
            default => null,
        };
    }

    /**
     * Runs one spoken command and records the state it replaced, when it is a device, media or mode
     * action that was done. Words said while undo sets a state back are not recorded.
     *
     * @param  callable(): ?string  $command
     */
    public function around(string $userId, string $t, callable $command): ?string
    {
        if (UndoActions::replaying() || ! $this->undo->ready() || self::replyWaits($userId)) {
            return $command();
        }
        $before = rescue(fn () => $this->states->before($userId, $t), null, false);
        $said = $command();
        if ($before !== null && $said !== null) {
            $reversible = $before['prior'] !== null && $before['inverse'] !== null && $before['kind'] !== 'message';
            // A reversible action is kept only when its answer says it was done. Any other action that answered is kept
            // as one that cannot be undone, so undo never reaches past it.
            if (! $reversible || SpokenUndo::succeeded($t, $said)) {
                rescue(fn () => $this->undo->record($userId, $this->acts->undoKey(), $before['kind'], $t, $before['prior'], $before['inverse']), null, false);
            }
        }

        return $said;
    }

    /** True when a mail reply waits for its words. It takes whatever is said next (VoiceCommands::mail), so those words are the reply. */
    private static function replyWaits(string $userId): bool
    {
        $draft = Cache::get('jarvis:reply:'.$userId);

        return is_array($draft) && array_key_exists('body', $draft) && $draft['body'] === null;
    }

    /** The cache key the screens page sets each time it reads its layout. */
    public static function seenKey(string $userId, string $displayKey): string
    {
        return 'lay:seen:'.$userId.':'.$displayKey;
    }
}
