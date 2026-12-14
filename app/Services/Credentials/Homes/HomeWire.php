<?php

namespace App\Services\Credentials\Homes;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane credential-homes (W-0681). The shared parts of the credential home channel.
 *
 * Every message between the origin of a credential and a home is one signed POST to WIRE_PATH
 * (FederationClient). Each message carries a message id. The receiver takes each id once only
 * (claim), so the same signed message sent again changes nothing. A home that was removed keeps a
 * mark, so an old "store" message can never make the copy again.
 *
 * A sealed credential travels as an entry: the ciphertext and the wrapped data key exactly as the
 * origin keeps them, with the plain fields the page shows. The secret is never in the clear on
 * the wire. Only the owner key opens the data key, and the owner key travels sealed to the public
 * key of the one node it is for.
 */
class HomeWire
{
    public const WIRE_PATH = '/api/federation/credential-home';

    /** The most credentials one message carries. A person keeps at most 100. */
    public const MAX_ENTRIES = 100;

    /** The most characters of one sealed value. */
    public const MAX_SEALED = 100000;

    /** The most use lines one message carries. */
    public const MAX_USES = 100;

    public const TRUSTED = [
        FederationPeer::STATUS_TRUST_ESTABLISHED, FederationPeer::STATUS_SYNCING,
        FederationPeer::STATUS_CONFLICT_RESOLUTION, FederationPeer::STATUS_BORDER_SETTLED,
    ];

    /** Nodes that did not answer during this process. They are not tried again in it. */
    private array $unreachable = [];

    public function __construct(
        private readonly FederationClient $client,
        private readonly InstanceIdentityService $identity,
    ) {}

    public function serverId(): string
    {
        return strtolower($this->identity->serverId());
    }

    /** A linked node that this node trusts now, or null. A blocked or removed node is not trusted. */
    public function trustedPeer(?string $serverId): ?FederationPeer
    {
        if ($serverId === null || ! Str::isUuid($serverId)) {
            return null;
        }
        $peer = FederationPeer::query()->where('server_id', $serverId)->first();

        return $peer !== null && in_array($peer->status, self::TRUSTED, true) && trim((string) $peer->public_key) !== '' ? $peer : null;
    }

