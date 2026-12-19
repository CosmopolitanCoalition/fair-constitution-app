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
 *   display.device     the id of the sign-in key of the device, kept through every change of person
 * A display opened with a PIN is a limited session: it never has operator rights. The person gets
 * them back when they sign in fully, with their passkey on the display or on their own device.
 * A request with no session (an API key call) is never a display.
 */
class DisplaySession
{
    public static function isKiosk(Request $request): bool
    {
        return $request->hasSession() && (bool) $request->session()->get('kiosk');
    }

    /**
     * The name of this display for things a person keeps per display, such as tab groups.
     * A TV kiosk is named by the sign-in key of its device. Every other session is the person's "own".
     */
    public static function key(Request $request): string
    {
        if (! self::isKiosk($request)) {
            return 'own';
        }
        $device = (string) $request->session()->get('display.device', '');

        return preg_match('/^[A-Za-z0-9\-]{1,60}$/', $device) ? 'key:'.$device : 'kiosk';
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

    /**
     * The operator check for a request. True for an operator who signed in fully. A display that a
     * short PIN opened, a guest uses or a lock holds is never an operator session, whoever the person is.
     */
    public static function operator(Request $request): bool
    {
        if (self::openedByPin($request) || self::mode($request) !== null) {
            return false;
        }
        $user = $request->user();

        return $user !== null && (bool) $user->is_operator;
    }

    /**
     * Takes the operator right off the signed-in person for this request when a PIN opened the
     * display. Every operator check in the application reads the same person, so all of them refuse.
     * The change is in memory only: the value is marked as unchanged, so a save does not write it.
     */
    public static function holdOperator(Request $request): void
    {
        if (! self::openedByPin($request)) {
            return;
        }
        $user = $request->user();
        if ($user instanceof \Illuminate\Database\Eloquent\Model && (bool) $user->getAttribute('is_operator')) {
            $user->setAttribute('is_operator', false);
            $user->syncOriginalAttribute('is_operator');
        }
    }

    /** Called in the places that write. A guest changes and saves nothing. */
    public static function refuseGuestWrite(Request $request): void
    {
        abort_if(self::mode($request) !== null, 403, __('Guest mode does not change or save anything.'));
    }
}
