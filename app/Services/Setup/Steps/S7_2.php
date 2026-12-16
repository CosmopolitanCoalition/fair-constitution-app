<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use App\Services\Devices\Discovery\DeviceDiscovery;
use App\Services\Setup\Connect\ConnectStepPage;
use Illuminate\Http\Request;

/**
 * Setup flow S7.2 (W-0781): Home Assistant and devices on the home network.
 *
 * 'Look for Home Assistant and devices on my home network?' Yes or Not now. The look is opt-in and
 * short (App\Services\Devices\Discovery\DeviceDiscovery). Results: Home Assistant first, then TVs,
 * speakers and lights, each with Connect and its address filled in. 'Add a device by address'
 * always works. A connection belongs to the person who saved it, and the card says so.
 * The connected services page with the part 'devices'.
 */
class S7_2 extends ConnectStepPage
{
    public const PAGE = 'devices';

    public function component(): string
    {
        return self::SERVICES;
    }

    public function part(): string
    {
        return self::PAGE;
    }

    public function props(Request $request, array $ctx): array
    {
        return $this->cardProps($request, $ctx, self::PAGE, $this->extra());
    }

    public function sample(array $ctx): array
    {
        return $this->sampleCardProps($ctx, self::PAGE, $this->extra());
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        return $this->cardSave($request, self::PAGE);
    }

    public function probe(?User $user): ?string
    {
        return $this->cardProbe($user, self::PAGE);
    }

    private function extra(): array
    {
        return ['discovery' => ['scan_url' => '/api/setup/connect/discover', 'manual_url' => '/api/setup/connect/device', 'kinds' => DeviceDiscovery::KINDS]];
    }
}
