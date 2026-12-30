<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\BaselineFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0610 - where the map data of this node comes from.
 *
 * Operator ruling 2026-12-13: the map data is served from this box first, then from a linked
 * node, then from the official public sources. This class answers the state of each source in
 * that order. It reads only cheap facts:
 *
 *   this box     one bounded EXISTS for a country row (the indexed adm_level column), the
 *                acceptance stamp on instance_settings, a folder check of the map-data roots,
 *                and on PostgreSQL the planner's row estimate. It never counts a large table.
 *   linked node  the nodes the person is linked to that serve the community record
 *                (NodeCapability), each asked once through RemoteRead with the 'map_data' read.
 *   official     the public sources the setup wizard downloads from, with their licences.
 *
 * This class starts nothing. The copy from a linked node is MapSourceCopy, and it runs only when
 * the node operator asks for it. A download from the official sources is the setup wizard.
 */
class MapSources
{
    /** The order the sources are tried in (operator ruling 2026-12-13). */
    public const ORDER = ['here', 'linked', 'official'];

    /** The map level of a country. Level 0 is the planet row, which exists before any map is loaded. */
    private const COUNTRY_LEVEL = 1;

    /** How long the answer this node gives to another node is kept. */
    private const SERVE_CACHE_SECONDS = 300;

    /** W-0794: the linked nodes this node knows hold the baseline files, kept this long. */
    private const HOLDERS_CACHE_KEY = 'mapserve:baseline-holders';

    private const HOLDERS_CACHE_SECONDS = 86400;

    /** W-0794: the most nodes one answer names in serve_from. */
    public const MAX_SERVE_FROM = 8;

    /**
     * The official public sources, as the setup wizard names them (Step 2, the download cards).
     * `site` is the address of the source. The setup wizard downloads from them.
     */
    public const OFFICIAL = [
        ['id' => 'geoboundaries', 'name' => 'geoBoundaries', 'gives' => 'boundaries', 'licence' => 'CC BY 4.0', 'site' => 'https://github.com/wmgeolab/geoBoundaries'],
        ['id' => 'worldpop', 'name' => 'WorldPop', 'gives' => 'population', 'licence' => 'CC BY 4.0', 'site' => 'https://data.worldpop.org/GIS/Population'],
        ['id' => 'openstreetmap', 'name' => 'OpenStreetMap (Protomaps basemap)', 'gives' => 'basemap', 'licence' => 'ODbL', 'site' => 'https://www.openstreetmap.org/'],
    ];

    public function __construct(
        private readonly NodeCapability $capability,
        private readonly RemoteRead $remote,
    ) {}

    /**
     * The state of this box. `state` is `present` (a map is loaded), `partial` (a copy from a
     * linked node put map rows here and did not finish), `files` (map-data files sit in a folder
     * this box reads, but no map is loaded) or `absent`. `resume_from` names the node of the
     * copy that did not finish.
     *
     * @return array{state: string, loaded: bool, resume_from: string|null, accepted_at: string|null, places_estimate: int|null, files: array{boundaries: bool, population: bool}}
     */
    public function here(): array
    {
        $loaded = $this->loaded();
        $files = $this->files();
        $resume = $loaded ? $this->resumeFrom() : null;
        $state = $loaded ? ($resume !== null ? 'partial' : 'present') : (($files['boundaries'] || $files['population']) ? 'files' : 'absent');

        return [
            'state' => $state,
            'loaded' => $loaded,
            'resume_from' => $resume,
            'accepted_at' => $this->acceptedAt(),
            'places_estimate' => $loaded ? $this->estimate() : null,
            'files' => $files,
        ];
    }

