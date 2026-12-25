<?php

namespace App\Services\Flows\Home;

use App\Services\Devices\DevicePairing;
use App\Services\Devices\PairApproval;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Node\BoxAddress;
use App\Support\ReaderLanguage;

/**
 * Lane GF5-C: the services of the pair-screen flow (resources/flows/pair-screen.json).
 *
 *   screens.where  (read) the address a new screen opens to ask for a code: the same address the
 *                  Interfaces page shows (BoxAddress::link('/pair')). In practice it also names the
 *                  sample screen of the scenario and the code it shows.
 *   screens.pair   approves the code through Devices\PairApproval, the one approval path of the
 *                  Interfaces page: wrong codes are counted and throttled, a code works once, the
 *                  owner is the person, the room is the person's own words.
 *   screens.read   (read) the person's paired screens, in words.
 *
 * Nothing here makes a key. The screen collects its own key after the approval (DevicePairing::collect).
 */
final class ScreenPairGuide
{
    /** What a screen may do: a screen always shows pages; "both" also listens. */
    public const ALLOWED = ['display', 'both'];

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        return match ($id) {
            'screens.where' => $this->where(),
            'screens.pair' => $this->pair($holder, $payload),
            'screens.read' => $this->read($holder),
        };
    }

    private function where(): array
    {
        $out = ['status' => 'read', 'address' => BoxAddress::link('/pair', request()), 'note' => BoxAddress::note(request())];
        $sample = Rehearsal::open() ? HomeWorlds::sampleScreen() : null;
        if ($sample !== null) {
            $out += ['practice' => true, 'sample_name' => $sample['name'], 'sample_code' => $sample['code']];
        }

        return $out;
    }

    private function pair(FlowHolder $holder, array $p): array
    {
        $allowed = in_array($p['allowed'] ?? null, self::ALLOWED, true) ? (string) $p['allowed'] : 'display';
        $code = trim((string) ($p['code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 20) {
            return ['status' => 'refused', 'reason' => __('Type the code the screen shows.')];
        }
        // Practice pairs only the sample screen. Any other code is refused here, before the pairing
        // service sees it: a practice try never tests a real code, so it is not counted either.
        if (Rehearsal::open() && DevicePairing::normalize($code) !== DevicePairing::normalize(HomeWorlds::SAMPLE_CODE)) {
            return ['status' => 'refused', 'reason' => __(PairApproval::WRONG)];
        }
        $room = trim((string) ($p['room'] ?? ''));
        $problem = app(PairApproval::class)->approve(request(), (string) $holder->userId(), [
            'code' => $code, 'allowed' => $allowed, 'owner_type' => 'person',
        ] + ($room !== '' ? ['room' => mb_substr($room, 0, \App\Services\Devices\DeviceIdentity::ROOM_MAX)] : []));
        if ($problem !== null) {
            return ['status' => 'refused', 'reason' => $problem[1]];
        }

        return ['status' => 'accepted', 'words' => __('The screen is paired. It signs itself in within a few seconds.')];
    }

    private function read(FlowHolder $holder): array
    {
        $devices = app(DevicePairing::class)->devices((string) $holder->userId())
            ->filter(fn ($d) => in_array($d['allowed'] ?? null, ['display', 'both'], true))->take(10);
        if ($devices->isEmpty()) {
            return ['status' => 'read', 'words' => __('You have no paired screens yet.')];
        }
        $list = $devices->map(fn ($d) => $d['collected'] ? __(':name (signed in)', ['name' => $d['name']]) : __(':name (signing in)', ['name' => $d['name']]))->pipe(ReaderLanguage::list(...));

        return ['status' => 'read', 'words' => __('Your screens: :list.', ['list' => $list])];
    }
}
