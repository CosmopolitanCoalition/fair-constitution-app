<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesSignIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** The code page between the password (or the outside provider) and the session. The wait lasts ten minutes. */
class TwoFactorChallengeController extends Controller
{
    use CompletesSignIn;

    public function create(Request $request)
    {
        return $this->pending($request) ? Inertia::render('Auth/TwoFactor') : redirect('/login');
    }

    public function store(Request $request, TwoFactor $twoFactor)
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect('/login');
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        // Lane sec-signin (W-0655): wrong codes are counted per account and address, per account, and per address.
        $tries = app(\App\Services\Auth\SecretTries::class);
        $uid = (string) $pending['id'];
        if ($tries->held('second_factor', $uid, $request, $uid)) {
            $seconds = $tries->wait('second_factor', $uid, $request);
            throw ValidationException::withMessages(['code' => trans('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)])]);
        }
        $user = User::query()->find($uid);
        if (! $user || in_array((string) $user->status, ['closed', 'deceased'], true) || ! $twoFactor->verify($uid, $data['code'])) {
            $tries->fail('second_factor', $uid, $request, $uid);
            throw ValidationException::withMessages(['code' => __('That code is not right.')]);
        }
        $tries->pass('second_factor', $uid, $request);

        return $this->openSession($request, $user, (bool) $pending['remember']);
    }

    /** @return array{id: string, remember: bool, at: int}|null */
    private function pending(Request $request): ?array
    {
        $p = $request->session()->get('two_factor.pending');
        if (! is_array($p) || empty($p['id']) || time() - (int) ($p['at'] ?? 0) > 600) {
            $request->session()->forget('two_factor.pending');

            return null;
        }

        return $p;
    }
}