    /**
     * The linked nodes that can answer about map data, each asked once. `state` is `holds` (the
     * node has a map loaded), `empty` (it has none) or `silent` (no valid answer arrived;
     * `reason` names why).
     *
     * W-0794: each node also says whether it holds the map baseline files (baseline_files, with
     * manifest_sha256 and commit), and serve_from names the linked nodes it knows hold them.
     *
     * @return list<array{server_id: string, name: string, state: string, reason: string|null, accepted: bool, places_estimate: int|null, baseline_files: bool, manifest_sha256: string|null, commit: string|null, serve_from: list<array{server_id: string, url: string}>}>
     */
    public function linked(?User $by): array
    {
        if ($by === null) {
            return [];
        }
        $out = [];
        foreach (array_slice($this->capability->nodesServing('community_record', $by, true), 0, NodeCapability::MAX_NODES) as $node) {
            $read = $this->remote->read($node['server_id'], 'map_data');
            if (! $read['ok'] || ! is_array($read['data'])) {
                $out[] = ['server_id' => $node['server_id'], 'name' => $node['name'], 'state' => 'silent', 'reason' => $read['reason'] ?? 'unreachable', 'accepted' => false, 'places_estimate' => null,
                    'baseline_files' => false, 'manifest_sha256' => null, 'commit' => null, 'serve_from' => []];

                continue;
            }
            $data = self::cleanAnswer($read['data']);
            $out[] = [
                'server_id' => $node['server_id'],
                'name' => $node['name'],
                'state' => $data['loaded'] ? 'holds' : 'empty',
                'reason' => null,
                'accepted' => $data['accepted'],
                'places_estimate' => $data['places_estimate'],
                'baseline_files' => $data['baseline_files'],
                'manifest_sha256' => $data['manifest_sha256'],
                'commit' => $data['commit'],
                'serve_from' => $data['serve_from'],
                'public_bundle' => ($data['public_bundle'] ?? false) === true,
            ];
        }
        $this->rememberHolders($out);

        return $out;
    }

    /**
     * W-0793: the answers of the nodes this box trusts and is linked to, for the background fetch.
     * No person asks here, so every active link of the box counts (BaselineFetch::isLinked).
     *
     * @return list<array<string, mixed>>
     */
    public function linkedToBox(): array
    {
        $out = [];
        $fetch = app(BaselineFetch::class);
        try {
            $peers = FederationPeer::query()->orderByDesc('last_heartbeat_at')->limit(100)->get()->filter(fn (FederationPeer $p) => $p->isTrusted());
        } catch (\Throwable) {
            return [];
        }
        foreach ($peers as $peer) {
            $id = strtolower((string) $peer->server_id);
            if (count($out) >= NodeCapability::MAX_NODES || ! $fetch->isLinked(null, $id)) {
                continue;
            }
            $read = $this->remote->read($id, 'map_data');
            $answer = $read['ok'] && is_array($read['data']) ? self::cleanAnswer($read['data']) : null;
            $out[] = ['server_id' => $id, 'name' => (string) $peer->name, 'state' => $answer === null ? 'silent' : 'holds']
                + ($answer ?? ['baseline_files' => false, 'manifest_sha256' => null, 'serve_from' => []]);
        }
        $this->rememberHolders($out);

        return $out;
    }

