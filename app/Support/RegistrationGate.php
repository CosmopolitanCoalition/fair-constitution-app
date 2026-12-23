<?php

namespace App\Support;

use App\Models\Invite;
use Illuminate\Http\Request;

/**
 * The node's registration mode: open, invite or closed. One owner for every way to register.
 *
 * Setup flow wave V2 (W-0781): the owner sets the mode in the setup flow, stored on the settings row
 * (App\Support\BoxChoices::registrationMode). The stored value comes first. A box that has not
 * chosen reads the settings file (config cga.registration). An unknown value reads 'open', the
 * default of the settings file.
 */
class RegistrationGate
{
    public const MODES = ['open', 'invite', 'closed'];

    /** The mode in force: the stored choice, else the settings file. */
    public static function mode(): string
    {
        $stored = BoxChoices::registrationMode();
        if ($stored !== null) {
            return $stored;
        }
        $file = (string) config('cga.registration', 'open');

        return in_array($file, self::MODES, true) ? $file : 'open';
    }

    /** 'stored' when the owner chose the mode on this box, 'file' when the settings file decides. */
    public static function source(): string
    {
        return BoxChoices::registrationMode() !== null ? 'stored' : 'file';
    }

    /** Stores the owner's choice. Null clears it, so the settings file decides again. */
    public static function set(?string $mode): bool
    {
        return BoxChoices::setRegistrationMode($mode);
    }

    /** The reason a new account is refused, or null when it may proceed. */
    public static function refusal(Request $request): ?string
    {
        $mode = self::mode();
        if ($mode === 'closed') {
            return __('New accounts are created by the operator of this box.');
        }
        if ($mode === 'invite') {
            // The visitor must have arrived through a live invite link, which leaves pending_invite in the session.
            $inviteId = $request->session()->get('pending_invite');
            if (! is_string($inviteId) || $inviteId === '' || Invite::find($inviteId) === null) {
                return __('This box takes new accounts by invite. Open your invite link first.');
            }
        }

        return null;
    }
}
