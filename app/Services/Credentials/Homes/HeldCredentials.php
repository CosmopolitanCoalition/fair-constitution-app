<?php

namespace App\Services\Credentials\Homes;

use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane credential-homes (W-0681). The credentials this node holds as a home for a person whose
 * credentials live on another node (the origin).
 *
 * The origin sends the owner key sealed to this node's public key, and the sealed credentials. This
 * node keeps both as they came. It opens the owner key with its own private key only at the moment
 * of a use, and never writes it down in the clear. A use is decided here the same way the origin
 * decides it: the owner, or a grant that came with the credential. Each use is written to the use
 * log here and reported to the origin.
 *
 * The connections the origin sent are made here for the owner, so the same connection works when
 * the owner signs in on this node, with no secret entered again. A connection made here names the
 * copy in its settings under "_held_secret". A stored account names it under "_token_id", as on
 * the origin.
 *
 * A token that runs out is renewed by the node the owner named. When that is this node, it renews
 * here and sends the new sealed value to the origin. Otherwise it asks the origin.
 */
class HeldCredentials
{
    private const RENEW_BEFORE_SECONDS = 120;

    /** One use line per actor, credential, use and outcome every ten minutes is enough. */
    private const USE_LINE_SECONDS = 600;

    public function __construct(private readonly HomeWire $wire) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable('credential_home_keys') && Schema::hasTable('credential_home_copies')
                && Schema::hasTable('credential_home_uses') && Schema::hasTable('credential_home_messages');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Messages from the origin ─────────────────────────────────────────────────────────────

    /** The origin sends the sealed owner key and the sealed credentials. */
    public function receiveStore(string $server, array $body): array
    {
        $wire = strtolower((string) ($body['wire_id'] ?? ''));
        $owner = strtolower((string) ($body['owner'] ?? ''));
        $linkWire = strtolower((string) ($body['link'] ?? ''));
        $sealed = $body['sealed_key'] ?? null;
        $entries = $body['entries'] ?? [];
        $connections = $body['connections'] ?? [];
        if (! Str::isUuid($owner) || ! Str::isUuid($linkWire) || ! is_string($sealed) || strlen($sealed) > 4000
            || ! is_array($entries) || count($entries) > HomeWire::MAX_ENTRIES || ! is_array($connections) || count($connections) > HomeWire::MAX_ENTRIES) {
            return [422, ['state' => 'invalid']];
        }
        if ($this->wire->wasRemoved($server, $wire)) {
            return [409, ['state' => 'removed']];
        }
        // The link that the person made between their own accounts: it names the owner on this side.
        $link = DB::table('peer_links')->where('wire_id', $linkWire)->where('peer_server_id', $server)->where('status', 'active')->where('kind', 'person')->first();
        if ($link === null) {
            return [403, ['state' => 'no_link']];
        }
        $here = $link->direction === 'incoming' ? (string) $link->target_id : (string) $link->requester_user_id;
        if (strtolower($here) !== $owner || ! DB::table('users')->where('id', $owner)->exists()) {
            return [403, ['state' => 'not_owner']];
        }
        $ownerKey = $this->wire->openOwnerKey($sealed, $owner, $wire);
        if ($ownerKey === null) {
            return [422, ['state' => 'invalid']];
        }
        $valid = [];
        foreach ($entries as $raw) {
            $e = HomeWire::readEntry($raw);
            if ($e === null || CredentialVault::openWithOwnerKey((object) ['id' => $e['id'], 'ciphertext' => $e['ciphertext'], 'wrapped_key' => $e['wrapped_key']], $ownerKey) === null) {
                continue;
            }
            $valid[$e['id']] = $e;
        }

        // W-1114: a connection that the owner no longer sends goes below. Its ads stop first, while the sign-in still stands.
        $sent = array_filter(array_column(array_filter($connections, 'is_array'), 'provider'), 'is_string');
        $this->stopAds($this->listOf(DB::table('credential_home_keys')->where('from_server_id', $server)->where('owner_user_id', $owner)->value('made_integrations')), $owner, $sent);

        DB::transaction(function () use ($server, $wire, $owner, $linkWire, $sealed, $ownerKey, $valid, $connections) {
            $keyRow = DB::table('credential_home_keys')->where('from_server_id', $server)->where('owner_user_id', $owner)->first();
            $made = $keyRow ? $this->listOf($keyRow->made_integrations) : [];
            if ($keyRow !== null && $keyRow->wire_id !== $wire) {
                // The owner removed this node as a home and chose it again. The old copies go.
                DB::table('credential_home_copies')->where('from_server_id', $server)->where('wire_id', $keyRow->wire_id)->delete();
            }
            $fields = ['wire_id' => $wire, 'link_wire_id' => $linkWire, 'sealed_key' => $sealed, 'key_fingerprint' => hash('sha256', $ownerKey), 'updated_at' => now()];
            if ($keyRow === null) {
                DB::table('credential_home_keys')->insert($fields + ['id' => (string) Str::uuid(), 'from_server_id' => $server, 'owner_user_id' => $owner, 'made_integrations' => json_encode([]), 'created_at' => now()]);
            } else {
                DB::table('credential_home_keys')->where('id', $keyRow->id)->update($fields);
            }

            foreach ($valid as $e) {
                $row = [
                    'wire_id' => $wire, 'owner_user_id' => $owner, 'name' => $e['name'], 'provider' => $e['provider'], 'kind' => $e['kind'],
                    'credential_type' => $e['credential_type'], 'hint' => $e['hint'], 'ciphertext' => $e['ciphertext'], 'wrapped_key' => $e['wrapped_key'],
                    'expires_at' => $e['expires_at'], 'version' => $e['version'], 'authority_server_id' => $e['authority'],
                    'grants' => json_encode($e['grants']), 'updated_at' => now(),
                ];
                $copy = DB::table('credential_home_copies')->where('from_server_id', $server)->where('credential_id', $e['id'])->first();
                if ($copy === null) {
                    DB::table('credential_home_copies')->insert($row + ['id' => (string) Str::uuid(), 'from_server_id' => $server, 'credential_id' => $e['id'], 'created_at' => now()]);
                } elseif ((int) $copy->version <= $e['version']) {
                    // An older message that arrives late never replaces a newer copy.
                    DB::table('credential_home_copies')->where('id', $copy->id)->update($row);
                }
            }
            // The message holds the whole set. A credential the owner no longer sends here goes.
            DB::table('credential_home_copies')->where('from_server_id', $server)->where('wire_id', $wire)
                ->whereNotIn('credential_id', array_keys($valid) ?: ['00000000-0000-0000-0000-000000000000'])->delete();

            $made = $this->makeConnections($owner, $connections, array_keys($valid), $made);
            DB::table('credential_home_keys')->where('from_server_id', $server)->where('owner_user_id', $owner)->update(['made_integrations' => json_encode($made)]);
        });

        return [200, ['state' => 'stored', 'count' => count($valid)]];
    }