    public function federationOn(): bool
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')) {
                return false;
            }

            return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Posts one signed message to a trusted node. Returns the HTTP status and the answer, or null
     * when the node was not reached. Each message gets a new message id.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    public function tell(string $serverId, array $payload): ?array
    {
        if (isset($this->unreachable[$serverId])) {
            return null;
        }
        try {
            $peer = $this->federationOn() ? $this->trustedPeer($serverId) : null;
            if ($peer === null || trim((string) $peer->url) === '') {
                $this->unreachable[$serverId] = true;

                return null;
            }
            $response = $this->client->post((string) $peer->url, self::WIRE_PATH, ['msg_id' => (string) Str::uuid()] + $payload);
            $body = $response->json();

            return [$response->status(), is_array($body) ? $body : []];
        } catch (\Throwable) {
            $this->unreachable[$serverId] = true;

            return null;
        }
    }

    /** Forgets the nodes that did not answer, before a new round of deliveries. */
    public function resetUnreachable(): void
    {
        $this->unreachable = [];
    }

    /**
     * Takes one message id of one sender. True the first time. False when the same id came before:
     * the message is a replay and changes nothing.
     */
    public function claim(string $fromServerId, string $msgId, string $wireId, string $type): bool
    {
        if (! Str::isUuid($msgId)) {
            return false;
        }
        try {
            $made = DB::table('credential_home_messages')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'from_server_id' => strtolower($fromServerId), 'msg_id' => strtolower($msgId),
                'wire_id' => strtolower($wireId), 'type' => mb_substr($type, 0, 12), 'received_at' => now(),
            ]);

            return $made === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when the origin removed this home. The mark is a message row of the type "remove". */
    public function wasRemoved(string $fromServerId, string $wireId): bool
    {
        return DB::table('credential_home_messages')->where('wire_id', strtolower($wireId))->where('type', 'remove')
            ->where('from_server_id', strtolower($fromServerId))->exists();
    }

    /**
     * Removes message ids older than two days, a small batch at a time. The mark of a removed home
     * stays for thirty days. A signed message is refused after the replay window of a few minutes,
     * and the origin sends no store for a removed home, so an older mark protects nothing. Without
     * this limit a linked node could make rows here that are never removed.
     */
    public function prune(): void
    {
        $old = DB::table('credential_home_messages')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('type', '!=', 'remove')->where('received_at', '<', now()->subDays(2)))
                ->orWhere(fn ($w) => $w->where('type', 'remove')->where('received_at', '<', now()->subDays(30))))
            ->orderBy('received_at')->limit(500)->pluck('id')->all();
        if ($old !== []) {
            DB::table('credential_home_messages')->whereIn('id', $old)->delete();
        }
    }

    /**
     * One sealed credential as it travels. The grants go with it, so a home decides the same way.
     *
     * @param  list<object>  $grants  rows of credential_grants
     */
    public static function entry(object $secret, array $grants, ?string $authority, int $version): array
    {
        return [
            'id' => strtolower((string) $secret->id),
            'name' => mb_substr((string) $secret->name, 0, 80),
            'provider' => mb_substr((string) $secret->provider, 0, 40),
            'kind' => mb_substr((string) ($secret->kind ?? 'api_key'), 0, 16),
            'credential_type' => isset($secret->credential_type) && $secret->credential_type !== null ? mb_substr((string) $secret->credential_type, 0, 32) : null,
            'hint' => $secret->hint !== null ? mb_substr((string) $secret->hint, 0, 8) : null,
            'ciphertext' => (string) $secret->ciphertext,
            'wrapped_key' => (string) $secret->wrapped_key,
            'expires_at' => self::iso($secret->expires_at ?? null),
            'version' => $version,
            'authority' => $authority,
            'grants' => array_values(array_map(fn ($g) => [
                'type' => (string) $g->grantee_type, 'id' => (string) $g->grantee_id,
                'uses' => is_string($g->uses) ? (json_decode($g->uses, true) ?: []) : (array) $g->uses,
                'expires_at' => self::iso($g->expires_at), 'revoked' => $g->revoked_at !== null,
            ], $grants)),
        ];
    }

    /**
     * An entry read from a message, with every field checked, or null when it is not valid.
     *
     * @return array<string, mixed>|null
     */
    public static function readEntry(mixed $e): ?array
    {
        if (! is_array($e)) {
            return null;
        }
        foreach (['id', 'name', 'provider', 'kind', 'ciphertext', 'wrapped_key'] as $field) {
            if (! isset($e[$field]) || ! is_string($e[$field]) || $e[$field] === '') {
                return null;
            }
        }
        foreach (['credential_type', 'hint', 'expires_at', 'authority'] as $field) {
            if (isset($e[$field]) && ! is_string($e[$field])) {
                return null;
            }
        }
        $version = filter_var($e['version'] ?? null, FILTER_VALIDATE_INT);
        if (! Str::isUuid($e['id']) || $version === false || $version < 0 || ! str_starts_with($e['ciphertext'], 'v2.')
            || strlen($e['ciphertext']) > self::MAX_SEALED || strlen($e['wrapped_key']) > 1000
            || ($e['authority'] ?? null) !== null && ! Str::isUuid($e['authority'])) {
            return null;
        }
        $grants = [];
        foreach (array_slice(is_array($e['grants'] ?? null) ? $e['grants'] : [], 0, 200) as $g) {
            if (! is_array($g) || ! in_array($g['type'] ?? null, ['user', 'organization'], true) || ! is_string($g['id'] ?? null) || ! Str::isUuid($g['id'])) {
                continue;
            }
            $uses = array_values(array_filter(is_array($g['uses'] ?? null) ? $g['uses'] : [], fn ($u) => is_string($u) && strlen($u) <= 40));
            $grants[] = ['type' => $g['type'], 'id' => strtolower($g['id']), 'uses' => array_slice($uses, 0, 10),
                'expires_at' => is_string($g['expires_at'] ?? null) ? $g['expires_at'] : null, 'revoked' => (bool) ($g['revoked'] ?? false)];
        }

        return [
            'id' => strtolower($e['id']), 'name' => mb_substr($e['name'], 0, 80), 'provider' => mb_substr($e['provider'], 0, 40),
            'kind' => mb_substr($e['kind'], 0, 16), 'credential_type' => isset($e['credential_type']) ? mb_substr($e['credential_type'], 0, 32) : null,
            'hint' => isset($e['hint']) ? mb_substr($e['hint'], 0, 8) : null, 'ciphertext' => $e['ciphertext'], 'wrapped_key' => $e['wrapped_key'],
            'expires_at' => self::parseTime($e['expires_at'] ?? null), 'version' => (int) $version,
            'authority' => isset($e['authority']) ? strtolower($e['authority']) : null, 'grants' => $grants,
        ];
    }

    /** A time in milliseconds, used as the version of a sealed credential. */
    public static function millis(mixed $value): int
    {
        try {
            return $value === null || $value === '' ? 0 : (int) Carbon::parse($value)->getPreciseTimestamp(3);
        } catch (\Throwable) {
            return 0;
        }
    }

    public static function iso(mixed $value): ?string
    {
        try {
            return $value === null || $value === '' ? null : Carbon::parse($value)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function parseTime(?string $value): ?Carbon
    {
        try {
            return $value === null || $value === '' ? null : Carbon::parse($value)->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** The sealed owner key for one node: the key, the owner and the home, so the node can check all three. */
    public static function sealOwnerKey(string $publicKeyB64, string $ownerKey, string $ownerId, string $wireId): string
    {
        return InstanceIdentityService::sealTo($publicKeyB64, (string) json_encode([
            'key' => base64_encode($ownerKey), 'owner' => strtolower($ownerId), 'wire' => strtolower($wireId),
        ]));
    }

    /** The owner key from a sealed value addressed to this node, or null when it does not open or names another owner or home. */
    public function openOwnerKey(string $sealed, string $ownerId, string $wireId): ?string
    {
        try {
            $plain = json_decode($this->identity->openSealed($sealed), true);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($plain) || ($plain['owner'] ?? null) !== strtolower($ownerId) || ($plain['wire'] ?? null) !== strtolower($wireId)) {
            return null;
        }
        $key = base64_decode((string) ($plain['key'] ?? ''), true);

        return is_string($key) && strlen($key) === 32 ? $key : null;
    }
}
