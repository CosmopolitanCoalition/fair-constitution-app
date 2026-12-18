<?php

namespace App\Http\Middleware;

use App\Services\Assistant\Voice\SpeechStyle;
use App\Services\Assistant\Voice\VoiceConfirm;
use App\Services\HomeRooms\RoomScreens;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane voice-sounds (W-0731) - adds the "confirm" field to the reply of a spoken request.
 *
 * via "voice": the room loop's request (POST /api/v1/assistant/voice). The room is the room of the
 * paired microphone behind the voice key.
 * via "display": the assistant of a display (POST /node/assistant/chat). Only a spoken turn gets the
 * field. The room is the room of the paired screen.
 *
 * The reply is read as it is. Nothing in it changes but the new fields. VoiceConfirm decides the
 * "confirm" field. SpeechStyle gives the "speech_style" field (lane voice-quality), when the person or
 * the room chose a speed, a speech volume or a voice.
 */
class AttachVoiceConfirm
{
    public function handle(Request $request, Closure $next, string $via = 'voice'): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200 || $request->user() === null) {
            return $response;
        }
        if ($via === 'display' && $request->input('channel') !== 'spoken') {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || ($data['mode'] ?? '') === 'ignored') {
            return $response;
        }
        try {
            $confirm = app(VoiceConfirm::class);
            $uid = (string) $request->user()->id;
            $room = $via === 'display'
                ? rescue(fn () => app(RoomScreens::class)->roomOf($request), null, false)
                : $confirm->roomOfKey($uid, (string) $request->attributes->get('api_key_id', ''));
            $kind = match ($data['mode'] ?? '') {
                'command' => 'command',
                'decision' => 'decision',
                default => 'answer',
            };
            $text = (string) ($data['speech'] ?? $data['text'] ?? '');
            $fault = is_string($data['fault'] ?? null) ? $data['fault'] : null;
            // A failure with reading aloud off has no speech. Its one plain sentence is said instead.
            if (trim($text) === '' && $fault !== null && is_string($data['fault_text'] ?? null)) {
                $text = $data['fault_text'];
            }
            $data['confirm'] = $confirm->decide($kind, $text, $data, $fault, $confirm->prefs($uid, $room));
            // Lane voice-quality: the speed, the speech volume and the voice of the person in this room.
            $style = rescue(fn () => app(SpeechStyle::class)->forReply($uid, $room), [], true);
            if ($style !== []) {
                $data['speech_style'] = $style;
            }
            $response->setData($data);
        } catch (\Throwable $e) {
            // A reply without the field is spoken as before. The request itself never fails here.
            report($e);
        }

        return $response;
    }
}
