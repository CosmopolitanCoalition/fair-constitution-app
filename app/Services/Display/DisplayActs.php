<?php

namespace App\Services\Display;

use App\Services\Assistant\Modes\DisplayModes;
use App\Services\Assistant\Modes\ModeBook;
use App\Services\Assistant\Voice\CommandWords;
use App\Services\Assistant\VoiceCommands;
use App\Support\DisplaySession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane voice-join - the one implementation of the screen acts that both assistant paths use.
 *
 * The spoken commands (SpokenLayouts, ModeVoice) and the assistant tools of the typed and the model
 * path (vcj_layout, vcj_place, vcj_close, vcj_back, vcj_undo, vcj_mode) call the same methods here,
 * so the same checks run: the layout fits the screen, the tile number is in the layout, the page is
 * open to the person and its part of the node is on, a person undoes only their own action on the
 * display they ask from, and a mode changes only on a room screen.
 *
 * The display is named by DisplayKey, so a change asked by voice, by typing or by touch reaches the
 * same display.
 */
class DisplayActs
{
    public const LAYOUT = 'vcj_layout';

    public const PLACE = 'vcj_place';

    public const CLOSE = 'vcj_close';

    public const BACK = 'vcj_back';

    public const UNDO = 'vcj_undo';

    public const MODE = 'vcj_mode';

    /** The assistant tools this class answers for. */
    public const TOOLS = [self::LAYOUT, self::PLACE, self::CLOSE, self::BACK, self::UNDO, self::MODE];

    /** One word of any language, and a name of one to three words, as they stand in a place of a list. */
    private const WORD = '[\p{L}\p{M}\p{N}]+';

    private const NAME = '[\p{L}\p{M}\p{N}]+(?: [\p{L}\p{M}\p{N}]+){0,2}?';

    public function __construct(
        private readonly ScreenLayouts $layouts,
        private readonly UndoActions $undo,
        private readonly DisplayModes $modes,
        private readonly ModeBook $book,
    ) {}

    // ── Words ─────────────────────────────────────────────────────────────────────────────────

    /**
     * The tool and its values for words in the plain form (lower case, letters, digits and spaces),
     * or null when the words are not a screen act. "Back" alone is not read here: it means the
     * earlier layout only soon after a layout change, which SpokenLayouts checks.
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    public static function words(string $t): ?array
    {
        $lex = CommandWords::current();
        $t = $lex->withoutLead('command_lead', trim($t));
        if ($lex->is('layout_undo', $t)) {
            return [self::UNDO, []];
        }
        if ($lex->is('layout_back', $t)) {
            return [self::BACK, []];
        }
        $layout = self::layoutWord($t);
        if ($layout !== null) {
            return [self::LAYOUT, ['layout' => $layout]];
        }
        if (($m = $lex->match('tile_place', $t, ['tile' => [null, self::WORD]])) !== null && ($n = self::tileNumber($m['tile'])) !== null) {
            return [self::PLACE, ['what' => $m['name'], 'tile' => $n]];
        }
        if (($m = $lex->match('tile_close', $t, ['tile' => [null, self::WORD]])) !== null && ($n = self::tileNumber($m['tile'])) !== null) {
            return [self::CLOSE, ['tile' => $n]];
        }
        $mode = self::modeName($t);
        if ($mode !== null) {
            return [self::MODE, ['mode' => $mode]];
        }

        return null;
    }

    /**
     * The tool for typed words with no model (the phrase router), or null. A mode name counts only
     * when the person has that mode, so "turn on dark mode" goes on to the other tools.
     */
    public static function routed(string $userId, string $t): ?string
    {
        $call = self::words($t);
        if ($call === null) {
            return null;
        }
        if ($call[0] === self::MODE && app(ModeBook::class)->named($userId, (string) $call[1]['mode']) === null) {
            return null;
        }

        return $call[0];
    }

    /** The tile number of "focus screen 3", or null. Focus is not a tool: it is a spoken and touch act only. */
    public static function focusWords(string $t): ?int
    {
        $m = CommandWords::current()->match('tile_focus', $t, ['tile' => [null, self::WORD]]);

        return $m !== null ? self::tileNumber($m['tile']) : null;
    }

    /** The layout these words ask for, or null. A layout word needs "layout", "screens", "view" or "split" with it. */
    public static function layoutWord(string $t): ?string
    {
        $lex = CommandWords::current();
        if (($alone = $lex->value('layout_alone', $t)) !== null) {
            return $alone;
        }
        // "Three" alone, or "split" alone with a word that is not about a layout, is not a layout command.
        $m = $lex->match('layout_set', $t, ['layout' => 'layout_words']);

        return $m !== null ? $lex->value('layout_words', $m['layout']) : null;
    }

