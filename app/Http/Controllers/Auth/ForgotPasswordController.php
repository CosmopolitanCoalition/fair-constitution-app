<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\NodeMail\AddressConfirmation;
use App\Services\NodeMail\PasswordResetByMail;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane node-mail (W-0683): the "Forgot password" page, and the confirmation link of a mail address.
 *
 * The page always answers with the same sentence (PasswordResetByMail::ANSWER). When the node
 * cannot send mail, the page says so and that the operator can issue a link, as before.
 */
class ForgotPasswordController extends Controller
{
    public function create(PasswordResetByMail $reset)
    {
        return Inertia::render('Auth/ForgotPassword', ['can_mail' => $reset->available()]);
    }

    public function store(Request $request, PasswordResetByMail $reset)
    {
        $d = $request->validate(['email' => 'required|string|max:255']);
        $reset->ask($d['email'], (string) $request->ip());

        return $request->expectsJson()
            ? response()->json(['message' => __(PasswordResetByMail::ANSWER)])
            : redirect('/forgot')->with('status', __(PasswordResetByMail::ANSWER));
    }

    /** Opens an address confirmation link. Works signed in or not. */
    public function confirm(string $token, AddressConfirmation $confirmations)
    {
        $sentence = $confirmations->confirm($token);

        return redirect(auth()->check() ? '/settings/mail' : '/login')->with('status', $sentence);
    }
}
