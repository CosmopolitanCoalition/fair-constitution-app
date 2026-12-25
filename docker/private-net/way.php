<?php

/**
 * The way in for linked boxes, the part between the name reader and the private network (W-1112).
 *
 * The name reader (compose service "entry-pass") hands the stream of a visitor to one port of this script for
 * each linked box. The script connects to that box through the way out of the client program (SOCKS 5) and
 * passes the bytes on as they are. The streams are encrypted for the other box. This script holds no key.
 *
 * It reads /entry/ways.json: {"ways": [{"port": 20001, "to": "100.64.0.5:7481"}]}. The app writes the file.
 * It is read again when it changed. A box that is not in it any more loses its open streams too.
 */
$file = getenv('WAYS_FILE') ?: '/entry/ways.json';
$proxy = getenv('WAYS_PROXY') ?: 'private-net:1055';
$bind = getenv('WAYS_BIND') ?: '0.0.0.0';
$every = (float) (getenv('WAYS_CHECK_SECONDS') ?: 5);
// One stream needs two connections, and select() takes at most 1024 of them.
const MOST = 400;
const BUFFER = 131072;
const IDLE = 3600;
const CONNECT = 15;

$doors = $pairs = [];
$text = null;
$looked = 0.0;
$run = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, function () use (&$run) {
            $run = false;
        });
    }
}

/** The list in the file: port => address on the private network. Null when the file cannot be read. */
function ways(string $file, ?string &$text): ?array
{
    $new = @file_get_contents($file);
    if ($new === false || $new === $text) {
        return null;
    }
    $list = json_decode($new, true);
    if (! is_array($list['ways'] ?? null)) {
        return null;
    }
    $text = $new;
    $out = [];
    foreach ($list['ways'] as $way) {
        $to = (string) ($way['to'] ?? '');
        $port = (int) ($way['port'] ?? 0);
        // Only an address of the private network and only the port for visitors: never another program behind this box.
        if ($port >= 20001 && $port <= 20999 && preg_match('/^(100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3}):7481$/D', $to, $m) === 1 && ip2long($m[1]) !== false) {
            $out[$port] = $m[1];
        }
    }

    return $out;
}

function shut(array &$pairs, int $id): void
{
    @fclose($pairs[$id]['in']);
    @fclose($pairs[$id]['out']);
    unset($pairs[$id]);
}

