<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Assistant\OneConversation;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0588 - the person's one conversation with the assistant, for the drawer on any device.
 * Every answer here is the signed-in person's own conversation and nobody else's. A guest
 * display and a locked display have no conversation: they read nothing and store nothing.
 */
class AssistantConversationController extends Controller
{
    /** The latest turns. With the change mark the screen already holds, only "unchanged" goes back. */
    public function show(Request $request, OneConversation $one): JsonResponse
    {
        $data = $request->validate(['rev' => ['nullable', 'string', 'max:40']]);
        if (DisplaySession::mode($request) !== null) {
            // "changed" with no conversation: a thread of the person before, cached in this browser, is dropped.
            return response()->json(['id' => null, 'rev' => null, 'changed' => true, 'summary' => null, 'turns' => []]);
        }

        return response()->json($one->thread((string) $request->user()->id, $data['rev'] ?? null));
    }

    /** Start a new conversation. The one before it stays in the person's saved conversations. */
    public function fresh(Request $request, OneConversation $one): JsonResponse
    {
        abort_if(DisplaySession::mode($request) !== null, 403, __('This display keeps no conversation.'));
        $uid = (string) $request->user()->id;
        $one->startNew($uid);

        return response()->json($one->thread($uid), 201);
    }

    /** Delete this conversation and all of its turns. */
    public function destroy(Request $request, OneConversation $one, string $id): JsonResponse
    {
        abort_if(DisplaySession::mode($request) !== null, 403, __('This display keeps no conversation.'));
        $uid = (string) $request->user()->id;
        abort_unless($one->remove($uid, $id), 404, __('Conversation not found.'));

        return response()->json($one->thread($uid));
    }
}
