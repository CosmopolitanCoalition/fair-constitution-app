<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Display\BoxAccess;
use App\Services\Display\BoxHelper;
use App\Services\Display\BoxTools;
use App\Services\Display\TouchSettings;
use App\Support\DisplaySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * The display box (W-0740, W-0741, lane display-box): the touch settings of displays, and the USB
 * drives and Bluetooth devices of the box with the display.
 *
 * Anyone signed in reads the page. The actions need the display's own session and a level
 * (BoxAccess): a manager (the display's owner or a household officer) does everything; a guest or
 * another member lists, ejects a drive and connects a paired speaker, and pairs a new device only
 * when the household allowed it. The box's device service checks the same things again.
 */
class DisplayBoxController extends Controller
{
    public function __construct(private readonly BoxAccess $access, private readonly BoxHelper $box, private readonly TouchSettings $touch) {}

    public function page(Request $r)
    {
        $c = $this->access->caller($r);

        return Inertia::render('Personal/DisplayBox', [
            'level' => $c['level'],
            'why' => $c['why'],
            'available' => $this->box->available(),
            'guest_pair' => $c['guest_pair'],
            'household' => $c['level'] === 'manager' ? $c['household'] : null,
            // The id the box's settings file names as display_key. Shown to a manager only.
            'display_key' => $c['level'] === 'manager' ? $c['display'] : null,
            'touch' => $this->touch->get(),
            'touch_limits' => TouchSettings::LIMITS,
            // Lane display: a pairing the person asked for in words ("pair a Bluetooth speaker"). Read once, by the display it was asked at.
            'look_for' => $c['level'] === 'manager' || ($c['level'] !== null && $c['guest_pair']) ? Cache::pull(BoxTools::wantKey($c['display'])) : null,
            'can_set_touch' => DisplaySession::operator($r),
        ]);
    }

    /** The touch settings, and how often a display looks for a newly plugged-in drive. */
    public function touch(): JsonResponse
    {
        return response()->json($this->touch->get() + ['drive_poll_seconds' => max(3, (int) config('display.drive_poll_seconds', 10))]);
    }

    public function saveTouch(Request $r): JsonResponse
    {
        abort_unless(DisplaySession::operator($r), 403, __('Only the operator of this box changes the touch settings.'));
        $d = $r->validate([
            'edge_pct' => 'sometimes|integer|min:'.TouchSettings::LIMITS['edge_pct'][0].'|max:'.TouchSettings::LIMITS['edge_pct'][1],
            'long_press_ms' => 'sometimes|integer|min:'.TouchSettings::LIMITS['long_press_ms'][0].'|max:'.TouchSettings::LIMITS['long_press_ms'][1],
        ]);

        return response()->json($this->touch->set($d, (string) $r->user()->id));
    }

    public function drives(Request $r): JsonResponse
    {
        return $this->send($r, 'limited', 'drives', ['action' => 'list']);
    }

    public function mount(Request $r): JsonResponse
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID], 'write' => 'sometimes|boolean']);

        return $this->send($r, 'manager', 'drives', ['action' => 'mount', 'id' => $d['id'], 'write' => (bool) ($d['write'] ?? false)]);
    }

    public function eject(Request $r): JsonResponse
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID]]);

        return $this->send($r, 'limited', 'drives', ['action' => 'eject', 'id' => $d['id']]);
    }

    public function files(Request $r): JsonResponse
    {
        $d = $r->validate(['id' => ['required', 'string', 'regex:'.BoxAccess::DRIVE_ID], 'path' => 'nullable|string|max:1000']);

        return $this->send($r, 'manager', 'drives', ['action' => 'files', 'id' => $d['id'], 'path' => (string) ($d['path'] ?? '')]);
    }

    public function bluetooth(Request $r): JsonResponse
    {
        return $this->send($r, 'limited', 'bluetooth', ['action' => 'list']);
    }

    public function scan(Request $r): JsonResponse
    {
        return $this->send($r, 'pair', 'bluetooth', ['action' => 'scan'], true);
    }

    public function btAct(Request $r): JsonResponse
    {
        $d = $r->validate(['action' => 'required|in:pair,trust,connect,disconnect,forget', 'address' => ['required', 'string', 'regex:'.BoxAccess::BT_ADDRESS]]);
        $need = match ($d['action']) {
            'pair', 'trust' => 'pair',
            'forget' => 'manager',
            default => 'limited',
        };

        return $this->send($r, $need, 'bluetooth', ['action' => $d['action'], 'address' => strtoupper($d['address'])],
            in_array($d['action'], ['pair', 'connect'], true)); // a connect also waits for the sound output
    }

    public function guestPairing(Request $r): JsonResponse
    {
        $c = $this->level($r, 'manager');
        $d = $r->validate(['allowed' => 'required|boolean']);
        abort_if($c['household'] === null, 422, __('This display has no household.'));
        $this->access->setGuestPair($c['household'], (bool) $d['allowed'], (string) $r->user()->id);

        return response()->json(['guest_pair' => $this->access->guestPairAllowed($c['household'])]);
    }

    /**
     * The caller's level must reach $need: "limited", "pair" (a manager, or a limited person whose
     * household allowed guests to pair) or "manager".
     *
     * @return array{level: ?string, display: string, household: ?string, guest_pair: bool, why: ?string}
     */
    private function level(Request $r, string $need): array
    {
        $c = $this->access->caller($r);
        abort_if($c['level'] === null, 403, (string) $c['why']);
        $manager = $c['level'] === 'manager';
        abort_if($need === 'manager' && ! $manager, 403, __('Only the display\'s owner or a household officer can do that.'));
        abort_if($need === 'pair' && ! $manager && ! $c['guest_pair'], 403, __('The household has not allowed guests to pair new devices.'));

        return $c;
    }

    /** Checks the level, then sends one call to the box. The box's answer and status come back as they are. */
    private function send(Request $r, string $need, string $part, array $body, bool $long = false): JsonResponse
    {
        $c = $this->level($r, $need);
        $seconds = max(5, (int) config($long ? 'display.box_long_seconds' : 'display.box_seconds', $long ? 75 : 20));
        [$status, $out] = $this->box->call($part, $body + [
            'display' => $c['display'],
            'caller' => ['level' => $c['level'], 'guest_pair' => $c['guest_pair']],
        ], $seconds);
        if ($status < 200 || $status >= 300) {
            // The box refusing the node's token (401) is a setup fault of the box, not a signed-out person: it is 502 here.
            $lawful = $status >= 400 && $status < 600 && ! in_array($status, [401, 419], true);
            $message = $status === 401 ? __('The device service of this box refused the box\'s token.') : BoxHelper::sentence($out);

            return response()->json(['message' => $message], $lawful ? $status : 502);
        }

        return response()->json($out);
    }
}
