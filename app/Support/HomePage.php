<?php

namespace App\Support;

/**
 * W-0593 - the one home page. Every sign-in, on every kind of screen, opens this address.
 * Code that sends a signed-in person "home" reads the address here.
 *
 * Three older rules still come first and are not changed by this class: a box whose setup is
 * not finished opens the setup pages, a new account may open the first-run page of the
 * assistant, and a place the person was going to before signing in wins over the home page.
 */
final class HomePage
{
    /** The address of the home page. */
    public const PATH = '/workspace';

    /** Work row W-0579: the parts of the home page beside the person's own day. The old start pages are here now. */
    public const PARTS = ['community', 'display'];

    /** The address of one part, with the other values of the query kept (the step of the tour, for example). */
    public static function part(string $part, array $query = []): string
    {
        return self::PATH.'?'.http_build_query(['part' => $part] + $query);
    }

    /** Sends an old start address to its part. A message waiting for the next page is kept for it. */
    public static function toPart(\Illuminate\Http\Request $request, string $part): \Illuminate\Http\RedirectResponse
    {
        if ($request->hasSession()) {
            $request->session()->reflash();
        }

        return redirect(self::part($part, $request->query()));
    }
}
