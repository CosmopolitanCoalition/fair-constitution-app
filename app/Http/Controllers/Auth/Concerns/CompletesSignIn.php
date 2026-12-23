<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\User;
use App\Services\Auth\TwoFactor;
use App\Support\HomePage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The last step of every way in (password, outside provider). A person whose second factor is on is
 * held at the code page first: the session records who is waiting, and nobody is signed in yet.
 */
trait CompletesSignIn
{
    use RedeemsPendingInvite;

    protected function completeSignIn(Request $request, User $user, bool $remember = false): RedirectResponse
    {
        if (app(TwoFactor::class)->enabled((string) $user->getKey())) {
            Auth::guard('web')->logout();
            $request->session()->put('two_factor.pending', ['id' => (string) $user->getKey(), 'remember' => $remember, 'at' => time()]);

            return redirect('/login/verify');
        }

        return $this->openSession($request, $user, $remember);
    }

    protected function openSession(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->forget(['two_factor.pending', \App\Auth\NodeOperatorGuard::SWITCHED]);
        $request->session()->regenerate();
        $this->redeemPendingInvite($request, $user);

        // W-0593: the one home page, unless the person was going to another page before signing in.
        return redirect()->intended(HomePage::PATH);
    }
}
