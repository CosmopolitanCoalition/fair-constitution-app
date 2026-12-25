<?php

namespace App\Services\Rooms;

use App\Services\Matrix\LiveKitTokenService;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Setup flow 18 (W-0783): the server calls to the call server (LiveKit) that a host needs.
 *
 * A pass only limits the moment of joining, so a guest who is removed must be taken out of the
 * live call by the server. These calls go to the room service API of the call server
 * (POST <url>/twirp/livekit.RoomService/<Method>, JSON body) with a short server token that holds
 * roomAdmin for the one room. The token is signed with the same key and secret as every call pass
 * (config matrix.livekit.api_key and api_secret, through LiveKitTokenService::adminToken).
 *
 * The address is config matrix.livekit.url, the address of the call server inside the box. A ws
 * address becomes http and wss becomes https. Each call has a short timeout. A failure throws; the
 * caller decides (the host controls record the removal first, so a down call server never blocks
 * a Remove, the escape-hatch law).
 */
class LiveKitRoomAdmin
{
    public const SERVICE = '/twirp/livekit.RoomService/';

    public const TIMEOUT_SECONDS = 5;

    public function __construct(private readonly LiveKitTokenService $tokens) {}

    /** Takes one participant out of the live call. A participant who is not there counts as removed. */
    public function removeParticipant(string $room, string $identity): bool
    {
        $response = $this->call('RemoveParticipant', $room, ['room' => $room, 'identity' => $identity]);
        if ($response->successful() || $this->notFound($response)) {
            return true;
        }

        throw new RuntimeException(__('The call server did not remove the participant (HTTP :status).', ['status' => $response->status()]));
    }

    /** Mutes (or unmutes) one published track of one participant. */
    public function mutePublishedTrack(string $room, string $identity, string $trackSid, bool $muted = true): bool
    {
        $response = $this->call('MutePublishedTrack', $room, ['room' => $room, 'identity' => $identity, 'track_sid' => $trackSid, 'muted' => $muted]);
        if ($response->successful()) {
            return true;
        }

        throw new RuntimeException(__('The call server did not mute the track (HTTP :status).', ['status' => $response->status()]));
    }

    /**
     * The published tracks of one participant: [{sid, source, type}]. An empty list when the
     * participant is not in the call.
     *
     * @return list<array{sid:string,source:string,type:string}>
     */
    public function tracksOf(string $room, string $identity): array
    {
        $response = $this->call('GetParticipant', $room, ['room' => $room, 'identity' => $identity]);
        if ($this->notFound($response)) {
            return [];
        }
        if (! $response->successful()) {
            throw new RuntimeException(__('The call server did not answer (HTTP :status).', ['status' => $response->status()]));
        }
        $out = [];
        foreach ((array) ($response->json('tracks') ?? []) as $track) {
            if (! is_array($track) || empty($track['sid'])) {
                continue;
            }
            $out[] = ['sid' => (string) $track['sid'], 'source' => (string) ($track['source'] ?? ''), 'type' => (string) ($track['type'] ?? '')];
        }

        return $out;
    }

    /** Mutes every published track of one participant. Returns how many were muted. */
    public function muteAll(string $room, string $identity): int
    {
        $count = 0;
        foreach ($this->tracksOf($room, $identity) as $track) {
            $this->mutePublishedTrack($room, $identity, $track['sid'], true);
            $count++;
        }

        return $count;
    }

    /**
     * Work row W-1119: facts of the running call that every person in it gets at once from the call server, also a call
     * guest and a person of another box. An empty call has nobody to tell, so a missing room counts as told.
     *
     * @param  array<string, bool|string>  $facts
     */
    public function tellRoom(string $room, array $facts): bool
    {
        $response = $this->call('UpdateRoomMetadata', $room, ['room' => $room, 'metadata' => $facts === [] ? '' : json_encode($facts)]);
        if ($response->successful() || $this->notFound($response)) {
            return true;
        }

        throw new RuntimeException(__('The call server did not answer (HTTP :status).', ['status' => $response->status()]));
    }

    /** The room service address: the call server address inside the box, as http or https. */
    public function baseUrl(): string
    {
        $url = rtrim((string) config('matrix.livekit.url'), '/');

        return (string) preg_replace(['#^ws://#i', '#^wss://#i'], ['http://', 'https://'], $url);
    }

    private function call(string $method, string $room, array $body): \Illuminate\Http\Client\Response
    {
        if ((string) config('matrix.livekit.api_key') === '' || (string) config('matrix.livekit.api_secret') === '') {
            throw new RuntimeException(__('Calls are not set up on this box.'));
        }

        return Http::timeout(self::TIMEOUT_SECONDS)
            ->withToken($this->tokens->adminToken($room))
            ->acceptJson()
            ->asJson()
            ->post($this->baseUrl().self::SERVICE.$method, $body);
    }

    private function notFound(\Illuminate\Http\Client\Response $response): bool
    {
        return $response->status() === 404 || ($response->json('code') === 'not_found');
    }
}
