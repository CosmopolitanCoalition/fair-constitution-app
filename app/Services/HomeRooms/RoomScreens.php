<?php

namespace App\Services\HomeRooms;

use App\Services\Assistant\TurnRedactor;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the screens of a room show about the assistant (room-behaviour lane, W-0560, W-0563).
 *
 * The state of a room is kept in the cache for two minutes, never in the database:
 *   listening   the assistant listens in this room
 *   speaking    the assistant answers in this room
 *   elsewhere   another room took the turn; the screen names that room
 *   idle        nothing happens
 *
 * The answer text is kept with the person it is for. A screen shows the text only while that
 * person is signed in on it, and never in guest mode or while the screen is locked. Every other
 * screen shows the state alone. A shared display never shows one person's answer to another.
 */
class RoomScreens
{
    /** Seconds a room state is kept. */
    public const SECONDS = 120;

    /** Puts the state of one room. $for is the person an answer is for, or null. */
    public function put(string $roomId, string $state, ?string $roomName = null, ?string $answeredIn = null, ?string $reply = null, ?string $for = null): void
    {
        if ($reply !== null && TurnRedactor::isBallot($reply)) {
            // Words of a ballot choice are not kept, not even for two minutes.
            $reply = __(TurnRedactor::BALLOT);
        }
        Cache::put(self::key($roomId), [
            'state' => $state, 'room' => $roomName, 'answered_in' => $answeredIn,
            'reply' => $reply !== null ? mb_substr($reply, 0, 2000) : null, 'for' => $for, 'at' => time(),
        ], self::SECONDS);
    }

    public function clear(string $roomId): void
    {
        Cache::forget(self::key($roomId));
    }

    /** @return array<string, mixed>|null the raw state of a room, for the services of this lane */
    public function raw(string $roomId): ?array
    {
        $s = Cache::get(self::key($roomId));

        return is_array($s) ? $s : null;
    }

    /**
     * What this screen shows: its room, the room's rules and the assistant state. The answer text
     * is in it only for the person it is for.
     *
     * @return array{room: ?array<string, mixed>, state: array<string, mixed>}
     */
    public function forScreen(Request $request): array
    {
        $room = $this->roomOf($request);
        $idle = ['state' => 'idle', 'answered_in' => null, 'reply' => null];
        if ($room === null) {
            return ['room' => null, 'state' => $idle];
        }
        $info = ['id' => (string) $room->id, 'name' => (string) $room->name, 'camera_allowed' => RoomRules::cameraAllowed($room),
            'listening_allowed' => RoomRules::refusal($room) === null, 'quiet_now' => RoomRules::quietNow($room)];
        $s = $this->raw((string) $room->id);
        if ($s === null) {
            return ['room' => $info, 'state' => $idle];
        }
        $userId = (string) ($request->user()?->getAuthIdentifier() ?? '');
        $mine = $userId !== '' && ($s['for'] ?? null) === $userId && DisplaySession::mode($request) === null;

        return ['room' => $info, 'state' => [
            'state' => (string) $s['state'], 'answered_in' => $s['answered_in'] ?? null,
            'reply' => $mine ? ($s['reply'] ?? null) : null,
        ]];
    }

    /** True unless this request comes from a screen in a room set to no camera. */
    public function cameraAllowed(Request $request): bool
    {
        $room = $this->roomOf($request);

        return $room === null || RoomRules::cameraAllowed($room);
    }

    /** The room of the paired screen behind this request, or null. */
    public function roomOf(Request $request): ?object
    {
        $deviceId = $this->deviceOf($request);
        if ($deviceId === null || ! Schema::hasTable('home_room_devices')) {
            return null;
        }
        $roomId = DB::table('home_room_devices')->where('device_id', $deviceId)->where('kind', 'screen')->value('room_id');

        return $roomId ? DB::table('home_rooms')->where('id', $roomId)->whereNull('deleted_at')->first() : null;
    }

    /**
     * The paired screen behind this request: a TV kiosk session that a device key opened. The
     * session keeps the id of that key through every change of person. Read the way ScreenActs reads it.
     */
    private function deviceOf(Request $request): ?string
    {
        if (! DisplaySession::isKiosk($request)) {
            return null;
        }
        $keyId = (string) ($request->session()->get('display.device') ?: $request->session()->get('kiosk_key', ''));
        if (preg_match('/^[A-Za-z0-9\-]{1,60}$/', $keyId) !== 1) {
            return null;
        }
        $id = Cache::remember('rmb:dev:'.$keyId, 300, fn () => (string) rescue(fn () => DB::table('device_pairings')->where('api_key_id', $keyId)->where('status', 'paired')->value('id'), '', false));

        return $id !== '' ? (string) $id : null;
    }

    private static function key(string $roomId): string
    {
        return 'rmb:room:'.$roomId;
    }
}
