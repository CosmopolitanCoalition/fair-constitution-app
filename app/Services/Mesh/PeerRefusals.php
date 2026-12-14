<?php

namespace App\Services\Mesh;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0658 (lane sec-hostile-node) - the record of messages from other nodes that this node refused.
 *
 * The peer channel calls record() at each refusal: a message with no signature, a stale time, a
 * sender that is not linked, a signature that does not match, a message seen before, a body that
 * is too large or has the wrong shape, a flood, an entry a service refused, a sync that failed its
 * checks, a false answer to a proof question. The mesh health page reads recent().
 *
 * The same refusal from the same node on the same path within a short span adds to the count of
 * one row, so a flood makes few writes. Old rows are removed in small batches. A record never stops
 * the refusal itself: every step catches its own errors. Only the id of a known node is kept; a
 * sender this node does not know is kept as null, so a flood of made-up ids makes no new rows.
 */
class PeerRefusals
{
    /** Every reason this node records. The page explains each one in plain words. */
    public const REASONS = [
        'missing_headers', 'stale_time', 'unknown_node', 'not_linked', 'bad_signature', 'replayed',
        'wrong_audience', 'old_signature', 'too_large', 'flood', 'bad_shape', 'refused_entry',
        'sync_rejected', 'false_proof',
        // Lane node-block-receipts (W-0691): a request of a node that this node blocked.
        'blocked',
    ];

    /** The most rows the page reads. */
    private const LIST_LIMIT = 50;

    /** The most old rows one call removes. */
    private const PRUNE_BATCH = 500;

    /** True when the table exists. A box before its database update has none. */
    public static function ready(): bool
    {
        try {
            return Schema::hasTable('peer_refusals');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Records one refusal. Returns true when a new row was made, false when the refusal was added
     * to the count of a recent row or when nothing could be written.
     */
    public static function record(?string $serverId, string $reason, ?string $path = null, ?string $detail = null): bool
    {
        try {
            if (! self::ready()) {
                return false;
            }
            $reason = in_array($reason, self::REASONS, true) ? $reason : 'refused_entry';
            $server = self::knownServer($serverId);
            $path = $path !== null ? mb_substr(ltrim(strtok($path, '?') ?: '', '/'), 0, 190) : null;
            $detail = $detail !== null ? mb_substr($detail, 0, 300) : null;
            $since = now()->subSeconds(max(1, (int) config('cga.federation_refusal_merge_seconds', 60)));

            $recent = DB::table('peer_refusals')
                ->when($server === null, fn ($q) => $q->whereNull('server_id'), fn ($q) => $q->where('server_id', $server))
                ->where('reason', $reason)
                ->when($path === null, fn ($q) => $q->whereNull('path'), fn ($q) => $q->where('path', $path))
                ->where('last_at', '>=', $since)
                ->orderByDesc('last_at')->first(['id']);
            if ($recent !== null) {
                DB::table('peer_refusals')->where('id', $recent->id)->update([
                    'count' => DB::raw('"count" + 1'), 'last_at' => now(), 'updated_at' => now(),
                ]);

                return false;
            }
            DB::table('peer_refusals')->insert([
                'id' => (string) Str::uuid(), 'server_id' => $server, 'reason' => $reason, 'path' => $path, 'detail' => $detail,
                'count' => 1, 'first_at' => now(), 'last_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            self::prune();

            return true;
        } catch (\Throwable) {
            // A record is never a reason for the refusal to fail.
            return false;
        }
    }

    /**
     * The newest refusals, newest first, with the name of each known node.
     *
     * @return list<array{server_id: ?string, name: ?string, reason: string, path: ?string, detail: ?string, count: int, first_at: ?string, last_at: ?string}>
     */
    public static function recent(int $limit = self::LIST_LIMIT): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('peer_refusals')->orderByDesc('last_at')->limit(max(1, min($limit, self::LIST_LIMIT)))
            ->get(['server_id', 'reason', 'path', 'detail', 'count', 'first_at', 'last_at']);
        $ids = array_values(array_unique(array_filter($rows->pluck('server_id')->all())));
        $names = [];
        if ($ids !== [] && Schema::hasTable('federation_peers')) {
            // The node table is small. A node that was removed keeps its name here.
            foreach (DB::table('federation_peers')->whereIn('server_id', $ids)->get(['server_id', 'name', 'url']) as $p) {
                $names[(string) $p->server_id] = (string) ($p->name ?: $p->url ?: $p->server_id);
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $server = $r->server_id !== null ? (string) $r->server_id : null;
            $out[] = [
                'server_id' => $server, 'name' => $server !== null ? ($names[$server] ?? $server) : null,
                'reason' => (string) $r->reason, 'path' => $r->path, 'detail' => $r->detail, 'count' => (int) $r->count,
                'first_at' => WaitingDeliveries::iso($r->first_at), 'last_at' => WaitingDeliveries::iso($r->last_at),
            ];
        }

        return $out;
    }

    /** The id of a known node, a removed one included, or null. Text that is not an id is never looked up. */
    private static function knownServer(?string $serverId): ?string
    {
        $serverId = trim((string) $serverId);
        if (! Str::isUuid($serverId) || ! Schema::hasTable('federation_peers')) {
            return null;
        }

        return DB::table('federation_peers')->where('server_id', $serverId)->exists() ? $serverId : null;
    }

    /** Removes rows older than the kept days, a small batch at a time. */
    private static function prune(): void
    {
        $cutoff = now()->subDays(max(1, (int) config('cga.federation_refusal_keep_days', 30)));
        $old = DB::table('peer_refusals')->where('last_at', '<', $cutoff)->limit(self::PRUNE_BATCH)->pluck('id')->all();
        if ($old !== []) {
            DB::table('peer_refusals')->whereIn('id', $old)->delete();
        }
    }
}
