<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Auth\Concerns\CompletesSignIn;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\Passkeys;
use Illuminate\Http\Request;

/**
 * Sign in with a passkey. The device proves possession of the key and checks the person (biometric
 * or device PIN), so a passkey stands for both factors: the code page is not shown after it.
 * While a person waits at the code page, their passkey also completes that step.
 */
class PasskeySignInController extends Controller
{
    use CompletesSignIn;

    public function options(Request $request, Passkeys $passkeys)
    {
        $pending = $request->session()->get('two_factor.pending');

        return response()->json($passkeys->assertionOptions($request, is_array($pending) ? (string) ($pending['id'] ?? '') ?: null : null));
    }

    public function store(Request $request, Passkeys $passkeys)
    {
        $d = $request->validate([
            'id' => 'required|string|max:1400', 'clientDataJSON' => 'required|string|max:4000',
            'authenticatorData' => 'required|string|max:4000', 'signature' => 'required|string|max:4000',
        ]);
        // Lane sec-signin (W-0655): refused passkeys are counted per passkey and address and per address, and recorded.
        $tries = app(\App\Services\Auth\SecretTries::class);
        abort_if($tries->held('passkey', $d['id'], $request), 429, __('Too many tries. Wait, then try again.'));
        $userId = $passkeys->assert($request, $d['id'], $d['clientDataJSON'], $d['authenticatorData'], $d['signature']);
        $user = $userId ? User::query()->find($userId) : null;
        if (! $user || in_array((string) $user->status, ['closed', 'deceased'], true)) {
            $tries->fail('passkey', $d['id'], $request, $userId ? (string) $userId : null);
            abort(422, __('That passkey was not accepted.'));
        }
        $tries->pass('passkey', $d['id'], $request);
        $pending = $request->session()->get('two_factor.pending');
        abort_if(is_array($pending) && (string) ($pending['id'] ?? '') !== (string) $user->id, 422, __('That passkey belongs to another account.'));
        $to = $this->openSession($request, $user, is_array($pending) && ! empty($pending['remember']))->getTargetUrl();

        return response()->json(['redirect' => $to]);
    }
}