    /** The origin removed this node as a home. The owner key, the copies and the connections made from them are deleted. */
    public function receiveRemove(string $server, array $body): array
    {
        $wire = strtolower((string) ($body['wire_id'] ?? ''));
        $keys = 0;
        $copies = 0;
        foreach (DB::table('credential_home_keys')->where('from_server_id', $server)->where('wire_id', $wire)->get(['owner_user_id', 'made_integrations']) as $k) {
            $this->stopAds($this->listOf($k->made_integrations), (string) $k->owner_user_id);
        }
        DB::transaction(function () use ($server, $wire, &$keys, &$copies) {
            foreach (DB::table('credential_home_keys')->where('from_server_id', $server)->where('wire_id', $wire)->get() as $k) {
                $made = $this->listOf($k->made_integrations);
                if ($made !== [] && Schema::hasTable('user_integrations')) {
                    DB::table('user_integrations')->whereIn('id', $made)->where('user_id', $k->owner_user_id)->delete();
                }
                $keys += DB::table('credential_home_keys')->where('id', $k->id)->delete();
            }
            $copies = DB::table('credential_home_copies')->where('from_server_id', $server)->where('wire_id', $wire)->delete();
            DB::table('credential_home_uses')->where('wire_id', $wire)->delete();
        });

        return [200, ['state' => 'removed', 'keys' => $keys, 'copies' => $copies]];
    }

