<?php

namespace App\Services\Node;

use App\Services\Satellite\OwnBox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * W-0500 - finds the boxes for an address text, nearest first.
 *
 * An address is "person@chain". The chain is a list of places read from the right, for example
 * rivers.mecklenburg.nc.usa.earth. A box serves an address when its tree name is the chain, or a
 * place above it in the chain.
 *
 * The lookup starts from the peers this node already holds a key for. It reads their signed
 * "where to reach me" documents, starting at the right end of the chain, and follows the peers
 * those documents list. Every document is checked with a key before it is used: the key this
 * node pinned for the box, or the key a checked document gave for it. The lookup stops at a hop
 * limit and at a time limit. A fetched document is reused from the cache.
 *
 * The answer is advisory. It says where to connect. It gives no right to any data.
 */
class BoxResolver
{
    /** The hop limit never goes above this, whatever the setting says. */
    public const MAX_HOPS = 12;

    /** The most documents one lookup opens, counting documents reused from the cache. */
    private const MAX_OPENED = 64;

    /** A box that did not answer, or answered wrongly, is not asked again for this many seconds. */
    private const FAILURE_CACHE_SECONDS = 60;

    /** The order of the nearness groups. */
    public const TIERS = ['this_box', 'home', 'tree'];

    public function __construct(private readonly ReachDocument $reach) {}

    /**
     * Splits an address text into its parts.
     *
     * @return array{person: string|null, subprofiles: list<string>, chain: string, labels: list<string>}
     */
    public static function parse(string $address): array
    {
        $text = trim($address);
        if ($text === '' || strlen($text) > 320) {
            throw new InvalidArgumentException(__('Enter an address.'));
        }

        $at = strrpos($text, '@');
        $left = $at === false ? '' : substr($text, 0, $at);
        $right = $at === false ? $text : substr($text, $at + 1);

        // A short address may leave out the mesh root. A full address has it stripped here.
        $right = strtolower(trim($right, " \t\n\r\0\x0B."));
        foreach ((array) config('cga.reach.mesh_roots', []) as $root) {
            $root = strtolower(trim((string) $root, '.'));
            if ($root !== '' && str_ends_with($right, '.'.$root)) {
                $right = substr($right, 0, -strlen('.'.$root));
                break;
            }
        }

        $chain = ReachDocument::normalizeName($right);
        if ($chain === null) {
            throw new InvalidArgumentException(__('The part after the @ is not a list of places.'));
        }

        $parts = $left === '' ? [] : array_values(array_filter(array_map('trim', explode('+', $left)), fn ($p) => $p !== ''));

        return [
            'person' => $parts[0] ?? null,
            'subprofiles' => array_slice($parts, 1),
            'chain' => $chain,
            'labels' => explode('.', $chain),
        ];
    }

