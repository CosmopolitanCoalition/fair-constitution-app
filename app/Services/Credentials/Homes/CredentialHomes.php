<?php

namespace App\Services\Credentials\Homes;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Credentials\CredentialAccess;
use App\Services\Integrations\Integrations;
use App\Services\Integrations\OAuthAccounts;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane credential-homes (W-0681). Homes for a person's credentials, on the node that keeps them (the origin).
 *
 * A connection belongs to the account, not to the box. The owner chooses linked nodes as homes for
 * their credentials. A home is one of the owner's own accounts on another node: an active person
 * link between the owner here and the same account there. Each home is added by a confirmed act
 * (the password, and the second factor when it is on), checked by the controller.
 *
 * For a home this node wraps the owner key for THAT node's public key (a sealed box only its
 * private key opens) and sends it with the sealed credentials the owner selected: all, or the ones
 * of chosen connections. A node that was not chosen receives nothing.
 *
 * One node renews each credential: this node, or a home the owner names. A home that renews sends
 * the new sealed token here ("refreshed"), and this node passes it to the other homes. A home that
 * does not renew asks this node ("pull"). This node asks the named home when its own copy is stale.
 *
 * Removing a home tells the node to delete the owner key and the copies. The node answers what it
 * deleted. When the node does not answer, the page says that a copy may still be there. A home
 * whose link ended, or whose node is no longer trusted, is removed here at once.
 *
 * Uses of a copy on a home are reported here ("use") and written to the owner's use log.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class CredentialHomes
{
    public const TABLE = 'credential_homes';

    private const LIST_LIMIT = 50;

    /** The most homes one person keeps. */
    private const MAX_HOMES = 20;

    /** The most characters of the saved settings of one connection that travel. */
    private const MAX_CONFIG = 20000;

    public function __construct(
        private readonly HomeWire $wire,
        private readonly CredentialAccess $access,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable('credential_home_sent') && Schema::hasTable('credential_authorities')
                && Schema::hasTable('credential_home_messages') && Schema::hasTable('peer_links') && Schema::hasTable('user_secrets');
        } catch (\Throwable) {
            return false;
        }
    }

    // ── What the page shows ──────────────────────────────────────────────────────────────────

    /** The owner's homes, the linked nodes that can become one, the connections and who renews each credential. */
    public function view(User $by): array
    {
        $out = ['ready' => $this->ready(), 'homes' => [], 'choices' => [], 'connections' => [], 'credentials' => []];
        if (! $out['ready']) {
            return $out;
        }
        $me = (string) $by->id;
        $this->dropUnlinked($me);
        $homes = DB::table(self::TABLE)->where('owner_user_id', $me)->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $out['homes'] = $homes->map(fn ($h) => [
            'id' => (string) $h->id, 'node' => (string) ($h->peer_name ?: $h->peer_server_id), 'server_id' => (string) $h->peer_server_id,
            'status' => (string) $h->status, 'selection' => (string) $h->selection, 'connections' => $this->listOf($h->connections),
            'held' => (int) $h->held_count, 'waiting' => $h->owed !== null, 'removal' => $h->removal,
            // A copy may still be on the other node: it did not answer the removal, or the link ended first.
            'may_remain' => in_array($h->removal, ['unconfirmed', 'unlinked'], true),
            'problem' => $h->last_problem, 'confirmed_at' => HomeWire::iso($h->confirmed_at), 'removed_at' => HomeWire::iso($h->removed_at),
        ])->values()->all();

        $taken = $homes->whereIn('status', ['active', 'refused'])->pluck('peer_server_id')->map(fn ($v) => strtolower((string) $v))->all();
        foreach ($this->personLinks($me) as $link) {
            $server = strtolower((string) $link->peer_server_id);
            if (in_array($server, $taken, true) || $this->wire->trustedPeer($server) === null) {
                continue;
            }
            $out['choices'][] = ['link_id' => (string) $link->id, 'server_id' => $server, 'node' => (string) ($link->peer_name ?: $server)];
            $taken[] = $server;
        }

        $out['connections'] = DB::table('user_integrations')->where('user_id', $me)->orderBy('provider')->limit(100)->get(['provider', 'secret_id', 'config'])
            ->filter(fn ($r) => $this->secretIdsOf($r) !== [])
            ->map(fn ($r) => ['key' => (string) $r->provider, 'name' => (string) (Integrations::provider((string) $r->provider)['name'] ?? $r->provider)])
            ->values()->all();

        $active = $homes->where('status', 'active')->mapWithKeys(fn ($h) => [strtolower((string) $h->peer_server_id) => (string) ($h->peer_name ?: $h->peer_server_id)])->all();
        $authorities = DB::table('credential_authorities')->whereIn('credential_id', $this->ownedIds($me))->pluck('server_id', 'credential_id')->all();
        $out['credentials'] = $this->owned($me)->map(fn ($s) => [
            'id' => (string) $s->id, 'name' => (string) $s->name, 'provider' => (string) $s->provider,
            'renewed_by' => isset($authorities[(string) $s->id]) ? strtolower((string) $authorities[(string) $s->id]) : null,
        ])->values()->all();
        $out['renewers'] = collect($active)->map(fn ($name, $server) => ['server_id' => $server, 'node' => $name])->values()->all();

        return $out;
    }

    // ── The owner adds, removes and names the renewing home ──────────────────────────────────

    /**
     * Makes a linked node a home and sends it the sealed credentials. The controller has already
     * asked for the password and the second factor.
     *
     * @param  list<string>  $connections  the connection keys, when $selection is "connections"
     */
    public function add(User $by, string $linkId, string $selection, array $connections): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready to keep homes for credentials yet.');
        }
        $me = (string) $by->id;
        $link = Str::isUuid($linkId) ? $this->personLinks($me)->firstWhere('id', $linkId) : null;
        if ($link === null) {
            return __('Choose one of your own accounts on a linked box.');
        }
        $server = strtolower((string) $link->peer_server_id);
        $peer = $this->wire->trustedPeer($server);
        if ($peer === null) {
            return __('This box does not trust that box now. It cannot be a home.');
        }
        if (! in_array($selection, ['all', 'connections'], true)) {
            return __('Choose all credentials, or the connections to send.');
        }
        $keys = array_values(array_unique(array_filter($connections, fn ($k) => is_string($k) && Integrations::validKey($k))));
        if ($selection === 'connections' && $keys === []) {
            return __('Choose at least one connection.');
        }
        if (DB::table(self::TABLE)->where('owner_user_id', $me)->whereIn('status', ['active', 'refused'])->where('peer_server_id', $server)->exists()) {
            return __('That box is already a home for your credentials.');
        }
        if (DB::table(self::TABLE)->where('owner_user_id', $me)->whereIn('status', ['active', 'refused'])->count() >= self::MAX_HOMES) {
            return __('You have the most homes allowed. Remove one first.');
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'owner_user_id' => $me, 'link_id' => (string) $link->id,
            'peer_server_id' => $server, 'peer_name' => mb_substr((string) ($peer->name ?: $link->peer_name ?: $server), 0, 160),
            'selection' => $selection, 'connections' => $selection === 'connections' ? json_encode(array_slice($keys, 0, 100)) : null,
            'status' => 'active', 'owed' => 'store', 'held_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deliver($id);

        return null;
    }

    /**
     * Removes a home. The node is told to delete the owner key and the copies. The answer is
     * returned so the page shows it: confirmed, or unconfirmed when the node did not answer.
     *
     * @return array{0: ?string, 1: ?string} a problem sentence, and the removal result
     */
    public function remove(User $by, string $homeId): array
    {
        $home = $this->ready() && Str::isUuid($homeId) ? DB::table(self::TABLE)->where('id', $homeId)->where('owner_user_id', (string) $by->id)->first() : null;
        if ($home === null) {
            return [__('This home was not found.'), null];
        }
        if ($home->status === 'removed') {
            return [null, (string) $home->removal];
        }
        $this->clearAuthority((string) $by->id, (string) $home->peer_server_id);
        DB::table(self::TABLE)->where('id', $home->id)->update(['status' => 'removing', 'owed' => 'remove', 'updated_at' => now()]);
        $this->deliver((string) $home->id);

        return [null, (string) DB::table(self::TABLE)->where('id', $home->id)->value('removal')];
    }

    /** Names the node that renews one credential: this node (null) or an active home. The homes are told. */
    public function setRenewer(User $by, string $credentialId, ?string $serverId): ?string
    {
        $me = (string) $by->id;
        $credentialId = strtolower($credentialId);
        if (! $this->ready() || ! in_array($credentialId, array_map('strtolower', $this->ownedIds($me)), true)) {
            return __('This credential is not yours.');
        }
        if ($serverId === null || $serverId === '' || strtolower($serverId) === $this->wire->serverId()) {
            DB::table('credential_authorities')->where('credential_id', $credentialId)->delete();
        } else {
            $serverId = strtolower($serverId);
            $home = DB::table(self::TABLE)->where('owner_user_id', $me)->where('status', 'active')->where('peer_server_id', $serverId)->first();
            if ($home === null || ! in_array($credentialId, array_column($this->selected($home)[0], 'id'), true)) {
                return __('Choose a home that holds this credential.');
            }
            $at = now();
            DB::table('credential_authorities')->updateOrInsert(['credential_id' => $credentialId], ['server_id' => $serverId, 'set_by_user_id' => $me, 'updated_at' => $at, 'created_at' => $at]);
        }
        $this->afterChange($credentialId);

        return null;
    }

    // ── Delivery ─────────────────────────────────────────────────────────────────────────────

    /**
     * The scheduled pass: homes whose link ended are removed, changed credentials go to every home,
     * and owed messages are sent again. `credential-homes:sync` calls this.
     */
    public function sync(int $limit = 200): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $this->wire->resetUnreachable();
        $this->dropUnlinked(null);
        $sent = 0;
        foreach (DB::table(self::TABLE)->whereIn('status', ['active', 'removing'])->orderBy('updated_at')->limit($limit)->get() as $home) {
            if ($home->owed === null && $home->status === 'active' && ! $this->changed($home)) {
                continue;
            }
            if ($home->owed === null) {
                DB::table(self::TABLE)->where('id', $home->id)->update(['owed' => 'store', 'updated_at' => now()]);
            }
            $sent += $this->deliver((string) $home->id) ? 1 : 0;
        }

        return $sent;
    }

    /** A credential changed here (a new value, a renewed token, a grant, the renewing node). Every home that holds it is told now. */
    public function afterChange(string $credentialId): void
    {
        try {
            if (! $this->ready() || ! Str::isUuid($credentialId)) {
                return;
            }
            $credentialId = strtolower($credentialId);
            $secret = DB::table('user_secrets')->where('id', $credentialId)->first(['id', 'owner_type', 'owner_id']);
            if ($secret === null || $secret->owner_type !== 'user') {
                return;
            }
            foreach (DB::table(self::TABLE)->where('owner_user_id', (string) $secret->owner_id)->where('status', 'active')->limit(self::MAX_HOMES)->get() as $home) {
                if (in_array($credentialId, array_column($this->selected($home)[0], 'id'), true)) {
                    DB::table(self::TABLE)->where('id', $home->id)->update(['owed' => 'store', 'updated_at' => now()]);
                    $this->deliver((string) $home->id);
                }
            }
        } catch (\Throwable) {
            // The scheduled pass sends it later.
        }
    }

    /** Delivers what one home is owed. True when the other node took it. */
    public function deliver(string $homeId): bool
    {
        $home = DB::table(self::TABLE)->where('id', $homeId)->first();
        if ($home === null || $home->owed === null) {
            return false;
        }
        $server = strtolower((string) $home->peer_server_id);
        if ($home->owed === 'remove') {
            if ($this->wire->trustedPeer($server) === null) {
                $this->closeRemoval($home, 'unlinked');

                return false;
            }
            $answer = $this->wire->tell($server, ['type' => 'remove', 'wire_id' => (string) $home->wire_id]);
            if ($answer !== null && $answer[0] >= 200 && $answer[0] < 300 && ($answer[1]['state'] ?? null) === 'removed') {
                $this->closeRemoval($home, 'confirmed');

                return true;
            }
            DB::table(self::TABLE)->where('id', $home->id)->update(['removal' => 'unconfirmed', 'last_problem' => __('The other box did not confirm that it deleted the copy.'), 'updated_at' => now()]);

            return false;
        }

        $peer = $this->wire->trustedPeer($server);
        $link = DB::table('peer_links')->where('id', $home->link_id)->where('status', 'active')->first();
        if ($peer === null || $link === null) {
            $this->closeRemoval($home, 'unlinked');

            return false;
        }
        [$entries, $connections, $versions] = $this->selected($home);
        try {
            $sealedKey = HomeWire::sealOwnerKey((string) $peer->public_key, CredentialVault::plainOwnerKey('user', (string) $home->owner_user_id), (string) $home->owner_user_id, (string) $home->wire_id);
        } catch (\Throwable) {
            DB::table(self::TABLE)->where('id', $home->id)->update(['last_problem' => __('The key of the other box is not usable.'), 'updated_at' => now()]);

            return false;
        }
        $answer = $this->wire->tell($server, [
            'type' => 'store', 'wire_id' => (string) $home->wire_id, 'link' => (string) $link->wire_id, 'owner' => (string) $home->owner_user_id,
            'sealed_key' => $sealedKey, 'complete' => true, 'entries' => $entries, 'connections' => $connections,
        ]);
        if ($answer === null) {
            DB::table(self::TABLE)->where('id', $home->id)->update(['last_problem' => __('The other box did not answer. It will be tried again.'), 'updated_at' => now()]);

            return false;
        }
        [$status, $body] = $answer;
        $state = is_string($body['state'] ?? null) ? $body['state'] : '';
        if ($status >= 200 && $status < 300 && $state === 'stored') {
            foreach ($versions as $credentialId => $version) {
                $where = ['home_id' => $home->id, 'credential_id' => $credentialId];
                DB::table('credential_home_sent')->where($where)->exists()
                    ? DB::table('credential_home_sent')->where($where)->update(['version' => $version, 'updated_at' => now()])
                    : DB::table('credential_home_sent')->insert($where + ['id' => (string) Str::uuid(), 'version' => $version, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('credential_home_sent')->where('home_id', $home->id)->whereNotIn('credential_id', array_keys($versions) ?: ['00000000-0000-0000-0000-000000000000'])->delete();
            DB::table(self::TABLE)->where('id', $home->id)->where('owed', 'store')->update([
                'owed' => null, 'held_count' => count($entries), 'confirmed_at' => now(), 'last_problem' => null, 'updated_at' => now(),
            ]);

            return true;
        }
        if (in_array($state, ['no_link', 'not_owner', 'removed', 'invalid'], true)) {
            DB::table(self::TABLE)->where('id', $home->id)->update([
                'status' => 'refused', 'owed' => null, 'updated_at' => now(),
                'last_problem' => match ($state) {
                    'no_link', 'not_owner' => __('That box does not hold a link to the same account as yours. Link your own account there first.'),
                    'removed' => __('That box removed this home before. Remove it here and add it again.'),
                    default => __('That box could not read what was sent.'),
                },
            ]);

            return false;
        }
        DB::table(self::TABLE)->where('id', $home->id)->update(['last_problem' => __('The other box did not take the credentials. It will be tried again.'), 'updated_at' => now()]);

        return false;
    }

    // ── Messages from a home ─────────────────────────────────────────────────────────────────

    /** A home asks for the current sealed copy of one credential. This node renews it first when it is the renewing node. */
    public function receivePull(string $server, array $body): array
    {
        $home = $this->homeFor($server, (string) ($body['wire_id'] ?? ''), ['active']);
        $credentialId = strtolower((string) ($body['credential_id'] ?? ''));
        if ($home === null) {
            return [403, ['state' => 'no_home']];
        }
        if (! Str::isUuid($credentialId) || ! in_array($credentialId, array_column($this->selected($home)[0], 'id'), true)) {
            return [404, ['state' => 'not_found']];
        }
        if ($this->authorityOf($credentialId) === null) {
            $this->renewHere((string) $home->owner_user_id, $credentialId);
        }
        $entry = collect($this->selected($home)[0])->firstWhere('id', $credentialId);

        return $entry === null ? [404, ['state' => 'not_found']] : [200, ['state' => 'current', 'entry' => $entry]];
    }

    /** The renewing home sends a renewed token. It replaces the sealed value here and goes to the other homes. */
    public function receiveRefreshed(string $server, array $body): array
    {
        $home = $this->homeFor($server, (string) ($body['wire_id'] ?? ''), ['active']);
        $entry = HomeWire::readEntry($body['entry'] ?? null);
        if ($home === null) {
            return [403, ['state' => 'no_home']];
        }
        if ($entry === null) {
            return [422, ['state' => 'invalid']];
        }
        $secret = DB::table('user_secrets')->where('id', $entry['id'])->where('owner_type', 'user')->where('owner_id', $home->owner_user_id)->first();
        if ($secret === null || ! in_array($entry['id'], array_column($this->selected($home)[0], 'id'), true)) {
            return [404, ['state' => 'not_found']];
        }
        if ($this->authorityOf($entry['id']) !== $server) {
            return [409, ['state' => 'not_renewer']];
        }
        $probe = (object) ['id' => $entry['id'], 'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key']];
        if (CredentialVault::openWithOwnerKey($probe, CredentialVault::plainOwnerKey('user', (string) $home->owner_user_id)) === null) {
            return [422, ['state' => 'invalid']];
        }
        if (HomeWire::millis($secret->updated_at) <= $entry['version']) {
            DB::table('user_secrets')->where('id', $secret->id)->update([
                'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key'], 'expires_at' => $entry['expires_at'], 'updated_at' => now(),
            ]);
            $this->afterChange((string) $secret->id);
        }

        return [200, ['state' => 'updated']];
    }

    /** A home reports uses of the owner's copies. Each line goes to the owner's use log, with the node named. */
    public function receiveUses(string $server, array $body): array
    {
        $home = $this->homeFor($server, (string) ($body['wire_id'] ?? ''), ['active', 'removing', 'removed', 'refused']);
        if ($home === null) {
            return [403, ['state' => 'no_home']];
        }
        $lines = is_array($body['uses'] ?? null) ? array_slice($body['uses'], 0, HomeWire::MAX_USES) : [];
        $ids = array_values(array_unique(array_filter(array_map(fn ($l) => is_array($l) && is_string($l['credential_id'] ?? null) && Str::isUuid($l['credential_id']) ? strtolower($l['credential_id']) : null, $lines))));
        $mine = $ids === [] ? [] : DB::table('user_secrets')->whereIn('id', $ids)->where('owner_type', 'user')->where('owner_id', $home->owner_user_id)->pluck('id')->map(fn ($v) => strtolower((string) $v))->all();
        $node = 'On '.mb_substr((string) ($home->peer_name ?: $server), 0, 100);
        $n = 0;
        foreach ($lines as $l) {
            if (! is_array($l) || ! in_array(strtolower((string) ($l['credential_id'] ?? '')), $mine, true)) {
                continue;
            }
            $actor = is_string($l['actor'] ?? null) && Str::isUuid($l['actor']) ? $l['actor'] : null;
            $outcome = in_array($l['outcome'] ?? null, ['ok', 'refused'], true) ? $l['outcome'] : 'ok';
            DB::table('credential_uses')->insert([
                'id' => (string) Str::uuid(), 'credential_id' => strtolower((string) $l['credential_id']), 'grant_id' => null, 'actor_id' => $actor,
                'use' => mb_substr(is_string($l['use'] ?? null) ? $l['use'] : 'connect', 0, 40), 'outcome' => $outcome,
                'detail' => mb_substr($node, 0, 160), 'created_at' => HomeWire::iso($l['at'] ?? null) ?? now(),
            ]);
            $n++;
        }

        return [200, ['state' => 'recorded', 'count' => $n]];
    }

    // ── The node that renews ─────────────────────────────────────────────────────────────────

    /** The home that renews this credential, or null when this node does. */
    public function authorityOf(string $credentialId): ?string
    {
        if (! $this->ready() || ! Str::isUuid($credentialId)) {
            return null;
        }
        $server = DB::table('credential_authorities')->where('credential_id', $credentialId)->value('server_id');

        return $server !== null ? strtolower((string) $server) : null;
    }

    /**
     * The access token of a stored account whose renewing node is a home. This node asks that home
     * for the current sealed value instead of renewing it here.
     */
    public function accessTokenFromAuthority(object $row, string $userId, string $use): ?string
    {
        $server = $this->authorityOf((string) $row->id);
        $home = $server === null ? null : DB::table(self::TABLE)->where('owner_user_id', (string) $row->owner_id)->where('peer_server_id', $server)->where('status', 'active')->first();
        if ($home === null) {
            return null;
        }
        $answer = $this->wire->tell($server, ['type' => 'ask', 'wire_id' => (string) $home->wire_id, 'credential_id' => (string) $row->id]);
        $entry = $answer !== null && $answer[0] === 200 ? HomeWire::readEntry($answer[1]['entry'] ?? null) : null;
        if ($entry === null || $entry['id'] !== strtolower((string) $row->id)) {
            return null;
        }
        $probe = (object) ['id' => $entry['id'], 'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key']];
        if (CredentialVault::openWithOwnerKey($probe, CredentialVault::plainOwnerKey('user', (string) $row->owner_id)) === null) {
            return null;
        }
        DB::table('user_secrets')->where('id', $row->id)->update([
            'ciphertext' => $entry['ciphertext'], 'wrapped_key' => $entry['wrapped_key'], 'expires_at' => $entry['expires_at'], 'updated_at' => now(),
        ]);
        $fresh = DB::table('user_secrets')->where('id', $row->id)->first();
        $tokens = $fresh ? json_decode((string) $this->access->open($userId, $fresh, $use), true) : null;
        $this->afterChange((string) $row->id);

        return is_array($tokens) && ! empty($tokens['access_token']) && (int) ($tokens['expires_at'] ?? 0) > time() ? (string) $tokens['access_token'] : null;
    }

    /** Renews a stored account here, through the owner's own connection, when it is close to running out. */
    private function renewHere(string $ownerId, string $credentialId): void
    {
        try {
            foreach (DB::table('user_integrations')->where('user_id', $ownerId)->limit(100)->get(['provider', 'config']) as $r) {
                $config = json_decode((string) $r->config, true) ?: [];
                if (strtolower((string) ($config['_token_id'] ?? '')) !== $credentialId) {
                    continue;
                }
                $c = app(Integrations::class)->load($ownerId, (string) $r->provider, 'connect');
                if ($c !== null) {
                    app(OAuthAccounts::class)->accessToken($ownerId, (string) $r->provider, $c['config'], $c['secret'], 'connect');
                }

                return;
            }
        } catch (\Throwable) {
            // The current sealed value is sent as it is.
        }
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The active person links of this person that reach another node: their own account there. */
    private function personLinks(string $me): \Illuminate\Support\Collection
    {
        return DB::table('peer_links')->where('status', 'active')->where('kind', 'person')->whereNotNull('peer_server_id')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('direction', 'outgoing')->where('requester_user_id', $me))
                ->orWhere(fn ($w) => $w->where('direction', 'incoming')->where('target_id', $me)))
            ->orderBy('created_at')->limit(100)->get();
    }

    /**
     * What one home holds now: the sealed entries, the connections, and the version of each entry.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, int>}
     */
    private function selected(object $home): array
    {
        $owner = (string) $home->owner_user_id;
        $integrations = DB::table('user_integrations')->where('user_id', $owner)->orderBy('provider')->limit(100)->get(['provider', 'secret_id', 'config']);
        if ($home->selection === 'connections') {
            $chosen = $this->listOf($home->connections);
            $integrations = $integrations->filter(fn ($r) => in_array((string) $r->provider, $chosen, true))->values();
        }
        $query = DB::table('user_secrets')->where('owner_type', 'user')->where('owner_id', $owner)
            ->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND]);
        if ($home->selection === 'connections') {
            $ids = $integrations->flatMap(fn ($r) => $this->secretIdsOf($r))->unique()->values()->all();
            $query->whereIn('id', $ids ?: ['00000000-0000-0000-0000-000000000000']);
        }
        $secrets = $query->orderBy('name')->limit(HomeWire::MAX_ENTRIES)->get();
        $ids = $secrets->pluck('id')->map(fn ($v) => (string) $v)->all();
        $grants = $ids === [] ? collect() : DB::table('credential_grants')->whereIn('credential_id', $ids)->limit(2000)->get()->groupBy('credential_id');
        $auth = $ids === [] ? collect() : DB::table('credential_authorities')->whereIn('credential_id', $ids)->get()->keyBy('credential_id');

        $entries = [];
        $versions = [];
        foreach ($secrets as $s) {
            $list = ($grants[(string) $s->id] ?? collect())->all();
            $a = $auth[(string) $s->id] ?? null;
            $version = max(HomeWire::millis($s->updated_at), HomeWire::millis($a?->updated_at),
                ...array_map(fn ($g) => HomeWire::millis($g->updated_at), $list ?: [(object) ['updated_at' => null]]));
            $entries[] = HomeWire::entry($s, $list, $a !== null ? strtolower((string) $a->server_id) : null, $version);
            $versions[strtolower((string) $s->id)] = $version;
        }
        $held = array_keys($versions);
        $connections = [];
        foreach ($integrations as $r) {
            $refs = array_map('strtolower', $this->secretIdsOf($r));
            if ($refs === [] || array_diff($refs, $held) !== []) {
                continue;
            }
            $config = json_decode((string) $r->config, true) ?: [];
            unset($config['_held_secret']);
            if (strlen((string) json_encode($config)) > self::MAX_CONFIG) {
                continue;
            }
            $connections[] = ['provider' => (string) $r->provider, 'secret_id' => $r->secret_id !== null ? strtolower((string) $r->secret_id) : null, 'config' => $config];
        }

        return [$entries, $connections, $versions];
    }

    /** True when a credential of this home changed since it was last sent, or one was added or removed. */
    private function changed(object $home): bool
    {
        [, , $versions] = $this->selected($home);
        $sent = DB::table('credential_home_sent')->where('home_id', $home->id)->pluck('version', 'credential_id')
            ->mapWithKeys(fn ($v, $k) => [strtolower((string) $k) => (int) $v])->all();
        ksort($sent);
        ksort($versions);

        return $sent !== $versions;
    }

    /** The credential ids one connection uses: its stored secret, and the stored sign-in of an account. */
    private function secretIdsOf(object $integration): array
    {
        $config = json_decode((string) ($integration->config ?? ''), true) ?: [];
        $ids = [];
        if ($integration->secret_id !== null) {
            $ids[] = (string) $integration->secret_id;
        }
        if (is_string($config['_token_id'] ?? null) && Str::isUuid($config['_token_id'])) {
            $ids[] = $config['_token_id'];
        }

        return $ids;
    }

    private function owned(string $me): \Illuminate\Support\Collection
    {
        return DB::table('user_secrets')->where('owner_type', 'user')->where('owner_id', $me)
            ->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND])
            ->orderBy('name')->limit(HomeWire::MAX_ENTRIES)->get(['id', 'name', 'provider']);
    }

    /** @return list<string> */
    private function ownedIds(string $me): array
    {
        return $this->owned($me)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    /** The home of this node with this wire id, held for the sender, in one of the states. */
    private function homeFor(string $server, string $wireId, array $states): ?object
    {
        if (! $this->ready() || ! Str::isUuid($wireId)) {
            return null;
        }

        return DB::table(self::TABLE)->where('wire_id', strtolower($wireId))->where('peer_server_id', strtolower($server))->whereIn('status', $states)->first();
    }

    /**
     * Homes whose link ended, or whose node is no longer trusted, are removed here at once. The
     * other node is not reached, so the page says a copy may still be there.
     */
    private function dropUnlinked(?string $owner): void
    {
        $homes = DB::table(self::TABLE)->whereIn('status', ['active', 'refused', 'removing'])
            ->when($owner !== null, fn ($q) => $q->where('owner_user_id', $owner))->limit(500)->get();
        foreach ($homes as $home) {
            $linked = DB::table('peer_links')->where('id', $home->link_id)->where('status', 'active')->exists();
            if (! $linked || $this->wire->trustedPeer((string) $home->peer_server_id) === null) {
                $this->closeRemoval($home, $home->status === 'refused' ? 'confirmed' : 'unlinked');
            }
        }
    }

    private function closeRemoval(object $home, string $result): void
    {
        $this->clearAuthority((string) $home->owner_user_id, (string) $home->peer_server_id);
        DB::table(self::TABLE)->where('id', $home->id)->update([
            'status' => 'removed', 'owed' => null, 'removal' => $result, 'removed_at' => now(), 'updated_at' => now(),
            'last_problem' => $result === 'confirmed' ? null : __('The other box could not be told. A copy may still be there.'),
        ]);
        DB::table('credential_home_sent')->where('home_id', $home->id)->delete();
    }

    /** A removed home renews nothing. Its credentials are renewed here again. */
    private function clearAuthority(string $owner, string $server): void
    {
        $ids = $this->ownedIds($owner);
        if ($ids !== []) {
            DB::table('credential_authorities')->whereIn('credential_id', $ids)->where('server_id', strtolower($server))->delete();
        }
    }

    private function listOf(mixed $value): array
    {
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
}
