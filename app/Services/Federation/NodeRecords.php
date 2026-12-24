<?php

namespace App\Services\Federation;

use App\Services\AuditService;
use MeshCertBroker\BrokerError;
use MeshCertBroker\GrantVerifier;
use Throwable;

/**
 * W-0824 - this box changes its own DNS records, and only its own.
 *
 * Two boxes can do the work:
 *   a box that keeps the DNS key of a domain writes the record itself, for that domain and the names under it;
 *   a box that holds a signed right to one name (a cert grant) asks the box that keeps the key. The request
 *   is signed by the asking box and carries the right. The box with the key checks the same chain as for a
 *   certificate (GrantVerifier), and then writes only the granted name and the names under it.
 *
 * So one key in one box serves every box, and no box can change a record of another one. No key is in a
 * request or in an answer. A record that a person made is never changed (CloudflareZone::put).
 */
class NodeRecords
{
    public const WIRE_PATH = '/api/federation/dns-records';

    /** The most records one request carries. */
    public const MAX = 24;

    private const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    public function __construct(
        private readonly BrokerCredentialService $credentials,
        private readonly CertGrantStore $grants,
        private readonly InstanceIdentityService $identity,
        private readonly CapabilityService $caps,
        private readonly MultiplexClient $mux,
        private readonly InMeshBrokerService $broker,
    ) {}

    /**
     * What lets this box write a record at this name: a key it keeps, or a right it was given. Null when neither.
     *
     * @return array{by: string, name: string}|null
     */
    public function rightFor(string $host): ?array
    {
        $host = strtolower(trim($host, '. '));
        $best = null;
        foreach ($this->credentials->domains() as $domain) {
            if (self::under($host, $domain) && ($best === null || strlen($domain) > strlen($best['name']))) {
                $best = ['by' => 'key', 'name' => $domain];
            }
        }
        if ($best !== null) {
            return $best;
        }
        foreach ($this->grants->fqdns() as $name) {
            if (self::under($host, $name) && (int) ($this->grants->get($name)['grant']['expires_at'] ?? 0) > now()->getTimestamp()) {
                return ['by' => 'grant', 'name' => $name];
            }
        }

        return null;
    }

    /**
     * Puts the records in place. Each record comes back with `state` (made, kept, changed, conflict,
     * refused or no_right). `ok` is true when each one is in place.
     *
     * @param  list<array{type: string, host: string, value: string}>  $records
     * @return array{ok: bool, message: string, records: list<array{type: string, host: string, value: string, state: string}>}
     */
    public function publish(array $records): array
    {
        $out = [];
        $ask = [];
        foreach (array_slice(array_values($records), 0, self::MAX) as $i => $r) {
            $r = ['type' => strtoupper((string) $r['type']), 'host' => strtolower(trim((string) $r['host'], '. ')), 'value' => (string) $r['value']];
            $right = self::valid($r) ? $this->rightFor($r['host']) : null;
            $out[$i] = $r + ['state' => $right === null ? 'no_right' : 'refused'];
            if ($right !== null && $right['by'] === 'key') {
                $out[$i]['state'] = $this->write($right['name'], $r, $records);
            } elseif ($right !== null) {
                $ask[$right['name']][$i] = $r;
            }
        }
        $trouble = null;
        foreach ($ask as $name => $list) {
            [$states, $said] = $this->askBroker($name, array_values($list));
            $trouble ??= $said;
            foreach (array_keys($list) as $n => $i) {
                $out[$i]['state'] = $states[$n] ?? 'refused';
            }
        }
        $states = array_column($out, 'state');
        $ok = $states !== [] && array_diff($states, ['made', 'kept', 'changed']) === [];

        return ['ok' => $ok, 'records' => array_values($out), 'message' => $ok ? __('The records are in place. The rest of the internet can need up to an hour to see them.') : match (true) {
            in_array('conflict', $states, true) => __('Another record stands on one of the names. This box does not change a record that a person made. Remove it at the DNS page, or change it there.'),
            $trouble !== null => $trouble,
            in_array('no_right', $states, true) => __('This box may not change the DNS records of that name. Copy the records to your DNS page, or store the DNS key in the guide Certificates of this box.'),
            default => __('The DNS provider did not take the records. Nothing else was changed. Try again in a few minutes.'),
        }];
    }

