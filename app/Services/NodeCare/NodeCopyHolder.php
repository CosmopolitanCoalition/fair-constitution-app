<?php

namespace App\Services\NodeCare;

use App\Services\Backup\BackupStore;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\WaitingDeliveries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-watch-copies (W-0668) - the copy home: this node keeps sealed copies for another node.
 *
 * A chunk is stored as it arrives. This node has no key for it and never opens it. A copy is taken
 * only while an approved link from the sending node allows storage (JoinLinks::allows). The operator
 * of this node sets the space each sending node may use and how many copies are kept. When a new
 * copy needs room, or when more copies are complete than are kept, the oldest complete copies of
 * that node are removed. The answer names them, so the sending node shows them as removed.
 *
 * Every message is answered only for the node that sent the copy. A message that arrives twice
 * changes nothing: a chunk sent again replaces the same chunk.
 * A refusal (403 or 422) is recorded for the mesh health page by the peer channel (VerifyPeerSignature).
 */
class NodeCopyHolder
{
    /** The kinds a sending box can name. The number of copies to keep counts for each kind. */
    private const SERIES = BackupStore::KINDS;

    /** True once the column is seen. Only a true answer is kept. */
    private bool $seriesSeen = false;

    public function __construct(private readonly JoinLinks $links, private readonly BackupStore $files) {}

    public function ready(): bool
    {
        return Schema::hasTable('node_copy_holdings') && Schema::hasTable('node_copy_held_chunks') && $this->links->ready();
    }

    /**
     * Takes one copy message from a trusted node. The signature is already checked. The sender is
     * the node the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(string $serverId, ?string $serverName, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'copy', 'link', 'chunks', 'bytes', 'made_at', 'idx', 'sha256', 'data', 'whole', 'series'] as $field) {
            if (isset($body[$field]) && ! is_scalar($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $copy = (string) ($body['copy'] ?? '');
        if (! Str::isUuid($copy)) {
            return [422, ['state' => 'invalid']];
        }

        return match ((string) ($body['type'] ?? '')) {
            'begin' => $this->begin($serverId, $serverName, $copy, $body),
            'chunk' => $this->chunk($serverId, $copy, $body),
            'finish' => $this->finish($serverId, $copy, $body),
            'fetch' => $this->fetch($serverId, $copy, $body),
            'drop' => $this->drop($serverId, $copy),
            default => [422, ['state' => 'invalid']],
        };
    }

    /** A node starts a copy. Room is made by removing its oldest complete copies when needed. */
    private function begin(string $serverId, ?string $serverName, string $copy, array $body): array
    {
        $wire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($wire)
            ? DB::table('peer_links')->where('wire_id', $wire)->where('peer_server_id', $serverId)->where('status', 'active')->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $chunks = (int) ($body['chunks'] ?? 0);
        $bytes = (int) ($body['bytes'] ?? 0);
        if ($chunks < 1 || $chunks > 10000000 || $bytes < 1) {
            return [422, ['state' => 'invalid']];
        }
        $holding = DB::table('node_copy_holdings')->where('wire_id', $copy)->first();
        if ($holding !== null) {
            if ((string) $holding->owner_server_id !== $serverId) {
                return [403, ['state' => 'refused']];
            }
            if ($holding->status === 'removed') {
                return [200, ['state' => 'full']];
            }

            return [200, ['state' => 'ready', 'have' => (int) $holding->have]];
        }

        $limit = $this->space($serverId);
        if ($bytes > $limit) {
            return [507, ['state' => 'full']];
        }
        $removed = [];
        $series = (string) ($body['series'] ?? 'people');
        if (! in_array($series, self::SERIES, true)) {
            return [422, ['state' => 'invalid']];
        }
        // The sending node sends one copy of a kind at a time under a link. A new copy of that kind
        // means an unfinished one was given up. It goes, so it does not hold space for ever.
        $left = DB::table('node_copy_holdings')->where('owner_server_id', $serverId)->where('link_id', $link->id)
            ->when($this->bySeries(), fn ($q) => $q->where('series', $series))->where('status', 'receiving')->orderBy('created_at')->limit(100)->get();
        foreach ($left as $old) {
            if ($this->erase($old)) {
                $removed[] = (string) $old->wire_id;
            }
        }
        // The copies that must go are named first. When they do not make enough room, none goes.
        $needed = $this->held($serverId) + $bytes - $limit;
        $go = $needed > 0 ? $this->oldestToGo($serverId, $series, $needed) : [];
        if ($go === null) {
            return [507, ['state' => 'full', 'removed' => $removed]];
        }
        foreach ($go as $oldest) {
            if (! $this->erase($oldest)) {
                return [507, ['state' => 'full', 'removed' => $removed]];
            }
            $removed[] = (string) $oldest->wire_id;
        }
        $madeAt = null;
        try {
            $madeAt = ($body['made_at'] ?? null) ? Carbon::parse((string) $body['made_at']) : null;
        } catch (\Throwable) {
            $madeAt = null;
        }
        try {
            DB::table('node_copy_holdings')->insert([
                'id' => (string) Str::uuid(), 'wire_id' => $copy, 'owner_server_id' => $serverId,
                'owner_name' => $serverName !== null ? mb_substr(strip_tags($serverName), 0, 160) : null, 'link_id' => (string) $link->id,
                'chunks' => $chunks, 'have' => 0, 'bytes' => 0, 'made_at' => $madeAt, 'status' => 'receiving',
                'created_at' => now(), 'updated_at' => now(),
            ] + ($this->bySeries() ? ['series' => $series] : []));
        } catch (\Throwable) {
            // The same begin arrived twice at the same time. The other one made the row.
        }

        return [200, ['state' => 'ready', 'have' => 0, 'removed' => $removed]];
    }

