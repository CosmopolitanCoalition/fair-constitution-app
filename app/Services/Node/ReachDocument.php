<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\TransportService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0500 - the signed "where to reach me" document of this node.
 *
 * The document says: the name of this box in the community tree, its public addresses, the
 * datastores it offers, and the peers it knows that offer the same. The node signs it with its
 * own node key (InstanceIdentityService). Another node checks the signature with the key it
 * holds for this node. The document holds public facts only. It holds no secret and no person.
 *
 * This class also opens a document that another box served: it checks the signature, the box id
 * and the dates, and it keeps only the fields it knows.
 */
class ReachDocument
{
    public const WELL_KNOWN_PATH = '/.well-known/cga-reach';

    public const PROTOCOL = 'cga-reach';

    public const VERSION = 1;

    /** The most places one name can hold, counted in labels. */
    public const MAX_LABELS = 12;

    /** The most peers one document lists, and the most this node reads from a document. */
    private const MAX_PEERS = 64;

    /** The largest signed text this node accepts from another box, in bytes. */
    private const MAX_BYTES = 262144;

    /** The cache key of the signed document this node serves. */
    public const ENVELOPE_CACHE_KEY = 'reach.envelope.v1';

    /** A document dated this many seconds ahead of this node's clock is refused. */
    private const CLOCK_SLACK_SECONDS = 300;

    public function __construct(
        private readonly InstanceIdentityService $identity,
        private readonly NodeKits $kits,
    ) {}