    /** The origin asks this node, the renewing node, for the current sealed value of one credential. */
    public function receiveAsk(string $server, array $body): array
    {
        $copy = $this->copyFrom($server, (string) ($body['wire_id'] ?? ''), (string) ($body['credential_id'] ?? ''));
        if ($copy === null) {
            return [404, ['state' => 'not_found']];
        }
        if ($copy->authority_server_id !== null && strtolower((string) $copy->authority_server_id) === $this->wire->serverId() && $copy->kind === 'oauth') {
            $this->renewHereIfStale($copy);
            $copy = $this->copyFrom($server, (string) $body['wire_id'], (string) $body['credential_id']) ?? $copy;
        }

        return [200, ['state' => 'current', 'entry' => $this->entryOf($copy)]];
    }

    // ── Use on this node ─────────────────────────────────────────────────────────────────────

    /**
     * A held copy in the shape of a user_secrets row, or null. CredentialAccess and the stored
     * account code read it like a row of their own. "home_copy" marks it.
     */
    public function row(string $credentialId): ?object
    {
        if (! Str::isUuid($credentialId) || ! $this->ready()) {
            return null;
        }
        $copy = DB::table('credential_home_copies')->where('credential_id', strtolower($credentialId))->orderByDesc('version')->first();
        if ($copy === null || ! DB::table('credential_home_keys')->where('from_server_id', $copy->from_server_id)->where('wire_id', $copy->wire_id)->exists()) {
            return null;
        }

        return (object) [
            'id' => (string) $copy->credential_id, 'user_id' => (string) $copy->owner_user_id, 'name' => (string) $copy->name,
            'provider' => (string) $copy->provider, 'kind' => (string) $copy->kind, 'hint' => $copy->hint,
            'owner_type' => 'user', 'owner_id' => (string) $copy->owner_user_id, 'ciphertext' => (string) $copy->ciphertext,
            'wrapped_key' => (string) $copy->wrapped_key, 'expires_at' => $copy->expires_at,
            'home_copy' => true, 'copy_id' => (string) $copy->id, 'wire_id' => (string) $copy->wire_id,
            'from_server_id' => (string) $copy->from_server_id, 'authority_server_id' => $copy->authority_server_id, 'grants' => $copy->grants,
            'version' => (int) $copy->version, 'credential_type' => $copy->credential_type,
        ];
    }

    /** True when this node holds a copy of the credential. */
    public function holds(string $credentialId): bool
    {
        return $this->row($credentialId) !== null;
    }

    /** May this person use the held copy for this use? The owner may. Anyone else needs a grant that came with it. */
    public function mayUse(string $actorId, object $copy, string $use): bool
    {
        return $this->decide($actorId, $copy, $use) !== null;
    }

    /** The secret of a held copy for a use the actor is allowed, or null. The use is logged here and reported to the origin. */
    public function open(string $actorId, object $copy, string $use): ?string
    {
        $access = app(CredentialAccess::class);
        $why = $this->decide($actorId, $copy, $use);
        if ($why === null) {
            $access->log($copy, $actorId, $use, 'refused', null, 'home copy');
            $this->queueUse($copy, $actorId, $use, 'refused');

            return null;
        }
        if ($copy->expires_at !== null && ($copy->kind ?? null) !== 'oauth' && now()->greaterThan($copy->expires_at)) {
            $access->log($copy, $actorId, $use, 'refused', null, 'expired');
            $this->queueUse($copy, $actorId, $use, 'refused');

            return null;
        }
        $key = $this->ownerKeyOf($copy);
        $plain = $key === null ? null : CredentialVault::openWithOwnerKey($copy, $key);
        $access->log($copy, $actorId, $use, $plain === null ? 'refused' : 'ok', null, 'home copy');
        $this->queueUse($copy, $actorId, $use, $plain === null ? 'refused' : 'ok');

        return $plain;
    }

    /**
     * The access token of a held stored account that runs out. The renewing node renews: this node
     * renews here when it is the one, and otherwise asks the origin for the current value.
     */
    public function renewedAccessToken(object $copy, string $userId, string $provider, array $config, ?string $clientSecret, string $use): ?string
    {
        $mine = $copy->authority_server_id !== null && strtolower((string) $copy->authority_server_id) === $this->wire->serverId();
        if ($mine) {
            $this->renewHereIfStale(DB::table('credential_home_copies')->where('id', $copy->copy_id)->first(), $config, $clientSecret);
        } else {
            $this->pullFromOrigin($copy);
        }
        $fresh = $this->row((string) $copy->id);
        $tokens = $fresh ? json_decode((string) $this->open($userId, $fresh, $use), true) : null;
        if (! is_array($tokens) || empty($tokens['access_token']) || (int) ($tokens['expires_at'] ?? 0) <= time()) {
            return null;
        }

        return (string) $tokens['access_token'];
    }

