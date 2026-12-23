<?php

namespace App\Services\Display;

use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who may use the USB drives and Bluetooth of a display box (W-0741, lane display-box).
 *
 * The call must come from the display's own session: a TV kiosk session that names its device key.
 * The display's owner is the person who owns that device key. A household officer is a head of the
 * display's household. Each of them is a "manager": they open drives, read files, pair and forget
 * devices. A guest on the display, and another member of the household, is "limited": they see the
 * lists, eject a drive and connect a paired speaker. A limited person pairs a new device only when
 * the household allowed guests to pair. Anyone else gets no level.
 *
 * Every read is one row by its key or one person's rows. Nothing scans a large table.
 */
class BoxAccess
{
    /** The display_settings key of a household's guest-pairing choice: this prefix and the household id (40 characters). */
    public const GUEST_PAIR_PREFIX = 'gbp:';

    public const DRIVE_ID = '/^(sd[a-z]{1,2}[0-9]{0,3}|mmcblk[0-9]{1,2}(p[0-9]{1,3})?|nvme[0-9]{1,2}n[0-9]{1,2}(p[0-9]{1,3})?)$/';

    public const BT_ADDRESS = '/^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$/';

    /**
     * The caller's level on this display.
     *
     * @return array{level: ?string, display: string, household: ?string, guest_pair: bool, why: ?string}
     */
    public function caller(Request $request): array
    {
        $none = fn (string $why) => ['level' => null, 'display' => '', 'household' => null, 'guest_pair' => false, 'why' => $why];
        if (! DisplaySession::isKiosk($request) || $request->user() === null) {
            return $none(__('These controls work on the display itself.'));
        }
        if (DisplaySession::mode($request) === 'locked') {
            return $none(__('This display is locked. Pick a person to go on.'));
        }
        $device = (string) $request->session()->get('display.device', '');
        if (! preg_match('/^[A-Za-z0-9\-]{1,60}$/', $device)) {
            return $none(__('This display has no device key. Pair it again.'));
        }
        $owner = (string) (rescue(fn () => DB::table('api_keys')->where('id', $device)->whereNull('revoked_at')->value('user_id'), null, false) ?? '');
        if ($owner === '') {
            return $none(__('The key of this display was removed. Pair it again.'));
        }
        $me = (string) $request->user()->id;
        $household = $this->household($request, $owner);
        $guestPair = $household !== null && $this->guestPairAllowed($household);
        $base = ['display' => $device, 'household' => $household, 'guest_pair' => $guestPair, 'why' => null];

        if (DisplaySession::isGuest($request)) {
            return ['level' => 'limited'] + $base;
        }
        if ($me === $owner || ($household !== null && $this->role($household, $me) === 'head')) {
            return ['level' => 'manager'] + $base;
        }
        if ($household !== null && $this->role($household, $me) !== null) {
            return ['level' => 'limited'] + $base;
        }

        return $none(__('Only the people of this display\'s household use its drives and Bluetooth.'));
    }

    /** The display's household: the one in its session, else the owner's first household. Null when there is none. */
    private function household(Request $request, string $owner): ?string
    {
        $id = (string) $request->session()->get('display.household', '');
        if ($id !== '') {
            return $id;
        }
        $first = rescue(fn () => DB::table('household_members')->where('user_id', $owner)->where('status', 'active')
            ->orderBy('created_at')->value('household_id'), null, false);

        return $first ? (string) $first : null;
    }

    /** The person's active role in the household, or null. */
    private function role(string $household, string $userId): ?string
    {
        $role = rescue(fn () => DB::table('household_members')->where('household_id', $household)->where('user_id', $userId)
            ->where('status', 'active')->value('role'), null, false);

        return $role ? (string) $role : null;
    }

    public function guestPairAllowed(string $household): bool
    {
        return rescue(fn () => DB::table('display_settings')->where('key', self::GUEST_PAIR_PREFIX.$household)->value('value'), null, false) === '1';
    }

    /** A manager lets guests on this household's displays pair new Bluetooth devices, or stops it. */
    public function setGuestPair(string $household, bool $allowed, string $byUserId): void
    {
        $key = self::GUEST_PAIR_PREFIX.$household;
        $row = ['value' => $allowed ? '1' : '0', 'updated_by' => $byUserId, 'updated_at' => now()];
        DB::table('display_settings')->where('key', $key)->exists()
            ? DB::table('display_settings')->where('key', $key)->update($row)
            : DB::table('display_settings')->insert($row + ['key' => $key, 'created_at' => now()]);
    }
}
