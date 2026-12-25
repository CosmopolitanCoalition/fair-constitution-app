<?php

namespace App\Services\Node\BundleCheck;

use App\Services\Node\BundlePrograms;
use App\Services\Node\Bundles;

/**
 * Lane bundle-check (W-0747). The declarations of the programs in this project's own catalogue.
 *
 * Each program of BundlePrograms::PROGRAMS has one declaration here. It repeats what its service in
 * docker-compose.yml says: the default image, the published ports, the volumes, the names of its
 * settings, its extra rights and the account it runs as. "needs" names the services it calls.
 * "data" names the places where it keeps data. A test checks each image against docker-compose.yml.
 *
 * A bundle of Bundles::CATALOG is checked through the programs it uses. A bundle with no program
 * adds only pages, tools and connections inside this app.
 */
class BundleDeclarations
{
    public const PROGRAMS = [
        'stream_server' => [
            'kind' => 'container',
            'image' => 'bluenviron/mediamtx:latest-ffmpeg',
            'ports' => ['1935:1935'],
            'volumes' => ['./docker/mediamtx/mediamtx.yml:/config/mediamtx.yml:ro', './docker/mediamtx:/scripts:ro', './storage/app/broadcast:/pipes'],
            'environment' => ['STREAM_SERVER_SECRET', 'STREAM_SERVER_APP', 'STREAMS_IN'],
            'needs' => ['nginx'],
            'data' => ['./storage/app/broadcast'],
        ],
        // Chat and calls (setup flow W-0771): the chat server is the container this declaration
        // describes, with its sign-in service (mas). Wave V2 (W-0781): the call server (livekit) is
        // the call_server program's own; a start of chat_calls asks for it, so its ports and file
        // are declared there only.
        'chat_calls' => [
            'kind' => 'container',
            'image' => 'ghcr.io/element-hq/synapse:latest',
            'ports' => ['127.0.0.1:8008:8008', '8090:8080'],
            'volumes' => ['./docker/matrix/conf.d:/data/conf.d:ro', './docker/matrix/appservice/registration.yaml:/data/appservice-registration.yaml:ro',
                './docker/matrix/mas/config.yaml:/config/config.yaml:ro'],
            'environment' => ['MATRIX_DOMAIN', 'MATRIX_HOST_PORT', 'MAS_HOST_PORT'],
            'needs' => ['postgres'],
            'data' => [],
        ],
        'call_server' => [
            'kind' => 'container',
            'image' => 'livekit/livekit-server:latest',
            'ports' => ['7880:7880', '7881:7881', '7882:7882/udp'],
            'volumes' => ['./docker/livekit/livekit.yaml:/etc/livekit.yaml:ro'],
            'environment' => ['REDIS_HOST'],
            'needs' => [],
            'data' => [],
        ],
        // W-1118: calls by telephone. This is the telephone part of the call server; the sound bridge beside it (phone_stream) is a
        // program of this app. Neither publishes a port.
        'phone_calls' => [
            'kind' => 'container',
            'image' => 'livekit/sip:v1.30.0',
            'ports' => [],
            'volumes' => ['./voice-assistant/statecraft_voice/__init__.py:/bridge/statecraft_voice/__init__.py:ro',
                './voice-assistant/statecraft_voice/phone_stream.py:/bridge/statecraft_voice/phone_stream.py:ro', './voice-assistant/statecraft_voice/phone_room.py:/bridge/statecraft_voice/phone_room.py:ro'],
            'environment' => ['LIVEKIT_API_KEY', 'LIVEKIT_API_SECRET', 'LIVEKIT_WS_URL'],
            'needs' => ['livekit', 'redis_queue'],
            'data' => [],
        ],
        // Work row W-1119: it shares the network of the call server and publishes no port.
        'streams_in' => [
            'kind' => 'container',
            'image' => 'livekit/ingress:latest',
            'ports' => [],
            'volumes' => [],
            'environment' => ['LIVEKIT_API_KEY', 'LIVEKIT_API_SECRET', 'LIVEKIT_WS_URL', 'INGRESS_CONFIG_BODY'],
            'needs' => ['livekit', 'mediamtx', 'redis_queue'],
            'data' => [],
        ],
        'tunnel' => [
            'kind' => 'container',
            'image' => 'cloudflare/cloudflared:latest',
            'user' => '0:0',
            'ports' => [],
            'volumes' => ['./storage/app/tunnel:/run/tunnel:ro'],
            'environment' => ['TUNNEL_TOKEN_FILE'],
            'needs' => ['nginx'],
            'data' => ['./storage/app/tunnel'],
        ],
        'relay' => [
            'kind' => 'container',
            'image' => 'lscr.io/linuxserver/wireguard:latest',
            'cap_add' => ['NET_ADMIN'],
            'ports' => ['51820:51820/udp'],
            'volumes' => ['./storage/app/relay:/config/wg_confs'],
            'environment' => [],
            'needs' => [],
            'data' => ['./storage/app/relay'],
        ],
        // The TLS service of the home network (W-0673). It reads the certificate folder and nothing else of the app.
        'direct_path' => [
            'kind' => 'container',
            'image' => 'nginx:1.27-alpine',
            'ports' => ['${TLS_HOST_PORT:-443}:443', '${LIVEKIT_WSS_PORT:-7443}:7443'],
            'volumes' => ['./docker/nginx/tls-proxy.conf:/etc/nginx/conf.d/default.conf:ro', './docker/nginx/tls-app.inc:/etc/nginx/tls-app.inc:ro', './docker/nginx/tls-meeting.inc:/etc/nginx/tls-meeting.inc:ro',
                './docker/nginx/tls-calls.inc:/etc/nginx/tls-calls.inc:ro', './docker/nginx/tls-proxy-run.sh:/tls-proxy-run.sh:ro', './storage/app/mesh-tls:/certs:ro'],
            'environment' => [],
            'needs' => ['nginx'],
            'data' => [],
        ],
        // The meeting point of the private network (W-1112). Its folder holds the keys of the program.
        'meeting_point' => [
            'kind' => 'container',
            'image' => 'headscale/headscale:0.29.9',
            'ports' => ['${MEETING_STUN_PORT:-3478}:3478/udp'],
            'volumes' => ['./storage/app/meeting/etc:/etc/headscale:ro', './storage/app/meeting/data:/var/lib/headscale'],
            'environment' => [],
            'needs' => ['nginx'],
            'data' => ['./storage/app/meeting'],
        ],
        // The client of the private network (W-1112). It opens no port and needs no right on the network of the box.
        'private_net' => [
            'kind' => 'container',
            'image' => 'tailscale/tailscale:v1.106.6',
            'ports' => [],
            'volumes' => ['./storage/app/private-net:/net', './docker/private-net/run.sh:/usr/local/bin/cga-private-net.sh:ro'],
            'environment' => ['TS_NO_LOGS_NO_SUPPORT'],
            'needs' => ['nginx'],
            'data' => ['./storage/app/private-net'],
        ],
        // The way in for linked boxes (W-1112). It reads a name and passes the encrypted stream on. It holds no key.
        'entry' => [
            'kind' => 'container',
            'image' => 'haproxy:2.9-alpine',
            'ports' => ['${ENTRY_TLS_PORT:-8444}:8443/tcp'],
            'volumes' => ['./storage/app/entry:/entry:ro', './docker/relay/pass.sh:/usr/local/bin/cga-pass.sh:ro'],
            'environment' => ['PASS_FILE'],
            'needs' => ['private_net'],
            'data' => ['./storage/app/entry'],
        ],
        // The home file share (lane home-shares, W-0729). The image is built on the box from docker/folders.
        'file_share' => [
            'kind' => 'container',
            'image' => '${FOLDERS_IMAGE:-statecraft-folders:local}',
            'ports' => ['${FOLDERS_BIND_ADDRESS:-${FOLDERS_PAGE_BIND_ADDRESS:-127.0.0.1}}:445:445'],
            'volumes' => ['./storage/app/private/folders:/shares', './storage/app/folders-config:/config:ro'],
            'environment' => ['FOLDERS_GROUP_ID'],
            'needs' => [],
            'data' => ['./storage/app/folders-config', './storage/app/private/folders'],
        ],
        // The signing program (row W-1115). DocuSeal with a fixed version, no port and its own folder.
        'signing' => [
            'kind' => 'container',
            'image' => '${DOCUSEAL_IMAGE:-docuseal/docuseal:3.4.4}',
            'ports' => [],
            'volumes' => ['./storage/app/signing:/data/docuseal'],
            'environment' => [],
            'needs' => ['nginx'],
            'data' => ['./storage/app/signing'],
        ],
        // The node's own mail server (lane node-mail, W-0501). The image is built on the box from docker/mail.
        'mail_server' => [
            'kind' => 'container',
            'image' => '${CONTAINER_PREFIX:-fc}_mail',
            'ports' => ['${MAIL_SMTP_PORT:-25}:25', '${MAIL_SERVICE_PORT:-2525}:2525', '${MAIL_PATH_PORT:-2465}:2465'],
            'volumes' => ['./storage/app/mail:/etc/cga:ro'],
            'environment' => [],
            'needs' => ['nginx'],
            'data' => ['./storage/app/mail'],
        ],
        // W-1118: the bridges to outside chats. None publishes a port. Each works as the account of the web server of this box.
        'bridge_whatsapp' => [
            'kind' => 'container',
            'image' => 'dock.mau.dev/mautrix/whatsapp:v26.12',
            'user' => '33:33',
            'ports' => [],
            'volumes' => ['./storage/app/bridge-whatsapp:/data'],
            'environment' => ['UID', 'GID'],
            'needs' => ['postgres', 'matrix'],
            'data' => ['./storage/app/bridge-whatsapp'],
        ],
        'bridge_signal' => [
            'kind' => 'container',
            'image' => 'dock.mau.dev/mautrix/signal:v26.12',
            'user' => '33:33',
            'ports' => [],
            'volumes' => ['./storage/app/bridge-signal:/data'],
            'environment' => ['UID', 'GID'],
            'needs' => ['postgres', 'matrix'],
            'data' => ['./storage/app/bridge-signal'],
        ],
        'bridge_telegram' => [
            'kind' => 'container',
            'image' => 'dock.mau.dev/mautrix/telegram:v26.12',
            'user' => '33:33',
            'ports' => [],
            'volumes' => ['./storage/app/bridge-telegram:/data'],
            'environment' => ['UID', 'GID'],
            'needs' => ['postgres', 'matrix'],
            'data' => ['./storage/app/bridge-telegram'],
        ],
        'bridge_discord' => [
            'kind' => 'container',
            'image' => 'dock.mau.dev/mautrix/discord:v0.7.8',
            'user' => '33:33',
            'ports' => [],
            'volumes' => ['./storage/app/bridge-discord:/data'],
            'environment' => ['UID', 'GID'],
            'needs' => ['postgres', 'matrix'],
            'data' => ['./storage/app/bridge-discord'],
        ],
    ];

