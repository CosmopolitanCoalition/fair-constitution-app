<?php

namespace App\Services\Devices\Discovery;

/**
 * Setup flow wave V2, lane connect (W-0781, design S7.2): what a look at the home network found.
 *
 * One interface. The box binds NetworkProbe. A test binds a fake. A probe never throws and stops
 * within the seconds it is given.
 */
interface DeviceProbe
{
    /**
     * What answered on the home network.
     *
     * Each answer: ['source' => 'mdns'|'ssdp'|'port', 'address' => IPv4 or host name,
     * 'port' => ?int, 'name' => ?string, 'service' => ?string (mDNS service type),
     * 'server' => ?string (SSDP SERVER and ST words), 'location' => ?string (SSDP LOCATION)].
     *
     * @return list<array<string, mixed>>
     */
    public function look(float $seconds): array;
}
