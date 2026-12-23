<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Upkeep\ConversationUpkeep;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0631 - the upkeep of the person's one conversation: the meter in the drawer, the summaries
 * of older turns (open and delete), a fold on request, and the person's settings (the share of
 * the context size and the guide note sent first). Every answer is the signed-in person's own.
 * A shared display in guest mode or locked has no conversation, so every action is refused there.
 */
class ConversationUpkeepController extends Controller
{
    public function __construct(private readonly ConversationUpkeep $upkeep) {}

    /** The meter, the summaries and the settings. */
    public function show(Request $r): JsonResponse
    {
        $this->ownerOnly($r);

        return response()->json($this->state($r));
    }

    /** Fold the older turns now. This never waits on a fold that waits or failed. */
    public function fold(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $started = $this->upkeep->foldNow($this->uid($r));

        return response()->json(['started' => $started] + $this->state($r));
    }

    /** One summary with the turns it folded in. */
    public function open(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        $s = $this->upkeep->open($this->uid($r), $id);
        abort_if($s === null, 404, __('That summary was not found.'));

        return response()->json($s);
    }

    /** Delete one summary and the later ones built on it. The stored turns are sent again. */
    public function destroy(Request $r, string $id): JsonResponse
    {
        $this->ownerOnly($r);
        abort_unless($this->upkeep->delete($this->uid($r), $id), 404, __('That summary was not found.'));

        return response()->json($this->state($r));
    }

    /** Save the share of the context size and the guide note sent first. */
    public function settings(Request $r): JsonResponse
    {
        $this->ownerOnly($r);
        $d = $r->validate([
            'percent' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:90'],
            'always_first_note_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        abort_unless($this->upkeep->save($this->uid($r), $d), 422, __('Pick one of your own guide notes.'));

        return response()->json($this->state($r));
    }

    private function uid(Request $r): string
    {
        return (string) $r->user()->id;
    }

    private function ownerOnly(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null, 403, __('This display keeps no conversation.'));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = $this->uid($r);
        $first = $this->upkeep->alwaysFirst($uid, false);

        return [
            'meter' => $this->upkeep->meter($uid),
            'settings' => $this->upkeep->settings($uid) + [
                'node_percent' => (int) round(min(0.9, max(0.1, (float) config('assistant.upkeep.fold_fraction', 0.5))) * 100),
                'first_cap' => $this->upkeep->firstCap(),
            ],
            'first' => $first === null ? null : ['id' => $first['id'], 'title' => $first['title'], 'chars' => $first['chars'], 'cap' => $first['cap'], 'cut' => $first['cut']],
            'guide_notes' => $this->upkeep->guideNotes($uid, false)->map(fn ($n) => ['id' => $n['id'], 'title' => $n['title'], 'chars' => $n['chars']])->values()->all(),
        ];
    }
}
