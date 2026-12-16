<?php

namespace App\Listeners;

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
            app(GuestCalls::class)->linkToUser($seat, $user);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
