<?php

namespace App\Services\Display;

use App\Services\Assistant\Modes\DisplayModes;
use App\Support\DisplaySession;
use Illuminate\Http\Request;

/**
 * Lane voice-join - the one name of the display behind a request.
 *
 * The voice loop, the typed assistant and the kiosk browser all name a display here, so a layout
 * changed by voice is the layout the screens page reads, and an action recorded on one path is
 * undone from the other.
 *
 *   a request with a device key (the voice loop)   the display that key speaks through: its own
 *                                                  screen, or the screen of the room of a microphone
 *                                                  paired alone (DisplayModes::forVoiceKey)
 *   a TV kiosk session                             "key:" and the device key that opened the session
 *   any other session                              "own", the person's own devices
 *
 * A device key and a kiosk session of the same paired screen give the same name: "key:" and the
 * id of that screen's device key.
 */
class DisplayKey
{
    /** The request attribute that keeps the answer for the rest of the request. */
    private const KEPT = 'vcj_display_key';

    /** The name of the display for layouts, undo and the screens page. */
    public static function of(Request $request): string
    {
        $apiKey = self::apiKey($request);
        if ($apiKey === null) {
            return $request->hasSession() ? DisplaySession::key($request) : 'own';
        }
        // The room of a device key is read once for each request and each key: a few small reads by index.
        $kept = $request->attributes->get(self::KEPT);
        if (is_array($kept) && ($kept['for'] ?? null) === $apiKey && is_string($kept['key'] ?? null)) {
            return $kept['key'];
        }
        $user = $request->user();
        $uid = $user !== null ? (string) $user->getAuthIdentifier() : '';
        $key = $uid !== '' ? DisplayModes::forVoiceKey($uid, $apiKey) : 'key:'.$apiKey;
        $request->attributes->set(self::KEPT, ['for' => $apiKey, 'key' => $key]);

        return $key;
    }

    /**
     * The name of the display for its mode, or null when no mode is kept for it: a guest, a locked
     * display, or a person's own device. A mode belongs to a room screen.
     */
    public static function forMode(Request $request, string $userId): ?string
    {
        $apiKey = self::apiKey($request);
        if ($apiKey !== null) {
            return DisplayModes::forVoiceKey($userId, $apiKey);
        }
        if (! DisplaySession::isKiosk($request)) {
            return null;
        }

        return DisplayModes::displayKeyFor($request);
    }

    /** The device key of the request, or null when the request has none. */
    private static function apiKey(Request $request): ?string
    {
        $key = (string) $request->attributes->get('api_key_id', '');

        return $key !== '' && preg_match('/^[A-Za-z0-9\-]{1,60}$/', $key) === 1 ? $key : null;
    }
}
