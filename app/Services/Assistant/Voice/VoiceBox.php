<?php

namespace App\Services\Assistant\Voice;

use App\Services\Assistant\Modes\DisplayModes;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane wi-voice-state-card: the box a voice loop speaks from, and the box a screen shows.
 *
 * One person can have more than one voice loop: the main box and a helper box in another room.
 * Each loop keeps its state under its own box, so two loops of one owner do not overwrite each
 * other. The box of a loop is the display its key speaks through (DisplayModes::forVoiceKey):
 * a device paired for screen and voice is its own box, a microphone paired alone is the box of
 * the screen in its room.
 *
 * Three cache entries are written for each state:
 *   <prefix>:<uid>                 the newest state of any loop of the person (a browser not bound to a box)
 *   <prefix>:<uid>:box:<box>       the state of that box
 *   <prefix>:<uid>:unbound         the newest state of a loop whose key is not a paired device
 * A screen bound to a box reads its own box first. When its box has no loop, it reads the loop
 * that is not a paired device (the main box's own loop), never the loop of another paired box.
 */
final class VoiceBox
{
    /**
     * The box of a voice key. A turn with no key (a request another box relayed here) has no box
     * and is shown only to a browser that is not bound to a box.
     *
     * @return array{box: ?string, bound: bool}
     */
    public static function ofKey(string $userId, string $apiKeyId): array
    {
        if ($apiKeyId === '') {
            return ['box' => null, 'bound' => true];
        }
        $bound = (bool) rescue(fn () => Schema::hasTable('device_pairings')
            && DB::table('device_pairings')->where('api_key_id', $apiKeyId)->where('user_id', $userId)->where('status', 'paired')->exists(), false, false);

        return ['box' => DisplayModes::forVoiceKey($userId, $apiKeyId), 'bound' => $bound];
    }

    /**
     * What a screen reads: "key:<id>" for a display a device key opened, "kiosk" for a display with
     * no device key, null for a person's own browser (not bound to a box).
     */
    public static function ofScreen(?Request $request): ?string
    {
        if ($request === null || ! DisplaySession::isKiosk($request)) {
            return null;
        }
        $key = DisplaySession::key($request);

        return str_starts_with($key, 'key:') ? $key : 'kiosk';
    }

    /**
     * The cache keys one state is written to. The first one is the box's own entry when there is a box.
     *
     * @param  array{box: ?string, bound: bool}  $box
     * @return list<string>
     */
    public static function writeKeys(string $prefix, string $userId, array $box): array
    {
        $keys = [];
        if ($box['box'] !== null) {
            $keys[] = $prefix.':'.$userId.':box:'.$box['box'];
        }
        $keys[] = $prefix.':'.$userId;
        if ($box['box'] !== null && ! $box['bound']) {
            $keys[] = $prefix.':'.$userId.':unbound';
        }

        return $keys;
    }

    /**
     * The cache keys a screen reads, in order. The first one that holds an entry is shown.
     *
     * @return list<string>
     */
    public static function readKeys(string $prefix, string $userId, ?string $screen): array
    {
        return match (true) {
            $screen === null => [$prefix.':'.$userId],
            $screen === 'kiosk' => [$prefix.':'.$userId.':unbound'],
            default => [$prefix.':'.$userId.':box:'.$screen, $prefix.':'.$userId.':unbound'],
        };
    }
}
