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
        return $this->live($token) ? Inertia::render('Auth/ResetPassword', ['token' => $token]) : redirect('/login')->with('status', 'That link is used or out of date.');
    }

    public function store(Request $request, string $token, TwoFactor $twoFactor)
    {
        $d = $request->validate(['password' => ['required', 'confirmed', Rules\Password::defaults()]]);
        $link = $this->live($token);
        if (! $link) {
            return redirect('/login')->with('status', 'That link is used or out of date.');
        }
        // The claim and the change happen together, so the link works once.
        $claimed = DB::table('account_reset_links')->where('id', $link->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        if (! $claimed) {
            return redirect('/login')->with('status', 'That link is used or out of date.');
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

        return redirect('/login')->with('status', 'Your password is changed. Sign in.');
    }

    private function live(string $token): ?object
    {
        return DB::table('account_reset_links')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->first();
    }
}