    /**
     * Finds the boxes for an address, nearest first. With a datastore id, only boxes that offer
     * that datastore are returned.
     *
     * @return array{address: array<string, mixed>, boxes: list<array<string, mixed>>, hops: int, stopped: string|null, refused: list<array{server_id: string, reason: string}>}
     */
    public function resolve(string $address, ?string $datastore = null): array
    {
        $parsed = self::parse($address);
        $chain = $parsed['chain'];
        $started = microtime(true);
        $timeLimit = max(0.5, (float) config('cga.reach.time_limit_seconds', 4));
        $hopTimeout = max(0.2, (float) config('cga.reach.hop_timeout_seconds', 2));
        $hopLimit = max(1, min(self::MAX_HOPS, (int) config('cga.reach.hop_limit', 8)));

        $selfId = $this->reach->serverId();
        $pinned = $this->reach->pinnedPeers();

        // Checked documents of boxes that serve this address, keyed by box id.
        $found = [];
        if ($selfId !== '') {
            $selfName = $this->reach->treeName();
            if ($selfName !== null && ReachDocument::onChain($selfName, $chain)) {
                $found[$selfId] = [
                    'name' => $selfName,
                    'addresses' => $this->reach->addresses(),
                    'datastores' => $this->reach->datastores(),
                    'trust' => 'self',
                    'vouched' => true,
                ];
            }
        }

        // The boxes still to read. A pinned peer with a known name off the chain is left out.
        $queue = [];
        foreach ($pinned as $id => $peer) {
            if ($id === $selfId || ! $peer['trusted'] || $peer['url'] === '') {
                continue;
            }
            if ($peer['name'] !== null && ! ReachDocument::onChain($peer['name'], $chain)) {
                continue;
            }
            $queue[$id] = ['server_id' => $id, 'public_key' => $peer['public_key'], 'url' => $peer['url'], 'name' => $peer['name'], 'trust' => 'pinned', 'vouched' => false];
        }

        $seen = $selfId !== '' ? [$selfId => true] : [];
        $refused = [];
        $hops = 0;
        $opened = 0;
        $stopped = null;

        while ($queue !== [] && $opened < self::MAX_OPENED) {
            $id = $this->nextFromTheRight($queue);
            $entry = $queue[$id];
            unset($queue[$id]);
            $seen[$id] = true;

            $cacheKey = 'reach:doc:'.$id.':'.sha1($entry['public_key'].'|'.$entry['url']);
            $result = Cache::get($cacheKey);
            if (! is_array($result) || (is_array($result['document'] ?? null) && (int) $result['document']['expires_at'] <= now()->timestamp)) {
                if ($hops >= $hopLimit) {
                    $stopped = 'hops';
                    break;
                }
                $left = $timeLimit - (microtime(true) - $started);
                if ($left <= 0.05) {
                    $stopped = 'time';
                    break;
                }
                $hops++;
                $result = $this->fetch($entry, min($left, $hopTimeout));
                Cache::put($cacheKey, $result, $this->cacheSeconds($result));
                if ($entry['trust'] === 'pinned' && $result['document'] !== null) {
                    $this->reach->remember($id, $result['document']);
                }
            }
            $opened++;

            $doc = $result['document'] ?? null;
            if (! is_array($doc)) {
                $refused[] = ['server_id' => $id, 'reason' => (string) ($result['reason'] ?? 'unreachable')];

                continue;
            }
            // A box that was found through another box's document must carry the name it was listed under.
            if ($entry['trust'] === 'delegated' && $doc['name'] !== $entry['name']) {
                $refused[] = ['server_id' => $id, 'reason' => 'name'];

                continue;
            }
            $name = $doc['name'];
            if ($name === null || ! ReachDocument::onChain($name, $chain)) {
                continue;
            }

            $found[$id] = [
                'name' => $name,
                'addresses' => $doc['addresses'] !== [] ? $doc['addresses'] : [['transport' => 'https', 'url' => rtrim($entry['url'], '/')]],
                'datastores' => $doc['datastores'],
                'trust' => $entry['trust'],
                'vouched' => $entry['vouched'],
            ];

            foreach ($doc['peers'] as $listed) {
                $pid = $listed['server_id'];
                if (isset($seen[$pid]) || ! ReachDocument::onChain($listed['name'], $chain)) {
                    continue;
                }
                // The box that sits above another in the tree vouches for it, as a parent zone does for a child.
                $vouched = $listed['name'] !== $name && ReachDocument::onChain($name, $listed['name']);
                if (isset($queue[$pid])) {
                    $queue[$pid]['vouched'] = $queue[$pid]['vouched'] || $vouched;
                    $queue[$pid]['name'] ??= $listed['name'];

                    continue;
                }
                // A key this node pinned always wins. A box this node no longer trusts is not asked.
                if (isset($pinned[$pid])) {
                    if (! $pinned[$pid]['trusted'] || $pinned[$pid]['url'] === '') {
                        continue;
                    }
                    $queue[$pid] = ['server_id' => $pid, 'public_key' => $pinned[$pid]['public_key'], 'url' => $pinned[$pid]['url'], 'name' => $listed['name'], 'trust' => 'pinned', 'vouched' => $vouched];

                    continue;
                }
                $url = self::webUrl($listed['addresses']);
                if ($url === null || ! self::publicAddress($url)) {
                    continue;
                }
                $queue[$pid] = ['server_id' => $pid, 'public_key' => $listed['public_key'], 'url' => $url, 'name' => $listed['name'], 'trust' => 'delegated', 'vouched' => $vouched];
            }
        }
        if ($stopped === null && $queue !== []) {
            $stopped = 'hops';
        }

        $boxes = [];
        foreach ($found as $id => $box) {
            if ($datastore !== null && $datastore !== '' && ! in_array($datastore, $box['datastores'], true)) {
                continue;
            }
            $boxes[] = [
                'server_id' => (string) $id,
                'name' => $box['name'],
                'depth' => substr_count($box['name'], '.') + 1,
                'tier' => $id === $selfId ? 'this_box' : ($box['name'] === $chain ? 'home' : 'tree'),
                'url' => self::webUrl($box['addresses']),
                'addresses' => $box['addresses'],
                'datastores' => $box['datastores'],
                'trust' => $box['trust'],
                'vouched' => $box['vouched'],
            ];
        }

        return [
            'address' => $parsed,
            'boxes' => self::order($boxes),
            'hops' => $hops,
            'stopped' => $stopped,
            'refused' => $refused,
        ];
    }

