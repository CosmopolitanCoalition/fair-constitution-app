<?php

namespace App\Support;

/**
 * A small WebSocket client for devices on the home network that speak JSON over a socket (RFC 6455, text frames).
 * It does what a device connector needs and no more: connect, send text, read the next text message, close.
 */
class WebSocketLite
{
    private string $buffer = '';

    /** @param resource|null $socket */
    protected function __construct(protected $socket = null) {}

    /** @param bool $verify false for a device that signs its own certificate; the call must stay on the home network */
    public static function connect(string $url, float $timeout = 5.0, bool $verify = true): ?self
    {
        $p = parse_url($url);
        if (! $p || ! in_array($p['scheme'] ?? '', ['ws', 'wss'], true) || empty($p['host'])) {
            return null;
        }
        $tls = $p['scheme'] === 'wss';
        $port = (int) ($p['port'] ?? ($tls ? 443 : 80));
        $context = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => ! $verify]]);
        $socket = @stream_socket_client(($tls ? 'ssl://' : 'tcp://').$p['host'].':'.$port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            return null;
        }
        stream_set_timeout($socket, (int) ceil($timeout));
        $key = base64_encode(random_bytes(16));
        fwrite($socket, 'GET '.($p['path'] ?? '/')." HTTP/1.1\r\nHost: {$p['host']}:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $head = '';
        while (! str_contains($head, "\r\n\r\n")) {
            $line = fgets($socket, 4096);
            if ($line === false || strlen($head) > 16384) {
                fclose($socket);

                return null;
            }
            $head .= $line;
        }
        $accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (! preg_match('#^HTTP/1\.1 101#', $head) || ! preg_match('/^Sec-WebSocket-Accept:\s*'.preg_quote($accept, '/').'\s*$/mi', $head)) {
            fclose($socket);

            return null;
        }

        return new self($socket);
    }

    /** One masked frame from a client, as the standard requires. Opcode 1 is text. */
    public static function frame(string $payload, int $opcode = 1): string
    {
        $n = strlen($payload);
        $head = chr(0x80 | $opcode).($n < 126 ? chr(0x80 | $n) : ($n < 65536 ? chr(0x80 | 126).pack('n', $n) : chr(0x80 | 127).pack('J', $n)));
        $mask = random_bytes(4);

        return $head.$mask.($payload ^ str_pad('', $n, $mask));
    }

    /**
     * Take one whole frame off the front of the buffer.
     *
     * @return array{0: int, 1: string, 2: bool}|null opcode, payload and the final-fragment flag; null when the buffer holds no whole frame yet
     */
    public static function parse(string &$buffer): ?array
    {
        if (strlen($buffer) < 2) {
            return null;
        }
        $b0 = ord($buffer[0]);
        $b1 = ord($buffer[1]);
        $n = $b1 & 0x7F;
        $at = 2;
        if ($n === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $n = unpack('n', substr($buffer, 2, 2))[1];
            $at = 4;
        } elseif ($n === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }
            $n = unpack('J', substr($buffer, 2, 8))[1];
            $at = 10;
        }
        $masked = ($b1 & 0x80) !== 0;
        if ($n > 4_000_000 || strlen($buffer) < $at + ($masked ? 4 : 0) + $n) {
            return $n > 4_000_000 ? [8, '', true] : null;
        }
        $mask = $masked ? substr($buffer, $at, 4) : '';
        $at += $masked ? 4 : 0;
        $payload = substr($buffer, $at, $n);
        $buffer = substr($buffer, $at + $n);

        return [$b0 & 0x0F, $masked ? $payload ^ str_pad('', $n, $mask) : $payload, ($b0 & 0x80) !== 0];
    }

    public function send(string $text): bool
    {
        return @fwrite($this->socket, self::frame($text)) !== false;
    }

    /** The next text message, or null when none came in time or the other side closed. */
    public function read(float $timeout = 5.0): ?string
    {
        $until = microtime(true) + $timeout;
        $message = '';
        while (true) {
            while ($frame = self::parse($this->buffer)) {
                [$opcode, $payload, $final] = $frame;
                if ($opcode === 8) {
                    return null;
                }
                if ($opcode === 9) {
                    @fwrite($this->socket, self::frame($payload, 10));

                    continue;
                }
                if ($opcode === 0 || $opcode === 1) {
                    $message .= $payload;
                    if ($final) {
                        return $message;
                    }
                }
            }
            $left = $until - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $read = [$this->socket];
            $none = null;
            if (! @stream_select($read, $none, $none, (int) $left, (int) (($left - (int) $left) * 1_000_000))) {
                return null;
            }
            $chunk = fread($this->socket, 65536);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $this->buffer .= $chunk;
        }
    }

    public function close(): void
    {
        @fwrite($this->socket, self::frame('', 8));
        @fclose($this->socket);
    }
}
