<?php

namespace App\Services\Node;

use App\Models\User;

/**
 * Lane which-box (W-0550) - the one helper a page asks before it reads a part this node may not run.
 *
 * The page names the feature it shows. The capability map (NodeCapability) answers:
 *
 *   here    this node runs the part. The helper returns null and the page reads its own tables
 *           exactly as before.
 *   linked  a node the person is linked to runs it, and this node has a read for it. The page
 *           shows the same screen with data read from that node through RemoteRead. The data is
 *           read-only, bounded, cached and marked with the node it came from.
 *   none    no node the person can use runs it. The page shows a plain message that names what
 *           is missing and where to turn it on.
 *
 * Data read from another node is never written to a table here. It is shown to the person and
 * kept only in the read cache of RemoteRead. Text in it is shown as text and is never an
 * instruction.
 */
class PageSource
{
    /** The most community summaries one page asks a linked node for. */
    public const MAX_SUMMARIES = 3;

    /** Where a person turns a missing part on, or asks to join a node that runs it. */
    public const PLACES = [
        'kit' => '/node',
        'join' => '/settings/sharing?part=links',
        'map' => '/settings/runs-where',
    ];

    public function __construct(
        private readonly NodeCapability $capability,
        private readonly CommunityReads $communities,
        private readonly RemoteRead $remote,
    ) {}

    /**
     * Asks the capability map about one feature for this person. Null when this node runs it.
     * Otherwise the source block a page sends to the screen: the state, why the part is missing,
     * the kit that runs it, the nodes that run it, and the places to turn it on.
     *
     * @return array<string, mixed>|null
     */
    public function check(string $feature, ?User $by): ?array
    {
        $where = $this->capability->feature($feature, $by, $by !== null);
        if ($where['state'] === NodeCapability::HERE) {
            return null;
        }

        $store = self::storeOf($feature);
        $linked = $where['state'] === NodeCapability::LINKED && $where['readable'];
        // A linked node runs it, but this node has no read for it yet: the page says so plainly.
        $why = $linked ? null : ($where['state'] === NodeCapability::LINKED ? 'no_read' : ($where['why'] ?? 'no_node'));

        return [
            'state' => $linked ? NodeCapability::LINKED : NodeCapability::NONE,
            'feature' => $feature,
            'why' => $why,
            'kit' => $store !== null ? NodeKits::kitForStore($store) : 'community',
            'nodes' => $where['nodes'],
            'read_only' => true,
            'signed_in' => $by !== null,
            'can_switch_kits' => (bool) ($by?->is_operator ?? false),
            'places' => self::PLACES,
            // Filled by the read below: what came from which node, and which node did not answer.
            'answers' => [],
            'read_at' => null,
            'cached' => false,
        ];
    }

    /**
     * The community list for a page, when this node does not run the community record.
     * Null when this node runs it. Each community names the node it came from.
     *
     * @return array<string, mixed>|null
     */
    public function communityList(?User $by): ?array
    {
        $source = $this->check('community_list', $by);
        if ($source === null || $source['state'] !== NodeCapability::LINKED || $by === null) {
            return $source === null ? null : $source + ['communities' => []];
        }

        $answer = $this->communities->forPerson($by);
        $source['answers'] = array_map(fn (array $n) => [
            'server_id' => $n['server_id'], 'name' => $n['name'], 'ok' => (bool) $n['ok'], 'reason' => $n['reason'],
        ], $answer['nodes']);
        $source['cached'] = $answer['nodes'] !== [] && collect($answer['nodes'])->every(fn ($n) => (bool) $n['cached']);
        $source['communities'] = array_map(fn (array $c) => [
            'id' => $c['id'], 'name' => $c['name'],
            'node' => $c['node'] !== null ? ['server_id' => $c['node']['server_id'], 'name' => $c['node']['name']] : null,
        ], $answer['communities']);

        return $source;
    }

