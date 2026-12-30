<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * W-0550 - the one interface this node uses to read from another node.
 *
 * A read goes over the signed peer channel (FederationClient) to a node this node trusts. It is
 * read-only: it is always a GET and it changes nothing on either node. It is bounded: a fixed
 * list of kinds, a short time limit, a size limit and a row limit. It is cached: the same read
 * is not sent again until the kept answer is old.
 *
 * The other node signs its answer with its node key. This node checks the signature with the key
 * it holds for that node, and checks that the answer is for this exact question (the kind, the
 * id and a one-time value). An answer that fails a check is refused and never shown.
 *
 * This class also seals the answer when this node is the one that is asked.
 */
class RemoteRead
{
    public const PATH = '/api/federation/node-read';

    public const PROTOCOL = 'cga-node-read';

    public const VERSION = 1;

    /** The kinds of read, each with the datastore the answering node must serve. */
    public const KINDS = [
        'communities' => 'community_record',
        'community_summary' => 'community_record',
        // map-sources lane (W-0610): does the node hold the map data. A node that serves the community record answers it.
        'map_data' => 'community_record',
    ];

    /** The most rows one list answer holds. */
    public const MAX_ROWS = 50;

    /** The most recent records one community summary holds. */
    public const MAX_RECORDS = 10;

    /** The largest answer this node accepts, in bytes. */
    private const MAX_BYTES = 65536;

    /** An answer dated this far from this node's clock, in seconds, is refused. */
    private const CLOCK_SLACK_SECONDS = 300;

