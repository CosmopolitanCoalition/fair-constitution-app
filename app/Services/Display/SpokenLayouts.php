<?php

namespace App\Services\Display;

use App\Services\Assistant\VoiceCommands;
use App\Support\DisplaySession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
 * The display is the one the words came from: the voice key of the room loop, or the browser session.
 * A voice key with no layout of its own uses the layout the person changed last.
 */
class SpokenLayouts
{
    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8,
        'first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'to' => 2, 'too' => 2, 'for' => 4];

    private const LAYOUT_WORDS = [
        'single' => 'single', 'one' => 'single',
        'split' => 'split', 'side by side' => 'split', 'two' => 'split', 'dual' => 'split',
        'vertical split' => 'vsplit', 'split vertical' => 'vsplit', 'top and bottom' => 'vsplit', 'stacked' => 'vsplit',
        'three' => 'three', 'triple' => 'three',
        'quad' => 'quad', 'four' => 'quad',
        'six' => 'six', 'eight' => 'eight',
    ];

    public function __construct(private readonly ScreenLayouts $layouts, private readonly UndoActions $undo, private readonly SpokenUndo $states) {}

    /**
     * What to say back, or null when the words are not a layout, "back" or "undo" command.
     * $t is lower case with no punctuation, as VoiceCommands gives it.
     */
    public function handle(string $userId, string $t): ?string
    {
        if (UndoActions::replaying()) {
            return null;
        }
        if (self::replyWaits($userId)) {
            return null;
        }
        if (preg_match('/^(?:undo|undo that|undo it|undo the last (?:thing|action|change)|take that back|reverse that)$/', $t)) {
            return $this->undo->undo($userId, $this->undoKey());
        }
        if (preg_match('/^(?:previous layout|last layout|layout back|undo (?:the )?layout|go back to the (?:previous|last|earlier) layout)$/', $t)) {
            return $this->answer($userId, fn (string $k) => $this->layouts->back($userId, $k), 'The earlier layout is back.');
        }
        // "Back" alone returns to the earlier layout only soon after a layout change. Otherwise it goes back a page, as before.
        if (preg_match('/^(?:go )?back$/', $t)) {
            $key = $this->layoutKey($userId);
            $since = $this->layouts->sinceChange($userId, $key);

            return $since !== null && $since <= UndoActions::window() ? $this->answer($userId, fn (string $k) => $this->layouts->back($userId, $k), '') : null;
        }
        $layout = $this->layoutWord($t);
        if ($layout !== null) {
            return $this->answer($userId, fn (string $k) => $this->layouts->setLayout($userId, $k, $layout), '');
        }
        if (preg_match('/^(?:put|show|open|move|place|bring up) (.+?) (?:on|in|to|into|onto) (?:screen|tile|panel|window|square) ([a-z0-9]+)$/', $t, $m) && ($n = self::number($m[2])) !== null) {
            $tile = $this->layouts->resolve($userId, $m[1], $this->operator($userId));
            if (is_string($tile)) {
                return $tile;
            }

            return $this->answer($userId, fn (string $k) => $this->layouts->place($userId, $k, $n, $tile), '');
        }
        if (preg_match('/^(?:close|clear|remove|shut) (?:screen|tile|panel|window|square) ([a-z0-9]+)$/', $t, $m) && ($n = self::number($m[1])) !== null) {
            return $this->answer($userId, fn (string $k) => $this->layouts->close($userId, $k, $n), '');
        }
        if (preg_match('/^(?:focus(?: on)?|select|go to|switch to|use) (?:screen|tile|panel|window|square) ([a-z0-9]+)$/', $t, $m) && ($n = self::number($m[1])) !== null) {
            return $this->answer($userId, fn (string $k) => $this->layouts->focus($userId, $k, $n), '');
        }

        return null;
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
                rescue(fn () => $this->undo->record($userId, $this->undoKey(), $before['kind'], $t, $before['prior'], $before['inverse']), null, false);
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

    /** The layout these words ask for, or null. A layout word needs "layout", "screens", "view" or "split" with it. */
    private function layoutWord(string $t): ?string
    {
        if (in_array($t, ['quad', 'quad view', 'split screen', 'split', 'vertical split', 'vertical split screen', 'side by side'], true)) {
            return self::LAYOUT_WORDS[preg_replace('/ (screen|view|layout)$/', '', $t)] ?? null;
        }
        if (! preg_match('/^(?:use |show |switch to |set |make it |go to |change to )?(?:a |an |the )?(?:layout )?(single|one|split|side by side|two|dual|vertical split|split vertical|top and bottom|stacked|three|triple|quad|four|six|eight)(?: way)?(?: (screen|screens|tile|tiles|split|window|windows))?(?: (layout|view))?$/', $t, $m)) {
            return null;
        }
        // "Three" alone, or "split" alone with a word that is not about a layout, is not a layout command.
        if (($m[2] ?? '') === '' && ($m[3] ?? '') === '') {
            return null;
        }

        return self::LAYOUT_WORDS[$m[1]] ?? null;
    }

    /**
     * Runs a layout change on the display these words came from, and brings up the screens page when
     * the display is not showing it. Returns the sentence to say.
     *
     * @param  callable(string): ?string  $change
     */
    private function answer(string $userId, callable $change, string $done): string
    {
        $key = $this->layoutKey($userId);
        $problem = $change($key);
        if ($problem !== null) {
            return $problem;
        }
        // The screens page reads its layout every few seconds and marks that it did. A display that did not
        // read it lately is not showing it: the display is asked to open it.
        if (! Cache::has(self::seenKey($userId, $key))) {
            VoiceCommands::sendToScreen($userId, 'nav', ScreenLayouts::PAGE);
        }

        return $done;
    }

    /** The cache key the screens page sets each time it reads its layout. */
    public static function seenKey(string $userId, string $displayKey): string
    {
        return 'lay:seen:'.$userId.':'.$displayKey;
    }

    /** The display key of the layout to change: this display's own, else the one the person changed last. */
    private function layoutKey(string $userId): string
    {
        $key = ScreenLayouts::keyFor(request());
        if (str_starts_with($key, 'key:') && ! request()->hasSession() && ! $this->layouts->has($userId, $key)) {
            return $this->layouts->latestKey($userId) ?? $key;
        }

        return $key;
    }

    /** The display key an action is recorded under and undone from: the display the words came from. */
    private function undoKey(): string
    {
        return ScreenLayouts::keyFor(request());
    }

    private function operator(string $userId): bool
    {
        $r = request();
        $user = $r->user();
        if ($r->hasSession() && $user !== null && (string) $user->getAuthIdentifier() === $userId) {
            return DisplaySession::operator($r);
        }

        return (bool) rescue(fn () => DB::table('users')->where('id', $userId)->value('is_operator'), false, false);
    }

    private static function number(string $s): ?int
    {
        $n = ctype_digit($s) ? (int) $s : (self::NUMBERS[$s] ?? null);

        return $n !== null && $n >= 1 && $n <= 8 ? $n : null;
    }
}
