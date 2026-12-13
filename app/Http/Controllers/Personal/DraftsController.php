<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Drafts\Drafts;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0592 - a person's own drafts. Signed-in session only. Every action uses the id of the
 * signed-in person, so one person never reads or changes the draft of another.
 */
class DraftsController extends Controller
{
    public function __construct(private readonly Drafts $drafts) {}

    /** The draft for one key, or null. A shared screen in guest mode gets no draft. */
    public function show(Request $r): JsonResponse
    {
        $d = $r->validate(['key' => 'required|string|max:190']);
        if (DisplaySession::mode($r) !== null) {
            return response()->json(['draft' => null]);
        }

        return response()->json(['draft' => $this->drafts->read((string) $r->user()->id, $d['key'])]);
    }

    /** The keys and times of the person's drafts. No text. */
    public function index(Request $r): JsonResponse
    {
        if (DisplaySession::mode($r) !== null) {
            return response()->json(['data' => []]);
        }

        return response()->json(['data' => $this->drafts->keys((string) $r->user()->id)]);
    }

    /** Saves a draft. A refused kind is answered with a clear message and is not stored. */
    public function save(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['key' => 'required|string|max:190', 'text' => 'nullable|string', 'fields' => 'nullable|array']);
        // An empty field arrives as null. It is kept as an empty text.
        $fields = array_map(fn ($value) => $value === null ? '' : $value, $d['fields'] ?? []);
        $result = $this->drafts->save((string) $r->user()->id, $d['key'], (string) ($d['text'] ?? ''), $fields);
        if (isset($result['problem'])) {
            return response()->json(['message' => $result['problem'], 'denied' => (bool) ($result['denied'] ?? false)], 422);
        }

        return response()->json($result);
    }

    /** Removes a draft. The page calls this on send and on discard. */
    public function destroy(Request $r): JsonResponse
    {
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate(['key' => 'required|string|max:190']);
        $this->drafts->forget((string) $r->user()->id, $d['key']);

        return response()->json(['removed' => true]);
    }
}
