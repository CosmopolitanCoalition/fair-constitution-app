<?php

namespace App\Services\Node;

use App\Models\User;
use App\Services\RoleService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0550 - the community list and the public summary of one community, read from where they
 * are served.
 *
 * The capability map (NodeCapability) says where: this node, a linked node, or no node. When
 * this node serves the community record, the local answer is used and no other node is asked.
 * When a linked node serves it, the answer comes through RemoteRead. When no node serves it,
 * the answer says so and the page tells the person what to do.
 *
 * Every read here returns public facts only: names of places and titles of the public record.
 * A title can name a person, as it does on the public records page of this node. No other
 * fact about a person is read, and nothing is written.
 */
class CommunityReads
{
    public const STORE = 'community_record';

    /** How long this node keeps its own answer for other nodes, in seconds. */
    private const SERVE_CACHE_SECONDS = 60;

    /** A summary looks for a community's records among this many of the node's newest publications. */
    private const RECORD_WINDOW = 20000;

    public function __construct(
        private readonly NodeCapability $capability,
        private readonly RemoteRead $remote,
    ) {}

    // ── What a page shows to a person ────────────────────────────────────────────────────────

    /**
     * The communities of this person. `source` is here, linked or none. Each community names the
     * node that serves it (null for this node). `nodes` reports each linked node that was asked.
     *
     * @return array{source: string, why: string|null, communities: list<array{id: string, name: string, node: array{server_id: string, name: string}|null}>, nodes: list<array{server_id: string, name: string, ok: bool, reason: string|null, cached: bool}>}
     */
    public function forPerson(User $by): array
    {
        $where = $this->capability->store(self::STORE, $by, true);
        $out = ['source' => $where['state'], 'why' => $where['why'], 'communities' => [], 'nodes' => []];

        if ($where['state'] === NodeCapability::HERE) {
            foreach ($this->mine($by) as $place) {
                $out['communities'][] = ['id' => $place['id'], 'name' => $place['name'], 'node' => null];
            }

            return $out;
        }

        foreach ($where['nodes'] as $node) {
            $answer = $this->remote->read($node['server_id'], 'communities');
            $out['nodes'][] = ['server_id' => $node['server_id'], 'name' => $node['name'], 'ok' => $answer['ok'], 'reason' => $answer['reason'], 'cached' => $answer['cached']];
            foreach ($answer['data']['communities'] ?? [] as $place) {
                $out['communities'][] = ['id' => $place['id'], 'name' => $place['name'], 'node' => $node];
            }
        }

        return $out;
    }

    /**
     * The public summary of one community. With no node id the community is on this node. With
     * a node id the community is on that linked node. `reason` names why there is no summary:
     * `not_served` (this node does not serve the community record), `not_linked` (the person has
     * no link to a node that serves it), `not_found`, or a reason from RemoteRead.
     *
     * @return array{ok: bool, source: string, node: array{server_id: string, name: string}|null, summary: array<string, mixed>|null, reason: string|null}
     */
    public function summaryFor(User $by, string $id, ?string $serverId = null): array
    {
        if ($serverId === null || $serverId === '') {
            if (! $this->capability->servedHere(self::STORE)) {
                return ['ok' => false, 'source' => NodeCapability::NONE, 'node' => null, 'summary' => null, 'reason' => 'not_served'];
            }
            $summary = $this->summary($id);

            return ['ok' => $summary !== null, 'source' => NodeCapability::HERE, 'node' => null, 'summary' => $summary, 'reason' => $summary === null ? 'not_found' : null];
        }

        $serverId = strtolower($serverId);
        foreach ($this->capability->nodesServing(self::STORE, $by) as $node) {
            if ($node['server_id'] === $serverId) {
                $answer = $this->remote->read($serverId, 'community_summary', $id);
                $found = $answer['ok'] && ($answer['data']['community'] ?? null) !== null;

                return [
                    'ok' => $found, 'source' => NodeCapability::LINKED, 'node' => $node,
                    'summary' => $found ? $answer['data'] : null,
                    'reason' => $found ? null : ($answer['reason'] ?? 'not_found'),
                ];
            }
        }

        return ['ok' => false, 'source' => NodeCapability::NONE, 'node' => null, 'summary' => null, 'reason' => 'not_linked'];
    }

