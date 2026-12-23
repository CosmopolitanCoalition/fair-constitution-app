<?php

namespace App\Services\Node;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * W-0673 - the direct path on the home network.
 *
 * Outside the home a device reaches the box through the tunnel. At home the same address can go
 * straight to the box: the home router answers the name of the box with the home address of the
 * box, and the box answers on port 443 with its own certificate (TlsSites, compose service
 * tlsproxy). The address and the sign-in stay the same, because the name is the same.
 *
 * This class gives the page the exact line for the home router, says whether a certificate for
 * the name is on the box, asks the host step to start or stop the TLS service, and runs one check
 * from inside the box: the TLS service answers for the name with the certificate of the box, and
 * the name is looked up to see which address the home network gives.
 */
class DirectPath
{
    public const PROGRAM = 'direct_path';

    public const CACHE_KEY = 'node-direct-path-check';

    public const COMMANDS = [
        'list' => 'docker compose exec app php artisan node:tls-sites',
        'start' => 'docker compose --profile tls up -d tlsproxy',
        'stop' => 'docker compose --profile tls stop tlsproxy',
    ];

    public function __construct(
        private readonly PublicAccess $access,
        private readonly ZoneData $zone,
        private readonly TlsSites $sites,
    ) {}

    /** The name devices use for this box: the saved public name, else the name of the box in the mesh. */
    public function name(): ?string
    {
        $row = $this->access->row();
        $host = $row ? PublicAccess::host((string) $row->public_host) : null;
        if ($host !== null && filter_var($host, FILTER_VALIDATE_IP) === false) {
            return $host;
        }

        return $this->zone->origin();
    }

    /** The address of this box inside the home, as the operator saved it on the zone page. */
    public function homeAddress(): ?string
    {
        $ip = $this->zone->row()->lan_ipv4 ?? null;

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $ip : null;
    }

    /**
     * What the page shows.
     *
     * @return array<string, mixed>
     */
    public function state(bool $canManage): array
    {
        $name = $this->name();
        $lan = $this->homeAddress();
        $pair = $name === null ? null : $this->sites->covering($name);
        $last = Cache::get(self::CACHE_KEY);

        return [
            'name' => $name,
            'home_address' => $lan,
            // The one entry the home router needs, in the three forms routers take.
            'router' => $name !== null && $lan !== null ? [
                'name' => $name, 'address' => $lan,
                'hosts' => $lan.' '.$name,
                'dnsmasq' => 'address=/'.$name.'/'.$lan,
                'unbound' => 'local-data: "'.$name.'. IN A '.$lan.'"',
            ] : null,
            'certificate' => $pair === null ? null : [
                'covers' => $pair['pattern'], 'expires_at' => Carbon::createFromTimestamp($pair['expires_at'])->toIso8601String(),
                'source' => $pair['source'],
            ],
            'service' => $this->service(),
            'last_check' => is_array($last) ? $last : null,
            'commands' => $canManage ? self::COMMANDS : null,
        ];
    }

    /**
     * Where the TLS service stands, from the last report of the host step.
     *
     * @return array{state: string, waiting: ?string, silent: bool}
     */
    public function service(): array
    {
        $programs = app(BundlePrograms::class);
        if (! $programs->ready()) {
            return ['state' => 'unknown', 'waiting' => null, 'silent' => true];
        }
        $h = $programs->health(self::PROGRAM);
        $waiting = $h['waiting'];
        $age = $waiting !== null ? now()->getTimestamp() - Carbon::parse($waiting['requested_at'])->getTimestamp() : 0;

        return [
            'state' => in_array($h['state'] ?? null, ['running', 'stopped', 'unhealthy'], true) ? $h['state'] : 'unknown',
            'waiting' => $waiting['action'] ?? null,
            'silent' => $waiting !== null && ($waiting['status'] ?? '') === 'pending' && $age >= PublicAccess::HELPER_SILENT_AFTER,
        ];
    }

    /** Writes the list of names for port 443, then asks the host step to start or stop the TLS service. */
    public function ask(string $action, ?string $userId): ?string
    {
        if ($action !== 'stop') {
            try {
                $this->sites->write();
            } catch (\Throwable) {
                return __('This box cannot write the list of names for port 443.');
            }
        }

        return app(BundlePrograms::class)->request(self::PROGRAM, $action === 'stop' ? 'stop' : 'start', $userId, 'reach');
    }

