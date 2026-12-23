<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Voice\SatelliteVoice;
use App\Services\Assistant\Voice\VoiceFailures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lane voice-satellite (W-0726). The calls of a voice satellite: a small board that hears the wake
 * word and sends the recorded request to the node as audio.
 *
 *   GET  hello   the bounds, the room of the device and the failure sentences the board keeps
 *   POST audio   one piece of the request, raw 16-bit mono samples, in order
 *   POST turn    the request is complete: the node turns it into text and answers through the
 *                same voice path as a full room box (VoiceAssistantApiController::turn)
 *   POST speak   the node turns a text into speech and returns a WAV file
 *
 * Every call needs the key of a paired voice device. A removed device is refused by the key check
 * at its next call. A room the board names must be the room the device was paired for.
 */
class VoiceSatelliteApiController extends Controller
{
    public function __construct(private readonly SatelliteVoice $satellite) {}

    public function hello(Request $request): JsonResponse
    {
        $row = $this->device($request);
        $b = $this->satellite->bounds();

        return response()->json([
            'room' => $this->satellite->roomName((string) $request->user()->id, $this->keyId($request), $row),
            'chunk_max_bytes' => $b['chunk_max_bytes'], 'max_seconds' => $b['max_seconds'], 'rates' => $b['rates'],
            'speak_max_chars' => $b['speak_max_chars'],
            'sentences' => $this->satellite->storedSentences(),
        ]);
    }

    public function audio(Request $request): JsonResponse
    {
        $this->device($request);
        $utterance = (string) $request->header('X-Utterance', '');
        $seq = (string) $request->header('X-Seq', '');
        $rate = (string) $request->header('X-Rate', '');
        abort_unless(preg_match('/^[a-f0-9]{16,64}$/', $utterance) === 1 && ctype_digit($seq) && ctype_digit($rate), 422, __('The piece of audio has no request id, number or sample rate.'));
        $refused = $this->satellite->addChunk($this->keyId($request), $utterance, (int) $seq, (int) $rate, (string) $request->getContent());
        abort_if($refused !== null, $refused[0] ?? 422, $refused[1] ?? '');

        return response()->json(['ok' => true, 'next' => (int) $seq + 1], 202);
    }

