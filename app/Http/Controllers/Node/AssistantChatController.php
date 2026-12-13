<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\ScreenPictures;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** W-0523 - the drawer posts what the person said. The reply comes from AssistantService. */
class AssistantChatController extends Controller
{
    public function chat(Request $request, AssistantService $assistant, ScreenPictures $pictures): JsonResponse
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
            // A picture of the screen (W-0566). The browser takes it only after the person agrees, each time.
            // The consent mark must come with it. ScreenPictures checks the type and the size.
            'picture' => ['nullable', 'array'],
            'picture.data' => ['required_with:picture', 'string', 'max:12000000'],
            'picture.type' => ['required_with:picture', 'string', 'max:40'],
            'picture.consent' => ['exclude_without:picture', 'accepted'],
            'picture.keep' => ['nullable', 'boolean'],
        ]);
        $sent = $data['picture'] ?? null;

        // A guest on a shared display gets the read-only assistant: shared household items only, no screen, nothing saved.
        if (DisplaySession::isGuest($request)) {
            // A guest display never shares a picture. The picture is dropped and no model is asked.
            if ($sent !== null) {
                return response()->json(['text' => 'Guest mode does not share a picture of the screen.', 'mode' => 'router', 'tool' => null, 'denied' => 'guest-no-picture']);
            }

            return response()->json($assistant->reply((string) $request->user()->id, $data['message'], $data['history'] ?? [], ['guest_household' => app(SharedDisplay::class)->household($request)]));
        }

        // W-0552 - the node owner asks for a maintenance action by name. It comes from the fixed catalogue, never from command text.
        if (($admin = app(\App\Services\Admin\AdminCommands::class)->chat($request, $data['message'])) !== null) {
            return response()->json($admin);
        }

        $uid = (string) $request->user()->id;
        if ($sent === null) {
            // A member who took a shared display over keeps their own assistant. The household's tool switches for the display apply too.
            $display = DisplaySession::isKiosk($request) ? rescue(fn () => app(SharedDisplay::class)->household($request), null, false) : null;

            return response()->json($assistant->reply($uid, $data['message'], $data['history'] ?? [], ['screen' => $data['screen'] ?? null, 'display_household' => $display]));
        }

        // A locked display shares no picture either.
        if (DisplaySession::mode($request) !== null) {
            return response()->json(['text' => 'This display does not share a picture of the screen.', 'mode' => 'router', 'tool' => null, 'denied' => 'guest-no-picture']);
        }
        if (! $pictures->allow($uid)) {
            return response()->json(['text' => 'You shared several pictures just now. Wait a minute and try again.', 'mode' => 'router', 'tool' => null, 'denied' => 'picture-throttled']);
        }
        $picture = $pictures->read($sent);
        if (! $picture['ok']) {
            return response()->json(['text' => $picture['text'], 'mode' => 'router', 'tool' => null, 'denied' => $picture['denied']]);
        }
        $out = $assistant->reply($uid, $data['message'], $data['history'] ?? [], ['screen' => $data['screen'] ?? null,
            'picture' => ['type' => $picture['type'], 'data' => base64_encode($picture['bytes'])]]);
        // The picture is kept only when the person said so. Otherwise it ends with this request.
        $kept = ! empty($sent['keep']) ? $pictures->keep($uid, $picture['type'], $picture['bytes'], $data['screen']['path'] ?? null) : null;
        $out['picture'] = ['seen' => ($out['denied'] ?? null) !== 'no-vision' && ($out['mode'] ?? '') === 'model',
            'kept' => is_array($kept) ? $kept : null, 'keep_problem' => is_string($kept) ? $kept : null];

        return response()->json($out);
    }
}