    public function __construct(
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    /**
     * Reads one thing from one trusted node. `reason` names why there is no data:
     * `unknown_kind`, `unknown_node`, `unreachable`, `refused`, `too_large`, `malformed`,
     * `signature`, `wrong_box`, `mismatch` or `stale`.
     *
     * @return array{ok: bool, data: array<string, mixed>|null, reason: string|null, cached: bool, read_at: int|null}
     */
    public function read(string $serverId, string $what, ?string $id = null): array
    {
        if (! isset(self::KINDS[$what]) || ($id !== null && ! Str::isUuid($id))) {
            return ['ok' => false, 'data' => null, 'reason' => 'unknown_kind', 'cached' => false, 'read_at' => null];
        }

        $key = 'node-read:'.sha1($serverId.'|'.$what.'|'.($id ?? ''));
        $kept = Cache::get($key);
        if (is_array($kept) && array_key_exists('data', $kept)) {
            return ['ok' => $kept['data'] !== null, 'data' => $kept['data'], 'reason' => $kept['reason'] ?? null, 'cached' => true, 'read_at' => $kept['read_at'] ?? null];
        }

        $result = $this->ask($serverId, $what, $id);
        $ok = $result['data'] !== null;
        // A failed read is kept for a short time, so a node that is down is not asked on every page view.
        $seconds = $ok
            ? max(1, (int) config('cga.capability.read_cache_seconds', 300))
            : max(1, (int) config('cga.capability.failure_cache_seconds', 30));
        $readAt = now()->timestamp;
        Cache::put($key, ['data' => $result['data'], 'reason' => $result['reason'], 'read_at' => $readAt], $seconds);

        return ['ok' => $ok, 'data' => $result['data'], 'reason' => $result['reason'], 'cached' => false, 'read_at' => $readAt];
    }

    /**
     * Sends the one signed GET and checks the answer.
     *
     * @return array{data: array<string, mixed>|null, reason: string|null}
     */
    private function ask(string $serverId, string $what, ?string $id): array
    {
        $no = fn (string $reason): array => ['data' => null, 'reason' => $reason];

        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
        } catch (\Throwable) {
            $peer = null;
        }
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->public_key) === '' || trim((string) $peer->url) === '') {
            return $no('unknown_node');
        }

        $nonce = Str::random(32);
        $query = ['what' => $what, 'nonce' => $nonce];
        if ($id !== null) {
            $query['id'] = $id;
        }

        try {
            $timeout = max(1, (int) config('cga.capability.read_timeout_seconds', 5));
            $response = $this->client->get((string) $peer->url, self::PATH, $query, $timeout);
        } catch (\Throwable) {
            return $no('unreachable');
        }
        if (! $response->successful()) {
            return $no('refused');
        }
        if (strlen($response->body()) > self::MAX_BYTES) {
            return $no('too_large');
        }

        try {
            return $this->open($response->json(), $serverId, (string) $peer->public_key, $what, $id, $nonce);
        } catch (\Throwable) {
            // A signed answer with a field of the wrong type is refused. It never breaks the page.
            return $no('malformed');
        }
    }

    /**
     * Seals one answer of this node. `payload` is the exact text that is signed.
     *
     * @param  array<string, mixed>  $data
     * @return array{protocol: string, version: int, server_id: string, payload: string, signature: string}
     */
    public function seal(string $what, ?string $id, string $nonce, array $data): array
    {
        $serverId = $this->identity->serverId();
        $payload = json_encode([
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => $serverId,
            'what' => $what,
            'id' => $id,
            'nonce' => $nonce,
            'issued_at' => now()->timestamp,
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => $serverId,
            'payload' => $payload,
            'signature' => $this->identity->sign($payload),
        ];
    }

    /**
     * Opens an answer another node sent. The signature is checked with the key this node holds
     * for that node. The answer must name that node and this exact question. Only the known
     * fields of the data are kept.
     *
     * @return array{data: array<string, mixed>|null, reason: string|null}
     */
    public function open(mixed $envelope, string $serverId, string $publicKey, string $what, ?string $id, string $nonce): array
    {
        $no = fn (string $reason): array => ['data' => null, 'reason' => $reason];

        if (! is_array($envelope)
            || ($envelope['protocol'] ?? null) !== self::PROTOCOL
            || ! is_string($envelope['payload'] ?? null)
            || ! is_string($envelope['signature'] ?? null)) {
            return $no('malformed');
        }
        if (strlen($envelope['payload']) > self::MAX_BYTES) {
            return $no('too_large');
        }
        if ($publicKey === '' || ! InstanceIdentityService::verify($publicKey, $envelope['payload'], $envelope['signature'])) {
            return $no('signature');
        }

        $doc = json_decode($envelope['payload'], true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== self::PROTOCOL || (int) ($doc['version'] ?? 0) !== self::VERSION || ! is_array($doc['data'] ?? null)) {
            return $no('malformed');
        }
        if ($serverId === '' || strtolower((string) ($doc['server_id'] ?? '')) !== strtolower($serverId)) {
            return $no('wrong_box');
        }
        // The answer must be for this question. An old answer, or an answer to another question, is refused.
        if (($doc['what'] ?? null) !== $what || ($doc['id'] ?? null) !== $id || ! is_string($doc['nonce'] ?? null) || ! hash_equals($nonce, $doc['nonce'])) {
            return $no('mismatch');
        }
        if (abs(now()->timestamp - (int) ($doc['issued_at'] ?? 0)) > self::CLOCK_SLACK_SECONDS) {
            return $no('stale');
        }

        return ['data' => self::clean($what, $doc['data']), 'reason' => null];
    }

    /**
     * Keeps the known fields of an answer, with a limit on every text and every list.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function clean(string $what, array $data): array
    {
        // map-sources lane (W-0610): the map data answer keeps its own known fields.
        if ($what === 'map_data') {
            return MapSources::cleanAnswer($data);
        }
        // A place for a box with no map data (BorrowedPlaces). It has its own address, so it is not in KINDS.
        if ($what === \App\Services\FirstStart\BorrowedPlaces::WHAT) {
            return \App\Services\FirstStart\BorrowedPlaces::clean($data);
        }
        // The person of a new box of the home (OwnPerson), also at its own address.
        if ($what === \App\Services\Satellite\OwnPerson::WHAT) {
            return \App\Services\Satellite\OwnPerson::clean($data);
        }

        if ($what === 'communities') {
            $rows = [];
            foreach (is_array($data['communities'] ?? null) ? $data['communities'] : [] as $row) {
                $place = self::place($row);
                if ($place !== null) {
                    $rows[] = $place;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    break;
                }
            }

            return ['node' => self::text($data['node'] ?? null, 160), 'communities' => $rows];
        }

        // community_summary
        $place = self::place($data['community'] ?? null);
        $records = [];
        foreach (is_array($data['records'] ?? null) ? $data['records'] : [] as $record) {
            if (! is_array($record)) {
                continue;
            }
            $title = self::text($record['title'] ?? null, 255);
            if ($title === null) {
                continue;
            }
            $records[] = [
                'kind' => self::text($record['kind'] ?? null, 24),
                'title' => $title,
                'published_at' => self::text($record['published_at'] ?? null, 40),
            ];
            if (count($records) >= self::MAX_RECORDS) {
                break;
            }
        }

        return [
            'node' => self::text($data['node'] ?? null, 160),
            'community' => $place,
            'parent' => self::text($data['parent'] ?? null, 255),
            'population' => is_int($data['population'] ?? null) && $data['population'] >= 0 ? $data['population'] : null,
            'records' => $records,
        ];
    }

    /** @return array{id: string, name: string}|null one community row, or null when it is not valid */
    private static function place(mixed $row): ?array
    {
        if (! is_array($row) || ! is_string($row['id'] ?? null) || ! Str::isUuid($row['id'])) {
            return null;
        }
        $name = self::text($row['name'] ?? null, 255);

        return $name === null ? null : ['id' => strtolower($row['id']), 'name' => $name];
    }

    /** A plain text of at most $max characters, or null when the value is not a text. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(strip_tags($value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