    /**
     * A tree name in its stored form: lower case, labels joined by dots, read from the right.
     * Returns null when the text is empty or is not a valid name.
     */
    public static function normalizeName(?string $name): ?string
    {
        $name = strtolower(trim((string) $name, " \t\n\r\0\x0B."));
        if ($name === '' || strlen($name) > 255) {
            return null;
        }
        $labels = explode('.', $name);
        if (count($labels) > self::MAX_LABELS) {
            return null;
        }
        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                return null;
            }
        }

        return $name;
    }

    /** The id of this node, or an empty text when the node has no key yet and cannot make one. */
    public function serverId(): string
    {
        try {
            return $this->identity->serverId();
        } catch (\Throwable) {
            return '';
        }
    }

    /** The name of this box in the tree, or null when the operator has not set one. */
    public function treeName(): ?string
    {
        try {
            $row = DB::table('instance_settings')->whereNull('deleted_at')->first();
        } catch (\Throwable) {
            return null;
        }

        return self::normalizeName($row->tree_name ?? null);
    }

    /** Saves the name of this box in the tree. An empty text clears it. Returns the saved name. */
    public function setTreeName(?string $name, ?string $actorId = null): ?string
    {
        $clean = self::normalizeName($name);
        if ($clean === null && trim((string) $name) !== '') {
            throw new InvalidArgumentException(__('Use letters, numbers and hyphens, with a dot between places.'));
        }

        $before = $this->treeName();
        // The identity service makes the settings row when the node has none yet.
        $this->identity->ensureIdentity();
        DB::table('instance_settings')->whereNull('deleted_at')->update(['tree_name' => $clean, 'updated_at' => now()]);
        $this->forgetEnvelope();

        try {
            app(\App\Services\AuditService::class)->append(
                'operator',
                'node_tree_name.changed',
                ['before' => $before, 'after' => $clean],
                'instance_settings',
                $actorId,
            );
        } catch (\Throwable) {
            // The name is saved. A missing audit sink is not fatal on a fixture connection.
        }

        return $clean;
    }

    /**
     * The datastores this node offers. The capability map (NodeCapability) is the one owner of
     * that answer: the built stores of the kits that are on.
     *
     * @return list<string>
     */
    public function datastores(): array
    {
        return NodeCapability::storesServedBy($this->kits);
    }

    /**
     * The public addresses of this node: its registered transports, or its one public URL.
     *
     * @return list<array{transport: string, url: string}>
     */
    public function addresses(): array
    {
        $out = [];
        try {
            $out = app(TransportService::class)->selfEndpoints();
        } catch (\Throwable) {
            // A node with no transport table yet falls back to its one public URL.
        }
        // W-0613 (first-run-links): the outside address saved on the reach page is given first.
        // A transport row with the same address is not repeated.
        $saved = SelfAddress::saved();
        if ($saved !== null) {
            $out = array_values(array_filter($out, fn ($a) => ! is_array($a) || rtrim((string) ($a['url'] ?? ''), '/') !== $saved));
            array_unshift($out, ['transport' => 'https', 'url' => $saved]);
        }
        // W-0499: a box behind a router that uses a relay is reached at its public name. The
        // relaying box carries that name and passes the TLS stream to this box unopened.
        $relayed = $this->relayedUrl();
        if ($relayed !== null && ! in_array($relayed, array_map(fn ($a) => is_array($a) ? rtrim((string) ($a['url'] ?? ''), '/') : '', $out), true)) {
            array_unshift($out, ['transport' => 'https', 'url' => $relayed]);
        }
        $selfUrl = (string) SelfAddress::url();
        if ($out === [] && $selfUrl !== '') {
            $out = [['transport' => 'https', 'url' => $selfUrl]];
        }

        return $this->cleanAddresses($out);
    }

    /**
     * The document of this node, not yet signed.
     *
     * @return array<string, mixed>
     */
    public function self(): array
    {
        $name = $this->treeName();
        $stores = $this->datastores();
        $now = now()->timestamp;
        $ttl = max(60, (int) config('cga.reach.document_ttl_seconds', 86400));

        $document = [
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => $this->identity->serverId(),
            'public_key' => $this->identity->publicKey(),
            'name' => $name,
            'addresses' => $this->addresses(),
            'datastores' => $stores,
            'peers' => $this->peersOfferingTheSame($name, $stores),
            'issued_at' => $now,
            'expires_at' => $now + $ttl,
        ];
        // Lane atlas-boot (W-0693): a node its operator listed on the Atlas carries its coarse map point.
        $mapPoint = app(\App\Services\Atlas\AtlasPoints::class)->ownNodePoint();
        if ($mapPoint !== null) {
            $document['map_point'] = $mapPoint;
        }
        // W-1116: how this node shows on the map, only when its operator opened that to everybody.
        $mapEntry = rescue(fn () => app(\App\Services\Atlas\MapChoices::class)
            ->entry(\App\Services\Atlas\MapViewer::stranger(), 'node', \App\Services\Atlas\MapChoices::SELF), null, false);
        if ($mapEntry !== null) {
            $document['map_entry'] = $mapEntry;
        }
        // W-0501: the own mail domains of this box, each with its proof (MailDomainClaims). A box with none says nothing.
        $domains = rescue(fn () => app(\App\Services\NodeMail\MailDomainClaims::class)->mine((string) $document['server_id']), [], false);
        if ($domains !== []) {
            $document['mail_domains'] = $domains;
        }

        return $document;
    }

    /**
     * The signed document as this node serves it. `payload` is the exact text that was signed.
     *
     * @return array{protocol: string, version: int, server_id: string, payload: string, signature: string}
     */
    public function envelope(): array
    {
        $document = $this->self();
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => (string) $document['server_id'],
            'payload' => $payload,
            'signature' => $this->identity->sign($payload),
        ];
    }

    /**
     * The signed document, kept until one of its inputs changes.
     *
     * The inputs are the settings row of this node (name, key, kits), the peer rows, the transport
     * rows of this node and two configuration values. One small stamp is read from them on each
     * call. The kept document is served while the stamp is the same and the document is younger
     * than `cga.reach.envelope_cache_seconds`. That limit also bounds a change this stamp cannot
     * see. The limit is never longer than half the life of the document, so a served document is
     * never close to its end date.
     *
     * @return array{protocol: string, version: int, server_id: string, payload: string, signature: string}
     */
    public function cachedEnvelope(): array
    {
        $ttl = max(60, (int) config('cga.reach.document_ttl_seconds', 86400));
        $life = max(1, min((int) config('cga.reach.envelope_cache_seconds', 300), intdiv($ttl, 2)));

        $kept = Cache::get(self::ENVELOPE_CACHE_KEY);
        if (is_array($kept) && is_array($kept['envelope'] ?? null)
            && now()->timestamp - (int) ($kept['made_at'] ?? 0) < $life
            && ($kept['stamp'] ?? null) === $this->inputStamp()) {
            return $kept['envelope'];
        }

        $envelope = $this->envelope();
        // The stamp is read after the document is made. Making the first document can create the
        // node key, and that changes the settings row.
        Cache::put(self::ENVELOPE_CACHE_KEY, ['stamp' => $this->inputStamp(), 'made_at' => now()->timestamp, 'envelope' => $envelope], $life);

        return $envelope;
    }

    /** Drops the kept document. Called when this class changes one of its inputs. */
    public function forgetEnvelope(): void
    {
        Cache::forget(self::ENVELOPE_CACHE_KEY);
    }

    /**
     * A short text that changes when an input of the document changes. It reads one settings row
     * and one count with the newest change time from each of two small tables.
     */
    private function inputStamp(): string
    {
        $parts = [
            // W-0613 (first-run-links): the stated address, so a new saved address makes a new document.
            (string) SelfAddress::url(),
            (string) config('cga.reach.document_ttl_seconds', 86400),
        ];
        try {
            $row = (array) DB::table('instance_settings')->whereNull('deleted_at')->first();
            // The stored node key is not an input of the stamp text. The public key is.
            unset($row['private_key_encrypted']);
            $parts[] = json_encode($row);
            $serverId = (string) ($row['server_id'] ?? '');
        } catch (\Throwable) {
            $parts[] = 'no-settings';
            $serverId = '';
        }
        try {
            $peers = DB::table('federation_peers')->selectRaw('count(*) as n, max(updated_at) as newest')->first();
            $parts[] = ($peers->n ?? 0).'|'.($peers->newest ?? '');
        } catch (\Throwable) {
            $parts[] = 'no-peers';
        }
        try {
            // The id column is a uuid. An empty text is not asked for: PostgreSQL refuses it.
            if ($serverId === '') {
                throw new \RuntimeException('no server id');
            }
            $transports = DB::table('federation_transports')->where('server_id', $serverId)
                ->selectRaw('count(*) as n, max(updated_at) as newest')->first();
            $parts[] = ($transports->n ?? 0).'|'.($transports->newest ?? '');
        } catch (\Throwable) {
            $parts[] = 'no-transports';
        }

        return sha1(implode("\n", $parts));
    }

    /**
     * Opens a document another box served. The signature is checked with the key this node holds
     * for that box. A document that fails a check is refused and `reason` names the check.
     *
     * @return array{document: array<string, mixed>|null, reason: string|null}
     */
    public function open(mixed $envelope, string $expectedServerId, string $publicKey): array
    {
        $no = fn (string $reason): array => ['document' => null, 'reason' => $reason];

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
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== self::PROTOCOL || (int) ($doc['version'] ?? 0) !== self::VERSION) {
            return $no('malformed');
        }
        if ($expectedServerId === '' || (string) ($doc['server_id'] ?? '') !== $expectedServerId) {
            return $no('wrong_box');
        }

        $now = now()->timestamp;
        if ((int) ($doc['expires_at'] ?? 0) <= $now) {
            return $no('expired');
        }
        if ((int) ($doc['issued_at'] ?? 0) > $now + self::CLOCK_SLACK_SECONDS) {
            return $no('not_yet_valid');
        }

        $opened = [
            'server_id' => $expectedServerId,
            'name' => self::normalizeName(is_string($doc['name'] ?? null) ? $doc['name'] : null),
            'addresses' => $this->cleanAddresses($doc['addresses'] ?? []),
            'datastores' => $this->cleanStores($doc['datastores'] ?? []),
            'peers' => $this->cleanPeers($doc['peers'] ?? []),
            'issued_at' => (int) ($doc['issued_at'] ?? 0),
            'expires_at' => (int) $doc['expires_at'],
        ];
        // Lane atlas-boot (W-0693): keep a listed node's map point only when it is two numbers in range.
        $mapPoint = \App\Services\Atlas\AtlasPoints::cleanPoint($doc['map_point'] ?? null);
        if ($mapPoint !== null) {
            $opened['map_point'] = $mapPoint;
        }
        $mapEntry = \App\Services\Atlas\MapEntryClean::entry($doc['map_entry'] ?? null, \App\Services\Atlas\MapEntryClean::hosts($opened['addresses']));
        if ($mapEntry !== null && $mapEntry['type'] === 'node') {
            $opened['map_entry'] = $mapEntry;
        }
        $domains = \App\Services\NodeMail\MailDomainClaims::clean($doc['mail_domains'] ?? null);
        if ($domains !== []) {
            $opened['mail_domains'] = $domains;
        }

        return ['document' => $opened, 'reason' => null];
    }

    /**
     * Every peer row of this node, keyed by box id. The resolver reads keys and trust from here.
     * The peer table holds boxes, not people, so it is small. The read is capped all the same.
     *
     * @return array<string, array{server_id: string, public_key: string, url: string, trusted: bool, name: string|null, datastores: list<string>, addresses: list<array{transport: string, url: string}>}>
     */
    public function pinnedPeers(): array
    {
        $out = [];
        try {
            $peers = FederationPeer::query()->orderBy('created_at')->limit(500)->get();
        } catch (\Throwable) {
            return [];
        }
        foreach ($peers as $peer) {
            $id = (string) $peer->server_id;
            if ($id === '') {
                continue;
            }
            $reach = (array) (($peer->metadata ?? [])['reach'] ?? []);
            $out[$id] = [
                'server_id' => $id,
                'public_key' => (string) $peer->public_key,
                'url' => (string) $peer->url,
                'trusted' => $peer->isTrusted() && (string) $peer->public_key !== '',
                'name' => self::normalizeName(is_string($reach['name'] ?? null) ? $reach['name'] : null),
                'datastores' => $this->cleanStores($reach['datastores'] ?? []),
                'addresses' => $this->cleanAddresses($reach['addresses'] ?? []),
            ];
        }

        return $out;
    }

    /**
     * Keeps what a peer's checked document said, on the peer row. The next document of this node
     * can then list that peer, and the next lookup knows where the peer sits in the tree.
     *
     * @param  array<string, mixed>  $document  a document returned by open()
     */
    public function remember(string $serverId, array $document): void
    {
        try {
            $peer = FederationPeer::query()->where('server_id', $serverId)->first();
            if ($peer === null) {
                return;
            }
            $metadata = (array) ($peer->metadata ?? []);
            $metadata['reach'] = [
                'name' => $document['name'] ?? null,
                'datastores' => $document['datastores'] ?? [],
                'addresses' => $document['addresses'] ?? [],
                'read_at' => now()->toIso8601String(),
                'issued_at' => (int) ($document['issued_at'] ?? 0),
                // Lane atlas-boot (W-0693): the peer's Atlas point, null when it did not list itself.
                'map_point' => \App\Services\Atlas\AtlasPoints::cleanPoint($document['map_point'] ?? null),
            ];
            // W-1116: the map entry the peer opened to everybody. It ends on its own when no newer document comes.
            if (is_array($document['map_entry'] ?? null)) {
                $metadata['reach']['map_entry'] = $document['map_entry'] + ['until' => (int) ($document['issued_at'] ?? 0) + \App\Services\Atlas\MapExchange::LIFE_DAYS * 86400];
            }
            // W-0501: the mail domains the peer lists. The proof of each is checked when the domain is used.
            $domains = \App\Services\NodeMail\MailDomainClaims::clean($document['mail_domains'] ?? null);
            if ($domains !== []) {
                $metadata['reach']['mail_domains'] = $domains;
            }
            // W-0613 (first-run-links): the checked document names the address the peer answers
            // at now. The next delivery to the peer goes there. A document made before the one
            // this node already kept does not move the address back.
            $keptIssuedAt = (int) (((array) (((array) ($peer->metadata ?? []))['reach'] ?? []))['issued_at'] ?? 0);
            $older = (int) ($document['issued_at'] ?? 0) < $keptIssuedAt;
            if ($older) {
                $metadata['reach']['issued_at'] = $keptIssuedAt;
            }
            $moved = $older ? null : $this->followAddress($peer, (array) ($document['addresses'] ?? []));
            if ($moved !== null) {
                $metadata['reach']['moved_from'] = $moved;
                $metadata['reach']['moved_at'] = now()->toIso8601String();
            }
            $peer->metadata = $metadata;
            $peer->save();
            $this->forgetEnvelope();
        } catch (\Throwable) {
            // The lookup still answers when the note cannot be saved.
        }
    }

    /**
     * W-0613 (first-run-links). Sets the stored address of a peer to the first web address its
     * checked document gave, when that differs and SelfAddress::mayMove allows it. The https
     * transport row this node learned for the peer follows too. The caller saves the peer row.
     * Returns the old address when the address moved, else null.
     *
     * @param  list<array{transport: string, url: string}>  $addresses
     */
    private function followAddress(FederationPeer $peer, array $addresses): ?string
    {
        $next = SelfAddress::firstWebAddress($this->cleanAddresses($addresses));
        $current = rtrim(trim((string) $peer->url), '/');
        if ($next === null || $next === $current || ! SelfAddress::mayMove($current, $next)) {
            return null;
        }
        $peer->url = $next;
        try {
            if (Schema::hasTable('federation_transports')) {
                DB::table('federation_transports')
                    ->where('server_id', (string) $peer->server_id)
                    ->where('transport', 'https')
                    ->where('is_self', false)
                    ->update(['address' => $next, 'updated_at' => now()]);
            }
        } catch (\Throwable) {
            // The peer row carries the new address. The ladder also reads it from there.
        }

        return $current;
    }

    /** Is the first name the same place as the second, or a place above it in the tree? */
    public static function onChain(string $name, string $chain): bool
    {
        return $name === $chain || str_ends_with($chain, '.'.$name);
    }

    /**
     * The trusted peers this node lists in its document: a peer that offers one of the same
     * datastores, or a peer that sits above, below or beside this box in the tree.
     *
     * @param  list<string>  $stores
     * @return list<array<string, mixed>>
     */
    private function peersOfferingTheSame(?string $name, array $stores): array
    {
        $out = [];
        foreach ($this->pinnedPeers() as $peer) {
            if (! $peer['trusted'] || $peer['name'] === null) {
                continue;
            }
            $shared = array_values(array_intersect($stores, $peer['datastores']));
            $related = $name !== null && (self::onChain($peer['name'], $name) || self::onChain($name, $peer['name']));
            if ($shared === [] && ! $related) {
                continue;
            }
            $addresses = $peer['addresses'];
            if ($addresses === [] && $peer['url'] !== '') {
                $addresses = $this->cleanAddresses([['transport' => 'https', 'url' => $peer['url']]]);
            }
            $out[] = [
                'server_id' => $peer['server_id'],
                'name' => $peer['name'],
                'public_key' => $peer['public_key'],
                'addresses' => $addresses,
                'datastores' => $peer['datastores'],
            ];
            if (count($out) >= self::MAX_PEERS) {
                break;
            }
        }

        return $out;
    }

    /** The public name of this box when it is reached through a relay, as a URL. Null when it uses no relay. */
    private function relayedUrl(): ?string
    {
        try {
            if (! Schema::hasTable('node_relays') || ! DB::table('node_relays')->where('role', 'client')->where('status', 'active')->exists()) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $name = $this->treeName();
        $roots = (array) config('cga.reach.mesh_roots', []);
        $root = isset($roots[0]) && is_string($roots[0]) ? self::normalizeName($roots[0]) : null;
        if ($name === null || $root === null) {
            return null;
        }

        return 'https://'.($name === $root || str_ends_with($name, '.'.$root) ? $name : $name.'.'.$root);
    }

    /** @return list<array{transport: string, url: string}> */
    private function cleanAddresses(mixed $addresses): array
    {
        $out = [];
        foreach (is_array($addresses) ? $addresses : [] as $address) {
            $transport = is_array($address) && is_string($address['transport'] ?? null) ? $address['transport'] : '';
            $url = is_array($address) && is_string($address['url'] ?? null) ? rtrim(trim($address['url']), '/') : '';
            if ($transport === '' || $url === '' || strlen($transport) > 32 || strlen($url) > 500) {
                continue;
            }
            $out[] = ['transport' => $transport, 'url' => $url];
            if (count($out) >= 8) {
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function cleanStores(mixed $stores): array
    {
        $out = [];
        foreach (is_array($stores) ? $stores : [] as $store) {
            if (is_string($store) && preg_match('/^[a-z0-9_]{1,40}$/', $store) === 1 && ! in_array($store, $out, true)) {
                $out[] = $store;
            }
            if (count($out) >= 64) {
                break;
            }
        }

        return $out;
    }

    /** @return list<array{server_id: string, name: string, public_key: string, addresses: list<array{transport: string, url: string}>, datastores: list<string>}> */
    private function cleanPeers(mixed $peers): array
    {
        $out = [];
        foreach (is_array($peers) ? $peers : [] as $peer) {
            if (! is_array($peer)) {
                continue;
            }
            $id = is_string($peer['server_id'] ?? null) ? strtolower($peer['server_id']) : '';
            $name = self::normalizeName(is_string($peer['name'] ?? null) ? $peer['name'] : null);
            $key = is_string($peer['public_key'] ?? null) ? $peer['public_key'] : '';
            if (! Str::isUuid($id) || $name === null || $key === '' || strlen($key) > 100) {
                continue;
            }
            $out[] = [
                'server_id' => $id,
                'name' => $name,
                'public_key' => $key,
                'addresses' => $this->cleanAddresses($peer['addresses'] ?? []),
                'datastores' => $this->cleanStores($peer['datastores'] ?? []),
            ];
            if (count($out) >= self::MAX_PEERS) {
                break;
            }
        }

        return $out;
    }
}
