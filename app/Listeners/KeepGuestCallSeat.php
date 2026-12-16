<?php

namespace App\Listeners;

use App\Models\GuestCallSeat;
use App\Models\User;
use App\Services\Rooms\GuestCalls;
use App\Support\GuestCallSession;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Throwable;

/**
 * Setup flow 20 (W-0785, step G10): a call guest who makes an account, or signs in, during the call
 * keeps the seat. The seat gets the new user_id, the typed name stays, the raised hand stays in the
 * queue, and the guest link is recorded on the account (attribution). The call identity stays the
 * guest one until the call ends, so the media never drops.
 *
 * It listens on Registered and on Login: the sign-up page signs the new person in (Auth::login),
 * so a sign-up during the call reaches this listener through Login even where no Registered event
 * is sent. A failure here never stops a sign-up or a sign-in.
 *
 * Only a new account gets the link recorded on it (G10). An account counts as new when the event is
 * Registered, when the account row was made in this request, or when it was made after the seat.
 * An existing account that signs in during the call keeps the seat and nothing else changes.
 */
class KeepGuestCallSeat
{
    public function handle(Registered|Login $event): void
    {
        try {
            $user = $event->user;
            if (! $user instanceof User || ! app()->bound('request')) {
                return;
            }
            $request = request();
            if (! $request->hasSession()) {
                return;
            }
            $seat = GuestCallSession::seat($request);
            if ($seat === null || ! $seat->isLive()) {
                return;
            }
            app(GuestCalls::class)->linkToUser($seat, $user, self::isNewAccount($event, $user, $seat));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function isNewAccount(Registered|Login $event, User $user, GuestCallSeat $seat): bool
    {
        if ($event instanceof Registered || $user->wasRecentlyCreated) {
            return true;
        }

        return $user->created_at !== null && $seat->created_at !== null && $user->created_at->gte($seat->created_at);
    }
}
