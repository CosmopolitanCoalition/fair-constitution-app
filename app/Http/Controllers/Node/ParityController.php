<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Parity\ParityList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane parity-page (W-0632, W-0536). The parity page of the home assistant's features.
 * Anyone signed in reads it. Only the node operator sets a mark, and only by hand.
 * No request here marks a row by itself.
 */
class ParityController extends Controller
{
    public function __construct(private readonly ParityList $list) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/Parity', $this->state($r));
    }

    /** The operator marks one row seen or not seen, with the day of the look and a short note. */
    public function mark(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate([
            'feature' => ['required', 'string', 'max:80'],
            'state' => ['required', 'string', 'in:'.implode(',', ParityList::STATES)],
            'looked_on' => ['nullable', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:'.ParityList::NOTE_MAX],
        ]);
        $error = $this->list->mark($r->user(), $d['feature'], $d['state'], $d['looked_on'] ?? null, $d['note'] ?? null);
        if ($error !== null) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json($this->state($r));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $rows = $this->list->rows();

        return [
            'ready' => $this->list->ready(),
            'can_mark' => (bool) $r->user()->is_operator,
            'groups' => $this->list->data()['groups'],
            'rows' => $rows,
            'package' => $this->list->groups(),
            'export' => $this->list->text($rows),
            'today' => now()->toDateString(),
            // Lane routine-pack (W-0677): the flows of a feature package the person brought in, and whether each one is covered.
            'flows' => app(\App\Services\Routines\Pack\PackParity::class)->flows((string) $r->user()->id),
        ];
    }
}
