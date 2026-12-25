<?php

namespace App\Services\Node;

/**
 * W-0824, W-0673, W-0498 - the names this box serves on port 443, each with its own certificate.
 *
 * The certificate folder (cga.broker.tls_path) holds one pair of files for each name:
 *
 *   <name>.crt and <name>.key            the box's own name in the mesh (mesh:request-cert)
 *   wildcard.<domain>.crt and .key       one certificate for every name under a domain
 *   domains/<domain>.crt and .key        an own domain of a holder that this box hosts
 *
 * write() reads the folder and writes conf/sites.conf, the list of names for the TLS service
 * (compose service tlsproxy). A pair is served only when the certificate is valid today and the
 * key matches it. write() also writes conf/stamp. The TLS service reads the stamp on a timer and
 * loads the new list when the stamp changed, so a renewed certificate is served with no restart.
 *
 * This class reads no private key into a result and writes no key file. It writes only the list.
 */
class TlsSites
{
    /** The folder for own domains, inside the certificate folder. */
    public const DOMAINS_DIR = 'domains';

    /** The folder for the generated list, inside the certificate folder. */
    public const CONF_DIR = 'conf';

    /** Where the TLS service sees the certificate folder. */
    public const MOUNT = '/certs';

    /** The most names in one list. A folder with more files than this is read up to this number. */
    private const MAX_SITES = 200;

    public function dir(): string
    {
        return rtrim((string) config('cga.broker.tls_path', storage_path('app/mesh-tls')), '/\\');
    }

    public function domainsDir(): string
    {
        return $this->dir().'/'.self::DOMAINS_DIR;
    }

    /**
     * Every pair of files in the folder, with what the certificate says.
     *
     * @return list<array{name: string, pattern: string, source: string, file: string, expires_at: int, valid: bool, reason: ?string}>
     */
    public function pairs(): array
    {
        $out = [];
        foreach (['' => 'mesh', self::DOMAINS_DIR.'/' => 'domain'] as $prefix => $source) {
            $files = glob($this->dir().'/'.$prefix.'*.crt') ?: [];
            sort($files);
            foreach ($files as $crt) {
                if (count($out) >= self::MAX_SITES) {
                    break 2;
                }
                $base = basename($crt, '.crt');
                $name = strtolower($base);
                $pattern = $name;
                if (str_starts_with($name, 'wildcard.')) {
                    $name = substr($name, 9);
                    $pattern = '*.'.$name;
                }
                if (! self::isName($name)) {
                    continue;
                }
                $key = substr($crt, 0, -4).'.key';
                [$expires, $reason] = $this->judge($crt, $key, $pattern);
                $out[] = [
                    'name' => $name, 'pattern' => $pattern, 'source' => $source, 'file' => $prefix.$base,
                    'expires_at' => $expires, 'valid' => $reason === null, 'reason' => $reason,
                ];
            }
        }

        return $out;
    }

    /** The pairs that are served. */
    public function served(): array
    {
        return array_values(array_filter($this->pairs(), fn (array $p) => $p['valid']));
    }

    /** The served pair that answers this name, or null. An exact name wins over a wildcard. */
    public function covering(?string $host): ?array
    {
        $host = strtolower(trim((string) $host, '. '));
        if ($host === '') {
            return null;
        }

        return $this->coveringIn($this->served(), $host);
    }

    private function coveringIn(array $served, string $host): ?array
    {
        $wild = null;
        foreach ($served as $pair) {
            if ($pair['pattern'] === $host) {
                return $pair;
            }
            if (str_starts_with($pair['pattern'], '*.') && str_contains($host, '.')
                && substr($host, strpos($host, '.') + 1) === $pair['name']) {
                $wild ??= $pair;
            }
        }

        return $wild;
    }

