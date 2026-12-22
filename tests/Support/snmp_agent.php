<?php

/**
 * Work row W-0849: a small SNMP device for SnmpDeviceTest. Run: php snmp_agent.php <state file>
 * The state file is JSON: {"community": "...", "values": {"1.3.6...": 1 | "text"}}. No file: the
 * device is silent. It prints its UDP port and answers GET and GETBULK on 127.0.0.1.
 */

use App\Services\Monitoring\SnmpClient;

require __DIR__.'/../../app/Services/Monitoring/SnmpClient.php';

$sock = stream_socket_server('udp://127.0.0.1:0', $no, $why, STREAM_SERVER_BIND);
echo substr(strrchr(stream_socket_get_name($sock, false), ':'), 1)."\n";

/** The parts of a BER body: [[tag, body], ...]. */
$parts = function (string $s): array {
    for ($out = [], $at = 0; $at < strlen($s); $at += $n) {
        $tag = ord($s[$at]);
        $n = ord($s[$at + 1]);
        $at += 2;
        if ($n > 127) {
            $more = $n & 127;
            $n = hexdec(bin2hex(substr($s, $at, $more)));
            $at += $more;
        }
        $out[] = [$tag, substr($s, $at, $n)];
    }

    return $out;
};
$end = time() + 120;
while (time() < $end) {
    $read = [$sock];
    $none = null;
    if (stream_select($read, $none, $none, 1) < 1) {
        continue;
    }
    $packet = stream_socket_recvfrom($sock, 65535, 0, $from);
    $state = json_decode((string) @file_get_contents($argv[1]), true);
    [[, $version], [, $community], [$type, $pdu]] = $parts($parts($packet)[0][1]);
    // A device gives no answer to a wrong community word. A message that is no read gives none either.
    if (! $state || $community !== $state['community'] || $version !== "\1" || ! in_array($type, [0xA0, 0xA5], true)) {
        continue;
    }
    [[, $id], , [, $most], [, $binds]] = $parts($pdu);
    $values = $state['values'];
    uksort($values, 'version_compare');
    $rows = '';
    $row = fn (string $oid, string $value) => SnmpClient::tlv(0x30, SnmpClient::oid($oid).$value);
    $write = fn ($v) => is_int($v) ? SnmpClient::int($v) : (str_starts_with($v, 'hex:') ? SnmpClient::tlv(0x04, hex2bin(substr($v, 4))) : SnmpClient::tlv(0x04, $v));
    foreach ($parts($binds) as [, $bind]) {
        $raw = $parts($bind)[0][1];
        $asked = null;
        // The agent finds the asked id by its bytes, or the first id after it for GETBULK.
        if ($type === 0xA0) {
            foreach ($values as $oid => $v) {
                if (SnmpClient::oid($oid) === SnmpClient::tlv(0x06, $raw)) {
                    $asked = $oid;
                    $rows .= $row($oid, $write($v));
                }
            }
            if ($asked === null) {
                $rows .= SnmpClient::tlv(0x30, SnmpClient::tlv(0x06, $raw).SnmpClient::tlv(0x80, ''));
            }

            continue;
        }
        $ids = [intdiv(ord($raw[0]), 40), ord($raw[0]) % 40];
        for ($i = 1, $n = 0; $i < strlen($raw); $i++) {
            $n = ($n << 7) | (ord($raw[$i]) & 127);
            if (ord($raw[$i]) < 128) {
                $ids[] = $n;
                $n = 0;
            }
        }
        $after = array_slice(array_filter($values, fn ($oid) => version_compare((string) $oid, implode('.', $ids), '>'), ARRAY_FILTER_USE_KEY), 0, ord($most), true);
        foreach ($after as $oid => $v) {
            $rows .= $row($oid, $write($v));
        }
        if (count($after) < ord($most)) {
            $rows .= $row((string) (array_key_last($values)), SnmpClient::tlv(0x82, ''));
        }
    }
    $answer = SnmpClient::tlv(0xA2, SnmpClient::tlv(0x02, $id).SnmpClient::int(0).SnmpClient::int(0).SnmpClient::tlv(0x30, $rows));
    stream_socket_sendto($sock, SnmpClient::tlv(0x30, SnmpClient::int(1).SnmpClient::tlv(0x04, $community).$answer), 0, $from);
}
