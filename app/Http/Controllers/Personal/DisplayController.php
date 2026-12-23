<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\Passkeys;
use App\Services\Household\SharedDisplay;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;

/**
 * The person picker of a shared display, the display PIN, and guest mode.
 *
 * A shared display is a TV kiosk session. A member of its household takes it over with their own
 * passkey or their display PIN. A guest reads what the household shares and saves nothing.
 */
class DisplayController extends Controller
{
    /** Wrong PIN tries allowed for one person in fifteen minutes, and in one day. */
    private const TRIES_SHORT = 5;

    private const TRIES_DAY = 20;

    public function __construct(private readonly SharedDisplay $display) {}

    /** The picker page. Any signed-in person may open it. Only a shared display can act on it. */
    public function show(Request $r)
    {
        return Inertia::render('Personal/DisplayPicker', $this->state($r));
    }

    public function people(Request $r)
    {
        return $this->state($r);
    }

    /** A member takes the display over with their display PIN. Wrong tries are counted per person. */
    public function unlock(Request $r)
    {
        $this->kiosk($r);
        $d = $r->validate(['user_id' => 'required|uuid', 'pin' => ['required', 'string', 'regex:/^\d{4,8}$/']]);
        $household = $this->display->household($r);
        abort_unless($this->display->isMember($household, $d['user_id']), 404);
        if (! $this->display->hasPin($d['user_id'])) {
            return response()->json(['message' => __('This person has no display PIN yet. They set one on their own Security page.')], 422);
        }
        [$short, $day] = ['display-pin:'.$d['user_id'], 'display-pin-day:'.$d['user_id']];
        if (RateLimiter::tooManyAttempts($short, self::TRIES_SHORT) || RateLimiter::tooManyAttempts($day, self::TRIES_DAY)) {
            $wait = max(RateLimiter::availableIn($short), RateLimiter::tooManyAttempts($day, self::TRIES_DAY) ? RateLimiter::availableIn($day) : 0);

            return response()->json(['message' => __('Too many wrong tries. Wait, then try again.'), 'retry_after' => $wait], 429);
        }
        // Each try is counted before the PIN is checked, so tries sent at the same moment cannot pass the limit together.
        $shortTries = RateLimiter::hit($short, 900);
        $dayTries = RateLimiter::hit($day, 86400);
        if ($shortTries > self::TRIES_SHORT || $dayTries > self::TRIES_DAY) {
            return response()->json(['message' => __('Too many wrong tries. Wait, then try again.'), 'retry_after' => max(RateLimiter::availableIn($short), $dayTries > self::TRIES_DAY ? RateLimiter::availableIn($day) : 0)], 429);
        }
        if (! $this->display->checkPin($d['user_id'], $d['pin'])) {
            // Lane sec-signin (W-0655): the wrong PIN is recorded for the member, who reads it on the Security page.
            app(\App\Services\Auth\SecretTries::class)->record('display_pin', 'wrong', $d['user_id'], $r, $d['user_id']);

            return response()->json(['message' => __('That PIN is not right.')], 422);
        }
        RateLimiter::clear($short);
        RateLimiter::clear($day);

        return $this->switchTo($r, $d['user_id'], $household, 'pin');
    }

    /** The passkey request for one member. The challenge is kept in the display session. */
    public function passkeyOptions(Request $r, Passkeys $passkeys)
    {
        $this->kiosk($r);
        $d = $r->validate(['user_id' => 'required|uuid']);
        abort_unless($this->display->isMember($this->display->household($r), $d['user_id']), 404);

        return response()->json($passkeys->assertionOptions($r, $d['user_id']));
    }

    /** A member takes the display over with their passkey. The passkey must belong to a member of the household. */
    public function passkey(Request $r, Passkeys $passkeys)
    {
        $this->kiosk($r);
        $d = $r->validate([
            'id' => 'required|string|max:1400', 'clientDataJSON' => 'required|string|max:4000',
            'authenticatorData' => 'required|string|max:4000', 'signature' => 'required|string|max:4000',
        ]);
        $household = $this->display->household($r);
        $userId = $passkeys->assert($r, $d['id'], $d['clientDataJSON'], $d['authenticatorData'], $d['signature']);
        abort_unless($userId !== null && $this->display->isMember($household, $userId), 422, __('That passkey was not accepted.'));

        return $this->switchTo($r, $userId, $household, 'passkey');
    }

    /** Start guest mode. It needs one member who can unlock the display afterwards. */
    public function guest(Request $r)
    {
        $this->kiosk($r);
        $household = $this->display->household($r);
        abort_unless($this->display->canUnlock($household), 422, __('Nobody in the household has a display PIN or a passkey yet. Set one first, so the display can be unlocked after the guest.'));
        // Setup flow S5.2a (W-0781): the household head may say no to screen guests.
        abort_unless(\App\Support\BoxChoices::screenGuests($household), 403, __('This household does not let screen guests use its screens.'));
        $this->display->enterGuest($r);

        return response()->json(['redirect' => '/display/guest']);
    }

    /** The guest page. Outside guest mode it is the picker. */
    public function guestPage(Request $r)
    {
        if (! DisplaySession::isGuest($r)) {
            return redirect('/display');
        }

        return Inertia::render('Personal/DisplayGuest', $this->display->shared($this->display->household($r)));
    }

