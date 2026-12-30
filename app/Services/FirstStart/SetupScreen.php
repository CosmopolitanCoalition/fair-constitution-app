<?php

namespace App\Services\FirstStart;

use App\Services\Devices\DeviceDisplay;
use App\Services\Devices\DeviceIdentity;
use App\Services\Devices\DevicePairing;
use App\Services\Flows\BoxClaim;
use App\Services\Flows\FlowRuns;
use App\Services\Node\FirstRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The screen of the box connects by itself when the setup ends on a phone.
 *
 * The screen showed the QR code, and the phone that scanned it made the owner. When the owner chose
 * "Keep this device signed in", that screen needs no code: it proves itself with the token it got when
 * it offered the run (BoxClaim::offered), on the home network. It becomes an ordinary paired device of
 * the owner, in the list of devices, and the owner can remove it there. It works once, and only until
 * HOURS after the end of the setup. A passkey or a password was chosen: the screen shows its code as before.
 */
class SetupScreen
{
    public const HOURS = 24;

    public function __construct(private readonly DevicePairing $pairing, private readonly DeviceIdentity $identity, private readonly DeviceDisplay $display) {}

    /** none: not that screen. waiting: the setup goes on, on the phone. ready: connect() may run. */
    public function state(Request $request): string
    {
        return rescue(function () use ($request) {
            $run = $this->run($request);
            if ($run === null) {
                return 'none';
            }
            if (empty($run->finished_at)) {
                return 'waiting';
            }

            return strtotime((string) $run->finished_at) > time() - self::HOURS * 3600 ? 'ready' : 'none';
        }, 'none', false);
    }

    /**
     * Pairs this screen with the owner and opens its session. Null when it may not.
     *
     * @return array{to: string, key: string, key_id: string}|null
     */
    public function connect(Request $request): ?array
    {
        if ($this->state($request) !== 'ready') {
            return null;
        }
        $run = $this->run($request);
        $owner = (string) $run->user_id;
        if ($this->pairing->count($owner) >= DevicePairing::MAX_DEVICES) {
            return null;
        }
        // The update names the screen it uses, so the way works once.
        $won = DB::table(FlowRuns::TABLE)->where('id', $run->id)->where('handover_by', $run->handover_by)->update(['handover_by' => null]);
        if ($won !== 1) {
            return null;
        }
        $settings = FirstRun::peek();
        $name = $settings !== null && FirstRun::named($settings) ? (string) $settings->instance_name : '';
        $asked = $this->pairing->start($name, 'tv');
        DB::transaction(function () use ($owner, $asked) {
            if ($this->pairing->approve($owner, $asked['code'], 'display')) {
                $this->identity->place($owner, $asked['code'], ['owner_type' => 'person']);
            }
        });
        $got = $this->pairing->collect($asked['poll_token']);
        $key = $got['status'] === 'paired' ? $this->display->liveKey($got['key']) : null;
        $to = $key !== null ? $this->display->enter($request, $key) : null;

        return $to === null ? null : ['to' => $to, 'key' => $got['key'], 'key_id' => (string) $got['key_id']];
    }

    /** The run of the owner that this screen offered, when the owner keeps devices signed in. */
    private function run(Request $request): ?object
    {
        if ($request->user() !== null || ! FirstStart::available() || ! FirstRun::available()) {
            return null;
        }
        $settings = FirstRun::peek();
        $owner = (string) ($settings->first_run_owner_id ?? '');
        if ($owner === '' || (FirstRun::record($settings)['owner_sign_in'] ?? null) !== 'pair') {
            return null;
        }
        $run = FirstStart::runOf($owner);

        return $run !== null && BoxClaim::offered($request, $run) ? $run : null;
    }
}
