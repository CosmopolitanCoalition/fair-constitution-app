<?php

namespace App\Services\Flows\Box;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\PrivateNetwork\PersonalDevices;
use App\Support\DisplaySession;

/**
 * W-1112: the service of the own-device guide (resources/flows/own-device.json).
 *
 *   dev.state  (read) may this person add a device here, is the box ready for it, and which devices are there
 *
 * The code itself is made by the page endpoint (Node\MyDevicesController), from the screen DeviceCode.vue: it is
 * secret, so it is never in a run of a guide. Practice: a sample box with one phone. No code is made.
 */
final class OwnDeviceGuide
{
    private const PAGE = '/node/my-devices';

    public function __construct(private readonly PersonalDevices $devices) {}

    public function run(string $id, FlowHolder $holder, array $payload): array
    {
        $practice = Rehearsal::open();
        if (! $practice && ! $holder->isPerson()) {
            return ['status' => 'read', 'may_act' => false, 'offer_practice' => true, 'lines' => [['key' => 'od_not_you']]];
        }
        $s = $practice ? self::sample() : $this->devices->state($holder->userId(), BoxOwner::is($holder));
        $may = $s['ready'] && $s['may'] && $s['on'] && ($practice || ! DisplaySession::isKiosk(request()));

        return ['status' => 'read', 'may_act' => $may, 'offer_practice' => ! $practice && ! $may, 'lines' => $this->lines($s, $may), 'links' => [['key' => 'od_open_page', 'href' => self::PAGE]]];
    }

    private function lines(array $s, bool $may): array
    {
        if (! $may) {
            return [['key' => match (true) {
                ! $s['ready'] => 'pn_not_ready',
                ! $s['may'] => 'od_not_you',
                ! $s['on'] => $s['can_manage'] ? 'od_no_network_owner' : 'od_no_network',
                default => 'od_shared',
            }]];
        }
        $out = [['key' => 'od_ready']];
        foreach (array_slice($s['devices'], 0, 6) as $d) {
            $out[] = ['key' => 'od_is_'.$d['state'], 'args' => ['name' => (string) $d['name']]];
        }
        if ($s['devices'] === []) {
            $out[] = ['key' => 'od_no_device'];
        }
        if ($s['address'] !== null) {
            $out[] = ['key' => 'od_address', 'args' => ['address' => $s['address']]];
        }

        return $out;
    }

    private static function sample(): array
    {
        return ['ready' => true, 'may' => true, 'on' => true, 'can_manage' => true, 'address' => 'https://my.sample-domain.example', 'devices' => [['name' => __('Sample phone'), 'state' => 'on']]];
    }
}