    /**
     * The declaration of one catalogue program, with its id, name and origin, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function program(string $programId): ?array
    {
        $program = BundlePrograms::find($programId);
        if ($program === null || ! isset(self::PROGRAMS[$programId])) {
            return null;
        }

        return ['id' => $programId, 'name' => (string) $program['name'], 'origin' => 'catalogue'] + self::PROGRAMS[$programId];
    }

    /**
     * Who uses one program: the bundles that run it, and the other catalogue programs that need it.
     *
     * @return list<string> names
     */
    public static function dependentsOf(string $programId): array
    {
        $out = [];
        $program = BundlePrograms::find($programId);
        foreach ((array) ($program['bundles'] ?? []) as $bundleId) {
            $bundle = Bundles::find((string) $bundleId);
            if ($bundle !== null) {
                $out[] = __('the bundle :name', ['name' => $bundle['name']]);
            }
        }
        $services = (array) ($program['services'] ?? []);
        foreach (self::PROGRAMS as $otherId => $other) {
            if ($otherId === $programId) {
                continue;
            }
            if (in_array($programId, $other['needs'], true) || array_intersect($services, $other['needs']) !== []) {
                $out[] = __('the program :name', ['name' => BundlePrograms::PROGRAMS[$otherId]['name']]);
            }
        }

        return $out;
    }

    /**
     * Every dependent of every catalogue program, by program id. The check reads it from the box facts.
     *
     * @return array<string, list<string>>
     */
    public static function dependents(): array
    {
        $out = [];
        foreach (array_keys(self::PROGRAMS) as $id) {
            $out[$id] = self::dependentsOf($id);
        }

        return $out;
    }
}
