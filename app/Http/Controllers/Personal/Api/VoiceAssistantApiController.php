<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Approvals;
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
    public function presence(Request $request, Approvals $approvals): JsonResponse
    {
        $d = $request->validate(['state' => 'required|in:idle,listening,thinking,speaking,dictating', 'heard' => 'nullable|string|max:4000', 'reply' => 'nullable|string|max:2000']);
        $approvals->setPresence((string) $request->user()->id, $d['state'], $d['heard'] ?? null, $d['reply'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function dictation(Request $request): JsonResponse
    {
        $d = $request->validate(['text' => 'required|string|max:20000']);
        $uid = (string) $request->user()->id;
        if ((\Illuminate\Support\Facades\Cache::get('jarvis:ui:'.$uid)['path'] ?? '') === '/workspace/jarvis') {
            \Illuminate\Support\Facades\Cache::put('jarvis:act:'.$uid, ['n' => (string) \Illuminate\Support\Str::uuid(), 'act' => 'draft', 'arg' => $d['text'], 'at' => time()], 60);

            return response()->json(['ok' => true, 'where' => 'message'], 201);
        }
        \Illuminate\Support\Facades\DB::table('personal_notes')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $request->user()->id, 'section' => 'scratch',
            'title' => \Illuminate\Support\Str::limit($d['text'], 80), 'body' => $d['text'], 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['ok' => true], 201);
    }

    public function turn(Request $request, AssistantService $assistant, Approvals $approvals): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'tz' => ['nullable', 'string', 'max:64'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:2000'],
        ]);
        $said = $approvals->spoken((string) $request->user()->id, $data['message']);
        if ($said === 'Approved.') {
            // The request just approved by voice may stand for an assistant tool. It runs now, and its answer is spoken.
            $uid = (string) $request->user()->id;
            $id = \Illuminate\Support\Facades\DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'approved')->where('decided_via', 'voice')
                ->whereNotNull('tool')->whereNull('result')->orderByDesc('decided_at')->value('id');
            $ran = $id ? app(\App\Services\Assistant\AssistantService::class)->runApproved($uid, (string) $id) : null;
            $said = $ran !== null ? 'Approved. '.$ran : $said;
        }
        if ($said !== null) {
            return response()->json(['mode' => 'decision', 'text' => $said, 'speech' => $said, 'follow' => false]);
        }
        $commands = app(\App\Services\Assistant\VoiceCommands::class);
        $done = $commands->handle((string) $request->user()->id, $data['message'], $data['tz'] ?? null);
        if ($done !== null) {
            return response()->json(['mode' => 'command', 'text' => $done, 'speech' => $done, 'follow' => str_contains($done, '?'), 'open' => $commands->open]);
        }
        // The voice conversation is one standing chat: it keeps its own thread, role and summary on the node.
        $uid = (string) $request->user()->id;
        $cid = \Illuminate\Support\Facades\DB::table('assistant_conversations')->where('user_id', $uid)->where('channel', 'voice')->whereNull('deleted_at')->orderByDesc('updated_at')->value('id')
            ?? ConversationsApiController::create($uid, 'Voice', 'voice');
        $reply = app(\App\Services\Assistant\Conversations::class)->turn(\Illuminate\Support\Facades\DB::table('assistant_conversations')->find($cid), $uid, $data['message']);
        $prefs = app(\App\Services\Node\NodeChoices::class)->get($uid, 'voice') ?? [];
        $speech = trim((string) preg_replace('/\s+/', ' ', preg_replace('/[*_#>`|~]+/', ' ', (string) ($reply['text'] ?? ''))));
        $sentences = preg_split('/(?<=[.!?])\s+/', $speech) ?: [];
        $tail = implode(' ', array_slice($sentences, -2));
        if (! empty($prefs['short'])) {
            $speech = implode(' ', array_slice($sentences, 0, 2));
        }
        if (array_key_exists('read_aloud', $prefs) && ! $prefs['read_aloud']) {
            $speech = '';
        }

        return response()->json($reply + ['speech' => mb_substr($speech, 0, 1200), 'follow' => $speech !== '' && str_contains($tail, '?')]);
    }
}
