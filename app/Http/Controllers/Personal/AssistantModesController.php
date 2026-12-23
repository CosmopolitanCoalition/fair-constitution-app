<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Modes\DisplayModes;
use App\Services\Assistant\Modes\ModeBook;
use App\Services\Assistant\ToolCatalog;
use App\Services\Display\TabGroups;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0733 - assistant modes: the settings page where a person or a household edits and adds modes,
 * and the display calls that change the mode of this display by a key or by touch.
 *
 * Every person reads the page. A guest or a locked display changes nothing. Only an adult or the
 * head of a household edits the household's modes. Only the operator, from a full sign-in, sets
 * the idle time of modes for the node.
 */
class AssistantModesController extends Controller
{
    public function __construct(private readonly ModeBook $book, private readonly DisplayModes $modes) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/AssistantModes', $this->state($r));
    }

    public function data(Request $r)
    {
        return $this->state($r);
    }

    /** Saves the person's or a household's version of one mode, or a new mode. */
    public function save(Request $r, string $key)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'scope' => 'required|in:person,household',
            'household_id' => 'nullable|uuid',
            'name' => 'required|string|max:60',
            'open' => 'nullable|string|max:300',
            'tabs' => 'nullable|array|max:'.TabGroups::MAX_TABS,
            'tabs.*.label' => 'nullable|string|max:60',
            'tabs.*.href' => 'nullable|string|max:300',
            'primed' => 'nullable|array|max:'.ModeBook::MAX_PRIMED,
            'primed.*' => 'nullable|string|max:60',
            'toolkits' => 'nullable|array|max:'.count(ToolCatalog::TOOLKITS),
            'toolkits.*' => 'nullable|string|max:40',
            'dictation' => 'nullable|boolean',
            'end_words' => 'nullable|array|max:12',
            'end_words.*' => 'nullable|string|max:60',
        ]);
        $problem = $this->book->save($this->me($r), $key, [
            'name' => $d['name'], 'layout' => ['open' => $d['open'] ?? null, 'tabs' => $d['tabs'] ?? []],
            'primed' => $d['primed'] ?? [], 'toolkits' => $d['toolkits'] ?? [], 'dictation' => (bool) ($d['dictation'] ?? false),
            'end_words' => $d['end_words'] ?? [],
        ], $d['scope'], $d['household_id'] ?? null);
        abort_if($problem !== null, 422, (string) $problem);

        return $this->state($r);
    }

    /** Removes the person's or a household's version of one mode. A shipped mode comes back as it shipped. */
    public function remove(Request $r, string $key)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['scope' => 'required|in:person,household', 'household_id' => 'nullable|uuid']);
        $problem = $this->book->remove($this->me($r), $key, $d['scope'], $d['household_id'] ?? null);
        abort_if($problem !== null, 422, (string) $problem);

        return $this->state($r);
    }

    /** The operator sets how long a display stays in a mode with no use. Zero means it stays. */
    public function setIdle(Request $r)
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the operator of this box sets the idle time, from a full sign-in.'));
        $d = $r->validate(['minutes' => 'required|integer|min:0|max:'.(int) config('display.idle_max_minutes', 720)]);
        $this->modes->setIdleMinutes((int) $d['minutes'], $this->me($r));

        return $this->state($r);
    }

    /** The mode of this display, chosen by a key or by touch on the display. */
    public function choose(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['mode' => 'required|string|max:40', 'by' => 'nullable|in:key,touch,person']);
        $display = $this->display($r);
        $problem = $this->modes->change($display, $this->me($r), $d['mode'], $d['by'] ?? 'touch');
        abort_if($problem !== null, 422, (string) $problem);

        return ['mode' => $this->modes->forScreen($r)];
    }

    /** The mode this display goes back to after the idle time. */
    public function setDefault(Request $r)
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['mode' => 'required|string|max:40']);
        $problem = $this->modes->setDefault($this->display($r), $this->me($r), $d['mode']);
        abort_if($problem !== null, 422, (string) $problem);

        return $this->state($r);
    }

    /** Someone used the display by touch or by a key: the idle time starts again. */
    public function touch(Request $r)
    {
        $display = DisplayModes::displayKeyFor($r);
        if ($display !== null) {
            $this->modes->touch($display);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = $this->me($r);
        // A mode belongs to a room screen. A person's own device shows the modes without a display part.
        $display = DisplaySession::isKiosk($r) ? DisplayModes::displayKeyFor($r) : null;
        $current = $display !== null ? $this->modes->current($display, $uid) : null;

        return [
            'modes' => $this->book->forPerson($uid),
            'households' => $this->book->editableHouseholds($uid),
            'toolkits' => collect(ToolCatalog::TOOLKITS)->map(fn ($k, $id) => ['id' => $id, 'name' => \App\Support\Words::of($k['name'])])->values()->all(),
            'display' => $current === null ? null : ['current' => $current['key'], 'default' => $current['default'], 'kiosk' => DisplaySession::isKiosk($r)],
            'idle_minutes' => $this->modes->idleMinutes(),
            'can_set_idle' => DisplaySession::operator($r),
            'guest' => DisplaySession::mode($r) !== null,
        ];
    }

    private function display(Request $r): string
    {
        $display = DisplayModes::displayKeyFor($r);
        abort_if($display === null, 403, __('Guest mode does not change or save anything.'));
        abort_unless(DisplaySession::isKiosk($r), 422, __('A mode belongs to a room screen. Choose it on the screen.'));

        return $display;
    }

    private function me(Request $r): string
    {
        return (string) $r->user()->id;
    }
}
