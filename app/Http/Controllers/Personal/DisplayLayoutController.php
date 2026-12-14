<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Display\ScreenLayouts;
use App\Services\Display\SpokenLayouts;
use App\Services\Display\UndoActions;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * Lane layouts-undo (W-0734, W-0735) - the screens page of a display: its layout of tiles by key
 * and touch, "back" to the earlier layout, and "undo that" for the person's last action.
 *
 * Every answer is for the person signed in on this display. A guest, or a locked display, reads
 * one empty tile and changes nothing.
 */
class DisplayLayoutController extends Controller
{
    public function __construct(private readonly ScreenLayouts $layouts, private readonly UndoActions $undo) {}

    /** The screens page. */
    public function show(Request $r)
    {
        return Inertia::render('Personal/DisplayScreens', $this->payload($r));
    }

    /** The layout as data. The page reads it every few seconds, so a spoken change shows. */
    public function state(Request $r)
    {
        if (DisplaySession::mode($r) === null) {
            // The display shows the screens page now. A spoken layout change then does not ask it to open the page.
            Cache::put(SpokenLayouts::seenKey($this->me($r), DisplaySession::key($r)), true, max(5, $this->pollSeconds() * 3));
        }

        return $this->payload($r);
    }

    /** A new layout. The screen sends its real size with it, and a layout too large for it is refused in plain words. */
    public function setLayout(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['layout' => 'required|in:'.implode(',', array_keys(ScreenLayouts::LAYOUTS)), 'width' => 'nullable|integer|min:1|max:20000', 'height' => 'nullable|integer|min:1|max:20000']);

        return $this->answer($r, $this->layouts->setLayout($this->me($r), DisplaySession::key($r), $d['layout'], $d['width'] ?? null, $d['height'] ?? null));
    }

    /** The screen's real size, sent when the page opens and when the window changes size. */
    public function viewport(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['width' => 'required|integer|min:1|max:20000', 'height' => 'required|integer|min:1|max:20000']);
        $this->layouts->setViewport($this->me($r), DisplaySession::key($r), (int) $d['width'], (int) $d['height']);

        return $this->payload($r);
    }

    /** Fills one tile with a choice from the picker: a page, a connected service or the assistant. */
    public function place(Request $r, int $n)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['choice' => 'required|string|max:320']);
        $tile = $this->layouts->fromChoice($this->me($r), $d['choice']);
        if (is_string($tile)) {
            return $this->answer($r, $tile);
        }

        return $this->answer($r, $this->layouts->place($this->me($r), DisplaySession::key($r), $n, $tile));
    }

    /** Closes one tile. The tiles after it move up. */
    public function close(Request $r, int $n)
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($r, $this->layouts->close($this->me($r), DisplaySession::key($r), $n));
    }

    /** Moves the focus and the TV remote to one tile. */
    public function focus(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['tile' => 'required|integer|min:1|max:8']);

        return $this->answer($r, $this->layouts->focus($this->me($r), DisplaySession::key($r), (int) $d['tile']));
    }

    /** Returns to the layout before the last change. */
    public function back(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);

        return $this->answer($r, $this->layouts->back($this->me($r), DisplaySession::key($r)));
    }

    /** Undoes the person's last action on this display. The answer is one plain sentence. */
    public function undo(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $said = $this->undo->undo($this->me($r), DisplaySession::key($r));

        return response()->json(['done' => $said === 'Undone.', 'said' => $said]);
    }

    /** A refusal is a 422 with its sentence. Otherwise the new layout. */
    private function answer(Request $r, ?string $problem)
    {
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json($this->payload($r));
    }

    /** @return array<string, mixed> */
    private function payload(Request $r): array
    {
        [$minW, $minH] = ScreenLayouts::tileMin();
        $guest = DisplaySession::mode($r) !== null;
        $state = $guest
            ? ['layout' => 'single', 'cols' => 1, 'rows' => 1, 'tiles' => [['kind' => 'empty', 'label' => '', 'href' => null]], 'focus' => 0, 'viewport' => null, 'can_go_back' => false, 'changed_at' => null]
            : $this->layouts->state($this->me($r), DisplaySession::key($r));

        return $state + [
            'guest' => $guest,
            'ready' => $this->layouts->ready(),
            'layouts' => array_map(fn ($id, $l) => ['id' => $id] + $l, array_keys(ScreenLayouts::LAYOUTS), ScreenLayouts::LAYOUTS),
            'tile_min' => ['w' => $minW, 'h' => $minH],
            'choices' => $guest ? [] : $this->layouts->choices($this->me($r)),
            'poll_seconds' => $this->pollSeconds(),
            'undo_seconds' => UndoActions::window(),
        ];
    }

    private function pollSeconds(): int
    {
        return max(1, (int) config('display.layout_poll_seconds', 3));
    }

    private function me(Request $r): string
    {
        return (string) $r->user()->id;
    }
}