    /**
     * W-0794: keeps the linked nodes that said they hold the baseline files, so this node can
     * name them to a node that asks it (serve()).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    private function rememberHolders(array $nodes): void
    {
        $holders = Cache::get(self::HOLDERS_CACHE_KEY);
        $holders = is_array($holders) ? $holders : [];
        foreach ($nodes as $node) {
            $id = strtolower((string) $node['server_id']);
            if ($node['state'] === 'silent') {
                continue;
            }
            if (! $node['baseline_files']) {
                unset($holders[$id]);

                continue;
            }
            try {
                $url = (string) FederationPeer::query()->where('server_id', $id)->value('url');
            } catch (\Throwable) {
                $url = '';
            }
            if ($url !== '') {
                // W-0793: the sha256 of its list, and whether any box may download there without a link.
                $holders[$id] = ['server_id' => $id, 'url' => mb_substr($url, 0, 255), 'manifest_sha256' => $node['manifest_sha256'] ?? null,
                    'public_bundle' => ($node['public_bundle'] ?? false) === true];
            }
        }
        Cache::put(self::HOLDERS_CACHE_KEY, array_slice($holders, 0, self::MAX_SERVE_FROM, true), self::HOLDERS_CACHE_SECONDS);
        Cache::forget('node-read-serve:map_data');
    }

    /**
     * The page state, without asking any other node. The page asks the linked nodes with a
     * second read (linked()), so the page opens fast.
     *
     * @return array<string, mixed>
     */
    public function state(?User $by): array
    {
        return [
            'order' => self::ORDER,
            'here' => $this->here(),
            'official' => \App\Support\Words::of(self::OFFICIAL, ['name']),
            'requests' => app(MapSourceCopy::class)->recent(),
            // W-0794: the fetch and load of the map baseline files. The Downloads card reads it.
            'baseline' => app(BaselineFetch::class)->state(),
            'can_copy' => (bool) ($by?->is_operator ?? false),
            // The setup wizard downloads from the official sources. It is open until setup is complete.
            'setup_open' => $this->setupOpen(),
        ];
    }