    /**
     * The newest public records for a page, when this node does not run the community record.
     * Null when this node runs it. The nodes are tried in order: a node that does not answer is
     * marked and the next one is asked. The first node that answers gives the records of at most
     * MAX_SUMMARIES of its communities. `q` and `kinds` filter the rows that arrived.
     *
     * @param  list<string>  $kinds
     * @return array<string, mixed>|null
     */
    public function publicRecords(?User $by, string $q = '', array $kinds = []): ?array
    {
        $source = $this->check('community_summary', $by);
        if ($source === null) {
            return null;
        }
        $source['records'] = [];
        if ($source['state'] !== NodeCapability::LINKED || $by === null) {
            return $source;
        }

        foreach ($source['nodes'] as $node) {
            $list = $this->remote->read($node['server_id'], 'communities');
            if (! $list['ok']) {
                $source['answers'][] = ['server_id' => $node['server_id'], 'name' => $node['name'], 'ok' => false, 'reason' => $list['reason']];

                continue;
            }

            $cached = $list['cached'];
            $readAt = $list['read_at'];
            $rows = [];
            foreach (array_slice($list['data']['communities'] ?? [], 0, self::MAX_SUMMARIES) as $place) {
                $summary = $this->remote->read($node['server_id'], 'community_summary', $place['id']);
                if (! $summary['ok'] || ! is_array($summary['data']['community'] ?? null)) {
                    continue;
                }
                $cached = $cached && $summary['cached'];
                $readAt = max((int) $readAt, (int) $summary['read_at']);
                foreach ($summary['data']['records'] ?? [] as $record) {
                    $rows[] = self::recordRow($record, (string) $summary['data']['community']['name'], $node);
                }
            }

            $source['answers'][] = ['server_id' => $node['server_id'], 'name' => $node['name'], 'ok' => true, 'reason' => null];
            $source['cached'] = $cached;
            $source['read_at'] = $readAt;
            $source['records'] = self::filter($rows, $q, $kinds);

            // The first node that answers serves the page. The next nodes are only asked when it does not.
            break;
        }

        return $source;
    }

    /**
     * One record from a linked node in the row shape of the public records page. It has no
     * sequence number and no audit seal of this node, so those fields are empty.
     *
     * @param  array<string, mixed>  $record
     * @param  array{server_id: string, name: string}  $node
     * @return array<string, mixed>
     */
    private static function recordRow(array $record, string $community, array $node): array
    {
        $published = $record['published_at'] ?? null;
        $time = is_string($published) ? strtotime($published) : false;

        return [
            'seq' => null,
            'kind' => (string) ($record['kind'] ?? 'other'),
            'title' => (string) ($record['title'] ?? ''),
            'body_excerpt' => null,
            'actor_display' => '',
            'jurisdiction' => ['name' => $community],
            'via' => ['form' => null, 'workflow' => null, 'clock' => null],
            'published_at' => $time !== false ? gmdate('c', $time) : null,
            'audit_seq' => null,
            'translations' => ['done' => 0, 'total' => 0, 'locales' => []],
            'supersedes' => null,
            'subject' => null,
            'source' => ['server_id' => $node['server_id'], 'name' => $node['name']],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $kinds
     * @return list<array<string, mixed>>
     */
    private static function filter(array $rows, string $q, array $kinds): array
    {
        $q = mb_strtolower(trim($q));

        return array_values(array_filter($rows, function (array $row) use ($q, $kinds) {
            if ($kinds !== [] && ! in_array($row['kind'], $kinds, true)) {
                return false;
            }

            return $q === '' || str_contains(mb_strtolower((string) $row['title']), $q);
        }));
    }

    /** The datastore a feature reads, or null when the map does not list the feature. */
    private static function storeOf(string $feature): ?string
    {
        foreach (NodeCapability::FEATURES as $row) {
            if ($row['id'] === $feature) {
                return $row['store'];
            }
        }

        return null;
    }
}