    /**
     * The side of the box that keeps the key: checks the right and writes the records.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function serve(array $body): array
    {
        if (($body['kind'] ?? null) !== 'dns_records' || ! is_array($body['records'] ?? null) || $body['records'] === [] || count($body['records']) > self::MAX) {
            return [422, ['error' => 'malformed']];
        }
        try {
            $config = $this->broker->config();
            $right = (new GrantVerifier($config, $this->broker->storeFor($config)))->authorize($body);
        } catch (BrokerError $e) {
            return [$e->status, ['error' => $e->getMessage()]];
        } catch (Throwable) {
            return [500, ['error' => 'not ready']];
        }
        $states = [];
        foreach (array_values($body['records']) as $r) {
            $ok = is_array($r) && is_string($r['type'] ?? null) && is_string($r['host'] ?? null) && is_string($r['value'] ?? null)
                && self::valid($r) && self::under($r['host'], $right['fqdn']);
            $states[] = $ok ? $this->write($right['domain'], $r, $body['records']) : 'no_right';
        }
        app(AuditService::class)->append('federation', 'broker.records.set', [
            'name' => $right['fqdn'], 'for_server_id' => (string) ($right['grant']['peer_server_id'] ?? ''), 'states' => $states,
        ], 'MESH-ROLES');

        return [200, ['states' => $states]];
    }

    /** @return array{0: list<string>, 1: ?string} the state of each record, and one sentence when the request failed */
    private function askBroker(string $name, array $records): array
    {
        $held = $this->grants->get($name);
        $body = ['kind' => 'dns_records', 'grant' => $held['grant'] ?? [], 'grant_signature' => $held['grant_signature'] ?? '', 'records' => $records,
            'nonce' => bin2hex(random_bytes(16)), 'requested_at' => now()->getTimestamp()];
        $body['request_signature'] = $this->identity->sign(AuditService::canonicalJson($body));
        // The box that gave the right keeps the key in most homes. Any other box that serves certificates is asked next.
        $boxes = array_values(array_unique(array_filter([(string) ($held['grant']['authority_server_id'] ?? ''), ...$this->caps->holdersOf('broker.tls')])));
        foreach (array_slice($boxes, 0, 3) as $box) {
            try {
                $r = $this->mux->reach($box, 'POST', self::WIRE_PATH, $body);
            } catch (Throwable) {
                continue;
            }
            if ($r->successful() && is_array($r->json('states'))) {
                return [array_map('strval', $r->json('states')), null];
            }
        }

        return [[], __('The box that keeps the DNS key did not do it. Look if that box is on, and if this box still has the right to its name.')];
    }

    /**
     * @param  array{type: string, host: string, value: string}  $record
     * @param  array<mixed>  $all  every record of the same request: the mail servers of one name stand together
     */
    private function write(string $domain, array $record, array $all): string
    {
        $together = array_column(array_filter($all, fn ($r) => is_array($r) && is_string($r['host'] ?? null) && is_string($r['value'] ?? null)
            && strtoupper((string) ($r['type'] ?? '')) === 'MX' && strcasecmp(trim($r['host'], '. '), $record['host']) === 0), 'value');
        $token = $this->credentials->tokenFor($domain);
        $zone = $this->credentials->zoneFor($domain);
        if ($token === null || $zone === null) {
            return 'refused';
        }
        try {
            return CloudflareZone::put($zone, $token, $record, false, $together);
        } catch (Throwable) {
            return 'refused';
        }
    }

    /** Is this name the given one, or a name under it? */
    public static function under(string $host, string $name): bool
    {
        $host = strtolower(trim($host, '. '));
        $name = strtolower($name);

        return $host === $name || str_ends_with($host, '.'.$name);
    }

    /** One record in a form this box writes: a known type, a DNS name, and a value of that type. */
    public static function valid(array $r): bool
    {
        $name = fn (string $v): bool => strlen($v) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/iD', $v) === 1;
        $v = (string) $r['value'];
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        return in_array($r['type'], self::TYPES, true) && $name((string) $r['host']) && match ($r['type']) {
            'A' => filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $public) !== false,
            'AAAA' => filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | $public) !== false,
            'CNAME' => $name(rtrim($v, '.')),
            'MX' => preg_match('/^(\d{1,5}) (\S+)$/D', $v, $m) === 1 && (int) $m[1] <= 65535 && $name(rtrim($m[2], '.')),
            'TXT' => $v !== '' && strlen($v) <= 2048 && preg_match('/^[\x20-\x7e]+$/D', $v) === 1,
        };
    }
}
