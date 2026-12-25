<?php

namespace App\Services\Mesh;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0619 - reads the deliveries that wait for another node, from the queues that already exist.
 * It makes no queue of its own. Each queue is a column on the rows that owe a message:
 *
 *   consent_entries.owed_server_id        a grant, a change or a withdrawal (consent:resend)
 *   join_requests.owed                     a join request, a decision or a withdrawal (links:resend)
 *   peer_links.owed = end                  the end of a link (links:resend)
 *   node_relays.owed = end                 the end of a relay (node:relay-config)
 *   node_connections.owed                  a connect request, a confirmation or a refusal
 *   replication_copies.owed = revoke       a request to delete a stopped copy (replication:run)
 *   map_entry_sends.owed                   a map entry, or that one is gone (atlas:map-entries)
 *
 * Each read groups only the rows that owe a message, by the node they are owed to. The owed
 * columns are indexed or sit on small tables, so no read walks a large table.
 */
class WaitingDeliveries
{
    /** The kinds of delivery, in the order the page lists them. */
    public const KINDS = [
        'consent', 'link_request', 'link_decision', 'link_withdraw', 'link_end',
        'connect_request', 'connect_confirm', 'connect_refuse', 'relay_end', 'copy_delete', 'map_entry',
    ];

    /**
     * Every waiting delivery, grouped by the node it is owed to.
     *
     * @return array<string, list<array{kind: string, count: int, oldest: ?string}>> server id => kinds
     */
    public function byNode(): array
    {
        $out = [];
        foreach ($this->rows() as [$server, $kind, $count, $oldest]) {
            if ($server === '' || $count < 1) {
                continue;
            }
            $out[$server][] = ['kind' => $kind, 'count' => $count, 'oldest' => $oldest];
        }
        foreach ($out as $server => $list) {
            usort($list, fn ($a, $b) => array_search($a['kind'], self::KINDS, true) <=> array_search($b['kind'], self::KINDS, true));
            $out[$server] = $list;
        }

        return $out;
    }

    /**
     * The names that the connect requests store for nodes that are not known nodes yet.
     *
     * @param  list<string>  $serverIds
     * @return array<string, array{name: string, address: ?string}>
     */
    public function connectNames(array $serverIds): array
    {
        if ($serverIds === [] || ! Schema::hasTable('node_connections')) {
            return [];
        }
        $out = [];
        foreach (DB::table('node_connections')->whereIn('peer_server_id', array_slice($serverIds, 0, 100))->orderByDesc('created_at')->limit(200)
            ->get(['peer_server_id', 'peer_name', 'peer_url']) as $r) {
            $id = (string) $r->peer_server_id;
            $out[$id] ??= ['name' => (string) ($r->peer_name ?: $r->peer_url ?: $id), 'address' => $r->peer_url];
        }

        return $out;
    }

    /**
     * One line per node and kind: [server id, kind, count, oldest time].
     *
     * @return list<array{0: string, 1: string, 2: int, 3: ?string}>
     */
    private function rows(): array
    {
        $rows = [];
        if ($this->has('consent_entries', 'owed_server_id')) {
            foreach (DB::table('consent_entries')->whereNotNull('owed_server_id')->groupBy('owed_server_id')
                ->selectRaw('owed_server_id as s, count(*) as n, min(created_at) as c')->limit(500)->get() as $r) {
                $rows[] = [(string) $r->s, 'consent', (int) $r->n, self::iso($r->c)];
            }
        }
        if ($this->has('join_requests', 'owed')) {
            foreach (DB::table('join_requests')->whereNotNull('owed')->whereNotNull('peer_server_id')->groupBy('peer_server_id', 'owed')
                ->selectRaw('peer_server_id as s, owed as k, count(*) as n, min(created_at) as c, min(decided_at) as d')->limit(500)->get() as $r) {
                $kind = match ((string) $r->k) {
                    'request' => 'link_request', 'decision' => 'link_decision', 'withdraw' => 'link_withdraw', default => null,
                };
                if ($kind !== null) {
                    $rows[] = [(string) $r->s, $kind, (int) $r->n, self::iso($kind === 'link_request' ? $r->c : ($r->d ?? $r->c))];
                }
            }
        }
        if ($this->has('peer_links', 'owed')) {
            foreach (DB::table('peer_links')->where('owed', 'end')->whereNotNull('peer_server_id')->groupBy('peer_server_id')
                ->selectRaw('peer_server_id as s, count(*) as n, min(ended_at) as e, min(updated_at) as u')->limit(500)->get() as $r) {
                $rows[] = [(string) $r->s, 'link_end', (int) $r->n, self::iso($r->e ?? $r->u)];
            }
        }
        if ($this->has('node_connections', 'owed')) {
            foreach (DB::table('node_connections')->whereNotNull('owed')->groupBy('peer_server_id', 'owed')
                ->selectRaw('peer_server_id as s, owed as k, count(*) as n, min(created_at) as c, min(confirmed_here_at) as f, min(decided_at) as d')->limit(500)->get() as $r) {
                [$kind, $at] = match ((string) $r->k) {
                    'request' => ['connect_request', $r->c],
                    'confirm' => ['connect_confirm', $r->f ?? $r->c],
                    'refuse' => ['connect_refuse', $r->d ?? $r->c],
                    default => [null, null],
                };
                if ($kind !== null) {
                    $rows[] = [(string) $r->s, $kind, (int) $r->n, self::iso($at)];
                }
            }
        }
        if ($this->has('node_relays', 'owed')) {
            foreach (DB::table('node_relays')->where('owed', 'end')->groupBy('peer_server_id')
                ->selectRaw('peer_server_id as s, count(*) as n, min(ended_at) as e, min(updated_at) as u')->limit(500)->get() as $r) {
                $rows[] = [(string) $r->s, 'relay_end', (int) $r->n, self::iso($r->e ?? $r->u)];
            }
        }
        if ($this->has('replication_copies', 'owed')) {
            foreach (DB::table('replication_copies')->where('owed', 'revoke')->groupBy('holder_server_id')
                ->selectRaw('holder_server_id as s, count(*) as n, min(revoked_at) as e, min(updated_at) as u')->limit(500)->get() as $r) {
                $rows[] = [(string) $r->s, 'copy_delete', (int) $r->n, self::iso($r->e ?? $r->u)];
            }
        }
        if ($this->has('map_entry_sends', 'owed')) {
            foreach (DB::table('map_entry_sends')->whereNotNull('owed')->groupBy('peer_server_id')
                ->selectRaw('peer_server_id as s, count(*) as n, min(updated_at) as u')->limit(500)->get() as $r) {
                $rows[] = [(string) $r->s, 'map_entry', (int) $r->n, self::iso($r->u)];
            }
        }

        return $rows;
    }

    private function has(string $table, string $column): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column);
    }

    /** A stored time as ISO 8601 in UTC, or null. */
    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($value)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
