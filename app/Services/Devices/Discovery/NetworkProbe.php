<?php

namespace App\Services\Devices\Discovery;

/**
 * Setup flow wave V2, lane connect (W-0781, design S7.2): a short, opt-in look at the home network.
 *
 * Three looks, one after the other, inside the seconds given:
 *   mDNS  one query for the service types in SERVICES, sent to 224.0.0.251:5353 from a free port,
 *         so the devices answer to this port directly (the legacy unicast answer of RFC 6762 s6.7).
 *   SSDP  one M-SEARCH to 239.255.255.250:1900 for every device.
 *   port  a connect to port 8123 (Home Assistant) on each address that sent an answer to the first
 *         two looks. An address named inside an answer (an SSDP LOCATION, an mDNS A record) is
 *         shown, but never probed: a device on the network cannot point the probe elsewhere.
 * The answers are read until the time is up. Each look is bounded: one packet out, at most
 * MAX_PACKETS read, at most MAX_PORT_PROBES connects. Nothing is kept on disk.
 *
 * This runs inside the app container. A container on a bridge network may not see the multicast
 * of the home network, so an empty answer is normal there: the page then offers 'Add a device by
 * address', which always works. Discovery on a real home network is not proven by any test.
 */
class NetworkProbe implements DeviceProbe
{
    /** The mDNS service types asked for. */
    public const SERVICES = [
        '_home-assistant._tcp.local', '_hue._tcp.local', '_wled._tcp.local', '_shelly._tcp.local',
        '_sonos._tcp.local', '_xbmc-jsonrpc-h._tcp.local', '_googlecast._tcp.local',
    ];

    private const MAX_PACKETS = 200;

    private const MAX_PORT_PROBES = 32;

    public function look(float $seconds): array
    {
        $seconds = max(0.5, min(10.0, $seconds));
        $until = microtime(true) + $seconds;
        $found = [];
        $share = $seconds * 0.4;
        $senders = [];
        foreach ([
            fn () => $this->multicast('224.0.0.251:5353', self::mdnsQuery(self::SERVICES), min($until, microtime(true) + $share), fn (string $p, string $from) => self::parseMdns($p, $from)),
            fn () => $this->multicast('239.255.255.250:1900', self::ssdpQuery(), min($until, microtime(true) + $share), fn (string $p, string $from) => array_filter([self::parseSsdp($p, $from)])),
        ] as $look) {
            foreach (rescue($look, [], false) as $row) {
                $senders[] = $row['from'] ?? null;
                unset($row['from']);
                $found[] = $row;
            }
        }
        foreach (array_slice(self::probeTargets($senders), 0, self::MAX_PORT_PROBES) as $address) {
            if (microtime(true) >= $until) {
                break;
            }
            if ($this->opens((string) $address, 8123, min(0.4, max(0.05, $until - microtime(true))))) {
                $found[] = ['source' => 'port', 'address' => (string) $address, 'port' => 8123, 'name' => null, 'service' => null, 'server' => null, 'location' => null];
            }
        }

        return $found;
    }

