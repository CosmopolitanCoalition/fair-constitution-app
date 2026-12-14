<?php

namespace App\Domain\Ballots;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Lane ballot-review (W-0689): the one-shot ballot receipt on its way to the ballot page.
 *
 * The ballot page shows the voter the ballot hash once, after the redirect. The hash travels
 * through the session flash for that one step. A session row names the person who is signed
 * in, and the session store (Redis or the sessions table) is written to disk. A plain hash in
 * that store would join the person to the row of their ballot for anyone who reads the store.
 *
 * So the hash is closed with the application key before it is flashed, and opened only when
 * the page is drawn. The salt of the commitment is not flashed at all: the ballot page never
 * shows it, and a salt joined to a hash lets the holder test any ranking against the hash.
 */
final class ReceiptFlash
{
    /** The one session key that carries the closed receipt. */
    public const KEY = 'ballot_receipt_sealed';

    /** Flash the closed receipt hash on a redirect. */
    public static function put(RedirectResponse $redirect, BallotReceipt $receipt): RedirectResponse
    {
        return $redirect->with(self::KEY, Crypt::encryptString($receipt->ballotHash));
    }

    /** Open a closed receipt hash. Null when there is none or it does not open. */
    public static function open(mixed $sealed): ?string
    {
        if (! is_string($sealed) || $sealed === '') {
            return null;
        }

        try {
            $hash = Crypt::decryptString($sealed);
        } catch (DecryptException) {
            return null;
        }

        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1 ? $hash : null;
    }

    /** The receipt hash flashed for this request, opened. Null when there is none. */
    public static function hashFor(Request $request): ?string
    {
        return $request->hasSession() ? self::open($request->session()->get(self::KEY)) : null;
    }
}
