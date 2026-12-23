<?php

namespace App\Services\Monitoring;

/**
 * Work row W-0849: a small SNMP version 2c reader, written here so that no Zabbix server and no
 * PHP extension is needed. It sends GET and GETBULK over UDP and reads the answer. It never writes
 * to a device: no SET message exists in this class.
 *
 * Every wait is bounded: a time-out for each try, a number of tries, and a most-rows limit for a walk.
 */
class SnmpClient
{
    private const GET = 0xA0;

    private const GET_BULK = 0xA5;

    private const RESPONSE = 0xA2;

    /** An answer row that says "no such value" or "end of the list". */
    private const NOTHING = [0x80, 0x81, 0x82];

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $community,
        private readonly float $timeout = 2.0,
        private readonly int $tries = 3,
    ) {}

    /**
     * The values of some object ids. An id the device does not have is left out.
     *
     * @param  list<string>  $oids
     * @return array<string, int|string>
     *
     * @throws SnmpSilent when the device gives no answer
     */
    public function get(array $oids): array
    {
        $out = [];
        foreach ($this->ask(self::GET, $oids, 0, 0) as [$oid, $value]) {
            if ($value !== null) {
                $out[$oid] = $value;
            }
        }

        return $out;
    }

    /**
     * One column of a table: the end of each id (the row number) and its value.
     *
     * @return array<string, int|string>
     *
     * @throws SnmpSilent
     */
    public function column(string $root, int $most): array
    {
        $out = [];
        $at = $root;
        while (count($out) < $most) {
            $rows = $this->ask(self::GET_BULK, [$at], 0, 25);
            if ($rows === []) {
                break;
            }
            foreach ($rows as [$oid, $value]) {
                // The column ended, the list ended, or a device repeats itself.
                if ($value === null || ! str_starts_with($oid, $root.'.') || version_compare($oid, $at, '<=')) {
                    return $out;
                }
                $out[substr($oid, strlen($root) + 1)] = $value;
                $at = $oid;
                if (count($out) >= $most) {
                    return $out;
                }
            }
        }

        return $out;
    }

    /**
     * One question and its answer.
     *
     * @param  list<string>  $oids
     * @return list<array{0: string, 1: int|string|null}>
     */
    private function ask(int $type, array $oids, int $second, int $third): array
    {
        $id = random_int(1, 0x7FFFFFFF);
        $binds = '';
        foreach ($oids as $oid) {
            $binds .= self::tlv(0x30, self::oid($oid).self::tlv(0x05, ''));
        }
        $packet = self::tlv(0x30, self::int(1).self::tlv(0x04, $this->community).self::tlv($type, self::int($id).self::int($second).self::int($third).self::tlv(0x30, $binds)));
        $host = str_contains($this->host, ':') ? '['.trim($this->host, '[]').']' : $this->host;
        $sock = @stream_socket_client("udp://$host:{$this->port}", $no, $why, $this->timeout);
        if (! $sock) {
            throw new SnmpSilent(__('The device did not answer.'));
        }
        try {
            for ($try = 0; $try < max(1, $this->tries); $try++) {
                @fwrite($sock, $packet);
                $until = microtime(true) + $this->timeout;
                while (($left = $until - microtime(true)) > 0) {
                    $read = [$sock];
                    $none = null;
                    if (@stream_select($read, $none, $none, (int) $left, (int) (($left - (int) $left) * 1e6)) < 1) {
                        break;
                    }
                    $reply = @fread($sock, 65535);
                    if ($reply === false || $reply === '') {
                        // The host says nothing listens on the port. The next try comes after a short wait.
                        usleep(200000);
                        break;
                    }
                    $rows = self::read($reply, $id);
                    if ($rows !== null) {
                        return $rows;
                    }
                }
            }
        } finally {
            fclose($sock);
        }
        throw new SnmpSilent(__('The device did not answer.'));
    }

    // ── The message format (BER) ─────────────────────────────────────────────────────────────

    public static function tlv(int $tag, string $body): string
    {
        $n = strlen($body);
        $len = $n < 128 ? chr($n) : ($n < 256 ? "\x81".chr($n) : "\x82".pack('n', $n));

        return chr($tag).$len.$body;
    }

    public static function int(int $value): string
    {
        $bytes = '';
        do {
            $bytes = chr($value & 0xFF).$bytes;
            $value >>= 8;
        } while (! (($value === 0 && ord($bytes[0]) < 128) || ($value === -1 && ord($bytes[0]) >= 128)));

        return self::tlv(0x02, $bytes);
    }

    public static function oid(string $oid): string
    {
        $parts = array_map('intval', explode('.', $oid));
        $out = chr($parts[0] * 40 + $parts[1]);
        foreach (array_slice($parts, 2) as $p) {
            $b = chr($p & 0x7F);
            while ($p >>= 7) {
                $b = chr(($p & 0x7F) | 0x80).$b;
            }
            $out .= $b;
        }

        return self::tlv(0x06, $out);
    }

    /**
     * The rows of an answer to the question $id, or null when the packet is not that answer.
     * Every length is checked against the packet, so a broken packet is only "not the answer".
     *
     * @return list<array{0: string, 1: int|string|null}>|null
     */
    private static function read(string $packet, int $id): ?array
    {
        try {
            $at = 0;
            $message = self::take($packet, $at, 0x30);
            $at = 0;
            self::take($message, $at, 0x02);
            self::take($message, $at, 0x04);
            $pdu = self::take($message, $at, self::RESPONSE);
            $at = 0;
            if (self::number(self::take($pdu, $at, 0x02)) !== $id) {
                return null;
            }
            $fault = self::number(self::take($pdu, $at, 0x02));
            self::take($pdu, $at, 0x02);
            if ($fault !== 0) {
                return [];
            }
            $list = self::take($pdu, $at, 0x30);
            $rows = [];
            for ($at = 0; $at < strlen($list);) {
                $row = self::take($list, $at, 0x30);
                $in = 0;
                $oid = self::oidText(self::take($row, $in, 0x06));
                $tag = ord($row[$in] ?? "\x05");
                $body = self::take($row, $in, null);
                $rows[] = [$oid, match (true) {
                    $tag === 0x05 || in_array($tag, self::NOTHING, true) => null,
                    $tag === 0x02 => self::number($body),
                    in_array($tag, [0x41, 0x42, 0x43, 0x46], true) => self::number("\0".$body),
                    $tag === 0x06 => self::oidText($body),
                    default => $body,
                }];
            }

            return $rows;
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    private static function take(string $s, int &$at, ?int $tag): string
    {
        if ($at + 2 > strlen($s) || ($tag !== null && ord($s[$at]) !== $tag)) {
            throw new \UnexpectedValueException(__('Not the expected part.'));
        }
        $n = ord($s[$at + 1]);
        $at += 2;
        if ($n >= 128) {
            $more = $n & 0x7F;
            if ($more < 1 || $more > 3 || $at + $more > strlen($s)) {
                throw new \UnexpectedValueException(__('A length that cannot be read.'));
            }
            for ($n = 0; $more > 0; $more--) {
                $n = ($n << 8) | ord($s[$at++]);
            }
        }
        if ($at + $n > strlen($s)) {
            throw new \UnexpectedValueException(__('The packet is cut.'));
        }
        $body = substr($s, $at, $n);
        $at += $n;

        return $body;
    }

    private static function number(string $body): int
    {
        if ($body === '') {
            return 0;
        }
        $v = ord($body[0]) >= 128 ? -1 : 0;
        foreach (str_split($body) as $c) {
            $v = ($v << 8) | ord($c);
        }

        return $v;
    }

    private static function oidText(string $body): string
    {
        if ($body === '') {
            throw new \UnexpectedValueException(__('An empty id.'));
        }
        $first = min(2, intdiv(ord($body[0]), 40));
        $out = [$first, ord($body[0]) - $first * 40];
        $v = 0;
        foreach (str_split(substr($body, 1)) as $c) {
            if ($c === '') {
                break;
            }
            $v = ($v << 7) | (ord($c) & 0x7F);
            if (ord($c) < 128) {
                $out[] = $v;
                $v = 0;
            }
        }

        return implode('.', $out);
    }
}
