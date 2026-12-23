<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Auth\Passkeys;
use App\Services\Auth\TwoFactor;
use App\Support\LockedArea;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;

/**
 * The locked area of the signed-in person (W-0607): what is locked, the PIN, and the second unlock.
 *
 * The check itself is App\Support\LockedArea. This controller is the person's way to it. Every
 * act that opens the area or changes it is refused on a shared screen before anything the person
 * entered is looked at, so a shared display never unlocks, whatever is entered.
 */
class LockedAreaController extends Controller
{
    private const SHARED_SCREEN = 'A locked area never opens on a shared screen. Use your own device.';

    public function page(Request $r)
    {
        return Inertia::render('Personal/LockedArea', ['state' => $this->view($r)]);
    }

    /** The state of the area for this session. Asking does not count as use of the area. */
    public function state(Request $r)
    {
        return response()->json($this->view($r));
    }

    /** Mark one thing locked. The person needs an unlock method first, so the thing can be opened again. */
    public function lock(Request $r)
    {
        $this->ownScreen($r);
        $d = $r->validate(['kind' => 'required|string|in:'.implode(',', LockedArea::KINDS), 'id' => 'required|uuid']);
        $uid = (string) $r->user()->id;
        abort_unless(in_array(true, LockedArea::methods($uid), true), 422, __('Set up a way to unlock first: a passkey, an authenticator app or a PIN.'));
        $problem = LockedArea::lock($uid, $d['kind'], $d['id']);
        abort_if($problem !== null, 422, (string) $problem);
        $this->changed($uid, $d['kind'], $d['id']);

        return response()->json($this->view($r));
    }

    /** Take the lock off one thing. The area must be open in this session. */
    public function release(Request $r)
    {
        $this->ownScreen($r);
        $d = $r->validate(['kind' => 'required|string|in:'.implode(',', LockedArea::KINDS), 'id' => 'required|uuid']);
        abort_unless(LockedArea::isOpen($r), 423, __('Unlock the locked area first.'));
        $uid = (string) $r->user()->id;
        abort_unless(LockedArea::unlock($uid, $d['kind'], $d['id']), 404, __('That item is not locked.'));
        $this->changed($uid, $d['kind'], $d['id']);

        return response()->json($this->view($r));
    }

    /** Set or change the locked-area PIN. The account password is asked, so an open session alone cannot change it. */
    public function setPin(Request $r)
    {
        $this->ownScreen($r);
        abort_unless(LockedArea::ready(), 503, __('The locked area is not ready on this box.'));
        $d = $r->validate(['pin' => 'required|string|max:12', 'password' => 'required|string|max:200']);
        abort_unless(Hash::check($d['password'], (string) $r->user()->password), 422, __('Password is not correct.'));
        $problem = LockedArea::pinProblem($d['pin']);
        abort_if($problem !== null, 422, (string) $problem);
        LockedArea::setPin((string) $r->user()->id, $d['pin']);

        return response()->json($this->view($r));
    }

    public function clearPin(Request $r)
    {
        $this->ownScreen($r);
        $d = $r->validate(['password' => 'required|string|max:200']);
        abort_unless(Hash::check($d['password'], (string) $r->user()->password), 422, __('Password is not correct.'));
        LockedArea::clearPin((string) $r->user()->id);

        return response()->json($this->view($r));
    }

    /** The second unlock by PIN or by a code from the authenticator app. */
    public function unlock(Request $r, TwoFactor $twoFactor)
    {
        $this->ownScreen($r);
        $d = $r->validate(['method' => 'required|string|in:pin,code', 'code' => 'required|string|max:20']);
        $uid = (string) $r->user()->id;
        $code = preg_replace('/\s+/', '', $d['code']) ?? '';
        // Lane sec-signin (W-0655): wrong PINs and codes are recorded for the owner, and wrong codes are counted per person and address.
        $tries = app(\App\Services\Auth\SecretTries::class);
        if ($d['method'] === 'pin') {
            abort_unless(LockedArea::hasPin($uid), 422, __('You have no PIN for the locked area.'));
            abort_if(LockedArea::pinBlocked($uid), 429, __('Too many wrong tries. Wait a few minutes or use another way to unlock.'));
            if (! LockedArea::checkPin($uid, $code)) {
                $tries->record('locked_area_pin', 'wrong', $uid, $r, $uid);
                abort(422, __('That PIN is not right.'));
            }
        } else {
            abort_if($tries->held('second_factor_step', $uid, $r, $uid), 429, __('Too many wrong codes. Wait, then try again.'));
            // Six digits only: a recovery code is for sign-in and is not spent here.
            if (! (preg_match('/^\d{6}$/', $code) === 1 && $twoFactor->enabled($uid) && $twoFactor->verify($uid, $code))) {
                $tries->fail('second_factor_step', $uid, $r, $uid);
                abort(422, __('That code is not right. Enter a current code from your authenticator app.'));
            }
            $tries->pass('second_factor_step', $uid, $r);
        }
        abort_unless(LockedArea::open($r, $d['method']), 403, __(self::SHARED_SCREEN));

        return response()->json($this->view($r));
    }

    /** The options for the passkey step. Only the person's own passkeys are offered. */
    public function passkeyOptions(Request $r, Passkeys $passkeys)
    {
        $this->ownScreen($r);

        return response()->json($passkeys->assertionOptions($r, (string) $r->user()->id));
    }

    /** The second unlock by passkey. The passkey must belong to the signed-in person. */
    public function passkey(Request $r, Passkeys $passkeys)
    {
        $this->ownScreen($r);
        $d = $r->validate([
            'id' => 'required|string|max:1400', 'clientDataJSON' => 'required|string|max:4000',
            'authenticatorData' => 'required|string|max:4000', 'signature' => 'required|string|max:4000',
        ]);
        $userId = $passkeys->assert($r, $d['id'], $d['clientDataJSON'], $d['authenticatorData'], $d['signature']);
        abort_unless($userId !== null && $userId === (string) $r->user()->id, 422, __('That passkey was not accepted.'));
        abort_unless(LockedArea::open($r, 'passkey'), 403, __(self::SHARED_SCREEN));

        return response()->json($this->view($r));
    }

    /** Close the area now. This is allowed on every screen. */
    public function close(Request $r)
    {
        LockedArea::close($r);

        return response()->json($this->view($r));
    }

    /** Refuses a shared screen before anything else is read from the request. */
    private function ownScreen(Request $r): void
    {
        abort_if(LockedArea::shared($r), 403, __(self::SHARED_SCREEN));
    }

    /** Tells the person's other screens that a list changed. Ids only, no title and no content. */
    private function changed(string $userId, string $kind, string $id): void
    {
        if ($kind === 'note') {
            rescue(fn () => app(\App\Services\Personal\ChangeFeed::class)->record($userId, 'note', $id, 'changed'), null, false);
        }
    }

    /**
     * What the page shows. While the area is closed it says only that a locked area exists.
     * The list of locked things, with titles, is given only when the area is open.
     *
     * @return array<string, mixed>
     */
    private function view(Request $r): array
    {
        $uid = (string) $r->user()->id;
        $open = LockedArea::isOpen($r, false);

        return [
            'exists' => LockedArea::exists($uid),
            'open' => $open,
            'shared_screen' => LockedArea::shared($r),
            'methods' => LockedArea::methods($uid),
            'idle_seconds' => LockedArea::idleSeconds(),
            'items' => $open ? LockedArea::items($uid) : [],
        ];
    }
}
