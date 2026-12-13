<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** W-0523 - the drawer posts what the person said. The reply comes from AssistantService. */
class AssistantChatController extends Controller
{
    public function chat(Request $request, AssistantService $assistant): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'history' => ['nullable', 'array', 'max:40'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:4000'],
            // The page the person asks from. Used for this answer only, never stored.
            'screen' => ['nullable', 'array'],
            'screen.path' => ['required_with:screen', 'string', 'max:200'],
            'screen.title' => ['nullable', 'string', 'max:200'],
            'screen.text' => ['nullable', 'string', 'max:4000'],
            'screen.trail' => ['nullable', 'array', 'max:8'],
            'screen.trail.*' => ['string', 'max:200'],
            // The one item in front on that page, when the page declares one. ScreenContext checks it.
            'screen.item' => ['nullable', 'array'],
            'screen.item.kind' => ['nullable', 'string', 'max:16'],
            'screen.item.id' => ['nullable', 'string', 'max:64'],
        ]);

        // A guest on a shared display gets the read-only assistant: shared household items only, no screen, nothing saved.
        if (DisplaySession::isGuest($request)) {
            return response()->json($assistant->reply((string) $request->user()->id, $data['message'], $data['history'] ?? [], ['guest_household' => app(SharedDisplay::class)->household($request)]));
        }

        // A member who took a shared display over keeps their own assistant. The household's tool switches for the display apply too.
        $display = DisplaySession::isKiosk($request) ? rescue(fn () => app(SharedDisplay::class)->household($request), null, false) : null;

        return response()->json($assistant->reply((string) $request->user()->id, $data['message'], $data['history'] ?? [], ['screen' => $data['screen'] ?? null, 'display_household' => $display]));
    }
}