    /**
     * The boxes for the signed-in person. The chain is the tree name of the person's home box:
     * this box, or the peer named in users.home_server_id. This box is always on the list,
     * because the person is signed in here.
     *
     * @return array{chain: string|null, this_box: array<string, mixed>, boxes: list<array<string, mixed>>, hops: int, stopped: string|null, refused: list<array{server_id: string, reason: string}>}
     */
    public function forPerson(object $user, ?string $datastore = null): array
    {
        $selfId = $this->reach->serverId();
        $selfName = $this->reach->treeName();
        $home = (string) ($user->home_server_id ?? '');

        $chain = $selfName;
        if ($home !== '' && $home !== $selfId) {
            $chain = $this->reach->pinnedPeers()[$home]['name'] ?? null;
        }

        $self = [
            'server_id' => $selfId,
            'name' => $selfName,
            'depth' => $selfName === null ? 0 : substr_count($selfName, '.') + 1,
            'tier' => 'this_box',
            'url' => self::webUrl($this->reach->addresses()),
            'addresses' => $this->reach->addresses(),
            'datastores' => $this->reach->datastores(),
            'trust' => 'self',
            'vouched' => true,
        ];

        $result = ['boxes' => [], 'hops' => 0, 'stopped' => null, 'refused' => []];
        if ($chain !== null) {
            $result = $this->resolve('@'.$chain, $datastore);
        }

        $boxes = $result['boxes'];
        $offers = $datastore === null || $datastore === '' || in_array($datastore, $self['datastores'], true);
        $listed = false;
        foreach ($boxes as $box) {
            $listed = $listed || $box['tier'] === 'this_box';
        }
        if (! $listed && $offers) {
            array_unshift($boxes, $self);
        }
        // The other boxes of the person are linked to this one. They need no place in the tree to be on the list.
        $known = array_column($boxes, 'server_id');
        foreach ($this->ownBoxes((string) ($user->id ?? '')) as $box) {
            if (! in_array($box['server_id'], $known, true) && ($datastore === null || $datastore === '' || in_array($datastore, $box['datastores'], true))) {
                $boxes[] = $box;
            }
        }

        return [
            'chain' => $chain,
            'this_box' => ['server_id' => $selfId, 'name' => $selfName],
            'boxes' => self::order($boxes),
            'hops' => $result['hops'],
            'stopped' => $result['stopped'],
            'refused' => $result['refused'],
        ];
    }

