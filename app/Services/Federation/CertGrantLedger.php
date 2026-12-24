<?php

namespace App\Services\Federation;

use App\Models\FederationPeer;
use Throwable;

/**
 * W-0824 - the grants this box gave as an authority, kept so they can be sent again.
 *
 * A grant lets one box ask a broker for a certificate for one name. It ends after 90 days. A box
 * renews its own certificate, so it needs a grant that has not ended. `mesh:cert-grant` records
 * each grant it delivers here: the domain, the label and the box. refresh() signs a new grant for
 * each recorded name whose last grant ends soon and delivers it. To end the right of a box, the
 * operator removes the name (end()): no new grant is sent, and the last one ends by its date.
 *
 * The file holds names, box ids and dates. It holds no key and no token.
 */
class CertGrantLedger
{
    /** A recorded grant that ends within this many days is sent again. */
    public const REFRESH_DAYS = 45;

    /** The most grants one run sends. */
    private const MAX_PER_RUN = 50;

    public function __construct(private readonly CertGrantService $grants, private readonly MultiplexClient $mux) {}

    /** @return array<string, array{domain: string, subdomain: string, peer_server_id: string, expires_at: int, delivered_at: int}> */
    public function all(): array
    {
        $data = json_decode((string) @file_get_contents($this->path()), true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $fqdn => $row) {
            if (is_array($row) && is_string($row['domain'] ?? null) && is_string($row['subdomain'] ?? null) && is_string($row['peer_server_id'] ?? null)) {
                $out[(string) $fqdn] = [
                    'domain' => $row['domain'], 'subdomain' => $row['subdomain'], 'peer_server_id' => $row['peer_server_id'],
                    'expires_at' => (int) ($row['expires_at'] ?? 0), 'delivered_at' => (int) ($row['delivered_at'] ?? 0),
                ];
            }
        }
        ksort($out);

        return $out;
    }

    /** Records a grant that was delivered. A later grant for the same name replaces the earlier one. */
    public function record(array $grant): void
    {
        $fqdn = strtolower((string) ($grant['subdomain'] ?? '')).'.'.strtolower((string) ($grant['domain'] ?? ''));
        $all = $this->all();
        $all[$fqdn] = [
            'domain' => strtolower((string) $grant['domain']), 'subdomain' => strtolower((string) $grant['subdomain']),
            'peer_server_id' => (string) ($grant['peer_server_id'] ?? ''), 'expires_at' => (int) ($grant['expires_at'] ?? 0),
            'delivered_at' => now()->getTimestamp(),
        ];
        $this->write($all);
    }

    /** Ends the standing grant of a name. Returns false when the name is not recorded. */
    public function end(string $fqdn): bool
    {
        $all = $this->all();
        $fqdn = strtolower(trim($fqdn));
        if (! isset($all[$fqdn])) {
            return false;
        }
        unset($all[$fqdn]);
        $this->write($all);

        return true;
    }

    /**
     * Signs and delivers a new grant for each recorded name whose grant ends within $days days.
     * A box that does not answer keeps its place: the next run tries again.
     *
     * @return array{read: int, due: int, sent: int, failed: int, lines: list<string>}
     */
    public function refresh(?int $days = null): array
    {
        $out = ['read' => 0, 'due' => 0, 'sent' => 0, 'failed' => 0, 'lines' => []];
        $limit = now()->addDays(max(1, $days ?? self::REFRESH_DAYS))->getTimestamp();
        foreach ($this->all() as $fqdn => $row) {
            $out['read']++;
            if ($row['expires_at'] > $limit) {
                continue;
            }
            if ($out['due'] >= self::MAX_PER_RUN) {
                break;
            }
            $out['due']++;
            $said = $this->deliver($row['domain'], $row['subdomain'], $row['peer_server_id']);
            $out[$said === null ? 'sent' : 'failed']++;
            $out['lines'][] = $fqdn.': '.($said ?? 'a new grant was delivered');
        }

        return $out;
    }

    /** Signs a grant for the box and delivers it. Returns null when the box stored it, else why not. */
    public function deliver(string $domain, string $subdomain, string $peerServerId): ?string
    {
        $peer = FederationPeer::query()->where('server_id', $peerServerId)->whereNull('deleted_at')->first();
        if ($peer === null || $peer->public_key === null) {
            return __('The box is no longer a linked box of this box.');
        }
        try {
            $minted = $this->grants->mint($domain, $subdomain, (string) $peer->server_id, (string) $peer->public_key);
        } catch (Throwable $e) {
            return __('Cannot mint the grant: :error', ['error' => $e->getMessage()]);
        }
        try {
            $resp = $this->mux->reach((string) $peer->server_id, 'POST', '/api/federation/cert-grant', [
                'grant' => $minted['grant'], 'grant_signature' => $minted['grant_signature'],
            ]);
        } catch (Throwable $e) {
            return __('Delivery failed: :error', ['error' => $e->getMessage()]);
        }
        if (! $resp->successful()) {
            return __('Grantee refused the grant (HTTP :status): :body', ['status' => $resp->status(), 'body' => (string) $resp->body()]);
        }
        $this->record($minted['grant']);

        return null;
    }

    private function path(): string
    {
        return (string) config('cga.broker.issued_grants_path', storage_path('app/broker/issued-grants.json'));
    }

    private function write(array $all): void
    {
        $dir = dirname($this->path());
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException(__('Could not create the broker grant directory.'));
        }
        file_put_contents($this->path(), json_encode($all, JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($this->path(), 0600);
    }
}
