<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Devices\DevicePairing;
use App\Services\Node\BoxAddress;
use App\Support\ApiKeys;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The Interfaces page of Settings (W-0510, W-0532): install the web app, the person's keys, pair a
 * device by a short code, and the list of paired devices. Everything is the signed-in person's own.
 * Keys are issued and revoked by the Connections routes. This controller adds the expiry change,
 * the pairing approval and the device list.
 */
class InterfacesController extends Controller
{
    /** Wrong codes a person may type in ten minutes before the form refuses for a while. */
    private const WRONG_TRIES = 5;

    private const WRONG_WINDOW_SECONDS = 600;

    public function __construct(private readonly DevicePairing $pairing) {}

    public function show(Request $r)
    {
        return Inertia::render('Personal/Interfaces', $this->state($r));
    }

    public function list(Request $r)
    {
        return response()->json($this->state($r));
    }

    /** Names the device a code belongs to, so the person can see it is their own device before they approve. */
    public function check(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:20']);
        $this->refuseWhenThrottled($r);
        $device = $this->pairing->waiting($d['code']);
        if (! $device) {
            $this->wrong($r);
        }

        return response()->json(['name' => $device->name, 'kind' => $device->kind, 'layout' => DevicePairing::layout($device->layout ?? null)]);
    }

    /** Approves a code and sets what the device may do. The device then collects its own key. */
    public function approve(Request $r)
    {
        $d = $r->validate([
            'code' => 'required|string|max:20',
            'allowed' => ['required', Rule::in(array_keys(DevicePairing::ALLOW))],
            'name' => 'nullable|string|max:80',
            'layout' => ['nullable', Rule::in(DevicePairing::LAYOUTS)],
            // Lane pair-surfaces (W-0532): the owner, the room and the level of the new device.
            'owner_type' => ['nullable', Rule::in(\App\Services\Devices\DeviceIdentity::OWNERS)],
            'owner_id' => 'nullable|uuid',
            'room' => 'nullable|string|max:'.\App\Services\Devices\DeviceIdentity::ROOM_MAX,
            'level' => ['nullable', Rule::in(\App\Services\Devices\DeviceIdentity::LEVELS)],
        ]);
        $uid = (string) $r->user()->id;
        $this->refuseWhenThrottled($r);
        abort_if($this->pairing->count($uid) >= DevicePairing::MAX_DEVICES, 422, 'Remove an old device first.');
        // Lane pair-surfaces: an owner the person does not belong to is refused before the code is used.
        abort_if(isset($d['owner_type']) && app(\App\Services\Devices\DeviceIdentity::class)->mayOwn($uid, (string) $d['owner_type'], $d['owner_id'] ?? null) === null, 422, 'The device cannot belong to that owner.');
        // A device that only shows pages cannot be speak-only: its key could never open the screen.
        abort_if($d['allowed'] === 'display' && ($d['level'] ?? null) === 'S1', 422, 'A screen needs level S2 or S3.');
        // The approval and the owner, room and level are saved together. A device that polls at the same moment never collects its key before its level is set.
        $approved = DB::transaction(function () use ($uid, $d) {
            if (! $this->pairing->approve($uid, $d['code'], $d['allowed'], $d['name'] ?? null, $d['layout'] ?? null)) {
                return false;
            }
            app(\App\Services\Devices\DeviceIdentity::class)->place($uid, $d['code'], $d);

            return true;
        });
        if (! $approved) {
            $this->wrong($r);
        }

        return response()->json($this->state($r), 201);
    }

    /** Removes a paired device. Its key stops working at once. */
    public function removeDevice(Request $r, string $id)
    {
        abort_unless($this->pairing->remove((string) $r->user()->id, $id), 404);

        return response()->json($this->state($r));
    }

    /** Sets when one of the person's keys stops working. No number of days means it does not expire. */
    public function keyExpiry(Request $r, string $id)
    {
        $d = $r->validate(['days' => 'nullable|integer|min:1|max:730']);
        $done = DB::table('api_keys')->where('id', $id)->where('user_id', $r->user()->id)->whereNull('revoked_at')
            ->update(['expires_at' => isset($d['days']) ? now()->addDays((int) $d['days']) : null, 'updated_at' => now()]);
        abort_unless($done, 404);

        return response()->json($this->state($r));
    }

    private function limiterKey(Request $r): string
    {
        return 'ifc-pair:'.$r->user()->id;
    }

    private function refuseWhenThrottled(Request $r): void
    {
        abort_if(RateLimiter::tooManyAttempts($this->limiterKey($r), self::WRONG_TRIES), 429, 'Too many wrong codes. Wait ten minutes and try again.');
        // Lane sec-signin (W-0655): many accounts from one address cannot try codes without limit either.
        abort_if(app(\App\Services\Auth\SecretTries::class)->held('pairing_code', null, $r, (string) $r->user()->id), 429, 'Too many wrong codes. Wait ten minutes and try again.');
    }

    /** Counts a wrong code and refuses. The same answer covers a wrong, a used and an expired code. */
    private function wrong(Request $r): never
    {
        RateLimiter::hit($this->limiterKey($r), self::WRONG_WINDOW_SECONDS);
        // Lane sec-signin (W-0655): the wrong code is counted for the address and recorded for the person.
        app(\App\Services\Auth\SecretTries::class)->fail('pairing_code', null, $r, (string) $r->user()->id);
        abort(422, 'This code is not right, or it ran out. Ask the device for a new code.');
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $uid = (string) $r->user()->id;
        // A key that belongs to a paired device shows in the device list, not in the key list.
        $deviceKeys = DB::table('device_pairings')->where('user_id', $uid)->whereNotNull('api_key_id')->pluck('api_key_id')->all();
        $keys = DB::table('api_keys')->where('user_id', $uid)->whereNull('revoked_at')->whereNotIn('id', $deviceKeys)
            ->orderByDesc('created_at')->limit(100)
            ->get(['id', 'name', 'key_prefix', 'scopes', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn ($k) => ['scopes' => json_decode($k->scopes, true) ?: []] + (array) $k)->values();

        return [
            'keys' => $keys,
            // Lane pair-surfaces (W-0532): the devices with owner, room and level, the household's devices too, and the assistant channels.
            'devices' => app(\App\Services\Devices\DeviceIdentity::class)->devices($r->user()),
            'owners' => app(\App\Services\Devices\DeviceIdentity::class)->owners($uid),
            'levels' => \App\Services\Devices\DeviceIdentity::LEVELS,
            'channels' => app(\App\Services\Devices\AssistantChannels::class)->rows($uid),
            // The phones and browsers that get notifications (W-0548). Removing one here stops its notifications.
            'notify_devices' => PhoneAppController::devices($uid),
            'scopes' => ApiKeys::SCOPES,
            'allow' => array_keys(DevicePairing::ALLOW),
            'layouts' => DevicePairing::LAYOUTS,
            'code_minutes' => DevicePairing::CODE_MINUTES,
            // Lane address (W-0777): the address a screen opens to pair itself, from the one base
            // address of the box, and the note code shown beside it.
            'pair_address' => BoxAddress::link('/pair', $r),
            'pair_note' => BoxAddress::note($r),
        ];
    }
}
