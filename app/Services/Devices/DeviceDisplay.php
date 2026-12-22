<?php

namespace App\Services\Devices;

use App\Models\User;
use App\Support\ApiKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * A paired screen that runs in a browser (W-0532, W-0549).
 *
 * The screen opens /pair. After a person approves its code, the node keeps the device key in a
 * cookie that page scripts cannot read, and opens the display session of that person. On the next
 * start the screen opens /pair again and the cookie signs it in. Removing the device revokes the
 * key, so the cookie stops working at once.
 *
 * A screen paired with the car layout carries a mark in its session. KeepCarLayout reads the mark
 * and keeps the screen on the short set of car pages.
 */
class DeviceDisplay
{
    /** The cookie that holds the device key. It is sent to /pair only. */
    public const COOKIE = 'cga_device';

    public const COOKIE_PATH = '/pair';

    /** Minutes the cookie lasts: five years. The key behind it can be revoked at any time. */
    private const COOKIE_MINUTES = 2628000;

    /** The session key that holds the layout of this screen. */
    public const SESSION_LAYOUT = 'device_layout';

    /** The pages of the car layout, in the order of the buttons. Navigation is a link out and is not in this list. */
    public const CAR_PAGES = [
        ['id' => 'assistant', 'href' => '/car'],
        ['id' => 'calls', 'href' => '/workspace/phone'],
        ['id' => 'messages', 'href' => '/workspace/texts'],
        ['id' => 'media', 'href' => '/workspace/media'],
    ];

    /**
     * Paths a car screen always reaches besides its pages: pairing, the sign-in link of a display,
     * the person picker of a shared display, and sign-in and sign-out.
     */
    private const CAR_ALWAYS = ['pair', 'pair/*', 'kiosk/enter', 'display', 'display/*', 'login', 'logout'];

    public function __construct(private readonly DevicePairing $pairing) {}

    /** The live key row for a device key that may sign in a display, or null. */
    public function liveKey(string $presented): ?object
    {
        $key = ApiKeys::find($presented);

        // Lane pair-surfaces (W-0532): a screen opens only when its device is still paired at level S2 or more.
        return $key && in_array('kiosk:login', json_decode((string) $key->scopes, true) ?: [], true)
            && app(DeviceIdentity::class)->proveScope((string) $key->id, 'kiosk:login') === null ? $key : null;
    }

    /**
     * Opens the display session of the key's owner in this browser. Returns the first page to
     * show, or null when the account cannot sign in. The session is the same kind the sign-in
     * link of a TV opens (KioskEntryController), plus the layout of this device.
     */
    public function enter(Request $request, object $key): ?string
    {
        $user = User::query()->find($key->user_id);
        if (! $user || in_array((string) $user->status, ['closed', 'deceased'], true)) {
            return null;
        }
        $layout = $this->pairing->layoutOfKey((string) $key->id);

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('kiosk', true);
        // A fresh sign-in by the device's own key ends guest mode and the lock.
        $request->session()->forget('display');
        $request->session()->put(self::SESSION_LAYOUT, $layout);
        // The key that opened the session names the paired device, as it does for the sign-in link of a TV
        // (KioskEntryController). The display keeps this name through every change of person, so a page
        // sent to this screen by name reaches it (W-0591).
        $request->session()->put('kiosk_key', (string) $key->id);
        $request->session()->put('display.device', (string) $key->id);
        // Lane pair-surfaces (W-0532): an S2 screen opens as a guest screen, a household's S3 screen opens locked for a member to sign in.
        app(DeviceIdentity::class)->openDisplay($request, (string) $key->id);

        return $layout === 'car' ? '/car' : '/workspace';
    }

    /** True when this session is a screen paired with the car layout. */
    public static function isCar(Request $request): bool
    {
        return $request->hasSession() && $request->session()->get(self::SESSION_LAYOUT) === 'car';
    }

