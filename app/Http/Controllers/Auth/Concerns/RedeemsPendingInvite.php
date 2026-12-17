<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\Invite;
use App\Models\User;
use App\Services\Household\Households;
use App\Services\Invites\InviteService;
use App\Services\Invites\OrganizationInvites;
use Illuminate\Http\Request;

/**
 * Share-to-signup glue for the auth controllers. When a guest lands on /i/{token}
 * (InviteController::land) the destination is stashed as `url.intended` and the invite id as
 * `pending_invite`; here, once that guest signs up or logs in, we redeem the invite (attribution)
 * and surface a "you'll continue to X" preview on the auth forms. Redemption is FAIL-OPEN — a bad
 * or expired invite never blocks the account from being created or the session from starting.
 */
trait RedeemsPendingInvite
{
    /**
     * Redeem the session's pending invite (if any) for the freshly-authenticated user. $newAccount
     * is true only for an account made in this request (the sign-up).
     */
    protected function redeemPendingInvite(Request $request, User $user, bool $newAccount = false): void
    {
        $inviteId = $request->session()->pull('pending_invite');

        if (! is_string($inviteId) || $inviteId === '') {
            return;
        }

        $invite = Invite::find($inviteId);

        if ($invite !== null) {
            $invites = app(InviteService::class);
            $invites->consume($invite, $user);
            $invites->grantAccess($invite, $user); // a `space` invite admits them to the private room
            // Lane people (W-0789): a household link made for a person record gives the record to a
            // new account. An account that existed before is invited and answers on /household.
            if ($invite->kind === Invite::KIND_HOUSEHOLD) {
                $households = app(Households::class);
                rescue(fn () => $newAccount
                    ? $households->claimByInvite((string) $invite->getKey(), (string) $user->getKey())
                    : $households->offerByInvite((string) $invite->getKey(), (string) $user->getKey()), false, false);
            }
            // Lane people (W-0778, S9.7): an organization link files the request to join in the same pass as the sign-up.
            if ($invite->kind === OrganizationInvites::KIND) {
                rescue(fn () => app(OrganizationInvites::class)->redeem($invite, $user), null, false);
            }
        }
    }

    /**
     * Inertia props the Register/Login pages use to show where the visitor will continue. The
     * destination lives in the SERVER session (survives the register↔login hop on its own), so the
     * pages only need to display it — they don't have to thread it through the URL.
     *
     * @return array{intendedUrl: ?string, invitePreview: ?array{label: ?string, inviter: ?string, kind: string}}
     */
    protected function continuationProps(Request $request): array
    {
        $intended = $request->session()->get('url.intended');

        $preview = null;
        $inviteId = $request->session()->get('pending_invite');
        if (is_string($inviteId) && $inviteId !== '') {
            $invite = Invite::find($inviteId);
            if ($invite !== null) {
                $preview = [
                    'label'   => $invite->label,
                    'inviter' => $invite->inviter?->display_name ?? $invite->inviter?->name,
                    'kind'    => $invite->kind,
                ];
            }
        }

        return [
            'intendedUrl'   => is_string($intended) ? $intended : null,
            'invitePreview' => $preview,
        ];
    }
}
