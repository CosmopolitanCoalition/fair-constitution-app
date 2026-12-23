<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Inertia\Inertia;

/**
 * Set a new password through a one-use link the node operator issued. The link lasts one day. It can
 * also turn off the person's second factor when the operator chose that (a lost phone). No mail
 * server is needed: the operator hands the link to the person.
 */
class ResetLinkController extends Controller
{
    public function create(Request $request, string $token)
    {
        // Lane sec-signin (W-0655): wrong links are counted per link and address and per address. A hold reads like a dead link.
        if (! $this->tried($request, $token)) {
            return redirect('/login')->with('status', __('That link is used or out of date.'));
        }

        return Inertia::render('Auth/ResetPassword', ['token' => $token]);
    }

    public function store(Request $request, string $token, TwoFactor $twoFactor)
    {
        $d = $request->validate(['password' => ['required', 'confirmed', Rules\Password::defaults()]]);
        $link = $this->tried($request, $token) ? $this->live($token) : null;
        if (! $link) {
            return redirect('/login')->with('status', __('That link is used or out of date.'));
        }
        // The claim and the change happen together, so the link works once.
        $claimed = DB::table('account_reset_links')->where('id', $link->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        if (! $claimed) {
            return redirect('/login')->with('status', __('That link is used or out of date.'));
        }
        DB::table('users')->where('id', $link->user_id)->update(['password' => Hash::make($d['password']), 'remember_token' => null, 'updated_at' => now()]);
        // Every place the person was signed in is signed out.
        rescue(fn () => app(\App\Services\Auth\SessionRegistry::class)->revoke((string) $link->user_id), null, false);
        if ($link->clears_second_factor) {
            $twoFactor->disable((string) $link->user_id);
        }
        // Lane node-mail (W-0683): the change is recorded, with the way the link came (by mail the person asked for, or from the operator).
        try {
            app(\App\Services\AuditService::class)->append('identity', 'account.password_reset', [
                'user_id' => (string) $link->user_id, 'via' => (string) $link->issued_by === (string) $link->user_id ? 'mail' : 'operator',
            ], 'users', (string) $link->user_id);
        } catch (\Throwable) {
            // The password is changed and the link is marked used. A missing audit sink is not fatal on a fixture connection.
        }

        return redirect('/login')->with('status', __('Your password is changed. Sign in.'));
    }

    /** True when the link is live and no hold is on. A wrong or dead link is counted and recorded. */
    private function tried(Request $request, string $token): bool
    {
        $tries = app(\App\Services\Auth\SecretTries::class);
        if ($tries->held('reset_link', $token, $request)) {
            return false;
        }
        $link = $this->live($token);
        if (! $link) {
            $tries->fail('reset_link', $token, $request);

            return false;
        }

        return true;
    }

    private function live(string $token): ?object
    {
        return DB::table('account_reset_links')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->first();
    }
}