while ($run) {
    $now = microtime(true);
    if ($now - $looked >= $every) {
        $looked = $now;
        clearstatcache();
        $ways = ways($file, $text);
        if ($ways !== null) {
            foreach ($doors as $port => $door) {
                if (($ways[$port] ?? null) !== $door['to']) {
                    fclose($door['socket']);
                    unset($doors[$port]);
                    foreach (array_keys($pairs) as $id) {
                        if ($pairs[$id]['port'] === $port) {
                            shut($pairs, $id);
                        }
                    }
                }
            }
            foreach (array_diff_key($ways, $doors) as $port => $to) {
                $socket = @stream_socket_server('tcp://'.$bind.':'.$port, $no, $why);
                if ($socket === false) {
                    // The next look tries again.
                    $text = null;
                    continue;
                }
                stream_set_blocking($socket, false);
                $doors[$port] = ['socket' => $socket, 'to' => $to];
            }
            echo 'entry-way: '.count($doors)." linked boxes can be reached through this box.\n";
        }
        foreach (array_keys($pairs) as $id) {
            if ($now - $pairs[$id]['at'] > ($pairs[$id]['step'] === 'open' ? IDLE : CONNECT)) {
                shut($pairs, $id);
            }
        }
    }

    $read = $write = [];
    $none = null;
    if (count($pairs) < MOST) {
        foreach ($doors as $port => $door) {
            $read['door:'.$port] = $door['socket'];
        }
    }
    foreach ($pairs as $id => $p) {
        // A side that is slow stops the other side: nothing is kept without end.
        if (! $p['in_end'] && strlen($p['to_out']) < BUFFER) {
            $read['in:'.$id] = $p['in'];
        }
        if (! $p['out_end'] && $p['step'] !== 'call' && strlen($p['to_in']) < BUFFER) {
            $read['out:'.$id] = $p['out'];
        }
        if ($p['step'] === 'call' || $p['say'] !== '' || ($p['step'] === 'open' && $p['to_out'] !== '')) {
            $write['out:'.$id] = $p['out'];
        }
        if ($p['to_in'] !== '') {
            $write['in:'.$id] = $p['in'];
        }
    }
    if ($read === [] && $write === []) {
        usleep((int) min(1e6, $every * 1e6));
        continue;
    }
    if (! @stream_select($read, $write, $none, 1)) {
        continue;
    }

    foreach ($read as $key => $socket) {
        [$kind, $id] = explode(':', $key);
        $id = (int) $id;
        if ($kind === 'door') {
            $in = @stream_socket_accept($socket, 0);
            if ($in === false) {
                continue;
            }
            $out = @stream_socket_client('tcp://'.$proxy, $no, $why, CONNECT, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if ($out === false) {
                fclose($in);
                continue;
            }
            stream_set_blocking($in, false);
            stream_set_blocking($out, false);
            // step: call (the connection is made), hello, ask, open. say: what the way out must hear first.
            $pairs[(int) $in] = ['in' => $in, 'out' => $out, 'port' => $id, 'to' => $doors[$id]['to'], 'step' => 'call', 'say' => "\x05\x01\x00", 'heard' => '',
                'to_out' => '', 'to_in' => '', 'in_end' => false, 'out_end' => false, 'at' => $now];
            continue;
        }
        if (! isset($pairs[$id])) {
            continue;
        }
        $data = @fread($socket, 65536);
        if ($data === false || ($data === '' && feof($socket))) {
            if ($pairs[$id]['step'] !== 'open') {
                shut($pairs, $id);
            } else {
                $pairs[$id][$kind.'_end'] = true;
            }
            continue;
        }
        $pairs[$id]['at'] = $now;
        if ($kind === 'in') {
            $pairs[$id]['to_out'] .= $data;
            continue;
        }
        if ($pairs[$id]['step'] === 'open') {
            $pairs[$id]['to_in'] .= $data;
            continue;
        }
        $heard = $pairs[$id]['heard'] .= $data;
        if ($pairs[$id]['step'] === 'hello' && strlen($heard) >= 2) {
            if (substr($heard, 0, 2) !== "\x05\x00") {
                shut($pairs, $id);
                continue;
            }
            $pairs[$id]['say'] = "\x05\x01\x00\x01".pack('N', ip2long($pairs[$id]['to'])).pack('n', 7481);
            $pairs[$id]['heard'] = '';
            $pairs[$id]['step'] = 'ask';
        } elseif ($pairs[$id]['step'] === 'ask' && strlen($heard) >= 5) {
            $long = match (ord($heard[3])) {
                1 => 10, 4 => 22, 3 => 7 + ord($heard[4]), default => 0,
            };
            if ($heard[1] !== "\x00" || $long === 0) {
                shut($pairs, $id);
            } elseif (strlen($heard) >= $long) {
                $pairs[$id]['step'] = 'open';
                $pairs[$id]['to_in'] = substr($heard, $long);
                $pairs[$id]['heard'] = '';
            }
        }
    }

    foreach ($write as $key => $socket) {
        [$kind, $id] = explode(':', $key);
        $id = (int) $id;
        if (! isset($pairs[$id])) {
            continue;
        }
        if ($kind === 'out' && $pairs[$id]['step'] === 'call') {
            if (stream_socket_get_name($socket, true) === false) {
                shut($pairs, $id);
                continue;
            }
            $pairs[$id]['step'] = 'hello';
        }
        $part = $kind === 'in' ? 'to_in' : ($pairs[$id]['say'] !== '' ? 'say' : 'to_out');
        if ($pairs[$id][$part] === '') {
            continue;
        }
        $sent = @fwrite($socket, $pairs[$id][$part]);
        if ($sent === false) {
            shut($pairs, $id);
            continue;
        }
        $pairs[$id][$part] = substr($pairs[$id][$part], $sent);
        $pairs[$id]['at'] = $now;
    }

    // A side that ended: the rest of its bytes go out first, then the other side hears the end.
    foreach (array_keys($pairs) as $id) {
        $p = &$pairs[$id];
        if ($p['in_end'] && $p['to_out'] === '' && ! isset($p['told_out'])) {
            @stream_socket_shutdown($p['out'], STREAM_SHUT_WR);
            $p['told_out'] = true;
        }
        if ($p['out_end'] && $p['to_in'] === '' && ! isset($p['told_in'])) {
            @stream_socket_shutdown($p['in'], STREAM_SHUT_WR);
            $p['told_in'] = true;
        }
        $over = isset($p['told_out'], $p['told_in']);
        unset($p);
        if ($over) {
            shut($pairs, $id);
        }
    }
}