    /** A layout given by its id or by a spoken word, or null. */
    public static function layoutOf(string $said): ?string
    {
        $s = trim(strtolower($said));
        if (isset(ScreenLayouts::LAYOUTS[$s])) {
            return $s;
        }

        return CommandWords::current()->value('layout_words', $s) ?? CommandWords::for('en')->value('layout_words', $s)
            ?? self::layoutWord($s) ?? self::layoutWord(CommandWords::current()->sentence('layout_named', ['name' => $s]));
    }

    /**
     * The mode name in "network mode", "switch to studio mode" or "mode comms", or null. A mode name
     * is one to three words. A longer sentence that ends in "mode" is a question for the assistant.
     */
    public static function modeName(string $t): ?string
    {
        return CommandWords::current()->match('mode_name', $t, ['mode' => [null, self::NAME]])['mode'] ?? null;
    }

    /** A spoken or written tile number from 1 to 8, or null. */
    public static function tileNumber(string $s): ?int
    {
        $s = trim($s);
        $n = ctype_digit($s) ? (int) $s : CommandWords::current()->number('tile_numbers', $s);

        return $n !== null && $n >= 1 && $n <= 8 ? $n : null;
    }

    // ── The acts. Each returns null when it was done, else the plain sentence of why not. ──────

    public function setLayout(string $userId, string $layout): ?string
    {
        return $this->apply($userId, fn (string $k) => $this->layouts->setLayout($userId, $k, $layout));
    }

    /** Fills tile $n with a page, a connected service or the assistant, named in words. */
    public function place(string $userId, int $n, string $what): ?string
    {
        $tile = $this->layouts->resolve($userId, $what, $this->operator($userId));
        if (is_string($tile)) {
            return $tile;
        }

        return $this->apply($userId, fn (string $k) => $this->layouts->place($userId, $k, $n, $tile));
    }

    public function close(string $userId, int $n): ?string
    {
        return $this->apply($userId, fn (string $k) => $this->layouts->close($userId, $k, $n));
    }

    public function focus(string $userId, int $n): ?string
    {
        return $this->apply($userId, fn (string $k) => $this->layouts->focus($userId, $k, $n));
    }

    public function back(string $userId): ?string
    {
        return $this->apply($userId, fn (string $k) => $this->layouts->back($userId, $k));
    }

    /** Undoes the person's last action on this display. Returns the sentence to say. */
    public function undo(string $userId): string
    {
        return $this->undo->undo($userId, $this->undoKey());
    }

    /** Seconds since the last layout change on this display, or null when there was none. */
    public function sinceLayoutChange(string $userId): ?int
    {
        return $this->layouts->sinceChange($userId, $this->layoutKey($userId));
    }

    /**
     * Changes the mode of one display to a mode the person has. $by is voice, person, key or touch.
     *
     * @param  array<string, mixed>  $mode  a mode of ModeBook
     * @param  array<string, mixed>|null  $before  the mode the display is in now, when the caller read it
     * @return array{refused: ?string, mode: array<string, mixed>, said: string}
     */
    public function changeMode(string $userId, string $display, array $mode, string $by, ?array $before = null): array
    {
        $refused = $this->modes->change($display, $userId, (string) $mode['key'], $by);
        if ($refused !== null) {
            return ['refused' => $refused, 'mode' => $before ?? $this->modes->current($display, $userId), 'said' => $refused];
        }
        $now = $this->modes->current($display, $userId);
        $said = $now['dictation'] ? __('Dictation mode. Say :end_words when you are done.', ['end_words' => ModeBook::endWords($now)[0] ?? '']) : __(':name mode.', ['name' => $now['name']]);

        return ['refused' => null, 'mode' => $now, 'said' => $said];
    }

    /**
     * The mode tool of the typed and the model path: the display of this request changes to the
     * mode named. Returns the sentence to say.
     */
    public function modeByName(string $userId, string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return __('Say which mode.').' '.DisplayModes::unknown('', $this->book->forPerson($userId));
        }
        $display = DisplayKey::forMode(request(), $userId);
        if ($display === null) {
            return __('A mode belongs to a room screen. Choose it on the screen, or say it in the room.');
        }
        $found = $this->book->named($userId, CommandWords::current()->withoutTail('mode_noun', mb_strtolower($name)));
        if ($found === null) {
            return DisplayModes::unknown($name, $this->book->forPerson($userId));
        }