    /**
     * Writes the list for the TLS service and the stamp. Returns the served pairs and whether the
     * list changed.
     *
     * @return array{sites: list<array<string, mixed>>, changed: bool, path: string}
     */
    public function write(): array
    {
        $served = $this->served();
        $conf = $this->conf($served);
        $dir = $this->dir().'/'.self::CONF_DIR;
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('The folder for the list of names cannot be made.'));
        }
        $path = $dir.'/sites.conf';
        // The stamp covers the list and the certificates, so a renewed certificate with the same
        // name changes it.
        $stamp = hash('sha256', $conf.'|'.implode('|', array_map(fn (array $p) => $p['file'].':'.$p['expires_at'].':'.@filemtime($this->dir().'/'.$p['file'].'.crt'), $served)));
        $changed = ! is_file($dir.'/stamp') || trim((string) @file_get_contents($dir.'/stamp')) !== $stamp;
        if ($changed) {
            $this->put($path, $conf);
            $this->put($dir.'/stamp', $stamp."\n");
        }

        return ['sites' => $served, 'changed' => $changed, 'path' => $path];
    }

    /** The text of the list: one server block for each served name. The first one answers an unknown name. */
    public function conf(array $served): string
    {
        $lines = ['# The names this box serves on port 443. This file is generated by `php artisan node:tls-sites`. Do not edit it.'];
        if ($served === []) {
            $lines[] = '# No valid certificate is in the folder. Port 443 is not served.';

            return implode("\n", $lines)."\n";
        }
        // W-1112: the meeting point of the private network has a name of its own. Its requests go to its program, not to the app.
        $meeting = $this->meetingHost();
        // W-1112: the same names on the port where the streams arrive that came in through another box.
        $also = $this->passedOn() ? implode("\n    ", ['', 'listen 7482 ssl proxy_protocol;', 'set_real_ip_from 0.0.0.0/0;', 'set_real_ip_from ::/0;', 'real_ip_header proxy_protocol;']) : '';
        foreach ($served as $i => $pair) {
            $names = $pair['pattern'] === $pair['name'] ? $pair['name'] : $pair['pattern'].' '.$pair['name'];
            $cert = self::MOUNT.'/'.$pair['file'];
            array_push($lines,
                'server {',
                '    listen 443 ssl'.($i === 0 ? ' default_server' : '').';'.$also,
                '    server_name '.$names.';',
                '    ssl_certificate     '.$cert.'.crt;',
                '    ssl_certificate_key '.$cert.'.key;',
                '    include /etc/nginx/'.($pair['pattern'] === $meeting ? 'tls-meeting.inc' : 'tls-app.inc').';',
                '}',
            );
        }
        $pair = $meeting === null ? null : $this->coveringIn($served, $meeting);
        if ($pair !== null && $pair['pattern'] !== $meeting) {
            $cert = self::MOUNT.'/'.$pair['file'];
            array_push($lines,
                'server {',
                '    listen 443 ssl;'.$also,
                '    server_name '.$meeting.';',
                '    ssl_certificate     '.$cert.'.crt;',
                '    ssl_certificate_key '.$cert.'.key;',
                '    include /etc/nginx/tls-meeting.inc;',
                '}',
            );
        }
        // The call server answers on its own port with the first certificate.
        $first = self::MOUNT.'/'.$served[0]['file'];
        array_push($lines,
            'server {',
            '    listen 7443 ssl;',
            '    server_name _;',
            '    ssl_certificate     '.$first.'.crt;',
            '    ssl_certificate_key '.$first.'.key;',
            '    include /etc/nginx/tls-calls.inc;',
            '}',
        );

        return implode("\n", $lines)."\n";
    }

    /** Do streams arrive here that another program passes on with the address of the visitor in front? */
    private function passedOn(): bool
    {
        try {
            $row = \App\Services\PrivateNetwork\PrivatePath::ready() ? app(\App\Services\PrivateNetwork\NetworkStore::class)->row() : null;

            return $row !== null && ($row->way_server_id !== null || $row->carries
                // The phones and computers of the household arrive on that port too.
                || (\App\Services\PrivateNetwork\PersonalDevices::ready() && \Illuminate\Support\Facades\DB::table(\App\Services\PrivateNetwork\PersonalDevices::TABLE)->exists()));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The name of the meeting point while this box is one, else null. A public box serves it with its own front. */
    private function meetingHost(): ?string
    {
        try {
            $store = app(\App\Services\PrivateNetwork\NetworkStore::class);
            if (\App\Services\PrivateNetwork\MeetingPoint::publicHostname() !== null || ! $store->ready() || ! ($row = $store->row())->serving) {
                return null;
            }

            return app(\App\Services\PrivateNetwork\MeetingPoint::class)->host($row);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** A DNS name with letters, numbers, hyphens and dots only. It is safe inside the list file. */
    public static function isName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $name) === 1;
    }

    /**
     * The end time of the certificate, and why the pair is not served, or null when it is served.
     *
     * @return array{0: int, 1: ?string}
     */
    private function judge(string $crt, string $key, string $pattern): array
    {
        $pem = (string) @file_get_contents($crt);
        $x509 = $pem === '' ? false : @openssl_x509_read($pem);
        $info = $x509 === false ? false : @openssl_x509_parse($x509);
        if (! is_array($info) || empty($info['validTo_time_t'])) {
            return [0, __('The file is not a certificate.')];
        }
        $expires = (int) $info['validTo_time_t'];
        if ($expires <= now()->getTimestamp()) {
            return [$expires, __('The certificate has ended.')];
        }
        if ((int) ($info['validFrom_time_t'] ?? 0) > now()->getTimestamp() + 300) {
            return [$expires, __('The certificate is not valid yet.')];
        }
        if (! $this->names($info, $pattern)) {
            return [$expires, __('The certificate is for another name.')];
        }
        $keyPem = is_file($key) ? (string) @file_get_contents($key) : '';
        if ($keyPem === '' || @openssl_x509_check_private_key($x509, $keyPem) !== true) {
            return [$expires, __('The key file is absent or does not match the certificate.')];
        }

        return [$expires, null];
    }

    /** Does the certificate name the pattern of its file? */
    private function names(array $info, string $pattern): bool
    {
        $names = [];
        if (is_string($info['subject']['CN'] ?? null)) {
            $names[] = strtolower($info['subject']['CN']);
        }
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);
            if (str_starts_with($entry, 'DNS:')) {
                $names[] = strtolower(substr($entry, 4));
            }
        }
        if (in_array($pattern, $names, true)) {
            return true;
        }
        // A file for one name is also served by a certificate for every name one label above it.
        $parent = str_contains($pattern, '.') ? '*.'.substr($pattern, strpos($pattern, '.') + 1) : '';

        return ! str_starts_with($pattern, '*.') && $parent !== '' && in_array($parent, $names, true);
    }

    /** Writes a file in one step, so the TLS service never reads half a list. */
    private function put(string $path, string $text): void
    {
        // The name starts with a dot, so the TLS service does not read the half-written file.
        $tmp = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($tmp, $text) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(__('The list of names cannot be written.'));
        }
        @chmod($path, 0644);
    }
}
