<?php

namespace App\Services\Node;

use App\Support\Words;

/**
 * W-1112 - every port of this box that a service listens on: what it is for, who may reach it, and what
 * closes it. This class is the one owner of that list. The page /node/exposed shows it, and the firewall
 * helper on the host (scripts/ops/box_firewall.py) opens these ports and no other.
 *
 * reach says from where a port answers. Each reach holds the ones before it:
 *   box       only programs of this box
 *   home      the home network
 *   mesh      the linked boxes over the private network, and the home network
 *   internet  everybody
 *
 * "reach" is the reach of a new box. The owner may choose another one between "least" and "most".
 * "parts" ties each port to the compose file that publishes it: file, service, port inside the container.
 * "program" is the id in BundlePrograms that stops the service. "from" names a program of the host itself.
 * A port that a compose file publishes and this list does not name fails tests/Unit/ExposedServicesTest.php.
 */
class ExposedServices
{
    public const REACHES = ['box', 'home', 'mesh', 'internet'];

    private const BASE = 'docker-compose.yml';

    private const PUBLIC = 'docker-compose.public.yml';

    private const VOICE = 'docker-compose.voice-assistant.yml';

    /** ports: protocol => list of a number, or the name of a port in config/exposed.php. */
    public const CATALOGUE = [
        'web' => ['name' => 'Pages of this box', 'why' => 'Phones, computers and screens at home open the box here. Linked boxes ask it here too.',
            'ports' => ['tcp' => ['web']], 'reach' => 'mesh', 'least' => 'home', 'most' => 'internet', 'program' => null, 'parts' => [[self::BASE, 'nginx', '80'], ['docker-compose.light.yml', 'nginx', '80']]],
        'secure_web' => ['name' => 'Secure pages of this box', 'why' => 'The same pages with the certificate of the box. A box that is reached from outside with no tunnel needs this port.',
            'ports' => ['tcp' => ['secure_web', 443], 'udp' => [443]], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'direct_path',
            'parts' => [[self::BASE, 'tlsproxy', '443'], [self::PUBLIC, 'edge', '443'], [self::PUBLIC, 'edge', '443/udp']]],
        'certificate_check' => ['name' => 'Certificate check', 'why' => 'The certificate service looks here before it gives a public box its certificate. Everybody else is sent on to the secure pages.',
            'ports' => ['tcp' => [80]], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => null, 'parts' => [[self::PUBLIC, 'edge', '80']]],
        'chat_between' => ['name' => 'Chat between boxes', 'why' => 'Other chat servers bring messages here.',
            'ports' => ['tcp' => [8448]], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => null, 'parts' => [[self::PUBLIC, 'edge', '8448']]],
        'home_calls' => ['name' => 'Secure calls at home', 'why' => 'A phone at home starts a call here.',
            'ports' => ['tcp' => ['home_calls']], 'reach' => 'home', 'least' => 'box', 'most' => 'internet', 'program' => 'direct_path', 'parts' => [[self::BASE, 'tlsproxy', '7443']]],
        'call_signal' => ['name' => 'Start of a call', 'why' => 'A device at home finds the call server here.',
            'ports' => ['tcp' => ['call_signal']], 'reach' => 'home', 'least' => 'box', 'most' => 'internet', 'program' => 'call_server', 'from' => ['livekit-server'],
            'parts' => [[self::BASE, 'livekit', '7880'], ['docker-compose.voice-local.yml', 'livekit', '7880']]],
        'call_media' => ['name' => 'Sound and picture of calls', 'why' => 'Sound and picture go straight to the box, also for a person who calls from outside.',
            'ports' => ['tcp' => [7881], 'udp' => ['call_media']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'call_server', 'from' => ['livekit-server'],
            'parts' => [[self::BASE, 'livekit', '7881'], [self::BASE, 'livekit', '7882/udp'], ['docker-compose.voice-local.yml', 'livekit', '7881'], ['docker-compose.voice-local.yml', 'livekit', '7882/udp']]],
        'chat_sign_in' => ['name' => 'Chat sign-in', 'why' => 'A browser at home opens the sign-in page of the chat here.',
            'ports' => ['tcp' => ['chat_sign_in']], 'reach' => 'home', 'least' => 'box', 'most' => 'internet', 'program' => 'chat_calls', 'parts' => [[self::BASE, 'mas', '8080']]],
        'stream' => ['name' => 'Stream server', 'why' => 'A camera program at home or a linked box sends a live picture here.',
            'ports' => ['tcp' => ['stream']], 'reach' => 'mesh', 'least' => 'box', 'most' => 'internet', 'program' => 'stream_server', 'parts' => [[self::BASE, 'mediamtx', '1935']]],
        'relay' => ['name' => 'Relay for another box', 'why' => 'A box behind a closed router keeps its private tunnel to this box here.',
            'ports' => ['udp' => ['relay']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'relay', 'parts' => [[self::BASE, 'relay', '${RELAY_PORT:-51820}/udp']]],
        'relay_web' => ['name' => 'Pages of a relayed box', 'why' => 'Visitors of a box behind a closed router come in here. This box passes them on and cannot read them.',
            'ports' => ['tcp' => ['relay_web']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'relay', 'parts' => [[self::BASE, 'relay', '8443/tcp']]],
        'meeting_point' => ['name' => 'Meeting point of linked boxes', 'why' => 'Linked boxes ask here which way leads to each other. The rest of their talk with it uses the secure pages.',
            'ports' => ['udp' => ['meeting']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'meeting_point', 'parts' => [[self::BASE, 'meeting', '3478/udp']]],
        'entry' => ['name' => 'Pages of linked boxes', 'why' => 'Visitors of a linked box come in here when you let it in. This box passes them on and cannot read them.',
            'ports' => ['tcp' => ['entry']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'entry', 'parts' => [[self::BASE, 'entry-pass', '8443/tcp']]],
        'names' => ['name' => 'Name server', 'why' => 'Others ask here for the addresses under the name of this box.',
            'ports' => ['tcp' => ['names'], 'udp' => ['names']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => null, 'parts' => [[self::BASE, 'names', '5353/udp'], [self::BASE, 'names', '5353/tcp']]],
        'mail' => ['name' => 'Incoming mail', 'why' => 'Other mail servers bring mail for the names of this box here.',
            'ports' => ['tcp' => ['mail', 'mail_service']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'mail_server', 'parts' => [[self::BASE, 'mail', '25'], [self::BASE, 'mail', '2525']]],
        'mail_path' => ['name' => 'Mail of a linked box', 'why' => 'A linked box hands mail over here. It opens only for a certificate this box knows.',
            'ports' => ['tcp' => ['mail_path']], 'reach' => 'internet', 'least' => 'box', 'most' => 'internet', 'program' => 'mail_server', 'parts' => [[self::BASE, 'mail', '2465']]],
        'folders' => ['name' => 'Home file share', 'why' => 'Computers and phones at home open their folders here.',
            'ports' => ['tcp' => [445]], 'reach' => 'home', 'least' => 'box', 'most' => 'home', 'program' => 'file_share', 'parts' => [[self::BASE, 'folders', '445']]],
        'remote_login' => ['name' => 'Remote sign-in', 'why' => 'The owner signs in to the system of the box here, to look after it.',
            'ports' => ['tcp' => ['remote_login']], 'reach' => 'home', 'least' => 'box', 'most' => 'internet', 'program' => null, 'from' => ['sshd', 'systemd'], 'follow' => ['sshd'], 'parts' => []],
        'home_search' => ['name' => 'Finding devices at home', 'why' => 'Speakers, screens and printers at home are found by name here.',
            'ports' => ['udp' => [5353, 5355], 'tcp' => [5355]], 'reach' => 'home', 'least' => 'box', 'most' => 'home', 'program' => null, 'from' => ['*'], 'parts' => []],
        'own_address' => ['name' => 'Address of this box', 'why' => 'The router gives the box its address here.',
            'ports' => ['udp' => [68, 546]], 'reach' => 'home', 'least' => 'home', 'most' => 'home', 'program' => null, 'from' => ['*'], 'parts' => []],
        'model_server' => ['name' => 'Model server', 'why' => 'The assistant asks its own language model here.',
            'ports' => ['tcp' => [11434]], 'reach' => 'box', 'least' => 'box', 'most' => 'mesh', 'program' => null, 'from' => ['ollama'], 'parts' => []],
        'developer' => ['name' => 'Developer server', 'why' => 'It gives a developer the pages while they change. An installed box does not run it.',
            'ports' => ['tcp' => ['developer']], 'reach' => 'home', 'least' => 'box', 'most' => 'home', 'program' => null, 'parts' => [[self::BASE, 'vite', '5173']]],
        // The parts below work inside the box only. No choice opens them.
        'database' => ['name' => 'Database', 'why' => 'It holds the records of the box. Only the box itself asks it.',
            'ports' => ['tcp' => ['database', 'cluster_write', 'cluster_read', 'cluster_page']], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => null,
            'parts' => [[self::BASE, 'postgres', '5432'], ['docker-compose.ha.yml', 'haproxy', '5432'], ['docker-compose.ha.yml', 'haproxy', '5433'], ['docker-compose.ha.yml', 'haproxy', '7000']]],
        'chat' => ['name' => 'Chat server', 'why' => 'The pages of the box pass chat on to it. Nobody reaches it directly.',
            'ports' => ['tcp' => ['chat']], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => 'chat_calls', 'parts' => [[self::BASE, 'matrix', '8008']]],
        'voice' => ['name' => 'Hearing and speaking', 'why' => 'The voice of the box turns speech into words and words into speech here.',
            'ports' => ['tcp' => ['hear', 'hear_live', 'speak']], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => null,
            'parts' => [[self::VOICE, 'whisper', '10300'], [self::VOICE, 'whisper-live', '10300'], [self::VOICE, 'piper', '10200']]],
        'call_queue' => ['name' => 'Waiting jobs of the call server', 'why' => 'The call server finds the jobs for telephone calls and streams here. Only the box itself asks it.',
            'ports' => ['tcp' => ['call_queue']], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => null, 'parts' => [['docker-compose.livekit-host.yml', 'redis_queue', '6379']]],
        'device_control' => ['name' => 'Screen and sound of this box', 'why' => 'The box sets the volume, the microphone and the camera of its own screen here.',
            'ports' => ['tcp' => ['device_control']], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => null, 'from' => ['python3', 'python'], 'parts' => []],
        'meeting_inside' => ['name' => 'Meeting point, inner door', 'why' => 'Only the secure pages of this box pass visitors of the meeting point on to it.',
            // The web server inside this box can hold port 8080 too. The list gives a port to the first service that names it.
            'ports' => ['tcp' => [8080]], 'reach' => 'box', 'least' => 'box', 'most' => 'box', 'program' => null, 'parts' => [['docker-compose.headscale.yml', 'headscale', '8080']]],
    ];

    /** Programs of Docker that hold a port in the name of a container. */
    private const HOLDERS = ['docker-proxy', 'rootlessport', 'dockerd'];

    /** @return array<string, mixed>|null one service with its id, or null when it does not exist */
    public static function find(string $id): ?array
    {
        return isset(self::CATALOGUE[$id]) ? ['id' => $id] + Words::of(self::CATALOGUE[$id], ['name', 'why']) : null;
    }

    /** @return list<string> the reaches the owner may choose for a service, from the smallest */
    public static function choices(string $id): array
    {
        $row = self::CATALOGUE[$id];
        [$from, $to] = [array_search($row['least'], self::REACHES, true), array_search($row['most'], self::REACHES, true)];

        return array_slice(self::REACHES, $from, $to - $from + 1);
    }

    /**
     * The ports of one service on this box. $listeners is what the helper saw: a program such as the
     * remote sign-in can listen on a port of the owner's choice, and the list follows it.
     *
     * @param  list<array<string, mixed>>  $listeners
     * @return list<array{proto: string, port: int}>
     */
    public static function ports(string $id, array $listeners = []): array
    {
        $row = self::CATALOGUE[$id];
        $out = [];
        foreach ($row['ports'] as $proto => $list) {
            foreach ($list as $port) {
                $number = is_int($port) ? $port : self::number(config('exposed.ports.'.$port));
                if ($number !== null) {
                    $out[$proto.$number] = ['proto' => $proto, 'port' => $number];
                }
            }
        }
        foreach ($listeners as $l) {
            if (in_array($l['program'] ?? null, $row['follow'] ?? [], true) && $l['bind'] !== 'box') {
                $out[$l['proto'].$l['port']] = ['proto' => $l['proto'], 'port' => $l['port']];
            }
        }

        return array_values($out);
    }

    /** The number in a port setting: 8080, "8080" or "127.0.0.1:8080". */
    public static function number(mixed $value): ?int
    {
        return preg_match('/(?:^|:)(\d{1,5})$/', trim((string) $value), $m) === 1 && (int) $m[1] >= 1 && (int) $m[1] <= 65535 ? (int) $m[1] : null;
    }

    /**
     * What the helper opens: each port with its reach. When two services name one port, the wider reach holds.
     *
     * @param  array<string, string>  $chosen  service => the reach the owner chose
     * @param  list<array<string, mixed>>  $listeners
     * @return list<array{proto: string, port: int, reach: string}>
     */
    public static function allow(array $chosen, array $listeners = []): array
    {
        $out = [];
        foreach (array_keys(self::CATALOGUE) as $id) {
            $reach = self::reach($id, $chosen);
            foreach (self::ports($id, $listeners) as $p) {
                $key = $p['proto'].$p['port'];
                if (! isset($out[$key]) || array_search($reach, self::REACHES, true) > array_search($out[$key]['reach'], self::REACHES, true)) {
                    $out[$key] = $p + ['reach' => $reach];
                }
            }
        }

        return array_values(array_filter($out, fn ($p) => $p['reach'] !== 'box'));
    }

    /** The reach of a service: the owner's choice when it is lawful for the service, else the reach of a new box. */
    public static function reach(string $id, array $chosen): string
    {
        return in_array($chosen[$id] ?? null, self::choices($id), true) ? $chosen[$id] : self::CATALOGUE[$id]['reach'];
    }

    /**
     * Compares the list with what the helper saw.
     *
     * services  the whole list. "seen" is open, quiet (nothing listens) or unknown (no helper). "inside" says
     *           that the port answers only inside the box, whatever the list allows. "wide" says that a part
     *           that works inside the box only answers the network.
     * unlisted  a port that answers the network and that no service of the list owns. The rules know port
     *           numbers, not programs, so "through" is the reach a closed box still gives it because a
     *           service of the list has the same number. It is null when a closed box shuts it.
     * blocked   what a closed box would stop: each port that answers now, from where it would stop, and
     *           whether it was tried from there
     * short     how many ports a program holds only for the answer to its own question
     *
     * @param  array<string, string>  $chosen
     * @param  list<array<string, mixed>>|null  $listeners
     * @param  list<array<string, mixed>>  $tried
     * @return array{services: list<array<string, mixed>>, unlisted: list<array<string, mixed>>, blocked: list<array<string, mixed>>, short: int}
     */
    public static function compare(array $chosen, ?array $listeners, array $tried = []): array
    {
        $rows = $listeners ?? [];
        $owner = [];
        $services = [];
        foreach (array_keys(self::CATALOGUE) as $id) {
            $row = self::find($id);
            $ports = self::ports($id, $rows);
            $mine = [];
            foreach ($rows as $i => $l) {
                if (! isset($owner[$i]) && in_array(['proto' => $l['proto'], 'port' => $l['port']], $ports, true) && self::owns($row, $l)) {
                    $owner[$i] = $id;
                    $mine[] = $l;
                }
            }
            $wide = array_values(array_filter($mine, fn ($l) => $l['bind'] !== 'box'));
            $reach = self::reach($id, $chosen);
            $services[] = [
                'id' => $id, 'name' => $row['name'], 'why' => $row['why'], 'ports' => $ports, 'reach' => $reach, 'choices' => self::choices($id), 'program' => $row['program'],
                'seen' => $listeners === null ? 'unknown' : ($mine === [] ? 'quiet' : 'open'),
                'inside' => $mine !== [] && $wide === [], 'wide' => $reach === 'box' && $wide !== [],
            ];
        }
        $names = array_column($services, null, 'id');
        $unlisted = $blocked = $open = [];
        foreach (self::allow($chosen, $rows) as $p) {
            $open[$p['proto'].$p['port']] = $p['reach'];
        }
        $was = array_fill_keys(array_map(fn ($t) => $t['proto'].$t['port'].$t['from'], $tried), true);
        foreach ($rows as $i => $l) {
            if ($l['bind'] !== 'net' || ($l['short'] && ! isset($owner[$i]))) {
                continue;
            }
            $id = $owner[$i] ?? null;
            $who = $l['service'] ?? $l['program'];
            $through = $open[$l['proto'].$l['port']] ?? null;
            if ($id === null) {
                $unlisted[] = ['proto' => $l['proto'], 'port' => $l['port'], 'who' => $who, 'through' => $through];
            }
            $reach = $through ?? 'box';
            foreach (['outside' => ['box', 'home', 'mesh'], 'home' => ['box']] as $from => $stops) {
                if (in_array($reach, $stops, true)) {
                    $blocked[] = ['proto' => $l['proto'], 'port' => $l['port'], 'name' => $id === null ? null : $names[$id]['name'], 'who' => $who, 'from' => $from, 'tried' => isset($was[$l['proto'].$l['port'].$from])];
                }
            }
        }
        usort($blocked, fn ($a, $b) => [$b['tried'], $a['port'], $a['from']] <=> [$a['tried'], $b['port'], $b['from']]);

        return ['services' => $services, 'unlisted' => $unlisted, 'blocked' => $blocked, 'short' => count(array_filter($rows, fn ($l) => $l['short']))];
    }

    /** Is the program behind a port the one the list names? Another program on a listed port is not listed. */
    private static function owns(array $row, array $l): bool
    {
        $from = $row['from'] ?? [];
        if (($l['service'] ?? null) !== null) {
            return in_array($l['service'], array_column($row['parts'], 1), true);
        }

        return ($l['program'] ?? null) === null || in_array('*', $from, true) || in_array($l['program'], $from, true)
            || ($row['parts'] !== [] && in_array($l['program'], self::HOLDERS, true));
    }
}