    /**
     * The boxes this person linked as their own (Services/Satellite/OwnBox), with the name of the link.
     *
     * @return list<array<string, mixed>>
     */
    private function ownBoxes(string $userId): array
    {
        if ($userId === '' || ! OwnBox::ready()) {
            return [];
        }
        $links = DB::table('peer_links')->where('kind', 'person')->where('own_box', true)->where('status', 'active')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('direction', 'outgoing')->where('requester_user_id', $userId))
                ->orWhere(fn ($w) => $w->where('direction', 'incoming')->where('target_id', $userId)))
            ->orderBy('created_at')->limit(50)->get(['peer_server_id', 'peer_name']);
        $peers = $this->reach->pinnedPeers();
        $out = [];
        foreach ($links as $link) {
            $id = (string) $link->peer_server_id;
            $peer = $peers[$id] ?? null;
            if ($peer === null || ! $peer['trusted'] || $peer['url'] === '') {
                continue;
            }
            $out[$id] = [
                'server_id' => $id, 'name' => (string) ($link->peer_name ?: $peer['name']), 'depth' => 0, 'tier' => 'home',
                'url' => rtrim($peer['url'], '/'), 'addresses' => $peer['addresses'], 'datastores' => $peer['datastores'], 'trust' => 'pinned', 'vouched' => true,
            ];
        }

        return array_values($out);
    }

    /**
     * Reads the document of every trusted peer once and keeps what each said. The next document
     * of this node can then list those peers. The peer table holds boxes, so the pass is short.
     *
     * @return array{read: int, refused: int}
     */
    public function refreshPeers(): array
    {
        $hopTimeout = max(0.2, (float) config('cga.reach.hop_timeout_seconds', 2));
        $read = 0;
        $refused = 0;
        foreach ($this->reach->pinnedPeers() as $id => $peer) {
            if (! $peer['trusted'] || $peer['url'] === '') {
                continue;
            }
            $result = $this->fetch(['server_id' => $id, 'public_key' => $peer['public_key'], 'url' => $peer['url']], $hopTimeout);
            if ($result['document'] !== null) {
                $this->reach->remember($id, $result['document']);
                $read++;
            } else {
                $refused++;
            }
        }

        return ['read' => $read, 'refused' => $refused];
    }

    /**
     * Reads the document of one trusted peer and keeps what it said. Returns true when the
     * document was read and passed every check.
     */
    public function refreshPeer(string $serverId): bool
    {
        $peer = $this->reach->pinnedPeers()[$serverId] ?? null;
        if ($peer === null || ! $peer['trusted'] || $peer['url'] === '') {
            return false;
        }
        $hopTimeout = max(0.2, (float) config('cga.reach.hop_timeout_seconds', 2));
        $result = $this->fetch(['server_id' => $serverId, 'public_key' => $peer['public_key'], 'url' => $peer['url']], $hopTimeout);
        if ($result['document'] === null) {
            return false;
        }
        $this->reach->remember($serverId, $result['document']);

        return true;
    }

    /**
     * Nearest first: this box, then the boxes that carry the full chain (the home mesh of the
     * address), then the boxes above it in the tree, the lowest place first.
     *
     * @param  list<array<string, mixed>>  $boxes
     * @return list<array<string, mixed>>
     */
    public static function order(array $boxes): array
    {
        usort($boxes, function (array $a, array $b): int {
            $tier = array_search($a['tier'], self::TIERS, true) <=> array_search($b['tier'], self::TIERS, true);
            if ($tier !== 0) {
                return $tier;
            }
            if ($a['depth'] !== $b['depth']) {
                return $b['depth'] <=> $a['depth'];
            }

            return strcmp((string) $a['server_id'], (string) $b['server_id']);
        });

        return array_values($boxes);
    }

    /**
     * The next box to read: the one nearest the right end of the chain. A box with no known
     * name is read last. Ties go to the lowest box id.
     *
     * @param  array<string, array<string, mixed>>  $queue
     */
    private function nextFromTheRight(array $queue): string
    {
        $best = null;
        $bestRank = null;
        foreach ($queue as $id => $entry) {
            $rank = [$entry['name'] === null ? 1 : 0, $entry['name'] === null ? 0 : substr_count($entry['name'], '.'), (string) $id];
            if ($bestRank === null || $rank < $bestRank) {
                $best = (string) $id;
                $bestRank = $rank;
            }
        }

        return (string) $best;
    }

    /**
     * Fetches one box's document and checks it. No sign-in data is sent.
     *
     * @param  array{server_id: string, public_key: string, url: string}  $entry
     * @return array{document: array<string, mixed>|null, reason: string|null}
     */
    private function fetch(array $entry, float $timeout): array
    {
        $base = rtrim($entry['url'], '/');
        if (preg_match('#^https?://#i', $base) !== 1) {
            return ['document' => null, 'reason' => 'unreachable'];
        }

        try {
            // A redirect is not followed, so a box cannot send this node to another target.
            $response = Http::withoutRedirecting()
                ->timeout($timeout)
                ->connectTimeout($timeout)
                ->acceptJson()
                ->get($base.ReachDocument::WELL_KNOWN_PATH);
        } catch (\Throwable) {
            return ['document' => null, 'reason' => 'unreachable'];
        }
        if (! $response->successful()) {
            return ['document' => null, 'reason' => 'unreachable'];
        }

        try {
            return $this->reach->open($response->json(), $entry['server_id'], $entry['public_key']);
        } catch (\Throwable) {
            // A signed document with a field of the wrong type is refused. It never stops the lookup.
            return ['document' => null, 'reason' => 'malformed'];
        }
    }

    /**
     * Is this the address of a box on the public internet? A box that another box's document
     * listed is asked only at such an address, so a document cannot point this node at its own
     * machine or its own network. A pinned peer keeps the address the operator gave it.
     * The check reads the text of the address. It does not look the name up.
     */
    private static function publicAddress(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        // A name with one label is a machine on this network, for example a container name.
        if (! str_contains($host, '.')) {
            return false;
        }
        foreach (['.localhost', '.local', '.internal', '.lan', '.home.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }

    /** @param array{document: array<string, mixed>|null, reason: string|null} $result */
    private function cacheSeconds(array $result): int
    {
        if ($result['document'] === null) {
            return self::FAILURE_CACHE_SECONDS;
        }
        $cache = max(1, (int) config('cga.reach.cache_seconds', 600));

        return max(1, min($cache, (int) $result['document']['expires_at'] - now()->timestamp));
    }

    /**
     * The first web address in a list, or null when the box has none.
     *
     * @param  list<array{transport: string, url: string}>  $addresses
     */
    private static function webUrl(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (preg_match('#^https://#i', $address['url']) === 1) {
                return $address['url'];
            }
        }
        foreach ($addresses as $address) {
            if (preg_match('#^http://#i', $address['url']) === 1) {
                return $address['url'];
            }
        }

        return null;
    }
}
