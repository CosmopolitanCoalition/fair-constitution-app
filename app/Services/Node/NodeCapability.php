<?php

namespace App\Services\Node;

use App\Models\User;
use App\Services\Links\JoinLinks;
use App\Support\NodeCatalog;
use Illuminate\Support\Facades\Cache;

/**
 * W-0550 - the one class that answers "what runs here and what comes from another node".
 *
 * For each datastore and each feature the answer is one of three states:
 *
 *   here    this node serves it. The local answer always wins.
 *   linked  this node does not serve it, and a node the person is linked to serves it.
 *   none    no node the person can use serves it.
 *
 * "This node serves it" means the store is built and its kit is on (NodeKits). "A linked node
 * serves it" needs three facts: the person holds an active link with that node (JoinLinks), this
 * node trusts that node, and the checked reach document of that node lists the store
 * (ReachDocument). A store that is not public also needs a link that allows the datastore scope.
 *
 * This class only answers where a thing is served. It moves no data. A page reads from a linked
 * node through RemoteRead.
 */
class NodeCapability
{
    public const HERE = 'here';

    public const LINKED = 'linked';

    public const NONE = 'none';

    /**
     * The features this map answers for. `store` is the datastore the feature reads. `read` is
     * the kind of read RemoteRead can make for it on a linked node, or null when this node has
     * no remote read for the feature yet.
     */
    public const FEATURES = [
        ['id' => 'community_list', 'store' => 'community_record', 'read' => 'communities'],
        ['id' => 'community_summary', 'store' => 'community_record', 'read' => 'community_summary'],
        ['id' => 'civic_pages', 'store' => 'community_record', 'read' => null],
        ['id' => 'organization_pages', 'store' => 'organization_records', 'read' => null],
        ['id' => 'household_pages', 'store' => 'household_notes', 'read' => null],
    ];

    /** The most linked nodes one answer lists. */
    public const MAX_NODES = 8;

    /** After a peer's document could not be read, this node waits this long before it asks again. */
    private const REACH_RETRY_SECONDS = 600;

    /** The linked nodes already read by this object, keyed by person. One request reads them once. */
    private array $linked = [];

    public function __construct(private readonly NodeKits $kits) {}

    /**
     * The datastores a node with these kits serves: the built stores of the kits that are on.
     * The reach document publishes this list.
     *
     * @return list<string>
     */
    public static function storesServedBy(NodeKits $kits): array
    {
        $out = [];
        foreach (NodeCatalog::datastores() as $store) {
            if (in_array($store['status'], ['built', 'partial'], true) && $kits->storeOn($store['id'])) {
                $out[] = (string) $store['id'];
            }
        }

        return $out;
    }

    /** @return list<string> the datastores this node serves */
    public function servedStores(): array
    {
        return self::storesServedBy($this->kits);
    }

    /** Does this node serve this datastore? */
    public function servedHere(string $store): bool
    {
        return in_array($store, $this->servedStores(), true);
    }

    /**
     * The nodes this person is linked to that this node trusts, oldest link first. `stores` is
     * what the node's checked reach document lists. With $refresh, a node whose document this
     * node has not read yet is asked once, with a short time limit.
     *
     * @return list<array{server_id: string, name: string, kinds: list<string>, scopes: list<string>, stores: list<string>}>
     */
    public function linkedNodes(?User $by, bool $refresh = false): array
    {
        if ($by === null) {
            return [];
        }
        $me = (string) $by->id;
        if (! $refresh && isset($this->linked[$me])) {
            return $this->linked[$me];
        }

        return $this->linked[$me] = $this->readLinkedNodes($by, $refresh);
    }

    /** @return list<array{server_id: string, name: string, kinds: list<string>, scopes: list<string>, stores: list<string>}> */
    private function readLinkedNodes(User $by, bool $refresh): array
    {
        try {
            $links = app(JoinLinks::class)->nodeLinks($by);
        } catch (\Throwable) {
            return [];
        }
        if ($links === []) {
            return [];
        }

        $reach = app(ReachDocument::class);
        $peers = $reach->pinnedPeers();
        $asked = false;
        if ($refresh) {
            foreach ($links as $link) {
                $peer = $peers[$link['server_id']] ?? null;
                if ($peer !== null && $peer['trusted'] && $peer['datastores'] === [] && $this->askReach($link['server_id'])) {
                    $asked = true;
                }
            }
        }
        if ($asked) {
            $peers = $reach->pinnedPeers();
        }

        $out = [];
        foreach ($links as $link) {
            $id = $link['server_id'];
            $peer = $peers[$id] ?? null;
            if ($peer === null || ! $peer['trusted']) {
                continue;
            }
            if (! isset($out[$id])) {
                if (count($out) >= self::MAX_NODES) {
                    continue;
                }
                $out[$id] = [
                    'server_id' => $id,
                    // The name the Sharing page shows for the link comes first, then the tree name.
                    'name' => $link['node'] !== '' ? $link['node'] : ($peer['name'] ?? $id),
                    'kinds' => [],
                    'scopes' => [],
                    'stores' => $peer['datastores'],
                ];
            }
            if (! in_array($link['kind'], $out[$id]['kinds'], true)) {
                $out[$id]['kinds'][] = $link['kind'];
            }
            $out[$id]['scopes'] = array_values(array_unique(array_merge($out[$id]['scopes'], $link['scopes'])));
        }

        return array_values($out);
    }