    public function turn(Request $request, AssistantService $assistant, Approvals $approvals): JsonResponse
    {
        $this->device($request);
        $data = $request->validate([
            'utterance' => ['required', 'string', 'regex:/^[a-f0-9]{16,64}$/'],
            'tz' => ['nullable', 'string', 'max:64'],
            'history' => ['nullable', 'array', 'max:20'],
            'history.*.role' => ['nullable', 'string', 'max:12'],
            'history.*.text' => ['nullable', 'string', 'max:2000'],
            'session' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
            'wakeless' => ['nullable', 'boolean'],
            // Lane F29-W4: the closed token of a guided flow the board holds (SpokenCarry).
            'carry' => ['nullable', 'string', 'max:24000'],
        ]);
        $audio = $this->satellite->take($this->keyId($request), $data['utterance']);
        abort_if($audio === null, 410, __('The audio of this request is gone. Say it again.'));
        // Lane satellite-node (W-0726): a satellite node that cannot process speech sends it to the person's main node.
        if (\App\Services\Satellite\VoiceRelay::sendsToMain()) {
            $answer = app(\App\Services\Satellite\VoiceRelay::class)->turn($request->user(), $audio, array_intersect_key($data, array_flip(['session', 'tz', 'history', 'wakeless'])));
            unset($audio);
            // Lane wi-voice-state-card: a record the main box made shows as a card on the screen of this board. Its id is on the main box.
            $remote = \App\Services\Assistant\TurnResult::clean($answer['result'] ?? null, true);
            unset($answer['result']);
            if ($remote !== null) {
                $answer['result'] = $remote;
                rescue(fn () => app(\App\Services\Assistant\TurnResult::class)->show((string) $request->user()->id, $this->keyId($request), $remote), null, false);
            }

            return response()->json($answer + ['heard' => '']);
        }
        try {
            $heard = $this->satellite->transcribe($audio['pcm'], $audio['rate']);
        } catch (\Throwable $e) {
            report($e);
            $said = VoiceFailures::sentence('stt_down');

            return response()->json(['mode' => 'error', 'text' => $said, 'speech' => $said, 'heard' => '', 'follow' => false,
                'fault' => 'stt_down', 'fault_text' => $said, 'approval_window' => 0]);
        } finally {
            // The joined audio is dropped as soon as it is text.
            unset($audio);
        }
        $heard = mb_substr($heard, 0, 2000);
        if ($heard === '') {
            // Nothing was said. The board goes back to listening for the wake word.
            return response()->json(['mode' => 'ignored', 'text' => '', 'speech' => '', 'heard' => '', 'follow' => false, 'approval_window' => 0]);
        }
        // Lane F29-W4: words for a guided flow run the flow turn, as at a room box, for this board's room.
        // The words of a sealed step (a ballot's order) are not shown, not kept and not sent back.
        $flow = app(\App\Services\Flows\Spoken\SpokenSatellite::class)->turn($request->user(), $this->keyId($request), $heard, $data['carry'] ?? null);
        if ($flow !== null) {
            unset($heard);

            return response()->json($flow)->header('Cache-Control', 'no-store');
        }
        // Lane wi-voice-state-card: the words are written down. The screen of this board goes from "writing down your words" to thinking, with the words.
        rescue(function () use ($request, $heard) {
            $uid = (string) $request->user()->id;
            $box = \App\Services\Assistant\Voice\VoiceBox::ofKey($uid, $this->keyId($request));
            app(\App\Services\Assistant\Voice\VoiceLoopState::class)->put($uid, 'thinking', null, null, null, $box);
            app(Approvals::class)->setPresence($uid, 'thinking', $heard, null, $box);
        }, null, false);
        // The same voice path as a full room box, as the key's owner, with the same session and approval window.
        $sub = Request::create('/api/v1/assistant/voice', 'POST', array_filter([
            'message' => $heard, 'tz' => $data['tz'] ?? null, 'history' => $data['history'] ?? null,
            'session' => $data['session'] ?? null, 'wakeless' => $data['wakeless'] ?? null,
        ], fn ($v) => $v !== null));
        $sub->headers->set('Accept', 'application/json');
        $user = $request->user();
        $sub->setUserResolver(fn () => $user);
        $sub->attributes->set('api_key_id', $this->keyId($request));
        $reply = app(VoiceAssistantApiController::class)->turn($sub, $assistant, $approvals);
        $out = $reply->getData(true);

        return response()->json((is_array($out) ? $out : []) + ['heard' => $heard], $reply->getStatusCode());
    }

    public function speak(Request $request): Response
    {
        $this->device($request);
        $b = $this->satellite->bounds();
        // Lane satellite-node (W-0726): the board may name the voice of the brain that answered.
        $d = $request->validate(['text' => ['required', 'string', 'max:'.$b['speak_max_chars']], 'voice' => ['nullable', 'string', 'regex:'.\App\Services\Satellite\VoiceRelay::VOICE_NAME]]);
        $voice = isset($d['voice']) && $d['voice'] !== '' ? (string) $d['voice'] : null;
        if (\App\Services\Satellite\VoiceRelay::sendsToMain()) {
            $wav = app(\App\Services\Satellite\VoiceRelay::class)->speak($request->user(), trim($d['text']), $voice);
            if ($wav === null) {
                return response(json_encode(['fault' => 'node_down', 'message' => VoiceFailures::sentence('node_down')]), 503, ['Content-Type' => 'application/json']);
            }

            return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
        }
        try {
            $wav = $this->satellite->speak(trim($d['text']), $voice);
        } catch (\Throwable $e) {
            report($e);

            return response(json_encode(['fault' => 'tts_down', 'message' => VoiceFailures::sentence('tts_down')]), 503, ['Content-Type' => 'application/json']);
        }
        abort_if(strlen($wav) > $b['reply_max_bytes'], 413, __('The spoken answer is too long.'));

        // The speech is made for this answer and kept nowhere.
        return response($wav, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'no-store']);
    }

    private function keyId(Request $request): string
    {
        return (string) $request->attributes->get('api_key_id', '');
    }

    /** The paired device behind the key. Refuses a key that is not a paired device's, and a room that is not the device's. */
    private function device(Request $request): object
    {
        [$row, $refusal] = $this->satellite->device((string) $request->user()->id, $this->keyId($request), $request->header('X-Room'));
        if ($row === null) {
            throw new HttpException(403, $refusal === 'room'
                ? __('This satellite was paired for another room. Pair it again for this room.')
                : __('Only a paired voice device can send audio. Pair it under Settings, Apps and devices.'));
        }
        $this->satellite->seen($row);

        return $row;
    }
}
