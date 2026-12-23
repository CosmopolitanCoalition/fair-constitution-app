<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Devices\DeviceDisplay;
use App\Services\Devices\DevicePairing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * TV kiosk mode sign-in. The link is signed, lasts two minutes and works once. The key it names
 * must still be live and carry the scope kiosk:login. The session it opens is the key owner's own
 * session, flagged "kiosk". Revoking the key stops every later ticket.
 */
class KioskEntryController extends Controller
{
    public function enter(Request $request): RedirectResponse
    {
        // Lane sec-signin (W-0655): a used ticket is recorded with the key it names, so the owner sees a copied link.
        if (! Cache::add('kiosk-ticket:'.hash('sha256', (string) $request->query('signature')), 1, 150)) {
            $owner = \Illuminate\Support\Str::isUuid((string) $request->query('key')) ? DB::table('api_keys')->where('id', (string) $request->query('key'))->value('user_id') : null;
            app(\App\Services\Auth\SecretTries::class)->record('kiosk_ticket', 'wrong', (string) $request->query('key'), $request, $owner !== null ? (string) $owner : null);
            abort(403, __('This link was already used.'));
        }
        $key = DB::table('api_keys')->where('id', (string) $request->query('key'))->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();
        abort_unless($key && in_array('kiosk:login', json_decode($key->scopes, true) ?: [], true), 403, __('This key cannot sign in a display.'));
        // Lane pair-surfaces (W-0532): the link opens a screen only while its device is still paired at level S2 or more.
        abort_if(app(\App\Services\Devices\DeviceIdentity::class)->proveScope((string) $key->id, 'kiosk:login') !== null, 403, __('This device may not open a screen.'));
        $user = User::query()->find($key->user_id);
        abort_unless($user && ! in_array((string) $user->status, ['closed', 'deceased'], true), 403, __('Account unavailable.'));

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('kiosk', true);
        // The key that opened the session names the paired device. A notification subscription made here belongs to that device.
        $request->session()->put('kiosk_key', (string) $key->id);
        // A fresh sign-in by the device's own key ends guest mode and the lock. It is the way back when nobody can unlock.
        $request->session()->forget('display');
        // The layout chosen when this device was paired (W-0549). A key that is not a paired device's key is a standard screen.
        $request->session()->put(DeviceDisplay::SESSION_LAYOUT, app(DevicePairing::class)->layoutOfKey((string) $key->id));
        // The display is named by its device key, so each person's tab groups stay with this display.
        $request->session()->put('display.device', (string) $key->id);
        // Lane pair-surfaces (W-0532): an S2 screen opens as a guest screen, a household's S3 screen opens locked. The same rule as DeviceDisplay::enter.
        app(\App\Services\Devices\DeviceIdentity::class)->openDisplay($request, (string) $key->id);
        DB::table('api_keys')->where('id', $key->id)->update(['last_used_at' => now()]);

        // W-0593: a screen that names no page opens the one home page.
        $to = (string) $request->query('to', \App\Support\HomePage::PATH);

        return redirect(preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%]*$#', $to) ? $to : \App\Support\HomePage::PATH);
    }
}