    /** Sends one packet to a multicast address and reads the answers until $until. */
    private function multicast(string $to, string $packet, float $until, callable $parse): array
    {
        $socket = @stream_socket_server('udp://0.0.0.0:0', $errno, $error, STREAM_SERVER_BIND);
        if ($socket === false) {
            return [];
        }
        $out = [];
        try {
            if (@stream_socket_sendto($socket, $packet, 0, $to) === false) {
                return [];
            }
            for ($i = 0; $i < self::MAX_PACKETS; $i++) {
                $left = $until - microtime(true);
                if ($left <= 0) {
                    break;
                }
                $read = [$socket];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1000000));
                if (! $ready) {
                    break;
                }
                $from = '';
                $data = @stream_socket_recvfrom($socket, 9000, 0, $from);
                if (! is_string($data) || $data === '') {
                    continue;
                }
                $host = preg_replace('/:\d+$/', '', (string) $from);
                foreach ($parse($data, (string) $host) as $row) {
                    $out[] = $row + ['from' => (string) $host];
                }
            }
        } finally {
            fclose($socket);
        }

        return $out;
    }

    /**
     * The addresses the port probe may connect to: the senders of the answers, each once, and
     * only plain IPv4 or IPv6 addresses. The addresses named inside the answers never count.
     *
     * @param  list<string|null>  $senders
     * @return list<string>
     */
    public static function probeTargets(array $senders): array
    {
        $out = [];
        foreach ($senders as $sender) {
            if (is_string($sender) && filter_var($sender, FILTER_VALIDATE_IP) !== false && ! in_array($sender, $out, true)) {
                $out[] = $sender;
            }
        }

        return $out;
    }

    /** True when a TCP connect to the address and port succeeds within the seconds given. */
    protected function opens(string $host, int $port, float $seconds): bool
    {
        $socket = @fsockopen($host, $port, $errno, $error, $seconds);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /** One mDNS query packet that asks for the PTR records of the given service types. */
    public static function mdnsQuery(array $names): string
    {
        $packet = pack('nnnnnn', 0, 0, count($names), 0, 0, 0);
        foreach ($names as $name) {
            foreach (explode('.', $name) as $label) {
                $packet .= chr(strlen($label)).$label;
            }
            $packet .= "\0".pack('nn', 12, 1); // PTR, IN
        }

        return $packet;
    }

    /** The SSDP search packet for every device. */
    public static function ssdpQuery(): string
    {
        return __("M-SEARCH * HTTP/1.1\r\nHOST: 239.255.255.250:1900\r\nMAN: \"ssdp:discover\"\r\nMX: 1\r\nST: ssdp:all")."\r\n\r\n";
    }

    /**
     * The services one mDNS answer packet names. A record the packet does not hold in full is
     * left out. A packet that is not a DNS answer gives [].
     *
     * @return list<array<string, mixed>>
     */
    public static function parseMdns(string $packet, string $from): array
    {
        if (strlen($packet) < 12) {
            return [];
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($packet, 0, 12));
        if (! is_array($h) || ($h['flags'] & 0x8000) === 0) {
            return [];
        }
        $at = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            if (self::name($packet, $at) === null) {
                return [];
            }
            $at += 4;
        }
        $ptr = [];
        $srv = [];
        $a = [];
        $count = min(256, $h['an'] + $h['ns'] + $h['ar']);
        for ($i = 0; $i < $count; $i++) {
            $owner = self::name($packet, $at);
            if ($owner === null || $at + 10 > strlen($packet)) {
                break;
            }
            $rr = unpack('ntype/nclass/Nttl/nlen', substr($packet, $at, 10));
            $at += 10;
            $start = $at;
            if ($start + $rr['len'] > strlen($packet)) {
                break;
            }
            if ($rr['type'] === 12) {
                $p = $start;
                $target = self::name($packet, $p);
                if ($target !== null) {
                    $ptr[] = [strtolower($owner), $target];
                }
            } elseif ($rr['type'] === 33 && $rr['len'] >= 7) {
                $port = unpack('n', substr($packet, $start + 4, 2))[1];
                $p = $start + 6;
                $target = self::name($packet, $p);
                $srv[strtolower($owner)] = ['port' => $port, 'target' => $target === null ? null : strtolower($target)];
            } elseif ($rr['type'] === 1 && $rr['len'] === 4) {
                $a[strtolower($owner)] = implode('.', array_map('ord', str_split(substr($packet, $start, 4))));
            }
            $at = $start + $rr['len'];
        }
        $out = [];
        foreach ($ptr as [$service, $instance]) {
            $s = $srv[strtolower($instance)] ?? null;
            $address = ($s !== null && $s['target'] !== null ? ($a[$s['target']] ?? null) : null) ?? $from;
            $label = explode('.', $instance)[0] ?? $instance;
            $out[] = ['source' => 'mdns', 'address' => $address, 'port' => $s['port'] ?? null, 'name' => $label,
                'service' => preg_replace('/\.local$/', '', $service), 'server' => null, 'location' => null];
        }

        return $out;
    }

    /** One SSDP answer as a row, or null when the packet is not one. */
    public static function parseSsdp(string $packet, string $from): ?array
    {
        if (! preg_match('#^HTTP/1\.[01] 200#i', $packet) && ! preg_match('#^NOTIFY #i', $packet)) {
            return null;
        }
        $headers = [];
        foreach (preg_split("/\r?\n/", $packet) ?: [] as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
                $headers[strtolower($m[1])] = mb_substr(trim($m[2]), 0, 300);
            }
        }
        $location = $headers['location'] ?? null;
        $host = $location !== null ? parse_url($location, PHP_URL_HOST) : null;
        $port = $location !== null ? parse_url($location, PHP_URL_PORT) : null;

        return ['source' => 'ssdp', 'address' => is_string($host) && $host !== '' ? $host : $from, 'port' => is_int($port) ? $port : null,
            'name' => null, 'service' => null, 'server' => trim(($headers['server'] ?? '').' '.($headers['st'] ?? '').' '.($headers['usn'] ?? '')),
            'location' => $location];
    }

    /** Reads a DNS name at $at (with compression). Moves $at past the name. Null when the name is broken. */
    private static function name(string $packet, int &$at): ?string
    {
        $labels = [];
        $p = $at;
        $jumped = false;
        $len = strlen($packet);
        for ($guard = 0; $guard < 128; $guard++) {
            if ($p >= $len) {
                return null;
            }
            $n = ord($packet[$p]);
            if ($n === 0) {
                if (! $jumped) {
                    $at = $p + 1;
                }

                return implode('.', $labels);
            }
            if (($n & 0xC0) === 0xC0) {
                if ($p + 1 >= $len) {
                    return null;
                }
                if (! $jumped) {
                    $at = $p + 2;
                }
                $jumped = true;
                $p = (($n & 0x3F) << 8) | ord($packet[$p + 1]);

                continue;
            }
            if ($p + 1 + $n > $len) {
                return null;
            }
            $labels[] = substr($packet, $p + 1, $n);
            $p += 1 + $n;
        }

        return null;
    }
}