        return $this->changeMode($userId, $display, $found, 'person')['said'];
    }

    // ── The tools ─────────────────────────────────────────────────────────────────────────────

    /**
     * One tool call. AssistantTools::run reaches here only with a permit for the person. When the
     * call carries the person's words (text), the missing values are read from them.
     *
     * @param  array<string, mixed>  $args
     * @return array{text: string, data: array<string, mixed>}
     */
    public function run(string $userId, string $toolId, array $args): array
    {
        if (DisplaySession::mode(request()) !== null) {
            return self::say(__('Guest mode does not change or save anything.'));
        }
        // A model may send any JSON value. Only plain values are read; a list or an object counts as missing.
        $args = array_map(fn ($v) => is_scalar($v) ? $v : null, self::filled($toolId, $args));
        $tile = isset($args['tile']) ? self::tileNumber((string) $args['tile']) : null;

        switch ($toolId) {
            case self::LAYOUT:
                $layout = self::layoutOf((string) ($args['layout'] ?? ''));
                if ($layout === null) {
                    return self::say(__('Say which layout: one screen, split, top and bottom, three, four, six or eight screens.'));
                }
                $no = $this->setLayout($userId, $layout);

                return self::say($no ?? __('The layout is now :names.', ['names' => ScreenLayouts::name($layout)]), ['layout' => $layout]);
            case self::PLACE:
                if ($tile === null) {
                    return self::say(__('Say which screen, from 1 to 8. For example: put the calendar on screen 2.'));
                }
                $no = $this->place($userId, $tile, (string) ($args['what'] ?? ''));

                return self::say($no ?? __('Screen :tile shows :what.', ['tile' => $tile, 'what' => trim((string) $args['what'])]), ['tile' => $tile]);
            case self::CLOSE:
                if ($tile === null) {
                    return self::say(__('Say which screen to close, from 1 to 8.'));
                }

                return self::say($this->close($userId, $tile) ?? __('Screen :tile is closed.', ['tile' => $tile]), ['tile' => $tile]);
            case self::BACK:
                return self::say($this->back($userId) ?? __('The earlier layout is back.'));
            case self::UNDO:
                return self::say($this->undo($userId));
            case self::MODE:
                return self::say($this->modeByName($userId, (string) ($args['mode'] ?? '')));
        }

        return self::say(__('That tool is not built yet.'));
    }

    /**
     * The values of a call, with the ones it lacks read from the person's words.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private static function filled(string $toolId, array $args): array
    {
        $text = is_string($args['text'] ?? null) ? $args['text'] : '';
        if ($text === '') {
            return $args;
        }
        $parsed = self::words(trim((string) preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower(str_replace("'", '', $text))))));
        if ($parsed !== null && $parsed[0] === $toolId) {
            foreach ($parsed[1] as $key => $value) {
                if (trim((string) (is_scalar($args[$key] ?? null) ? $args[$key] : '')) === '') {
                    $args[$key] = $value;
                }
            }
        }

        return $args;
    }

    // ── The display ───────────────────────────────────────────────────────────────────────────

    /**
     * Runs a layout change on the display of this request, and brings up the screens page when the
     * display is not showing it. Returns null when it was done, else the sentence of why not.
     *
     * @param  callable(string): ?string  $change
     */
    private function apply(string $userId, callable $change): ?string
    {
        $key = $this->layoutKey($userId);
        $problem = $change($key);
        if ($problem !== null) {
            return $problem;
        }
        // The screens page reads its layout every few seconds and marks that it did. A display that did not
        // read it lately is not showing it: the display is asked to open it.
        if (! Cache::has(SpokenLayouts::seenKey($userId, $key))) {
            VoiceCommands::sendToScreen($userId, 'nav', ScreenLayouts::PAGE);
        }

        return null;
    }

    /** The display key of the layout to change: this display's own, else the one the person changed last. */
    public function layoutKey(string $userId): string
    {
        $request = request();
        $key = DisplayKey::of($request);
        if (str_starts_with($key, 'key:') && ! $request->hasSession() && ! $this->layouts->has($userId, $key)) {
            return $this->layouts->latestKey($userId) ?? $key;
        }

        return $key;
    }

    /** The display key an action is recorded under and undone from: the display the words came from. */
    public function undoKey(): string
    {
        return DisplayKey::of(request());
    }

    /** True when the person may open the operator's pages on this display. */
    private function operator(string $userId): bool
    {
        $r = request();
        $user = $r->user();
        if ($r->hasSession() && $user !== null && (string) $user->getAuthIdentifier() === $userId) {
            return DisplaySession::operator($r);
        }

        // One row of the person by its key.
        return (bool) rescue(fn () => DB::table('users')->where('id', $userId)->value('is_operator'), false, false);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{text: string, data: array<string, mixed>}
     */
    private static function say(string $text, array $data = []): array
    {
        return ['text' => $text, 'data' => $data];
    }
}
