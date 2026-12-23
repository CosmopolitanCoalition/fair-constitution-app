<?php

namespace App\Services\Devices;

use App\Services\Auth\SecretTries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A signed-in person approves the pairing code a new device shows (W-0510, W-0532). The one path
 * for every place that approves a code: the Interfaces page (InterfacesController) and the
 * pair-screen guided flow (Flows\Home\ScreenPairFlow).
 *
 * Wrong codes are counted for the person and for the address, and refused for a while after a few
 * (WRONG_TRIES in WRONG_WINDOW_SECONDS). The same answer covers a wrong, a used and an expired code.
 * The approval and the owner, room and level are saved together, so a device that polls at the same
 * moment never collects its key before its level is set.
 */
class PairApproval
{
    /** Wrong codes a person may type in ten minutes before the approval refuses for a while. */
    public const WRONG_TRIES = 5;

    public const WRONG_WINDOW_SECONDS = 600;

    public const TOO_MANY = 'Too many wrong codes. Wait ten minutes and try again.';

    public const WRONG = 'This code is not right, or it ran out. Ask the device for a new code.';

    public function __construct(private readonly DevicePairing $pairing, private readonly DeviceIdentity $identity) {}

    /** The refusal while the person, or the address, typed too many wrong codes. Null: they may try. */
    public function throttled(Request $r, string $userId): ?string
    {
        if (RateLimiter::tooManyAttempts(self::limiterKey($userId), self::WRONG_TRIES)) {
            return __(self::TOO_MANY);
        }
        // Lane sec-signin (W-0655): many accounts from one address cannot try codes without limit either.
        if (app(SecretTries::class)->held('pairing_code', null, $r, $userId)) {
            return __(self::TOO_MANY);
        }

        return null;
    }

    /** Counts a wrong code for the person and the address. Answers the sentence to show. */
    public function wrong(Request $r, string $userId): string
    {
        RateLimiter::hit(self::limiterKey($userId), self::WRONG_WINDOW_SECONDS);
        // Lane sec-signin (W-0655): the wrong code is counted for the address and recorded for the person.
        app(SecretTries::class)->fail('pairing_code', null, $r, $userId);

        return __(self::WRONG);
    }

    /**
     * Approves a code. Null when the device is now the person's; else [status, sentence].
     * $d: code, allowed, and optionally name, layout, owner_type, owner_id, room, level (checked by the caller's rules).
     *
     * @param  array<string, mixed>  $d
     * @return array{0: int, 1: string}|null
     */
    public function approve(Request $r, string $userId, array $d): ?array
    {
        if (($held = $this->throttled($r, $userId)) !== null) {
            return [429, $held];
        }
        if (! isset(DevicePairing::ALLOW[$d['allowed'] ?? ''])) {
            return [422, __('Choose what the device may do.')];
        }
        if ($this->pairing->count($userId) >= DevicePairing::MAX_DEVICES) {
            return [422, __('Remove an old device first.')];
        }
        // Lane pair-surfaces: an owner the person does not belong to is refused before the code is used.
        if (isset($d['owner_type']) && $this->identity->mayOwn($userId, (string) $d['owner_type'], $d['owner_id'] ?? null) === null) {
            return [422, __('The device cannot belong to that owner.')];
        }
        // A device that only shows pages cannot be speak-only: its key could never open the screen.
        if ($d['allowed'] === 'display' && ($d['level'] ?? null) === 'S1') {
            return [422, __('A screen needs level S2 or S3.')];
        }
        $approved = DB::transaction(function () use ($userId, $d) {
            if (! $this->pairing->approve($userId, (string) ($d['code'] ?? ''), (string) $d['allowed'], $d['name'] ?? null, $d['layout'] ?? null)) {
                return false;
            }
            $this->identity->place($userId, (string) $d['code'], $d);

            return true;
        });

        return $approved ? null : [422, $this->wrong($r, $userId)];
    }

    private static function limiterKey(string $userId): string
    {
        return 'ifc-pair:'.$userId;
    }
}
