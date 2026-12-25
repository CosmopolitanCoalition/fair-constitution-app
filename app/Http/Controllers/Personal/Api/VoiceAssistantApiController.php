<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\ApprovalWindow;
use App\Services\Assistant\TurnResult;
use App\Services\Assistant\Voice\OwnSpeech;
use App\Services\Assistant\Voice\VoiceBox;
use App\Services\Assistant\Voice\VoiceFailures;
use App\Services\Assistant\Voice\VoiceLoopState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The room voice loop (wake word, speech to text) posts the words it heard.
 * The assistant answers as the key's owner and every tool run passes AssistantAccess.
 * The reply carries a speech text with no markup and a flag that says whether it asked a question.
 */
class VoiceAssistantApiController extends Controller
{
    /** Lane wb-turn-model: a decision, a command or a mode word is answered by the built-in rules, with no model. */
    private const RULES = \App\Services\Assistant\Brain\BrainRoster::RULES;

    public function presence(Request $request, Approvals $approvals): JsonResponse
    {
        // Lane voice-loop (W-0551): the loop also reports its microphone, a failure code and the seconds it waits for a yes or no.
        $d = $request->validate(['state' => 'required|in:'.implode(',', VoiceLoopState::STATES), 'heard' => 'nullable|string|max:4000', 'reply' => 'nullable|string|max:2000',
            'mic' => 'nullable|in:open,closed,none', 'fault' => 'nullable|in:'.implode(',', array_keys(VoiceFailures::SENTENCES)), 'window' => 'nullable|integer|min:0|max:60', 'beat' => 'nullable|boolean']);
        $uid = (string) $request->user()->id;
        // Lane wi-voice-state-card: the state is kept for the box of this key, so two boxes of one owner do not overwrite each other.
        $box = VoiceBox::ofKey($uid, (string) $request->attributes->get('api_key_id', ''));
        app(VoiceLoopState::class)->put($uid, $d['state'], $d['mic'] ?? null, $d['fault'] ?? null, isset($d['window']) ? (int) $d['window'] : null, $box);
        // Lane brain-voices (W-0744): the display is running. The local model of its household is kept loaded while it runs.
        rescue(fn () => app(\App\Services\Assistant\Brain\BrainRoster::class)->seen($uid, (string) $request->attributes->get('api_key_id', '')), null, false);
        // The words panel knows the older states: waiting for a yes or no is listening, and a failure shows its sentence as the reply.
        // The loop repeats its state every 30 seconds. A repeat is not news: the words panel keeps its age and stays hidden.
        if (empty($d['beat'])) {
            $approvals->setPresence($uid, ['waiting' => 'listening', 'error' => 'idle'][$d['state']] ?? $d['state'], $d['heard'] ?? null, $d['reply'] ?? null, $box);
        }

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

    /**
     * One spoken turn. Lane wi-voice-state-card: a turn that made or changed a record carries it as
     * "result" ({kind, id, title, list, link}), and the card goes to the screen of the box it was spoken at.
     */
    public function turn(Request $request, AssistantService $assistant, Approvals $approvals): JsonResponse
    {
        $made = app(TurnResult::class);
        $made->reset();
        $response = $this->answer($request, $assistant, $approvals);
        $out = $response->getData(true);
        if (! is_array($out) || ($out['mode'] ?? '') === 'ignored') {
            return $response;
        }
        $result = is_array($out['result'] ?? null) ? $out['result'] : $made->last();
        if ($result === null) {
            return $response;
        }
        $out['result'] = $result;
        rescue(fn () => $made->show((string) $request->user()->id, (string) $request->attributes->get('api_key_id', ''), $result), null, false);

        return response()->json($out, $response->getStatusCode());
    }

    private function answer(Request $request, AssistantService $assistant, Approvals $approvals): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'tz' => ['nullable', 'string', 'max:64'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:2000'],
            // Lane voice-loop (W-0551): the listening session of the loop, and whether the words came without the wake word.
            'session' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
            'wakeless' => ['nullable', 'boolean'],
        ]);
        $uid = (string) $request->user()->id;
        // W-0588 - a spoken turn joins the one conversation of the person who owns the voice key, the same one the drawer shows.
        $one = app(\App\Services\Assistant\OneConversation::class);
        $device = $one->device(null, 'voice', 'key:'.(string) $request->attributes->get('api_key_id', ''));
        // A turn answered with no model (a decision or a command) is stored as the spoken words and the spoken answer.
        $keep = function (string $text, ?string $tool = null) use ($one, $uid, $data, $device): void {
            // Lane sec-injection (W-0657): the words about to be said are noted, so the assistant's own voice cannot approve a card.
            OwnSpeech::remember($uid, $text);
            if ($one->ready()) {
                $one->finish($one->begin($uid, $data['message'], 'spoken', $device), $uid, ['text' => $text, 'mode' => 'router', 'tool' => $tool, 'answered_by' => self::RULES], 'spoken', $device);
            }
        };
        // Lane locked-assistant (W-0608): the last check for a spoken answer that no model made. A room answer never names a locked item.
        $sealed = fn (string $text): string => \App\Services\Assistant\CommandTurn::seal($uid, $text);
        // Lane brain-voices (W-0732): every spoken answer names the voice of the brain that holds the conversation, read after the answer.
        // The display is also marked as running, so its household's local model stays loaded (W-0744).
        $voice = function () use ($uid, $request, $one): array {
            $keyId = (string) $request->attributes->get('api_key_id', '');
            $roster = app(\App\Services\Assistant\Brain\BrainRoster::class);
            rescue(fn () => $roster->seen($uid, $keyId), null, false);

            $cid = $one->ready() ? $one->current($uid)?->id : null;

            return (array) rescue(fn () => $roster->forDisplay($uid, $keyId, $cid !== null ? (string) $cid : null), ['voice' => null, 'voice_brain' => null], false);
        };
        // Lane voice-loop (W-0551): a yes or no inside the approval window of this session and key decides that request.
        // Words without the wake word that are not such an answer are ignored: nothing runs and nothing is kept.
        $session = (string) ($data['session'] ?? '');
        $keyId = (string) $request->attributes->get('api_key_id', '');
        $window = app(ApprovalWindow::class);
        $answered = $window->answer($uid, $session, $keyId, $data['message']);
        if ($answered === null && ! empty($data['wakeless'])) {
            // Work row W-0629: during the speaker's own live workout "done", "next" and "pause" need no wake word.
            // With no live workout the same words are ignored like every other word without the wake word. The words are not kept.
            $step = rescue(fn () => app(\App\Services\Workouts\SpokenWorkout::class)->wakeless($uid, $data['message']), null, false);
            if (is_string($step)) {
                $step = $sealed($step);
                OwnSpeech::remember($uid, $step);

                return response()->json(['mode' => 'command', 'text' => $step, 'speech' => $step, 'follow' => false, 'approval_window' => 0, 'answered_by' => self::RULES] + $voice());
            }

            return response()->json(['mode' => 'ignored', 'text' => '', 'speech' => '', 'follow' => false, 'approval_window' => 0]);
        }
        // Lane assistant-modes (W-0733): the mode of the display this key speaks through. A mode name changes the mode. In a
        // dictation mode the words are typed into the focused field and only the words that end dictation act. Other words are
        // read against the mode's primed words and go on. Dictated text is not kept in the conversation.
        if ($answered === null) {
            $moded = rescue(fn () => app(\App\Services\Assistant\Modes\ModeVoice::class)->turn($uid, $keyId, $data['message']), null);
            if (is_array($moded) && $moded['reply'] !== null) {
                if (empty($moded['dictated'])) {
                    $keep($moded['reply']['speech']);
                }

                return response()->json($moded['reply'] + ['answered_by' => self::RULES]);
            }
            if (is_array($moded)) {
                $data['message'] = $moded['message'];
            }
        }
        if ($answered !== null) {
            $said = $sealed($answered['said']);
            $keep($said, $answered['tool']);

            return response()->json(['mode' => 'decision', 'text' => $said, 'speech' => $said, 'follow' => false, 'approval_window' => 0, 'answered_by' => self::RULES] + $voice());
        }
        // Work row W-0545, operator ruling 2026-12-20: the answer to "Go live on this box and on ...?". It comes before the
        // approvals, so a yes to this question approves no other request.
        $live = app(\App\Services\Assistant\Voice\PersonalRoomVoice::class)->answer($uid, $data['message']);
        if ($live !== null) {
            $live = $sealed($live);
            if ($live !== '') {
                $keep($live);
            }

            return response()->json(['mode' => 'command', 'text' => $live, 'speech' => $live, 'follow' => $live === '', 'approval_window' => 0, 'answered_by' => self::RULES] + $voice());
        }
        $confirm = app(\App\Services\Assistant\Voice\SpokenConfirmation::class);
        $confirm::$asked = null;
        $said = $approvals->spoken($uid, $data['message'], $keyId);
        if ($said === __('Approved.')) {
            // The request just approved by voice may stand for an assistant tool. It runs now, and its answer is spoken.
            $row = \Illuminate\Support\Facades\DB::table('assistant_approvals')->where('user_id', $uid)->where('status', 'approved')->where('decided_via', 'voice')
                ->whereNotNull('tool')->whereNull('result')->orderByDesc('decided_at')->first(['id', 'tool']);
            $ran = $row ? app(\App\Services\Assistant\AssistantService::class)->runApproved($uid, (string) $row->id) : null;
            $said = $ran !== null ? __('Approved.').' '.$ran : $said;
            $ranTool = $ran !== null ? (string) $row->tool : null;
        }
        if ($said !== null) {
            $said = $sealed($said);
            $keep($said, $ranTool ?? null);

            // Ruling flow-voice-only-acts (2026-12-19): the answer was the read-back of a high risk request. The next yes or no
            // of this session and key answers it with no wake word.
            $open = $confirm::$asked !== null ? $window->open($uid, $session, $keyId, $confirm::$asked, $said) : 0;

            return response()->json(['mode' => 'decision', 'text' => $said, 'speech' => $said, 'follow' => false, 'approval_window' => $open, 'answered_by' => self::RULES] + $voice());
        }
        // W-1113: the assistant this voice key talks to now ("talk to the network administrator"). Its own turn takes the words
        // that are no command of the room. When the person lost the right to talk to it, they hear that and the voice is free again.
        $assistants = app(\App\Services\Assistant\Sessions\SpokenAssistants::class);
        $with = $one->ready() ? $assistants->at($uid) : null;
        $said = $with['said'] ?? ($with !== null ? $assistants->fresh($with, $uid, $data['message']) : null);
        if ($said !== null) {
            $keep($said = $sealed($said));

            return response()->json(['mode' => 'command', 'text' => $said, 'speech' => $said, 'follow' => false, 'answered_by' => self::RULES] + $voice());
        }
        // Lane wj-typed-acts: the fixed commands run through their one owner, the same one a typed turn uses.
        $command = app(\App\Services\Assistant\CommandTurn::class)->run($uid, $data['message'], $data['tz'] ?? null, $with !== null ? $assistants::STEPS : null);
        if ($command !== null) {
            $done = $command['said'];
            $keep($done);

            return response()->json(['mode' => 'command', 'text' => $done, 'speech' => $done, 'follow' => str_contains($done, '?'), 'open' => $command['open'], 'answered_by' => self::RULES] + $voice());
        }
        if ($with !== null) {
            $reply = $assistants->turn($with, $uid, $data['message'], $device);
        } elseif ($one->ready()) {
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
        // Lane voice-loop (W-0551): a failure is said in one plain sentence that says what to do, even with reading aloud off.
        // A model answer keeps its own words; the display still shows the sentence.
        $fault = VoiceFailures::fromReply($reply);
        if ($fault !== null && in_array($reply['mode'] ?? '', ['error', 'router'], true)) {
            $speech = VoiceFailures::sentence($fault);
        }
        $speech = mb_substr($speech, 0, 1200);
        // Rulings flow-voice-only-acts and voice-real-civic-act (2026-12-19): a high risk request (a form filing) is read back
        // in full, whatever the person's choices for short answers or reading aloud, and the yes is asked for. A person with
        // no screen confirms it by voice (SpokenConfirmation). The card stays on the screen.
        if (($reply['denied'] ?? null) === 'approval-pending' && ($reply['approval']['risk'] ?? null) === 'high' && is_string($reply['approval']['id'] ?? null)) {
            $card = \Illuminate\Support\Facades\DB::table('assistant_approvals')->where('id', $reply['approval']['id'])->where('user_id', $uid)->where('status', 'pending')->first();
            $readBack = $card !== null ? $confirm->readBack($uid, $card, $keyId) : null;
            if ($readBack !== null) {
                $speech = $sealed($readBack);
            }
        }
        // A request filed for approval opens a short window: the next yes or no needs no wake word.
        // Lane sec-injection (W-0657): the words about to be said are noted, so the assistant's own voice cannot approve a card.
        OwnSpeech::remember($uid, $speech);
        $approvalId = ($reply['denied'] ?? null) === 'approval-pending' && is_string($reply['approval']['id'] ?? null) ? $reply['approval']['id'] : '';
        $open = $approvalId !== '' ? $window->open($uid, $session, $keyId, $approvalId, $speech) : 0;

        return response()->json($reply + ['speech' => $speech, 'follow' => $open === 0 && $speech !== '' && str_contains($tail, '?'),
            'fault' => $fault, 'fault_text' => $fault !== null ? VoiceFailures::sentence($fault) : null, 'approval_window' => $open] + $voice());
    }
}
