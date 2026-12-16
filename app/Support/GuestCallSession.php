<?php

namespace App\Support;

use App\Models\GuestCallSeat;
use Illuminate\Http\Request;

/**
 * Setup flow 17 (W-0782): the guest seat of this browser session.
 *
 * A guest has no account, so the seat lives in the session: 'guest_call.seat' holds the id of the
 * one current seat. 'guest_call.browser' is a random value made once per session; the seat keeps
 * only its hash, so one browser session gets one seat per link and a removed guest cannot come
 * back on the same link. The address of the guest is kept only as a salted hash.
 *
 * The session data survives a sign-in and a sign-up (the session id changes, the data moves), so a
 * guest who makes an account keeps the seat (G10).
 */
final class GuestCallSession
{
    public const SEAT = 'guest_call.seat';

    public const BROWSER = 'guest_call.browser';

    /** The hash of this browser session's random value. Made on first use. */
    public static function browserHash(Request $request): string
    {
        $value = $request->session()->get(self::BROWSER);
        if (! is_string($value) || strlen($value) !== 64) {
            $value = bin2hex(random_bytes(32));
            $request->session()->put(self::BROWSER, $value);
        }

        return hash('sha256', $value);
    }

    /** A salted hash of the address. Never the address. */
    public static function addressHash(Request $request): ?string
    {
        $ip = (string) $request->ip();

        return $ip === '' ? null : hash_hmac('sha256', $ip, 'guest-call|'.(string) config('app.key'));
    }

    public static function remember(Request $request, GuestCallSeat $seat): void
    {
        $request->session()->put(self::SEAT, (string) $seat->getKey());
    }

    /**
     * The current seat of this session, or null. A seat id in the session that does not belong to
     * this browser (its hash differs) is not returned.
     */
    public static function seat(Request $request): ?GuestCallSeat
    {
        if (! $request->hasSession()) {
            return null;
        }
        $id = $request->session()->get(self::SEAT);
        if (! is_string($id) || $id === '' || ! \App\Services\Rooms\GuestCalls::available()) {
            return null;
        }
        $seat = GuestCallSeat::query()->find($id);
        if ($seat === null || ! hash_equals($seat->browser_hash, self::browserHash($request))) {
            return null;
        }

        return $seat;
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget(self::SEAT);
    }
}
