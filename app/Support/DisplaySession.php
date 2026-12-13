<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The state of a shared display, kept in its session under the key "display".
 *
 * A shared display is a TV kiosk session. Its session can carry:
 *   display.household  the household whose members may take over the display
 *   display.mode       "guest" while a guest uses it, "locked" after a guest left, absent otherwise
 *   display.opened_by  "pin" or "passkey" when a member took the display over
 * A request with no session (an API key call) is never a display.
 */
class DisplaySession
{
    public static function isKiosk(Request $request): bool
    {
        return $request->hasSession() && (bool) $request->session()->get('kiosk');
    }

    /** "guest", "locked" or null. */
    public static function mode(Request $request): ?string
    {
        $mode = $request->hasSession() ? $request->session()->get('display.mode') : null;

        return in_array($mode, ['guest', 'locked'], true) ? $mode : null;
    }

    public static function isGuest(Request $request): bool
    {
        return self::mode($request) === 'guest';
    }

    /** True when a member opened this display with their PIN. Such a session cannot change sign-in settings. */
    public static function openedByPin(Request $request): bool
    {
        return $request->hasSession() && $request->session()->get('display.opened_by') === 'pin';
    }

    /** Called in the places that write. A guest changes and saves nothing. */
    public static function refuseGuestWrite(Request $request): void
    {
        abort_if(self::mode($request) !== null, 403, 'Guest mode does not change or save anything.');
    }
}
