<?php

namespace App\Console\Commands;

use App\Services\Node\ZoneAnswers;
use App\Services\Node\ZoneData;
use Illuminate\Console\Command;

/**
 * W-0497 - the name server of this box. It listens for DNS questions over UDP and TCP and
 * answers them from the zone of this box (ZoneAnswers). It answers only for its own zone: it
 * looks up no name for anybody, so it cannot be used to reach other servers.
 *
 *   php artisan node:zone-serve                      listen (the "names" part of the box runs this)
 *   php artisan node:zone-serve --ask=oak.elm.earth  answer one question on the screen and end
 *
 * The box publishes the port only when the operator starts the "names" part:
 *   docker compose --profile names up -d names
 */
class NodeZoneServeCommand extends Command
{
    protected $signature = 'node:zone-serve
        {--host=0.0.0.0 : The address to listen on}
        {--port= : The port to listen on (default: the setting cga.zone.port)}
        {--ask= : Answer one name on the screen and end}
        {--type=A : With --ask: the record type}
        {--questions=0 : End after this many questions (0: never). For a check run}';

    protected $description = 'Answer DNS questions about the zone of this node';

    /** The most TCP connections held open at one time. A new one beyond this is closed at once. */
    private const TCP_OPEN = 64;

    /** A TCP connection that sends nothing for this many seconds is closed. */
    private const TCP_IDLE = 5;

    public function handle(ZoneData $zone, ZoneAnswers $answers): int
    {
        if (! $zone->ready()) {
            $this->error('Run the database update first.');

            return self::FAILURE;
        }
        if ($this->option('ask') !== null) {
            return $this->askOne($answers, (string) $this->option('ask'), (string) $this->option('type'));
        }

        $host = (string) $this->option('host');
        $port = (int) ($this->option('port') ?? config('cga.zone.port', 5353));
        if ($port < 1 || $port > 65535) {
            $this->error('The port is a number from 1 to 65535.');

            return self::FAILURE;
        }
        $at = str_contains($host, ':') ? '['.$host.']' : $host;
        $udp = @stream_socket_server("udp://$at:$port", $code, $message, STREAM_SERVER_BIND);
        $tcp = @stream_socket_server("tcp://$at:$port", $code2, $message2);
        if ($udp === false || $tcp === false) {
            $this->error('The port could not be opened: '.($udp === false ? $message : $message2));

            return self::FAILURE;
        }
        stream_set_blocking($tcp, false);
        $answers->hold((int) config('cga.zone.hold_seconds', 5));
        $this->info("The name server listens on $host port $port (UDP and TCP).");
        if ($answers->origins() === []) {
            $this->warn('This box has no name in the tree yet. Every question is refused until the name is set.');
        }

        $this->serve($udp, $tcp, $answers, max(0, (int) $this->option('questions')));
        fclose($udp);
        fclose($tcp);

        return self::SUCCESS;
    }

    /**
     * Answers the questions that arrive on the two sockets. Ends after $limit questions
     * (0: never) or, with $idleEnds, when a second passes with nothing to read.
     *
     * @param  resource  $udp
     * @param  resource  $tcp
     * @return int the number of questions read
     */
    public function serve($udp, $tcp, ZoneAnswers $answers, int $limit = 0, bool $idleEnds = false): int
    {
        $count = 0;
        /** @var array<int, array{stream: resource, buffer: string, at: float}> $open */
        $open = [];
        while ($limit === 0 || $count < $limit) {
            $read = [$udp, $tcp];
            foreach ($open as $c) {
                $read[] = $c['stream'];
            }
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 1);
            if ($ready === false || ($ready === 0 && $idleEnds)) {
                break;
            }
            foreach ($read as $stream) {
                if ($stream === $udp) {
                    $packet = stream_socket_recvfrom($udp, 4096, 0, $peer);
                    if ($packet !== false && $packet !== '' && $peer !== null) {
                        $reply = $this->reply($answers, $packet, false);
                        if ($reply !== null) {
                            @stream_socket_sendto($udp, $reply, 0, $peer);
                        }
                        $count++;
                    }
                } elseif ($stream === $tcp) {
                    $conn = @stream_socket_accept($tcp, 0);
                    if ($conn === false) {
                        continue;
                    }
                    if (count($open) >= self::TCP_OPEN) {
                        fclose($conn);

                        continue;
                    }
                    stream_set_blocking($conn, false);
                    $open[(int) $conn] = ['stream' => $conn, 'buffer' => '', 'at' => microtime(true)];
                } else {
                    $id = (int) $stream;
                    $data = fread($stream, 4096);
                    if ($data === false || $data === '') {
                        fclose($stream);
                        unset($open[$id]);

                        continue;
                    }
                    $open[$id]['buffer'] .= $data;
                    $open[$id]['at'] = microtime(true);
                    // A question over TCP has its length in the first two bytes.
                    while (strlen($open[$id]['buffer']) >= 2) {
                        $length = unpack('n', $open[$id]['buffer'])[1];
                        if (strlen($open[$id]['buffer']) < 2 + $length) {
                            break;
                        }
                        $packet = substr($open[$id]['buffer'], 2, $length);
                        $open[$id]['buffer'] = substr($open[$id]['buffer'], 2 + $length);
                        $reply = $this->reply($answers, $packet, true);
                        if ($reply !== null) {
                            @fwrite($stream, pack('n', strlen($reply)).$reply);
                        }
                        $count++;
                    }
                }
            }
            foreach ($open as $id => $c) {
                if (microtime(true) - $c['at'] > self::TCP_IDLE) {
                    fclose($c['stream']);
                    unset($open[$id]);
                }
            }
        }
        foreach ($open as $c) {
            fclose($c['stream']);
        }

        return $count;
    }

    /** One answer. A fault in one question never ends the server: that question gets no answer. */
    private function reply(ZoneAnswers $answers, string $packet, bool $tcp): ?string
    {
        try {
            return $answers->answer($packet, $tcp);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function askOne(ZoneAnswers $answers, string $name, string $type): int
    {
        $found = $answers->lookup($name, $type);
        $this->line('Result: '.$found['code']);
        foreach (['answers' => 'Answer', 'authority' => 'Held by', 'extra' => 'Address'] as $section => $title) {
            foreach ($found[$section] as $r) {
                $this->line(sprintf('%s: %s %s %s', $title, $r['name'], $r['type'], $r['value']));
            }
        }

        return in_array($found['code'], ['answer', 'referral'], true) ? self::SUCCESS : self::FAILURE;
    }
}
