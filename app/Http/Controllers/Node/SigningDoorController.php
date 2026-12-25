<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Services\Signing\SigningProgram;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Row W-1115 - the four answers docker/nginx/signing.conf asks the app for at the name of the signing program.
 * That name has no session of the app. The owner comes with a pass for one use (SigningProgram::door).
 */
class SigningDoorController extends Controller
{
    /** Changes a pass for one use into the cookie of the owner, then opens the program. */
    public function door(Request $request, SigningProgram $signing): Response
    {
        $value = $signing->enter((string) $request->query('pass', ''));
        if ($value === null) {
            return $this->closed($request);
        }

        return response('', 302, ['Location' => '/', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'])
            ->withCookie(cookie(SigningProgram::COOKIE, $value, SigningProgram::STAY_MINUTES, '/', null, $request->isSecure(), true, false, 'lax'));
    }

    /** nginx asks this before each page of the administration. */
    public function pass(Request $request, SigningProgram $signing): Response
    {
        $cookie = $request->cookies->get(SigningProgram::COOKIE);

        return response('', $signing->passes(is_string($cookie) ? $cookie : null) ? 204 : 403, ['Cache-Control' => 'no-store']);
    }

    public function closed(Request $request): Response
    {
        return $this->page($request, 403, 'closed');
    }

    public function off(Request $request): Response
    {
        return $this->page($request, 503, 'off');
    }

    /** The name has no session, so the browser of the reader names the language. */
    private function page(Request $request, int $status, string $what): Response
    {
        app()->setLocale(SetLocale::negotiate((string) $request->header('Accept-Language', '')) ?? 'en');

        return response()->view('signing.notice', ['what' => $what], $status, ['Cache-Control' => 'no-store']);
    }
}
