<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * W-0666 (operator order of 2026-12-23): ONE sign-in. There is no operator sign-in page. A person
 * signs in once at /login; the operator pages read that person's node-operator permission
 * (App\Auth\NodeOperatorGuard, App\Services\Identity\NodeOperators).
 *
 * This is the old address /operator/login. It asks for no name and no password:
 *   a guest goes to /login and comes back to the operator pages after the sign-in;
 *   a signed-in person goes to the operator pages. Without the permission the pages say so and
 *   every operator act answers 403.
 */
class OperatorSessionController extends Controller
{
    public const NO_PERMISSION = 'Your account does not have the operator permission on this box. An operator of this box can give it on the People page.';

    /** The sentence in the language of the reader. */
    public static function noPermission(): string
    {
        return __(self::NO_PERMISSION);
    }

    public const HOME = '/operator';

    /** GET /operator/login */
    public function create(Request $request): RedirectResponse
    {
        if ($request->user() === null) {
            $request->session()->put('url.intended', self::HOME);

            return redirect('/login');
        }

        return redirect(self::HOME);
    }
}
