<?php

namespace App\Services\Assistant\Voice;

use App\Http\Controllers\Personal\Api\VoiceAssistantApiController;
use App\Models\User;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantService;
use Illuminate\Http\Request;

/**
 * Work row W-0532. One spoken turn that came in by a channel other than the room loop: an Alexa
 * skill or a phone call. The words go through the SAME door as the words of a room microphone
 * (VoiceAssistantApiController::turn): the same fixed commands, the same tools, the same
 * permissions of the person, the same approval cards. Nothing is decided here.
 *
 * $keyId is the id of the API key the channel proved (Alexa), or '' for a phone call (the call
 * proved itself by the provider signature, the caller number and the PIN).
 * $session names one Alexa session or one call: a yes or no answers a question of that session only.
 */
class SpokenDoor
{
    /** The longest words one turn takes. The door itself refuses more. */
    public const WORDS_MAX = 2000;

    /**
     * @return array{speech: string, follow: bool, mode: string}
     */
    public function turn(User $user, string $keyId, string $words, string $session): array
    {
        $words = trim(mb_substr($words, 0, self::WORDS_MAX));
        if ($words === '') {
            return ['speech' => '', 'follow' => false, 'mode' => 'ignored'];
        }
        $request = Request::create('/api/v1/assistant/voice', 'POST', [
            'message' => $words,
            'session' => substr((string) preg_replace('/[^A-Za-z0-9\-]/', '', $session), 0, 64) ?: null,
        ]);
        $request->headers->set('Accept', 'application/json');
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('api_key_id', $keyId);
        $out = app(VoiceAssistantApiController::class)->turn($request, app(AssistantService::class), app(Approvals::class))->getData(true);
        $speech = trim((string) ($out['speech'] ?? ''));
        if ($speech === '' && is_string($out['fault_text'] ?? null)) {
            $speech = trim($out['fault_text']);
        }

        return [
            'speech' => $speech,
            // The channel keeps listening when the answer asks something, or waits for a yes or no.
            'follow' => ! empty($out['follow']) || (int) ($out['approval_window'] ?? 0) > 0,
            'mode' => (string) ($out['mode'] ?? ''),
        ];
    }
}