    /**
     * One check from inside the box. It is kept for the page for one day.
     *
     * status: ok (the TLS service answers for the name with the certificate of this box),
     * no_name, no_certificate, no_service, wrong_certificate, wrong_answer.
     * router: home (the name gives the home address here), other (it gives another address, so a
     * device at home uses the outside path), none (no address), unknown (no home address is saved).
     *
     * @return array{status: string, router: string, at: string}
     */
    public function check(): array
    {
        $name = $this->name();
        $lan = $this->homeAddress();
        $result = ['status' => 'no_name', 'router' => 'unknown', 'at' => now()->toIso8601String()];
        if ($name !== null) {
            $pair = $this->sites->covering($name);
            if ($pair === null) {
                $result['status'] = 'no_certificate';
            } else {
                $nonce = bin2hex(random_bytes(16));
                Cache::put(PublicAccess::CACHE_KEY, $nonce, 60);
                $seen = $this->probe($name);
                Cache::forget(PublicAccess::CACHE_KEY);
                $own = (string) @file_get_contents($this->sites->dir().'/'.$pair['file'].'.crt');
                $result['status'] = match (true) {
                    $seen === null => 'no_service',
                    ! self::sameCertificate($seen['certificate'], $own) => 'wrong_certificate',
                    $seen['status'] !== 200 || ! hash_equals(hash('sha256', $nonce), (string) (json_decode($seen['body'], true)['reach'] ?? '')) => 'wrong_answer',
                    default => 'ok',
                };
            }
            $addresses = $this->resolve($name);
            $result['router'] = match (true) {
                $lan === null => 'unknown',
                $addresses === [] => 'none',
                in_array($lan, $addresses, true) => 'home',
                default => 'other',
            };
        }
        Cache::put(self::CACHE_KEY, $result, 86400);

        return $result;
    }

    /**
     * One request to the TLS service of this box for the name: the certificate it shows, and its
     * answer to the open check path. Null when the service does not answer.
     *
     * @return array{certificate: string, status: int, body: string}|null
     */
    protected function probe(string $name): ?array
    {
        // The certificate is compared with the file of this box below, so the chain is not checked here.
        $context = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => $name, 'verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true]]);
        $socket = @stream_socket_client('ssl://'.(string) config('cga.reach.tls_service_host', 'tlsproxy').':443', $errno, $error, 4, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }
        try {
            stream_set_timeout($socket, 6);
            $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
            $pem = '';
            if ($cert === null || ! openssl_x509_export($cert, $pem)) {
                return null;
            }
            fwrite($socket, 'GET '.PublicAccess::CHECK_PATH." HTTP/1.1\r\nHost: ".$name."\r\nAccept: application/json\r\nConnection: close\r\n\r\n");
            $raw = (string) stream_get_contents($socket, 65536);
        } finally {
            fclose($socket);
        }
        if (preg_match('#^HTTP/\S+ (\d{3})#', $raw, $m) !== 1) {
            return null;
        }
        $body = (string) substr($raw, (int) strpos($raw, "\r\n\r\n") + 4);
        // The answer can come in chunks. The check value is the one JSON object in it.
        if (preg_match('/\{.*\}/s', $body, $json) === 1) {
            $body = $json[0];
        }

        return ['certificate' => $pem, 'status' => (int) $m[1], 'body' => $body];
    }

    /** The IPv4 addresses the resolver of this box gives for the name. In a home it is the home router that answers. */
    protected function resolve(string $name): array
    {
        $found = @gethostbynamel($name);

        return is_array($found) ? array_values(array_unique($found)) : [];
    }

    /** Is the shown certificate the first certificate of the file? */
    private static function sameCertificate(string $shown, string $file): bool
    {
        $a = @openssl_x509_fingerprint($shown, 'sha256');
        $b = @openssl_x509_fingerprint($file, 'sha256');

        return is_string($a) && is_string($b) && hash_equals($a, $b);
    }
}
