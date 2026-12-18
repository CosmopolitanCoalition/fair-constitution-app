<?php

namespace App\Services\Reach;

/**
 * Lane S2 (wn-reach-check) - the calls to the operating system that the network check makes.
 * Each one is bounded by a timeout and returns null or an empty list when it cannot answer.
 * Nothing here opens a port or changes the router. Tests replace this class in the container.
 */
class NetworkProbe
{
    /** The IPv4 and IPv6 addresses of this machine's network interfaces. */
    public function addresses(): array
    {
        if (! function_exists('net_get_interfaces')) {
            return [];
        }
        $out = [];
        foreach ((array) (@net_get_interfaces() ?: []) as $iface) {
            foreach ((array) ($iface['unicast'] ?? []) as $u) {
                $ip = (string) ($u['address'] ?? '');
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $out[] = $ip;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** The kernel route table (Linux /proc/net/route), or null where it cannot be read. */
    public function routeTable(): ?string
    {
        $path = '/proc/net/route';
        if (! @is_readable($path)) {
            return null;
        }
        $text = @file_get_contents($path, false, null, 0, 65536);

        return is_string($text) ? $text : null;
    }

    /** The A and AAAA addresses of a name, through the system resolver. */
    public function resolve(string $name): array
    {
        $records = @dns_get_record($name, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }
        $out = [];
        foreach ($records as $r) {
            $ip = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $out[] = $ip;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * NAT-PMP (RFC 6886) opcode 0: the router's outside address. A read. It maps no port.
     * Null when the router does not answer in time or refuses.
     */
    public function natPmpExternal(string $gateway, float $timeout): ?string
    {
        if (! filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $sock = @stream_socket_client("udp://$gateway:5351", $errno, $errstr, $timeout);
        if (! $sock) {
            return null;
        }
        try {
            stream_set_timeout($sock, (int) floor($timeout), (int) (($timeout - floor($timeout)) * 1e6));
            if (@fwrite($sock, "\x00\x00") !== 2) {
                return null;
            }
            $read = [$sock];
            $none = null;
            if (@stream_select($read, $none, $none, (int) floor($timeout), (int) (($timeout - floor($timeout)) * 1e6)) < 1) {
                return null;
            }
            $reply = (string) @fread($sock, 16);

            return self::readNatPmp($reply);
        } finally {
            @fclose($sock);
        }
    }

    /** Reads a NAT-PMP answer to opcode 0. Null unless it is a success with an address. */
    public static function readNatPmp(string $reply): ?string
    {
        if (strlen($reply) < 12 || ord($reply[0]) !== 0 || ord($reply[1]) !== 128) {
            return null;
        }
        $result = unpack('n', substr($reply, 2, 2))[1] ?? 1;
        if ($result !== 0) {
            return null;
        }
        $ip = inet_ntop(substr($reply, 8, 4));

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    /**
     * One SSDP search for an internet gateway device on the home network. Returns the LOCATION
     * header of the first answer: the address of the router's description. A read only.
     */
    public function ssdpLocation(float $timeout): ?string
    {
        $sock = @stream_socket_server('udp://0.0.0.0:0', $errno, $errstr, STREAM_SERVER_BIND);
        if (! $sock) {
            return null;
        }
        try {
            $search = "M-SEARCH * HTTP/1.1\r\nHOST: 239.255.255.250:1900\r\nMAN: \"ssdp:discover\"\r\nMX: 2\r\n"
                ."ST: urn:schemas-upnp-org:device:InternetGatewayDevice:1\r\n\r\n";
            if (@stream_socket_sendto($sock, $search, 0, '239.255.255.250:1900') === false) {
                return null;
            }
            $until = microtime(true) + $timeout;
            while (($left = $until - microtime(true)) > 0) {
                $read = [$sock];
                $none = null;
                if (@stream_select($read, $none, $none, (int) floor($left), (int) (($left - floor($left)) * 1e6)) < 1) {
                    return null;
                }
                $reply = (string) @stream_socket_recvfrom($sock, 2048);
                if (preg_match('/^location:\s*(\S+)/mi', $reply, $m) === 1) {
                    return $m[1];
                }
            }

            return null;
        } finally {
            @fclose($sock);
        }
    }
}
