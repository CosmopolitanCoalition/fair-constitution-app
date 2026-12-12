<?php

namespace App\Support;

use App\Models\Invite;
use Illuminate\Http\Request;

/** The node's registration mode (config cga.registration): open, invite or closed. One owner for every way to register. */
class RegistrationGate
{
    /** The reason a new account is refused, or null when it may proceed. */
    public static function refusal(Request $request): ?string
    {
        $mode = (string) config('cga.registration', 'open');
        if ($mode === 'closed') {
            return 'New accounts are created by the operator of this node.';
        }
        if ($mode === 'invite') {
            // The visitor must have arrived through a live invite link, which leaves pending_invite in the session.
            $inviteId = $request->session()->get('pending_invite');
            if (! is_string($inviteId) || $inviteId === '' || Invite::find($inviteId) === null) {
                return 'This node takes new accounts by invite. Open your invite link first.';
            }
        }

        return null;
    }
}