    /** Stores one sealed chunk. The same chunk sent twice is stored once. */
    private function chunk(string $serverId, string $copy, array $body): array
    {
        $holding = $this->mine($serverId, $copy);
        if ($holding === null || $holding->status === 'removed') {
            return [404, ['state' => 'not_found']];
        }
        if (! $this->links->allows((string) $holding->link_id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $index = (int) ($body['idx'] ?? -1);
        $data = base64_decode((string) ($body['data'] ?? ''), true);
        if ($index < 0 || $index >= (int) $holding->chunks || $data === false || $data === '' || strlen($data) > NodeCopyPack::MAX_SEALED_BYTES
            || ! hash_equals(hash('sha256', $data), (string) ($body['sha256'] ?? ''))) {
            return [422, ['state' => 'invalid']];
        }
        $old = DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->where('idx', $index)->first();
        $add = strlen($data) - (int) ($old->bytes ?? 0);
        if ($add > 0 && $this->held($serverId) + $add > $this->space($serverId)) {
            return [507, ['state' => 'full']];
        }
        $file = $this->chunkFile($copy, $index);
        $this->files->ensure(dirname($file));
        if (file_put_contents($file.'.part', $data) !== strlen($data) || ! rename($file.'.part', $file)) {
            @unlink($file.'.part');

            return [500, ['state' => 'error']];
        }
        $sha = hash('sha256', $data);
        DB::transaction(function () use ($holding, $index, $sha, $data, $old) {
            DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->where('idx', $index)->delete();
            DB::table('node_copy_held_chunks')->insert(['holding_id' => (string) $holding->id, 'idx' => $index, 'sha256' => $sha, 'bytes' => strlen($data), 'created_at' => now()]);
            DB::table('node_copy_holdings')->where('id', $holding->id)->update([
                'have' => (int) DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->count(),
                'bytes' => (int) DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->sum('bytes'),
                'updated_at' => now(),
            ]);
        });

        return [200, ['state' => 'held', 'sha256' => $sha]];
    }

    /**
     * The sending node says the copy is complete. This node computes the checksum of the whole copy
     * from the checksums of the chunks it holds, and confirms when every chunk is here.
     */
    private function finish(string $serverId, string $copy, array $body): array
    {
        $holding = $this->mine($serverId, $copy);
        if ($holding === null || $holding->status === 'removed') {
            return [404, ['state' => 'not_found']];
        }
        $hashes = DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->orderBy('idx')->pluck('sha256', 'idx')->all();
        for ($i = 0; $i < (int) $holding->chunks; $i++) {
            if (! isset($hashes[$i])) {
                return [200, ['state' => 'missing', 'first_missing' => $i]];
            }
        }
        $whole = NodeCopyPack::whole(array_values($hashes));
        $removed = [];
        if ($holding->status !== 'complete') {
            DB::table('node_copy_holdings')->where('id', $holding->id)->update(['status' => 'complete', 'whole_sha' => $whole, 'completed_at' => now(), 'updated_at' => now()]);
            // More complete copies than are kept: the oldest go.
            $keep = $this->keep();
            $complete = DB::table('node_copy_holdings')->where('owner_server_id', $serverId)->where('status', 'complete')
                ->when($this->bySeries(), fn ($q) => $q->where('series', $holding->series))->orderBy('completed_at')->orderBy('created_at')->get();
            foreach ($complete->slice(0, max(0, $complete->count() - $keep)) as $old) {
                if ((string) $old->id !== (string) $holding->id && $this->erase($old)) {
                    $removed[] = (string) $old->wire_id;
                }
            }
        }

        return [200, ['state' => 'confirmed', 'whole' => $whole, 'removed' => $removed]];
    }

    /** Gives one sealed chunk back to the node that sent it. */
    private function fetch(string $serverId, string $copy, array $body): array
    {
        $holding = $this->mine($serverId, $copy);
        $index = (int) ($body['idx'] ?? -1);
        if ($holding === null || $holding->status === 'removed' || $index < 0 || $index >= (int) $holding->chunks) {
            return [200, ['state' => 'missing']];
        }
        $file = $this->chunkFile($copy, $index);
        $data = is_file($file) ? @file_get_contents($file) : false;

        return is_string($data) && $data !== '' ? [200, ['state' => 'chunk', 'data' => base64_encode($data)]] : [200, ['state' => 'missing']];
    }

    /** Deletes one copy at the word of the node that sent it. */
    private function drop(string $serverId, string $copy): array
    {
        $holding = DB::table('node_copy_holdings')->where('wire_id', $copy)->first();
        if ($holding === null) {
            return [200, ['state' => 'not_found']];
        }
        if ((string) $holding->owner_server_id !== $serverId) {
            return [403, ['state' => 'refused']];
        }

        return $this->erase($holding) ? [200, ['state' => 'dropped']] : [500, ['state' => 'error']];
    }

    /**
     * Deletes the copies this node holds on links that no longer allow storage. Bounded batches by
     * key. Returns how many copies it deleted.
     */
    public function sweep(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $gone = 0;
        $after = null;
        do {
            $rows = DB::table('node_copy_holdings')->where('status', '!=', 'removed')
                ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit(200)->get();
            foreach ($rows as $row) {
                $after = (string) $row->id;
                if (! $this->links->allows((string) $row->link_id, 'storage') && $this->erase($row)) {
                    $gone++;
                }
            }
        } while ($rows->count() === 200);

        return $gone;
    }

    // ── The operator's settings ──────────────────────────────────────────────────────────────

    /** @return array{space_bytes: int, keep: int, space_set: bool} */
    public function settings(): array
    {
        $row = Schema::hasTable('node_care_settings') ? DB::table('node_care_settings')->first() : null;
        $set = $row !== null && $row->copy_space_bytes !== null && (int) $row->copy_space_bytes > 0;

        return [
            'space_bytes' => $set ? (int) $row->copy_space_bytes : $this->defaultSpace(),
            'keep' => max(1, min(100, (int) ($row->copy_keep ?? 0) ?: (int) config('node_care.copies.keep', 3))),
            'space_set' => $set,
        ];
    }

    /** The operator sets the space for each sending node (in MB, empty for the default) and the copies kept. */
    public function saveSettings(?int $spaceMb, ?int $keep): ?string
    {
        if (! Schema::hasTable('node_care_settings')) {
            return __('Copies are not ready on this box yet.');
        }
        $values = [
            'copy_space_bytes' => $spaceMb !== null && $spaceMb > 0 ? min($spaceMb, 1024 * 1024 * 1024) * 1048576 : null,
            'copy_keep' => $keep !== null && $keep > 0 ? min(100, $keep) : null,
            'updated_at' => now(),
        ];
        $row = DB::table('node_care_settings')->first();
        if ($row === null) {
            DB::table('node_care_settings')->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        } else {
            DB::table('node_care_settings')->where('id', $row->id)->update($values);
        }

        return null;
    }

    /** The copies this node holds for other nodes, as counts and sizes. It cannot open them. */
    public function view(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('node_copy_holdings')->where('status', '!=', 'removed')->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($h) => [
                'id' => (string) $h->id, 'kind' => (string) ($h->series ?? 'people'), 'node' => (string) ($h->owner_name ?: $h->owner_server_id), 'status' => (string) $h->status,
                'chunks' => (int) $h->chunks, 'have' => (int) $h->have, 'bytes' => (int) $h->bytes,
                'made_at' => WaitingDeliveries::iso($h->made_at), 'completed_at' => WaitingDeliveries::iso($h->completed_at),
            ])->values()->all();
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────

    /** The folder of the sealed chunks of one copy. */
    public function copyFolder(string $copy): string
    {
        return rtrim((string) config('node_care.copies.root'), '/').'/held/'.$copy;
    }

    private function chunkFile(string $copy, int $index): string
    {
        return $this->copyFolder($copy).'/'.$index.'.bin';
    }

    private function bySeries(): bool
    {
        return $this->seriesSeen = $this->seriesSeen || Schema::hasColumn('node_copy_holdings', 'series');
    }

    /**
     * The complete copies that make room for a new one: the oldest of the same kind first, then the
     * oldest of the other kinds. The last copy of another kind always stays. Null when they do not
     * make enough room.
     *
     * @return list<object>|null
     */
    private function oldestToGo(string $serverId, string $series, int $needed): ?array
    {
        $complete = DB::table('node_copy_holdings')->where('owner_server_id', $serverId)->where('status', 'complete')
            ->orderBy('completed_at')->limit(1000)->get();
        $kindOf = fn (object $h) => $this->bySeries() ? (string) $h->series : $series;
        $same = $complete->filter(fn ($h) => $kindOf($h) === $series);
        $others = $complete->filter(fn ($h) => $kindOf($h) !== $series)->groupBy($kindOf)->flatMap(fn ($rows) => $rows->slice(0, -1))->sortBy('completed_at');
        $go = [];
        foreach ($same->concat($others) as $holding) {
            if ($needed <= 0) {
                break;
            }
            $go[] = $holding;
            $needed -= (int) $holding->bytes;
        }

        return $needed <= 0 ? $go : null;
    }

    private function mine(string $serverId, string $copy): ?object
    {
        $row = DB::table('node_copy_holdings')->where('wire_id', $copy)->first();

        return $row !== null && (string) $row->owner_server_id === $serverId ? $row : null;
    }

    /** Bytes this node holds for one sending node. */
    private function held(string $serverId): int
    {
        return (int) DB::table('node_copy_holdings')->where('owner_server_id', $serverId)->where('status', '!=', 'removed')->sum('bytes');
    }

    private function space(string $serverId): int
    {
        return $this->settings()['space_bytes'];
    }

    private function keep(): int
    {
        return $this->settings()['keep'];
    }

    /** One tenth (the set share) of the free disk space, when the operator did not set a space. */
    private function defaultSpace(): int
    {
        $fixed = (int) config('node_care.copies.space_bytes');
        if ($fixed > 0) {
            return $fixed;
        }
        $at = (string) config('node_care.copies.root');
        while ($at !== '' && ! is_dir($at) && dirname($at) !== $at) {
            $at = dirname($at);
        }
        $free = (float) (@disk_free_space($at) ?: 0);
        $share = max(0.0, min(1.0, (float) config('node_care.copies.space_share', 0.10)));

        return (int) max(0, floor($free * $share));
    }

    /** Removes the chunks of a copy from the disk and marks the row. */
    private function erase(object $holding): bool
    {
        if (! $this->files->remove($this->copyFolder((string) $holding->wire_id))) {
            return false;
        }
        DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->delete();
        DB::table('node_copy_holdings')->where('id', $holding->id)->update(['status' => 'removed', 'have' => 0, 'bytes' => 0, 'removed_at' => now(), 'updated_at' => now()]);

        return true;
    }
}