    /** Reports the waiting use lines to each origin. `credential-homes:sync` calls this. */
    public function reportUses(int $limit = 500): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->wire->resetUnreachable();
        $sent = 0;
        foreach (DB::table('credential_home_uses')->select('wire_id')->distinct()->limit(50)->pluck('wire_id') as $wire) {
            $key = DB::table('credential_home_keys')->where('wire_id', $wire)->first(['from_server_id']);
            if ($key === null) {
                DB::table('credential_home_uses')->where('wire_id', $wire)->delete();

                continue;
            }
            $lines = DB::table('credential_home_uses')->where('wire_id', $wire)->orderBy('used_at')->limit(min(HomeWire::MAX_USES, $limit))->get();
            $answer = $this->wire->tell((string) $key->from_server_id, ['type' => 'use', 'wire_id' => (string) $wire, 'uses' => $lines->map(fn ($l) => [
                'credential_id' => (string) $l->credential_id, 'actor' => $l->actor_id, 'use' => (string) $l->use, 'outcome' => (string) $l->outcome, 'at' => HomeWire::iso($l->used_at),
            ])->values()->all()]);
            if ($answer !== null && $answer[0] >= 200 && $answer[0] < 300) {
                DB::table('credential_home_uses')->whereIn('id', $lines->pluck('id')->all())->delete();
                $sent += $lines->count();
            }
        }
        $this->wire->prune();

        return $sent;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** "owner" or "grant" when the actor may use the copy for this use, else null. */
    private function decide(string $actorId, object $copy, string $use): ?string
    {
        if (in_array($copy->kind ?? null, [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND], true)) {
            return null;
        }
        if (strtolower((string) $copy->owner_id) === strtolower($actorId)) {
            return 'owner';
        }
        $grants = is_string($copy->grants) ? (json_decode($copy->grants, true) ?: []) : (array) $copy->grants;
        $orgs = null;
        foreach ($grants as $g) {
            if (! is_array($g) || ! empty($g['revoked']) || ! in_array($use, (array) ($g['uses'] ?? []), true)) {
                continue;
            }
            if (! empty($g['expires_at']) && now()->greaterThan($g['expires_at'])) {
                continue;
            }
            if (($g['type'] ?? null) === 'user' && strtolower((string) ($g['id'] ?? '')) === strtolower($actorId)) {
                return 'grant';
            }
            if (($g['type'] ?? null) === 'organization') {
                $orgs ??= array_map('strtolower', app(CredentialAccess::class)->organizationsOf($actorId));
                if (in_array(strtolower((string) ($g['id'] ?? '')), $orgs, true)) {
                    return 'grant';
                }
            }
        }

        return null;
    }

    /** The owner key of a copy, opened with this node's private key at this moment. */
    private function ownerKeyOf(object $copy): ?string
    {
        $key = DB::table('credential_home_keys')->where('from_server_id', $copy->from_server_id)->where('wire_id', $copy->wire_id)->first();

        return $key === null ? null : $this->wire->openOwnerKey((string) $key->sealed_key, (string) $key->owner_user_id, (string) $key->wire_id);
    }

    private function queueUse(object $copy, string $actorId, string $use, string $outcome): void
    {
        try {
            if (! Cache::add('crh-use:'.$copy->id.':'.$actorId.':'.$use.':'.$outcome, 1, self::USE_LINE_SECONDS)) {
                return;
            }
            DB::table('credential_home_uses')->insert([
                'id' => (string) Str::uuid(), 'wire_id' => (string) $copy->wire_id, 'credential_id' => (string) $copy->id,
                'actor_id' => Str::isUuid($actorId) ? $actorId : null, 'use' => mb_substr($use, 0, 40), 'outcome' => $outcome, 'used_at' => now(),
            ]);
        } catch (\Throwable) {
            // The use is already in the log here. A report that cannot be queued is not a reason to refuse.
        }
    }

