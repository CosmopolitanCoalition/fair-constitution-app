<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Voice\SpokenDoor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Work row W-0532: the Alexa channel. An Alexa skill of the person posts each request here
 * (POST /api/v1/assistant/alexa). The words reach the same assistant, the same tools and the same
 * permissions as the words of a room microphone (SpokenDoor).
 *
 * The guards:
 *   the key        the skill is linked to one person (account linking). The key of that person
 *                  rides in the request and is checked by the key door (scope assistant:alexa).
 *                  A removed key stops the skill at once.
 *   the skill      when this box names its skill (ALEXA_SKILL_ID in .env), another skill is refused.
 *   the time       a request older or newer than 150 seconds is refused, so a copied request
 *                  cannot be sent again later.
 *
 * The skill needs one intent with one slot that takes free words (type AMAZON.SearchQuery). The
 * example model is scripts/alexa/interaction-model.example.json; the guide is voice-assistant/ALEXA.md.
 */
class AlexaApiController extends Controller
{
    /** Seconds a request may differ from the clock of this box (the bound Amazon names). */
    public const FRESH_SECONDS = 150;

    public function handle(Request $request, SpokenDoor $door): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:8'],
            'request' => ['required', 'array'],
            'request.type' => ['required', 'string', 'max:60'],
            'request.timestamp' => ['required', 'string', 'max:40'],
            'request.intent.name' => ['sometimes', 'string', 'max:120'],
            'request.intent.slots' => ['sometimes', 'array', 'max:10'],
            'session.sessionId' => ['sometimes', 'string', 'max:200'],
            'session.application.applicationId' => ['sometimes', 'string', 'max:200'],
            'context.System.application.applicationId' => ['sometimes', 'string', 'max:200'],
        ]);
        try {
            $at = Carbon::parse((string) $request->input('request.timestamp'));
        } catch (\Throwable) {
            abort(400, __('The time of the request cannot be read.'));
        }
        abort_if(abs(now()->getTimestamp() - $at->getTimestamp()) > self::FRESH_SECONDS, 400, __('The request is too old.'));
        $skill = (string) ($request->input('context.System.application.applicationId') ?? $request->input('session.application.applicationId') ?? '');
        $own = trim((string) config('services.alexa.skill_id', ''));
        abort_if($own !== '' && ! hash_equals($own, $skill), 403, __('This skill is not the skill of this box.'));

        $type = (string) $request->input('request.type');
        if ($type === 'LaunchRequest') {
            return $this->say(__('Yes? Say what you need.'), false);
        }
        if ($type === 'SessionEndedRequest') {
            return response()->json(['version' => '1.0', 'response' => new \stdClass]);
        }
        if ($type !== 'IntentRequest') {
            return $this->say(__('I cannot do that from here.'), true);
        }
        $intent = (string) $request->input('request.intent.name', '');
        if (in_array($intent, ['AMAZON.StopIntent', 'AMAZON.CancelIntent', 'AMAZON.NavigateHomeIntent'], true)) {
            return $this->say(__('Goodbye.'), true);
        }
        if ($intent === 'AMAZON.HelpIntent' || $intent === 'AMAZON.FallbackIntent') {
            return $this->say(__('Say ask, then your words. For example: ask what is on today.'), false);
        }
        $words = $this->words($request);
        if ($words === '') {
            return $this->say(__('I did not hear your words. Say them again.'), false);
        }
        $session = 'alexa-'.substr(hash('sha256', (string) $request->input('session.sessionId', $skill)), 0, 40);
        $reply = $door->turn($request->user(), (string) $request->attributes->get('api_key_id', ''), $words, $session);
        $speech = $reply['speech'] !== '' ? $reply['speech'] : __('Done.');

        return $this->say($speech, ! $reply['follow']);
    }

    /** The free words of the request: the first slot that holds a value. A yes or no intent is its own word. */
    private function words(Request $request): string
    {
        $intent = (string) $request->input('request.intent.name', '');
        if ($intent === 'AMAZON.YesIntent') {
            return 'yes';
        }
        if ($intent === 'AMAZON.NoIntent') {
            return 'no';
        }
        foreach ((array) $request->input('request.intent.slots', []) as $slot) {
            $value = is_array($slot) ? ($slot['value'] ?? null) : null;
            if (is_string($value) && trim($value) !== '') {
                return trim(mb_substr($value, 0, SpokenDoor::WORDS_MAX));
            }
        }

        return '';
    }

    private function say(string $text, bool $end): JsonResponse
    {
        // Alexa reads at most 8000 characters. A spoken answer of the door is far shorter.
        $response = ['outputSpeech' => ['type' => 'PlainText', 'text' => mb_substr($text, 0, 6000)], 'shouldEndSession' => $end];
        if (! $end) {
            $response['reprompt'] = ['outputSpeech' => ['type' => 'PlainText', 'text' => __('Are you still there?')]];
        }

        return response()->json(['version' => '1.0', 'response' => $response]);
    }
}
