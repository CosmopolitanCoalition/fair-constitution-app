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
        $uid = (string) $request->user()->id;
        // W-0588 - a spoken turn joins the one conversation of the person who owns the voice key, the same one the drawer shows.
        $one = app(\App\Services\Assistant\OneConversation::class);
        $device = $one->device(null, 'voice', 'key:'.(string) $request->attributes->get('api_key_id', ''));
        // A turn answered with no model (a decision or a command) is stored as the spoken words and the spoken answer.
        $keep = function (string $text, ?string $tool = null) use ($one, $uid, $data, $device): void {
            if ($one->ready()) {
                $one->finish($one->begin($uid, $data['message'], 'spoken', $device), $uid, ['text' => $text, 'mode' => 'router', 'tool' => $tool], 'spoken', $device);
            }
        };
        $said = $approvals->spoken($uid, $data['message']);
        if ($said === 'Approved.') {
            // The request just approved by voice may stand for an assistant tool. It runs now, and its answer is spoken.
            $row = \Illuminate\Support\Facades\DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'approved')->where('decided_via', 'voice')
                ->whereNotNull('tool')->whereNull('result')->orderByDesc('decided_at')->first(['id', 'tool']);
            $ran = $row ? app(\App\Services\Assistant\AssistantService::class)->runApproved($uid, (string) $row->id) : null;
            $said = $ran !== null ? 'Approved. '.$ran : $said;
            $ranTool = $ran !== null ? (string) $row->tool : null;
        }
        // Lane locked-assistant (W-0608): the last check for a spoken answer that no model made. A room answer never names a locked item.
        $sealed = fn (string $text): string => (string) rescue(fn () => app(\App\Services\Assistant\Locked\LockedAnswers::class)->seal($uid, ['text' => $text])['text'], \App\Services\Assistant\Locked\LockedAnswers::CLOSED, false);
        if ($said !== null) {
            $said = $sealed($said);
            $keep($said, $ranTool ?? null);

            return response()->json(['mode' => 'decision', 'text' => $said, 'speech' => $said, 'follow' => false]);
        }
        $commands = app(\App\Services\Assistant\VoiceCommands::class);
        $done = $commands->handle($uid, $data['message'], $data['tz'] ?? null);
        if ($done !== null) {
            $done = $sealed($done);
            $keep($done);

            return response()->json(['mode' => 'command', 'text' => $done, 'speech' => $done, 'follow' => str_contains($done, '?'), 'open' => $commands->open]);
        }
        if ($one->ready()) {
            $reply = $one->turn($assistant, $uid, $data['message'], 'spoken', $device);
        } else {
            // A box before its database update keeps the older voice conversation.
            $cid = \Illuminate\Support\Facades\DB::table('assistant_conversations')->where('user_id', $uid)->where('channel', 'voice')->whereNull('deleted_at')->orderByDesc('updated_at')->value('id')
                ?? ConversationsApiController::create($uid, 'Voice', 'voice');
            $reply = app(\App\Services\Assistant\Conversations::class)->turn(\Illuminate\Support\Facades\DB::table('assistant_conversations')->find($cid), $uid, $data['message']);
        }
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
