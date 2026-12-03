<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The room voice loop (wake word, speech to text) posts the words it heard.
 * The assistant answers as the key's owner and every tool run passes AssistantAccess.
 * The reply carries a speech text with no markup and a flag that says whether it asked a question.
 */
class VoiceAssistantApiController extends Controller
{
    public function turn(Request $request, AssistantService $assistant): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:2000'],
        ]);
        $reply = $assistant->reply((string) $request->user()->id, $data['message'], $data['history'] ?? []);
        $uid = (string) $request->user()->id;
        $cid = \Illuminate\Support\Facades\DB::table('assistant_conversations')->where('user_id', $uid)->where('channel', 'voice')->whereNull('deleted_at')->value('id')
            ?? ConversationsApiController::create($uid, 'Voice', 'voice');
        ConversationsApiController::record($cid, $uid, $data['message'], $reply);
        $speech = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[*_#>`|~]+/', ' ', (string) ($reply['text'] ?? ''))));
        $sentences = preg_split('/(?<=[.!?])\s+/', $speech) ?: [];
        $tail = implode(' ', array_slice($sentences, -2));

        return response()->json($reply + ['speech' => mb_substr($speech, 0, 1200), 'follow' => str_contains($tail, '?')]);
    }
}