    // ── What this node answers to another node ───────────────────────────────────────────────

    /**
     * The data of one read kind, for RemoteRead::seal(). Null when this node has no such thing.
     * The answer is kept for a short time, so many nodes that ask cost one read.
     *
     * @return array<string, mixed>|null
     */
    public function serve(string $what, ?string $id): ?array
    {
        if ($what === 'communities') {
            return Cache::remember('node-read-serve:communities', self::SERVE_CACHE_SECONDS, fn () => [
                'node' => $this->nodeName(),
                'communities' => $this->hosted(),
            ]);
        }
        if ($what === 'community_summary' && $id !== null && Str::isUuid($id)) {
            $summary = Cache::remember('node-read-serve:summary:'.strtolower($id), self::SERVE_CACHE_SECONDS, fn () => $this->summary($id) ?? false);

            return is_array($summary) ? $summary : null;
        }

        return null;
    }

    // ── Local reads ──────────────────────────────────────────────────────────────────────────

    /**
     * The communities this person belongs to on this node: the places of their confirmed
     * residency. The read follows one person's rows only.
     *
     * @return list<array{id: string, name: string}>
     */
    public function mine(User $by): array
    {
        if (! Schema::hasTable('residency_confirmations') || ! Schema::hasTable('jurisdictions')) {
            return [];
        }
        try {
            $places = app(RoleService::class)->associationsFor($by);
        } catch (\Throwable) {
            return [];
        }

        return array_map(fn (array $a) => ['id' => (string) $a['id'], 'name' => (string) $a['name']], array_slice($places, 0, RemoteRead::MAX_ROWS));
    }

    /**
     * The communities this node hosts, as another node sees them: the places at the top of this
     * node's tree. The read uses the parent index and stops at the row limit.
     *
     * @return list<array{id: string, name: string}>
     */
    public function hosted(): array
    {
        if (! Schema::hasTable('jurisdictions')) {
            return [];
        }

        return DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')
            ->orderBy('name')->limit(RemoteRead::MAX_ROWS)->get(['id', 'name'])
            ->map(fn ($j) => ['id' => (string) $j->id, 'name' => (string) $j->name])->all();
    }

    /**
     * The public summary of one community on this node: its name, the place above it, its
     * population and the newest titles of its public record. Null when there is no such place.
     *
     * @return array<string, mixed>|null
     */
    public function summary(string $id): ?array
    {
        if (! Str::isUuid($id) || ! Schema::hasTable('jurisdictions')) {
            return null;
        }
        $place = DB::table('jurisdictions')->where('id', $id)->whereNull('deleted_at')->first(['id', 'name', 'parent_id', 'population']);
        if ($place === null) {
            return null;
        }
        $parent = $place->parent_id !== null
            ? DB::table('jurisdictions')->where('id', $place->parent_id)->whereNull('deleted_at')->value('name')
            : null;

        $records = [];
        if (Schema::hasTable('public_records')) {
            // The read is bounded on its input: it looks only at the newest publications of this
            // node, a fixed window of the publication order (the primary key). Inside the window it
            // keeps this community's rows. A small node has its whole record inside the window.
            $newest = (int) DB::table('public_records')->max('seq');
            $records = DB::table('public_records')->where('seq', '>', $newest - self::RECORD_WINDOW)->where('jurisdiction_id', $id)
                ->orderByDesc('seq')->limit(RemoteRead::MAX_RECORDS)->get(['kind', 'title', 'published_at'])
                ->map(fn ($r) => ['kind' => (string) $r->kind, 'title' => (string) $r->title, 'published_at' => (string) $r->published_at])->all();
        }

        return [
            'node' => $this->nodeName(),
            'community' => ['id' => (string) $place->id, 'name' => (string) $place->name],
            'parent' => $parent !== null ? (string) $parent : null,
            'population' => $place->population !== null ? (int) $place->population : null,
            'records' => $records,
        ];
    }

    /** The name the operator gave this node, or null when it has none. */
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
