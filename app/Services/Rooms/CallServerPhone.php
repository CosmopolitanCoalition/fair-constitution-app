<?php

namespace App\Services\Rooms;

use App\Models\GuestCallSeat;
use App\Services\Matrix\LiveKitTokenService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * W-1118 - brings a telephone call into a room of the call server.
 *
 * The call server (LiveKit) has a telephone part, the container livekit_sip. It calls a telephone address and
 * puts who answers into one room. Here the address is the phone stream program of this box, which holds the
 * sound of the caller: no telephone port of the box is open to the outside.
 *
 * The person on the telephone gets the name and the call identity of their guest seat. So the host sees them
 * in the list of guests, and Mute and Remove work as for a guest in a browser.
 */
class CallServerPhone
{
    public const PATH = '/twirp/livekit.SIP/CreateSIPParticipant';

    /** The longest one telephone call stays in a room. */
    public const MAX_SECONDS = 14400;

    public function __construct(private readonly LiveKitTokenService $tokens, private readonly LiveKitRoomAdmin $server) {}

    /**
     * Asks the call server to call the phone stream program. $extension is the name the program made for this one
     * call; it answers no other. The host is a setting of this box and never comes with a request.
     */
    public function bring(GuestCallSeat $seat, string $extension): void
    {
        if ((string) config('matrix.livekit.api_key') === '' || (string) config('matrix.livekit.api_secret') === '') {
            throw new RuntimeException(__('Calls are not set up on this box.'));
        }
        $answer = Http::timeout(10)->withToken($this->tokens->phoneToken())->acceptJson()->asJson()->post($this->server->baseUrl().self::PATH, [
            'trunk' => ['hostname' => (string) config('services.phone_stream.sip_host'), 'transport' => 'SIP_TRANSPORT_UDP'],
            'sip_call_to' => $extension,
            'sip_number' => 'room',
            'room_name' => (string) $seat->matrix_room_id,
            'participant_identity' => $seat->identity,
            'participant_name' => $seat->publicName(),
            'participant_metadata' => json_encode(['guest' => true]),
            // The number of the caller is in no part of the room.
            'hide_phone_number' => true,
            'ringing_timeout' => '15s',
            'max_call_duration' => self::MAX_SECONDS.'s',
        ]);
        if (! $answer->successful()) {
            throw new RuntimeException(__('The telephone part of the call server refused the call (HTTP :status).', ['status' => $answer->status()]));
        }
    }
}