    /** What the household shares with guests, as data. */
    public function guestData(Request $r)
    {
        abort_unless(DisplaySession::isGuest($r), 403, __('This is for guest mode only.'));

        return $this->display->shared($this->display->household($r));
    }

    /** The guest leaves. The display locks and shows the picker. */
    public function leaveGuest(Request $r)
    {
        if (DisplaySession::isGuest($r)) {
            $this->display->leaveGuest($r);
        }

        return response()->json(['redirect' => '/display']);
    }

    /**
     * The idle wait of shared displays. "active" says whether this session is a display that goes
     * back to the picker when nobody uses it: it is a shared display and one member can unlock it.
     */
    public function idle(Request $r)
    {
        $kiosk = DisplaySession::isKiosk($r);

        return [
            'minutes' => $this->display->idleMinutes(),
            'active' => $kiosk && DisplaySession::mode($r) !== 'locked' && $this->display->canUnlock($this->display->household($r)),
            'can_set' => DisplaySession::operator($r),
            'max' => (int) config('display.idle_max_minutes', 720),
        ];
    }

    /**
     * Nobody used the display for the idle wait. It locks and shows the picker. A guest's page ends the
     * same way. With no member who can unlock it, the display stays as it is.
     */
    public function idleLock(Request $r)
    {
        $this->kiosk($r);
        $locked = DisplaySession::mode($r) === 'locked';
        if (! $locked && $this->display->canUnlock($this->display->household($r))) {
            $this->display->lock($r);
            $locked = true;
        }

        return response()->json(['locked' => $locked, 'redirect' => '/display']);
    }

    /** The operator sets the idle wait, in minutes. Zero turns the idle timer off. */
    public function setIdle(Request $r)
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the operator of this box sets the idle time, from a full sign-in.'));
        $max = (int) config('display.idle_max_minutes', 720);
        $d = $r->validate(['minutes' => "required|integer|min:0|max:$max"]);
        $this->display->setIdleMinutes((int) $d['minutes'], (string) $r->user()->id);

        return response()->json(['minutes' => $this->display->idleMinutes()]);
    }

    /** A person sets their own display PIN. It asks for the account password, as the other sign-in settings do. */
    public function setPin(Request $r)
    {
        $this->ownDevice($r);
        $d = $r->validate(['pin' => 'required|string|max:8', 'password' => 'required|string']);
        abort_unless(Hash::check($d['password'], (string) $r->user()->password), 422, __('Password is not correct.'));
        $problem = $this->display->pinProblem($d['pin']);
        abort_if($problem !== null, 422, (string) $problem);
        $uid = (string) $r->user()->id;
        $this->display->setPin($uid, $d['pin']);
        RateLimiter::clear('display-pin:'.$uid);
        RateLimiter::clear('display-pin-day:'.$uid);

        return response()->json(['set' => true]);
    }

    public function clearPin(Request $r)
    {
        $this->ownDevice($r);
        $this->display->clearPin((string) $r->user()->id);

        return response()->json(['set' => false]);
    }

    private function switchTo(Request $r, string $userId, string $household, string $by)
    {
        // Lane pair-surfaces (W-0532): a person signs in only on a screen of level S3. A screen below S3 shows shared things only.
        abort_unless(app(\App\Services\Devices\DeviceIdentity::class)->maySignIn($r), 403, __('This screen shows only shared things. Nobody can sign in on it.'));
        $user = User::query()->find($userId);
        abort_unless($user && ! in_array((string) $user->status, ['closed', 'deceased'], true), 422, __('That account is not available.'));
        $this->display->become($r, $user, $household, $by);
        // Lane people-at-screen (W-0538): the display opens on the person's own place there, or on the start page.
        $to = app(\App\Services\Display\DisplayPlaces::class)->pathFor((string) $user->id, DisplaySession::key($r));

        return response()->json(['redirect' => $to]);
    }

    /** @return array{kiosk: bool, mode: ?string, limited: bool, me: string, people: list<array<string, mixed>>} */
    private function state(Request $r): array
    {
        $kiosk = DisplaySession::isKiosk($r);
        $mode = DisplaySession::mode($r);

        return [
            'kiosk' => $kiosk, 'mode' => $mode,
            // Setup flow S5.2a (W-0781): the guest button shows only when the household takes screen guests.
            'guests_allowed' => ! $kiosk || \App\Support\BoxChoices::screenGuests($this->display->household($r)),
            // A display a PIN opened is limited. The person can sign in fully with their passkey.
            'limited' => $mode === null && DisplaySession::openedByPin($r),
            // While the display is locked or with a guest, nobody is "the current person".
            'me' => $mode === null ? (string) $r->user()->id : '',
            'people' => $kiosk ? $this->display->people($this->display->household($r)) : [],
        ];
    }

    private function kiosk(Request $r): void
    {
        abort_unless(DisplaySession::isKiosk($r), 403, __('Only a shared display can do this.'));
    }

    /** The PIN is changed from the person's own sign-in, never from a display that a PIN, a guest or a lock holds. */
    private function ownDevice(Request $r): void
    {
        abort_if(DisplaySession::mode($r) !== null || DisplaySession::openedByPin($r), 403, __('Change your display PIN from your own device.'));
    }
}