    /** True while setup is not complete on this box. */
    private function setupOpen(): bool
    {
        try {
            return DB::table('instance_settings')->whereNull('deleted_at')->whereNotNull('setup_completed_at')->doesntExist();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * What this node answers when a linked node asks whether it holds the map data. Public facts
     * only. Kept for a short time, so many asks cost one read.
     *
     * W-0794 adds the baseline files: whether this node serves them, the sha256 of their manifest,
     * the source commit, and serve_from, the linked nodes this node knows hold them.
     *
     * @return array{node: string|null, loaded: bool, accepted: bool, places_estimate: int|null, baseline_files: bool, manifest_sha256: string|null, commit: string|null, serve_from: list<array{server_id: string, url: string}>}
     */
    public function serve(): array
    {
        return Cache::remember('node-read-serve:map_data', self::SERVE_CACHE_SECONDS, function () {
            $here = $this->here();
            $baseline = app(BaselineFiles::class)->summary();
            $holders = Cache::get(self::HOLDERS_CACHE_KEY);

            return self::cleanAnswer([
                'node' => $this->nodeName(),
                // A map that a copy left half done is not offered to another node.
                'loaded' => $here['state'] === 'present',
                'accepted' => $here['accepted_at'] !== null,
                'places_estimate' => $here['places_estimate'],
                'baseline_files' => $baseline !== null,
                'manifest_sha256' => $baseline['manifest_sha256'] ?? null,
                'commit' => $baseline['commit'] ?? null,
                'serve_from' => is_array($holders) ? array_values($holders) : [],
                'public_bundle' => app(MapBundleShare::class)->open(),
            ]);
        });
    }

    /**
     * Keeps the known fields of a map data answer from another node.
     *
     * @param  array<string, mixed>  $data
     * @return array{node: string|null, loaded: bool, accepted: bool, places_estimate: int|null, baseline_files: bool, manifest_sha256: string|null, commit: string|null, serve_from: list<array{server_id: string, url: string}>}
     */
    public static function cleanAnswer(array $data): array
    {
        $node = is_string($data['node'] ?? null) ? trim(strip_tags($data['node'])) : '';
        $estimate = $data['places_estimate'] ?? null;
        $sha = $data['manifest_sha256'] ?? null;
        $commit = $data['commit'] ?? null;
        $serveFrom = [];
        foreach (is_array($data['serve_from'] ?? null) ? $data['serve_from'] : [] as $holder) {
            if (count($serveFrom) >= self::MAX_SERVE_FROM) {
                break;
            }
            $id = is_array($holder) && is_string($holder['server_id'] ?? null) ? strtolower($holder['server_id']) : '';
            $url = is_array($holder) && is_string($holder['url'] ?? null) ? trim($holder['url']) : '';
            if (! Str::isUuid($id) || strlen($url) > 255 || preg_match('#^https?://[^\s<>"\']+$#i', $url) !== 1) {
                continue;
            }
            $theirs = $holder['manifest_sha256'] ?? null;
            $serveFrom[] = ['server_id' => $id, 'url' => $url]
                + (is_string($theirs) && preg_match('/^[0-9a-f]{64}$/', $theirs) === 1 ? ['manifest_sha256' => $theirs] : [])
                + (($holder['public_bundle'] ?? false) === true ? ['public_bundle' => true] : []);
        }

        return [
            'node' => $node === '' ? null : mb_substr($node, 0, 160),
            'loaded' => ($data['loaded'] ?? false) === true,
            'accepted' => ($data['accepted'] ?? false) === true,
            'places_estimate' => is_int($estimate) && $estimate >= 0 ? $estimate : null,
            'baseline_files' => ($data['baseline_files'] ?? false) === true,
            'manifest_sha256' => is_string($sha) && preg_match('/^[0-9a-f]{64}$/', $sha) === 1 ? $sha : null,
            'commit' => is_string($commit) && preg_match('/^[0-9a-f]{7,40}$/', $commit) === 1 ? $commit : null,
            'serve_from' => $serveFrom,
        ] + (($data['public_bundle'] ?? false) === true ? ['public_bundle' => true] : []);
    }

    /** True when a country row exists. One bounded EXISTS on the indexed adm_level column. */
    public function loaded(): bool
    {
        try {
            if (! Schema::hasTable('jurisdictions')) {
                return false;
            }
            $query = DB::table('jurisdictions')->where('adm_level', self::COUNTRY_LEVEL)
                // The few places that a small box took from a linked box are not its map data.
                ->where('source', '<>', \App\Services\FirstStart\BorrowedPlaces::SOURCE);
            if (Schema::hasColumn('jurisdictions', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            return $query->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The node a started copy did not finish from, or null. A map the operator accepted is
     * whole, so it has no copy to resume.
     */
    public function resumeFrom(): ?string
    {
        return $this->acceptedAt() !== null ? null : MapSourceCopy::unfinishedFrom();
    }

    /** When the operator accepted the map of this box, or null. */
    private function acceptedAt(): ?string
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'map_accepted_at')) {
                return null;
            }
            $at = DB::table('instance_settings')->whereNull('deleted_at')->value('map_accepted_at');
        } catch (\Throwable) {
            return null;
        }

        return $at === null || $at === '' ? null : (string) $at;
    }

    /**
     * The number of places on this box. On PostgreSQL this is the planner's estimate: one
     * catalog row, no scan. Other databases give no estimate, and no count is made.
     */
    private function estimate(): ?int
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return null;
            }
            $row = DB::selectOne('SELECT reltuples::bigint AS n FROM pg_class WHERE oid = to_regclass(?)', ['jurisdictions']);
            $n = (int) ($row->n ?? 0);

            return $n > 0 ? $n : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Do map-data files sit in a folder this box reads? The roots are the folders the setup
     * wizard reads (/archive and /data in the containers).
     *
     * @return array{boundaries: bool, population: bool}
     */
    private function files(): array
    {
        $boundaries = false;
        $population = false;
        foreach ((array) config('cga.map_sources.roots', ['/archive', '/data']) as $root) {
            $root = rtrim((string) $root, '/');
            if ($root === '') {
                continue;
            }
            $boundaries = $boundaries || is_dir($root.'/geoBoundaries_repo/releaseData/gbOpen');
            $population = $population || is_dir($root.'/worldpop_100m_latest');
        }

        return ['boundaries' => $boundaries, 'population' => $population];
    }

    private function nodeName(): ?string
    {
        try {
            $name = trim((string) DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name'));
        } catch (\Throwable) {
            return null;
        }

        return $name !== '' ? mb_substr($name, 0, 160) : null;
    }
}
