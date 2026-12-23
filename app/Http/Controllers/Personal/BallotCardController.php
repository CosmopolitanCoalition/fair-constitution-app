<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\BallotTools;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0602 - the ballot card of the assistant. A signed-in person reads the cards that wait for
 * them, approves one or refuses one. Every answer is for that one screen and is never stored:
 * the browser is told to keep no copy.
 *
 * The cards are read with POST, so the choices never ride in an address or a cached read.
 * A shared display shows no ballot card and decides none. A ballot is the person's own.
 */
class BallotCardController extends Controller
{
    private const SHARED_DISPLAY = 'A ballot card shows only on your own signed-in device, not on a shared display.';

    /** The ballot cards that wait for the person, with the race and every choice in order. */
    public function open(Request $r, BallotTools $tools): JsonResponse
    {
        return $this->answer(['cards' => DisplaySession::isKiosk($r) ? [] : $tools->cards((string) $r->user()->id)]);
    }

    /** The person approves a card. The ballot is cast once, as the person, through the path the page uses. */
    public function approve(Request $r, string $id, BallotTools $tools): JsonResponse
    {
        abort_if(DisplaySession::isKiosk($r), 403, __(self::SHARED_DISPLAY));
        // The order the person set on the card. With none, the order the card holds is cast.
        $d = $r->validate([
            'rankings' => ['nullable', 'array', 'min:1', 'max:300'],
            'rankings.*' => ['required', 'uuid', 'distinct'],
            // The yes or no the person set on a referendum card. With none, the choice the card holds is cast.
            'choice' => ['nullable', 'in:yes,no'],
        ]);
        $picked = isset($d['rankings']) ? array_values(array_map(fn ($one) => strtolower((string) $one), $d['rankings'])) : null;
        $out = $tools->approve($r->user(), $id, $picked, $d['choice'] ?? null);

        return $this->answer(['ok' => $out['ok'], 'text' => $out['text'], 'receipt' => $out['receipt'], 'cards' => $tools->cards((string) $r->user()->id)], $out['waiting'] ? 200 : 409);
    }

    /** The person refuses a card. Nothing is cast, and the choices on the card are destroyed. */
    public function refuse(Request $r, string $id, BallotTools $tools): JsonResponse
    {
        abort_if(DisplaySession::isKiosk($r), 403, __(self::SHARED_DISPLAY));
        $refused = $tools->refuse((string) $r->user()->id, $id);

        return $this->answer(['ok' => $refused, 'cards' => $tools->cards((string) $r->user()->id)], $refused ? 200 : 409);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }
}
