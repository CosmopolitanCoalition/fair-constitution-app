<?php

namespace App\Services\Integrations;

/**
 * Lane setup-recipes (W-0561). A mail server line over a network socket. The certificate of the
 * server is verified against its host name. Every wait is bounded by the timeout.
 */
final class SocketMailLine implements MailDataLine
{
    /** @param  resource  $stream */
    private function __construct(private $stream) {}

    /** Opens the line, encrypted from the start when $tls is true. Null when the server cannot be reached. */
    public static function open(string $host, int $port, bool $tls, float $timeout): ?self
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(($tls ? 'tls://' : 'tcp://').$host.':'.$port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return null;
        }
        stream_set_timeout($stream, max(1, (int) ceil($timeout)));

        return new self($stream);
    }

    public function send(string $line): void
    {
        @fwrite($this->stream, $line."\r\n");
    }

    public function read(): ?string
    {
        $line = @fgets($this->stream, 4096);

        return $line === false ? null : rtrim($line, "\r\n");
    }

    public function readBytes(int $count): ?string
    {
        $out = '';
        $empty = 0;
        while (strlen($out) < $count) {
            $piece = @fread($this->stream, min(65536, $count - strlen($out)));
            $state = stream_get_meta_data($this->stream);
            if ($piece === false || ($piece === '' && ($state['timed_out'] || $state['eof'] || ++$empty > 50))) {
                return null; // Closed, or no byte came within the timeout.
            }
            $out .= $piece;
        }

        return $out;
    }

    public function patience(int $seconds): void
    {
        stream_set_timeout($this->stream, max(1, $seconds));
    }

    public function startTls(): bool
    {
        return (bool) @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }
    }
}
