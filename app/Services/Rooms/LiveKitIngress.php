<?php

namespace App\Services\Rooms;

use App\Services\Broadcast\Broadcasts;
use App\Services\Matrix\LiveKitTokenService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Work row W-1119, lane 5: the ingress calls of the call server (LiveKit). They bring a stream that already arrives at
 * the stream server of this box into one room, as one participant.
 *
 *   POST <url>/twirp/livekit.Ingress/<Method>, JSON body, with a server token that holds ingressAdmin.
 *
 * The call server does not do the work itself. It asks the program "stream_ingress" (livekit/ingress,
 * docker-compose.yml, profile streams-in) through its queue. That program reads the stream (input URL_INPUT, an srt
 * address inside the box), encodes it once and publishes it.
 *
 * The stream is published as a shared screen with its sound. So every window that shows a call shows it large and whole,
 * and a broadcast and a recording of the room have it too.
 *
 * App\Services\Rooms\StreamsIn is the one caller and holds every rule.
 */
class LiveKitIngress
{
    public const SERVICE = '/twirp/livekit.Ingress/';

    /** The start of a stream waits for the program that reads it. */
    public const TIMEOUT_SECONDS = 8;

    public function __construct(private readonly LiveKitTokenService $tokens, private readonly LiveKitRoomAdmin $server) {}

    /** Brings the stream at the address into the room. Returns the id of the ingress. */
    public function start(string $room, string $identity, string $name, string $address): string
    {
        $response = $this->call('CreateIngress', [
            'input_type' => 'URL_INPUT', 'url' => $address, 'name' => 'statecraft-stream',
            'room_name' => $room, 'participant_identity' => $identity, 'participant_name' => $name,
            'participant_metadata' => (string) json_encode(['stream' => true]),
            'audio' => ['name' => 'stream-sound', 'source' => 'SCREEN_SHARE_AUDIO', 'preset' => 'OPUS_STEREO_96KBPS'],
            'video' => ['name' => 'stream-picture', 'source' => 'SCREEN_SHARE', 'preset' => self::preset()],
        ]);
        $id = (string) ($response->json('ingress_id') ?? '');
        if (! $response->successful() || $id === '') {
            throw new RuntimeException(__('The program that brings a stream into a call did not answer.'));
        }

        return $id;
    }

    /** The state of an ingress: ENDPOINT_BUFFERING, ENDPOINT_PUBLISHING and so on. Null when the call server does not know it. */
    public function state(string $id): ?string
    {
        $response = $this->call('ListIngress', ['ingress_id' => $id]);
        if ($response->status() === 404 || $response->json('code') === 'not_found') {
            return null;
        }
        if (! $response->successful()) {
            throw new RuntimeException(__('The call server did not answer (HTTP :status).', ['status' => $response->status()]));
        }
        $one = $response->json('items.0');

        return is_array($one) ? (string) ($one['state']['status'] ?? 'ENDPOINT_INACTIVE') : null;
    }

    /** Takes the stream out. One that is gone already counts as taken out. */
    public function stop(string $id): void
    {
        $response = $this->call('DeleteIngress', ['ingress_id' => $id]);
        if (! $response->successful() && $response->status() !== 404 && $response->json('code') !== 'not_found') {
            throw new RuntimeException(__('The call server did not answer (HTTP :status).', ['status' => $response->status()]));
        }
    }

    /** The picture size follows the size of this box, like the picture of a broadcast. */
    public static function preset(): string
    {
        [, $height] = Broadcasts::picture('landscape');

        return $height >= 1080 ? 'H264_1080P_30FPS_3_LAYERS' : ($height >= 720 ? 'H264_720P_30FPS_3_LAYERS' : 'H264_540P_25FPS_2_LAYERS');
    }

    private function call(string $method, array $body): Response
    {
        if ((string) config('matrix.livekit.api_key') === '' || (string) config('matrix.livekit.api_secret') === '') {
            throw new RuntimeException(__('Calls are not set up on this box.'));
        }

        return Http::timeout(self::TIMEOUT_SECONDS)->withToken($this->tokens->ingressToken())->acceptJson()->asJson()
            ->post($this->server->baseUrl().self::SERVICE.$method, $body);
    }
}