    /** Asks the origin for the current sealed value of one credential, and keeps it when it is newer. */
    private function pullFromOrigin(object $copy): void
    {
        $answer = $this->wire->tell((string) $copy->from_server_id, ['type' => 'pull', 'wire_id' => (string) $copy->wire_id, 'credential_id' => (string) $copy->id]);
        $entry = $answer !== null && $answer[0] === 200 ? HomeWire::readEntry($answer[1]['entry'] ?? null) : null;
        if ($entry === null || $entry['id'] !== strtolower((string) $copy->id)) {
            return;
        }
        $this->keepEntry($copy, $entry);
    }

    /** Keeps a newer sealed value of a copy, when it opens with the owner key. */
    private function keepEntry(object $copy, array $entry): void
    {
        $key = $this->ownerKeyOf($copy);
        $probe = (object) ['id' => $entry['id'], 'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key']];
        if ($key === null || CredentialVault::openWithOwnerKey($probe, $key) === null) {
            return;
        }
        DB::table('credential_home_copies')->where('id', $copy->copy_id ?? $copy->id)->where('version', '<=', $entry['version'])->update([
            'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key'], 'expires_at' => $entry['expires_at'],
            'version' => $entry['version'], 'authority_server_id' => $entry['authority'], 'grants' => json_encode($entry['grants']), 'updated_at' => now(),
        ]);
    }

    /**
     * Renews a stored account here, when this node is the renewing node and the token runs out. The
     * new value is sealed with the owner key and sent to the origin, which passes it to the other homes.
     */
    private function renewHereIfStale(?object $copyRow, ?array $config = null, ?string $clientSecret = null): void
    {
        if ($copyRow === null) {
            return;
        }
        $row = $this->row((string) $copyRow->credential_id);
        $key = $row ? $this->ownerKeyOf($row) : null;
        if ($row === null || $key === null) {
            return;
        }
        Cache::lock('crh-renew:'.$copyRow->id, 20)->block(15, function () use ($row, $key, $config, $clientSecret) {
            $fresh = $this->row((string) $row->id) ?? $row;
            $tokens = json_decode((string) CredentialVault::openWithOwnerKey($fresh, $key), true);
            if (! is_array($tokens) || empty($tokens['refresh_token']) || (int) ($tokens['expires_at'] ?? 0) - self::RENEW_BEFORE_SECONDS > time()) {
                return;
            }
            if ($config === null) {
                [$config, $clientSecret] = $this->connectionFor((string) $row->owner_id, (string) $row->id);
            }
            if (! is_array($config)) {
                return;
            }
            $provider = (string) ($config['_provider'] ?? $row->provider);
            unset($config['_provider']);
            $spec = OAuthAccounts::spec($provider, $config);
            if ($spec === null) {
                return;
            }
            $oauth = app(OAuthAccounts::class);
            $r = $oauth->tokenCall($spec, $config, $clientSecret, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
            if (! $r->successful() || ! is_string($r->json('access_token'))) {
                app(CredentialAccess::class)->log($row, (string) $row->owner_id, 'renew', 'refused', null, 'home copy');

                return;
            }
            $payload = $oauth->payload($r->json(), (string) $tokens['refresh_token']);
            $sealed = CredentialVault::sealWithOwnerKey($key, (string) $row->id, (string) json_encode($payload));
            $version = (int) floor(microtime(true) * 1000);
            DB::table('credential_home_copies')->where('id', $row->copy_id)->update($sealed + [
                'expires_at' => date('c', $payload['expires_at']), 'version' => $version, 'updated_at' => now(),
            ]);
            app(CredentialAccess::class)->log($row, (string) $row->owner_id, 'renew', 'ok', null, 'home copy');
            $copy = DB::table('credential_home_copies')->where('id', $row->copy_id)->first();
            if ($copy !== null) {
                $this->wire->tell((string) $copy->from_server_id, ['type' => 'refreshed', 'wire_id' => (string) $copy->wire_id, 'entry' => $this->entryOf($copy)]);
            }
        });
    }

    /**
     * The saved settings and the opened app secret of the connection made here for a stored account.
     *
     * @return array{0: ?array, 1: ?string}
     */
    private function connectionFor(string $ownerId, string $credentialId): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return [null, null];
        }
        foreach (DB::table('user_integrations')->where('user_id', $ownerId)->limit(100)->get(['provider', 'config']) as $r) {
            $config = json_decode((string) $r->config, true) ?: [];
            if (strtolower((string) ($config['_token_id'] ?? '')) !== strtolower($credentialId)) {
                continue;
            }
            $c = app(Integrations::class)->load($ownerId, (string) $r->provider, 'connect');

            return $c === null ? [null, null] : [$c['config'] + ['_provider' => (string) $r->provider], $c['secret']];
        }

        return [null, null];
    }

    /** A held copy as an entry on the wire. */
    private function entryOf(object $copy): array
    {
        return [
            'id' => strtolower((string) $copy->credential_id), 'name' => (string) $copy->name, 'provider' => (string) $copy->provider,
            'kind' => (string) $copy->kind, 'credential_type' => $copy->credential_type, 'hint' => $copy->hint,
            'ciphertext' => (string) $copy->ciphertext, 'wrapped_key' => (string) $copy->wrapped_key,
            'expires_at' => HomeWire::iso($copy->expires_at), 'version' => (int) $copy->version,
            'authority' => $copy->authority_server_id !== null ? strtolower((string) $copy->authority_server_id) : null,
            'grants' => is_string($copy->grants) ? (json_decode($copy->grants, true) ?: []) : (array) $copy->grants,
        ];
    }

    private function copyFrom(string $server, string $wireId, string $credentialId): ?object
    {
        if (! $this->ready() || ! Str::isUuid($wireId) || ! Str::isUuid($credentialId)) {
            return null;
        }

        return DB::table('credential_home_copies')->where('from_server_id', $server)->where('wire_id', strtolower($wireId))
            ->where('credential_id', strtolower($credentialId))->first();
    }

    /**
     * Makes the connections the origin sent, for the owner, when the owner has none of that service
     * here. A connection the owner made here is never changed. Returns the ids of the rows made here.
     *
     * @param  list<string>  $held  the ids of the credentials held now
     * @param  list<string>  $made  the ids of the rows made here before
     * @return list<string>
     */
    private function makeConnections(string $owner, array $connections, array $held, array $made): array
    {
        if (! Schema::hasTable('user_integrations')) {
            return $made;
        }
        $keep = [];
        foreach ($connections as $c) {
            if (! is_array($c) || ! is_string($c['provider'] ?? null) || ! Integrations::validKey($c['provider']) || ! is_array($c['config'] ?? null)) {
                continue;
            }
            $config = $c['config'];
            unset($config['_held_secret']);
            $secretId = is_string($c['secret_id'] ?? null) ? strtolower($c['secret_id']) : null;
            $token = is_string($config['_token_id'] ?? null) ? strtolower($config['_token_id']) : null;
            if (($secretId !== null && ! in_array($secretId, $held, true)) || ($token !== null && ! in_array($token, $held, true)) || strlen((string) json_encode($config)) > 20000) {
                continue;
            }
            if ($secretId !== null) {
                $config['_held_secret'] = $secretId;
            }
            $existing = DB::table('user_integrations')->where('user_id', $owner)->where('provider', $c['provider'])->first(['id']);
            if ($existing !== null && ! in_array((string) $existing->id, $made, true)) {
                continue;
            }
            if ($existing !== null) {
                DB::table('user_integrations')->where('id', $existing->id)->update(['config' => json_encode($config), 'enabled' => true, 'updated_at' => now()]);
                $keep[] = (string) $existing->id;

                continue;
            }
            $id = (string) Str::uuid();
            DB::table('user_integrations')->insert([
                'id' => $id, 'user_id' => $owner, 'provider' => $c['provider'], 'config' => json_encode($config),
                'secret_id' => null, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $keep[] = $id;
        }
        // A connection made here that the origin no longer sends goes.
        $gone = array_values(array_diff($made, $keep));
        if ($gone !== []) {
            DB::table('user_integrations')->whereIn('id', $gone)->where('user_id', $owner)->delete();
        }

        return $keep;
    }

    /**
     * W-1114: stops the ads that run on connections made here, outside the transaction, because it asks the service.
     *
     * @param  list<string>  $made  the ids of the connections
     * @param  list<string>  $stay  the services whose connection stays
     */
    private function stopAds(array $made, string $owner, array $stay = []): void
    {
        if ($made === [] || ! Schema::hasTable('user_integrations')) {
            return;
        }
        foreach (DB::table('user_integrations')->whereIn('id', $made)->where('user_id', $owner)->whereNotIn('provider', $stay)->pluck('id') as $id) {
            \App\Services\Ads\AdCampaigns::accountGoes('connection_id', (string) $id, true);
        }
    }

    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
