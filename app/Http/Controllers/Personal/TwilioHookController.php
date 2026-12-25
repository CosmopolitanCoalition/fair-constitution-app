<?php

namespace App\Http\Controllers\Personal;

use App\Services\Rooms\PhoneRooms;
use App\Support\ReaderLanguage;
use App\Http\Controllers\Controller;
use App\Services\Outside\OutsideThreads;
use App\Services\Outside\PhoneAttendant;
use App\Services\Outside\TwilioChannel;
use App\Services\Outside\TwilioVoice;
use Illuminate\Http\Request;

/**
 * The addresses Twilio posts to for one number (W-0622): an incoming text, an incoming call, the end
 * of a ringing round, a voicemail, and the reports of texts and calls. There is no session. The
 * token in the address names the channel, and the request signature is the guard: a request
 * without a valid X-Twilio-Signature is refused and nothing is stored.
 */
class TwilioHookController extends Controller
{
    public function handle(Request $request, string $token, string $event, ?string $call = null)
    {
        $threads = app(OutsideThreads::class);
        $twilio = app(TwilioChannel::class);
        $channel = $threads->channelByToken($token);
        abort_unless($channel && TwilioChannel::is($channel), 404);
        abort_unless($twilio->verify($request, $channel), 403, __('The signature is not valid.'));
        // Lane reader-language: the spoken menu, the answers of the assistant and a text reply are in the language of the owner of the number.
        ReaderLanguage::useFor((string) $channel->user_id);

        $voice = app(TwilioVoice::class);
        $fields = TwilioChannel::fields($request);
        $xml = match ($event) {
            'sms' => $this->text($threads, $twilio, $channel, $request),
            'sms-status' => $voice->messageStatus($channel, $fields),
            'voice' => $voice->incoming($channel, $fields),
            'dial' => $voice->dialDone($channel, (string) $call, $fields),
            'record' => $voice->recorded($channel, (string) $call, $fields),
            'recording' => $voice->recordingReady($channel, (string) $call, $fields),
            'call-status' => $voice->callStatus($channel, $fields),
            'bridge' => $voice->bridgeDone($channel, $fields),
            // Work row W-0532: the owner's own call reaches the assistant after the PIN.
            'assistant-pin' => $voice->assistantPin($channel, (string) $call, $fields),
            'assistant' => $voice->assistantTurn($channel, (string) $call, $fields),
            // Work row W-0677: the key a caller pressed in the spoken menu.
            'menu' => $voice->menuKey($channel, (string) $call, $fields),
            // The phone assistant: the language key, each thing the caller says, the end of a transfer and the end of a sound stream.
            'attendant-lang' => app(PhoneAttendant::class)->language($channel, (string) $call, $fields),
            'attendant' => app(PhoneAttendant::class)->turn($channel, (string) $call, $fields),
            'attendant-transfer' => app(PhoneAttendant::class)->transferDone($channel, (string) $call, $fields),
            'attendant-stream' => app(PhoneAttendant::class)->streamDone($channel, (string) $call, $fields),
            // W-1118: a caller joins a call of this box: the code, the wait for the host and the end of the sound stream.
            'room-code' => app(PhoneRooms::class)->key($channel, (string) $call, $fields),
            'room-wait' => app(PhoneRooms::class)->wait($channel, (string) $call),
            'room-done' => app(PhoneRooms::class)->done($channel, (string) $call),
            default => null,
        };
        abort_if($xml === null, 404);

        return response($xml, 200)->header('Content-Type', 'text/xml; charset=UTF-8');
    }

    /** An incoming text joins the sender's thread. The empty answer tells Twilio to send no reply. */
    private function text(OutsideThreads $threads, TwilioChannel $twilio, object $channel, Request $request): string
    {
        $threads->take($channel, $twilio->receive($channel, $request));

        return TwilioVoice::twiml();
    }
}