    /**
     * The linked nodes that serve this datastore for this person.
     *
     * @return list<array{server_id: string, name: string}>
     */
    public function nodesServing(string $store, ?User $by, bool $refresh = false): array
    {
        $entry = self::catalogEntry($store);
        if ($entry === null) {
            return [];
        }
        $public = ($entry['audience'] ?? null) === 'public';
        $out = [];
        foreach ($this->linkedNodes($by, $refresh) as $node) {
            if (in_array($store, $node['stores'], true) && ($public || in_array('datastore', $node['scopes'], true))) {
                $out[] = ['server_id' => $node['server_id'], 'name' => $node['name']];
            }
        }

        return $out;
    }

    /**
     * Where one datastore is served for this person. `why` is set when the state is "none":
     * `unknown` (no such store), `not_built` (no node can serve it yet), `kit_off` (the kit of
     * the store is off on this node) or `no_node` (no linked node serves it).
     *
     * @return array{state: string, nodes: list<array{server_id: string, name: string}>, why: string|null}
     */
    public function store(string $store, ?User $by, bool $refresh = false): array
    {
        $entry = self::catalogEntry($store);
        if ($entry === null) {
            return ['state' => self::NONE, 'nodes' => [], 'why' => 'unknown'];
        }
        if ($this->servedHere($store)) {
            return ['state' => self::HERE, 'nodes' => [], 'why' => null];
        }
        $nodes = $this->nodesServing($store, $by, $refresh);
        if ($nodes !== []) {
            return ['state' => self::LINKED, 'nodes' => $nodes, 'why' => null];
        }
        if (! in_array($entry['status'], ['built', 'partial'], true)) {
            return ['state' => self::NONE, 'nodes' => [], 'why' => 'not_built'];
        }

        return ['state' => self::NONE, 'nodes' => [], 'why' => $this->kits->storeOn($store) ? 'no_node' : 'kit_off'];
    }

    /**
     * Where one feature is served for this person. `readable` says this node can show it now:
     * it is served here, or it is served by a linked node and RemoteRead has a read for it.
     *
     * @return array{state: string, nodes: list<array{server_id: string, name: string}>, why: string|null, read: string|null, readable: bool}
     */
    public function feature(string $feature, ?User $by, bool $refresh = false): array
    {
        foreach (self::FEATURES as $row) {
            if ($row['id'] === $feature) {
                $answer = $this->store($row['store'], $by, $refresh);
                $answer['read'] = $row['read'];
                $answer['readable'] = $answer['state'] === self::HERE || ($answer['state'] === self::LINKED && $row['read'] !== null);

                return $answer;
            }
        }

        return ['state' => self::NONE, 'nodes' => [], 'why' => 'unknown', 'read' => null, 'readable' => false];
    }

    /**
     * The whole map for the "What runs where" page: this node, the linked nodes, every
     * datastore and every feature.
     *
     * @return array<string, mixed>
     */
    public function map(?User $by, bool $refresh = false): array
    {
        // The linked nodes are read once here. The second read below reuses what the first kept.
        $nodes = $this->linkedNodes($by, $refresh);

        $stores = [];
        foreach (NodeCatalog::datastores() as $entry) {
            $answer = $this->store((string) $entry['id'], $by);
            $stores[] = [
                'id' => (string) $entry['id'],
                'name' => (string) $entry['name'],
                'kit' => NodeKits::kitForStore((string) $entry['id']),
                'state' => $answer['state'],
                'nodes' => $answer['nodes'],
                'why' => $answer['why'],
            ];
        }

        $features = [];
        foreach (self::FEATURES as $row) {
            $answer = $this->feature($row['id'], $by);
            $features[] = [
                'id' => $row['id'],
                'store' => $row['store'],
                'kit' => NodeKits::kitForStore($row['store']),
                'state' => $answer['state'],
                'nodes' => $answer['nodes'],
                'why' => $answer['why'],
                'readable' => $answer['readable'],
            ];
        }

        $reach = app(ReachDocument::class);

        return [
            'this_node' => ['server_id' => $reach->serverId(), 'name' => $reach->treeName()],
            'nodes' => array_map(fn (array $n) => [
                'server_id' => $n['server_id'], 'name' => $n['name'], 'kinds' => $n['kinds'],
                'stores' => $n['stores'], 'known' => $n['stores'] !== [],
            ], $nodes),
            'stores' => $stores,
            'features' => $features,
        ];
    }

    /** @return array<string, mixed>|null the catalog row of one datastore */
    private static function catalogEntry(string $store): ?array
    {
        foreach (NodeCatalog::datastores() as $entry) {
            if ($entry['id'] === $store) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Asks one trusted peer for its reach document, at most once per waiting period. Returns
     * true when the document was read and kept.
     */
    private function askReach(string $serverId): bool
    {
        try {
            if (! Cache::add('node-capability:reach-asked:'.$serverId, 1, self::REACH_RETRY_SECONDS)) {
                return false;
            }

            return app(BoxResolver::class)->refreshPeer($serverId);
        } catch (\Throwable) {
            return false;
        }
    }
}
