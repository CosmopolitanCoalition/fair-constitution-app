<?php

namespace App\Services\Federation;

use App\Services\AuditService;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Mesh Roles & Channels of Trust — the operator's local broker-credential store. The Cloudflare DNS-edit
 * token a broker box needs lives HERE, on the box, and only here: a gitignored file under storage/app
 * (which the FF&C sync NEVER touches — the tail carries audit_log + records, not storage files),
 * encrypted at rest with the app key. The operator drops the token through the broker console (or the
 * CLI); it is WRITE-ONLY from the UI's perspective — status() returns whether a domain is configured but
 * NEVER the token value, and the token never rides a prop, a response, a log line, or the mesh.
 *
 * The tokenFor()/zoneFor() readers are for the broker's own Cloudflare calls (InMeshBrokerService /
 * Cloudflare) ONLY — never hand their return value to anything that renders or federates.
 */
class BrokerCredentialService
{
    private function path(): string
    {
        // Config-overridable so tests use an isolated store and never touch the operator's REAL credential.
        return (string) config('cga.broker.credentials_path', storage_path('app/broker/credentials.json'));
    }

    /** @return array<string,array<string,mixed>> domain => {zone_id, token_encrypted, updated_at} */
    private function read(): array
    {
        $p = $this->path();
        if (! is_file($p)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($p), true);

        return is_array($data) && isset($data['domains']) && is_array($data['domains']) ? $data['domains'] : [];
    }

    /** @param array<string,array<string,mixed>> $domains */
    private function write(array $domains): void
    {
        // Atomic write: a same-dir temp is created 0600 FIRST, then renamed into place — so the token file
        // is never momentarily umask-readable, and a concurrent reader sees the old file or the new one,
        // never a torn half-written JSON (which would silently decode to []).
        $path = $this->path();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('Could not create the broker credential directory.'));
        }
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(6));
        file_put_contents($tmp, (string) json_encode(['domains' => $domains], JSON_PRETTY_PRINT));
        @chmod($tmp, 0600);
        $this->handOver($dir, $tmp);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException(__('Could not write the broker credential file.'));
        }
    }

    /**
     * A key stored by a root process (an artisan command in the container) is given to the owner of the
     * folder above the store, so the web process that shows /operator/dns can read it. Without this the
     * page reads an empty store, and its next save replaces the file. The modes stay 0700 and 0600.
     */
    private function handOver(string $dir, string $file): void
    {
        $base = dirname($dir);
        $owner = @fileowner($base);
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || ! $owner) {
            return;
        }
        foreach ([$dir, $file] as $path) {
            @chown($path, $owner);
            @chgrp($path, (int) @filegroup($base));
        }
    }

    /**
     * Store (or replace) the Cloudflare credential for a domain. The token is encrypted at rest; it is
     * never returned to a UI-facing caller, never federated, never logged (the audit records the domain +
     * zone only). source='local' — a credential the OPERATOR entered on this box, the only kind that may be
     * shared onward (a received failover credential is never re-shared; see BrokerFailoverService).
     */
    public function setCredential(string $domain, string $zoneId, string $plaintextToken): void
    {
        $domain = strtolower(trim($domain));
        $domains = $this->read();
        $domains[$domain] = [
            'zone_id' => trim($zoneId),
            'token_encrypted' => Crypt::encryptString($plaintextToken),
            'source' => 'local',
            'from_server_id' => null,
            'updated_at' => now()->getTimestamp(),
        ];
        $this->write($domains);

        app(AuditService::class)->append('federation', 'broker.credential.set', [
            'domain' => $domain,
            'zone_id' => trim($zoneId), // NEVER the token
        ], 'MESH-ROLES');
    }

    /**
     * Store a credential RECEIVED from a trusted primary broker as failover (Identity Broker — roles
     * campaign Phase 4). source='failover' + the originating server_id, so it is (a) visibly distinct from
     * an operator-entered credential in status(), and (b) excluded from any onward share (no transitive
     * fan-out — only an origin credential leaves a box). The decrypted inner token is sealed-box material
     * that only this box could open; it is re-encrypted at rest here exactly like a local one and is NEVER
     * echoed, logged, or federated. Trust + provenance are enforced by BrokerFailoverService BEFORE this is
     * ever called — this method only persists.
     */
    public function storeReceived(string $domain, string $zoneId, string $plaintextToken, string $fromServerId): void
    {
        $domain = strtolower(trim($domain));
        $domains = $this->read();
        $domains[$domain] = [
            'zone_id' => trim($zoneId),
            'token_encrypted' => Crypt::encryptString($plaintextToken),
            'source' => 'failover',
            'from_server_id' => $fromServerId,
            'updated_at' => now()->getTimestamp(),
        ];
        $this->write($domains);

        app(AuditService::class)->append('federation', 'broker.credential.received', [
            'domain' => $domain,
            'zone_id' => trim($zoneId), // NEVER the token
            'from_server_id' => $fromServerId,
        ], 'MESH-ROLES');
    }

    /** 'local' (operator-entered) | 'failover' (received) | null (no credential). Provenance, never a secret. */
    public function sourceOf(string $domain): ?string
    {
        $s = $this->read()[strtolower(trim($domain))]['source'] ?? null;

        return $s !== null ? (string) $s : null;
    }

    public function forget(string $domain): void
    {
        $domains = $this->read();
        unset($domains[strtolower(trim($domain))]);
        $this->write($domains);
    }

    /** @return list<string> domains with a stored credential. */
    public function domains(): array
    {
        return array_map('strval', array_keys($this->read()));
    }

    public function has(string $domain): bool
    {
        return array_key_exists(strtolower(trim($domain)), $this->read());
    }

    public function zoneFor(string $domain): ?string
    {
        $z = $this->read()[strtolower(trim($domain))]['zone_id'] ?? null;

        return $z !== null ? (string) $z : null;
    }

    /** The DECRYPTED token — for the broker's own Cloudflare calls ONLY. Never return this to a prop/log/peer. */
    public function tokenFor(string $domain): ?string
    {
        $enc = $this->read()[strtolower(trim($domain))]['token_encrypted'] ?? null;
        if ($enc === null) {
            return null;
        }
        try {
            return Crypt::decryptString((string) $enc);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * UI-safe status — per domain, the zone + provenance (source + originating server, for a received
     * failover credential) + whether it's configured, NEVER the token.
     *
     * @return list<array{domain:string,zone_id:?string,source:string,from_server_id:?string,configured:bool,updated_at:?int}>
     */
    public function status(): array
    {
        $out = [];
        foreach ($this->read() as $domain => $c) {
            $out[] = [
                'domain' => (string) $domain,
                'zone_id' => isset($c['zone_id']) ? (string) $c['zone_id'] : null,
                'source' => isset($c['source']) ? (string) $c['source'] : 'local',
                'from_server_id' => isset($c['from_server_id']) && $c['from_server_id'] !== null ? (string) $c['from_server_id'] : null,
                'configured' => true,
                'updated_at' => isset($c['updated_at']) ? (int) $c['updated_at'] : null,
            ];
        }

        return $out;
    }
}