    /** The cookie that keeps the device key on the screen. Page scripts cannot read it. */
    public function cookie(string $key): Cookie
    {
        return new Cookie(self::COOKIE, $key, now()->addMinutes(self::COOKIE_MINUTES), self::COOKIE_PATH, null, self::secure(), true, false, 'lax');
    }

    /** The cookie that removes a device key that stopped working. */
    public function forgetCookie(): Cookie
    {
        return new Cookie(self::COOKIE, '', 1, self::COOKIE_PATH, null, self::secure(), true, false, 'lax');
    }

    /** The session setting for secure cookies. With no setting, the cookie is secure when the request is. */
    private static function secure(): ?bool
    {
        $secure = config('session.secure');

        return $secure === null ? null : (bool) $secure;
    }

    /** Path patterns a car screen may open as a page. */
    public static function carPatterns(): array
    {
        $patterns = self::CAR_ALWAYS;
        foreach (self::CAR_PAGES as $page) {
            $path = trim($page['href'], '/');
            $patterns[] = $path;
            $patterns[] = $path.'/*';
        }

        return $patterns;
    }

    /**
     * What the car frame needs: its pages and the address of the Navigation button.
     *
     * Work row W-0925: "motion" holds the driving rule: where the speed comes from and its limits.
     *
     * @return array{pages: list<array{id: string, href: string}>, navigation_url: string, motion: array{source: string, moving_mps: float, parked_after_s: int}}
     */
    public static function carProps(): array
    {
        $url = trim((string) config('devices.car_navigation_url', ''));
        // Only a web address or a map-app link is opened. Anything else falls back to the default map site.
        if (preg_match('#^(https?://|geo:)[^\s<>"\']+$#i', $url) !== 1) {
            $url = 'https://www.openstreetmap.org/';
        }

        // A mark for the place of an event is not part of the address of the button.
        return ['pages' => self::CAR_PAGES, 'navigation_url' => str_replace('{place}', '', $url), 'motion' => self::carMotion()];
    }

    /**
     * Work row W-0925: the driving rule of the car layout. A speed at or above "moving_mps" means
     * moving. The screen is parked again after the speed stayed below it for "parked_after_s"
     * seconds. A value that is not usable falls back to the safe default.
     *
     * @return array{source: string, moving_mps: float, parked_after_s: int}
     */
    public static function carMotion(): array
    {
        $mps = (float) config('devices.car_moving_mps', 2);
        $hold = (int) config('devices.car_parked_after_s', 10);

        return [
            'source' => config('devices.car_speed_source') === 'simulated' ? 'simulated' : 'device',
            'moving_mps' => $mps > 0 && $mps <= 100 ? $mps : 2.0,
            'parked_after_s' => $hold >= 0 && $hold <= 600 ? $hold : 10,
        ];
    }

    /**
     * Work row W-0926: the navigation link that opens one place (the place of the next event).
     * It is built from the same setting as the Navigation button:
     *  - "geo:..." opens the map app of the phone or tablet with the place as its search;
     *  - an address that holds the mark {place} gets the place in that position;
     *  - OpenStreetMap opens its search for the place;
     *  - any other map site gets the place as the value "q".
     */
    public static function carPlaceUrl(string $place): string
    {
        $place = trim(mb_substr($place, 0, 200));
        $said = rawurlencode($place);
        $url = trim((string) config('devices.car_navigation_url', ''));
        if (preg_match('#^(https?://|geo:)[^\s<>"\']+$#i', $url) !== 1) {
            $url = 'https://www.openstreetmap.org/';
        }
        if (str_contains($url, '{place}')) {
            return str_replace('{place}', $said, $url);
        }
        if (stripos($url, 'geo:') === 0) {
            return 'geo:0,0?q='.$said;
        }
        if (preg_match('#^https?://(www\.)?openstreetmap\.org(/|$)#i', $url) === 1) {
            return 'https://www.openstreetmap.org/search?query='.$said;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').'q='.$said;
    }
}
