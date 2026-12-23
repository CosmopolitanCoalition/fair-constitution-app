<?php

namespace App\Http\Middleware;

use App\Support\DisplaySession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a shared display inside its scope.
 *
 * In guest mode the display reaches the person picker, the guest page and the assistant, and nothing
 * else. Every other address is refused, so a guest reads only what the household shares and writes
 * nothing. After a guest leaves, the display is locked: it reaches the picker only, until a member
 * unlocks it. A display a member opened with a PIN cannot change keys, pair a device, remove a paired device, or change stored secrets, shared model keys or sign-in
 * settings: a short PIN must not be the way to a new passkey. Such a display also has no operator
 * rights: the operator signs in fully to use operator pages.
 */
class ScopeSharedDisplay
{
    /** Reachable while the display is locked or in guest mode. The device's own sign-in link is the way back in. */
    private const PICKER = ['kiosk/enter', 'display', 'display/people', 'display/unlock', 'display/passkey', 'display/passkey/options', 'display/guest', 'display/guest/leave', 'display/idle', 'display/idle/lock',
        // The display shell: a guest or a locked display reads its launcher and the alerts raised for guests. The controller gives it nothing else.
        'display/shell', 'display/shell/alerts',
        // Lane people-at-screen (W-0538): who the room loop thinks is speaking, by name only, and the tap that answers it. Neither signs anybody in.
        'display/speaker', 'display/speaker/answer'];

    /** Reachable in guest mode only. */
    private const GUEST = ['display/guest/data', 'node/assistant/chat',
        // Lane display-box (W-0741): a guest reads the touch settings and the drive and Bluetooth lists, ejects a drive and
        // connects a paired speaker. DisplayBoxController refuses every other drive or Bluetooth action to a guest.
        'display/box', 'display/box/touch', 'display/box/drives', 'display/box/drives/eject', 'display/box/bluetooth', 'display/box/bluetooth/scan', 'display/box/bluetooth/act'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }
        $mode = DisplaySession::mode($request);
        if ($mode === null) {
            // A display opened with a PIN never carries operator rights, on any page or action.
            DisplaySession::holdOperator($request);
            // Linking an outside sign-in account starts with a GET, so it is refused for every method.
            if (DisplaySession::openedByPin($request) && ($request->is('auth/*') || (! $request->isMethodSafe() && $request->is('connections', 'connections/*', 'assistant-keys', 'assistant-keys/*', 'settings/interfaces/*', 'display/pin')))) {
                return $this->refuse($request, __('A display opened with a PIN cannot change sign-in settings. Use your own device.'), '/display');
            }
            // Work row W-0921: a ballot or a vote is marked on the person's own phone, never on a shared display.
            if (\App\Support\OwnPhone::refuses($request)) {
                return $this->refuse($request, __(\App\Support\OwnPhone::REFUSAL), '/display');
            }

            return $next($request);
        }
        if ($request->is(...self::PICKER) || ($mode === 'guest' && $request->is(...self::GUEST))) {
            return $next($request);
        }

        return $mode === 'guest'
            ? $this->refuse($request, __('Guest mode shows only what the household shares. It does not change or save anything.'), '/display/guest')
            : $this->refuse($request, __('This display is locked. Pick a person to go on.'), '/display');
    }

    /**
     * True when a guest on a shared display may read the page at this address. The same two lists
     * decide as for a request, so the assistant offers a guest the pages this check lets through.
     */
    public static function guestReads(string $href): bool
    {
        $request = Request::create($href, 'GET');

        return $request->is(...self::PICKER) || $request->is(...self::GUEST);
    }

    /** A page request goes back to the display page. Anything else gets a plain refusal. */
    private function refuse(Request $request, string $message, string $to): Response
    {
        if ($request->isMethodSafe() && ! $request->expectsJson()) {
            return redirect($to);
        }

        return response()->json(['message' => $message], 403);
    }
}
