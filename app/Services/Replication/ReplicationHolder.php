<?php

namespace App\Services\Replication;

use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Links\JoinLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The holder's side of replication (W-0505): this box keeps sealed parts for another box.
 *
 * A part is stored as it arrives. This box has no key for it and never opens it. A new part is
 * taken only while an approved link from the owner's box allows storage (JoinLinks::allows) and
 * the allowance has room. Every other message is answered only for the box that owns the copy.
 * The holder proves that it holds a part by hashing a range of it with the nonce the owner sent.
 * A revoke deletes every part of the copy.
 *
 * What this box knows about a copy: the owner's box, the number of parts, and their size.
 */
class ReplicationHolder
{
    /** The most part ids one drop message names. */
    private const DROP_LIMIT = 500;

    public function __construct(private readonly JoinLinks $links, private readonly BackupStore $files) {}

    public function ready(): bool
    {
        return Schema::hasTable('replication_holdings') && $this->links->ready();
    }

    /**
     * Takes one replication message from a trusted box. The signature is already checked. The
     * sender is the box the signature names, never a value in the body.
     *
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer
     */
    public function receive(string $serverId, ?string $serverName, array $body): array
    {
        if (! $this->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        // Only plain values are read. A list where a word belongs is an invalid message, never an error.
        foreach (['type', 'copy', 'part', 'link', 'sha256', 'data', 'nonce', 'offset', 'length', 'check', 'secret', 'sealing', 'key', 'version'] as $field) {
            if (isset($body[$field]) && ! is_scalar($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $copy = (string) ($body['copy'] ?? '');
        if (! Str::isUuid($copy)) {
            return [422, ['state' => 'invalid']];
        }

        return match ((string) ($body['type'] ?? '')) {
            'put' => $this->put($serverId, $serverName, $copy, $body),
            // Work row W-1093: the owner asks with its choice (closed or open) before it sends a part.
            'terms' => $this->terms($serverId, $serverName, $copy, $body),
            'prove' => $this->prove($serverId, $copy, $body),
            'fetch' => $this->fetch($serverId, $copy, $body),
            'drop' => $this->drop($serverId, $copy, $body),
            'revoke' => $this->revoke($serverId, $copy),
            // Lane copies-restore: the sealed list of parts, reading it back, and a new box of the same person taking over.
            'index' => $this->index($serverId, $copy, $body),
            'index_fetch' => $this->indexFetch($serverId, $copy),
            'claim' => $this->claim($serverId, $serverName, $copy, $body),
            default => [422, ['state' => 'invalid']],
        };
    }

    // ── Lane copies-restore: the list of parts and the takeover by a new box ──────────────────

    /**
     * Stores the sealed list of the parts of a copy, beside the parts. This box cannot read it.
     * It also keeps the hash of the takeover secret, so the owner can later take the copy over
     * from a new box. The list is small and is not counted against the allowance.
     */
    private function index(string $serverId, string $copy, array $body): array
    {
        $data = base64_decode((string) ($body['data'] ?? ''), true);
        if ($data === false || $data === '' || strlen($data) > CopySeal::MAX_SEALED_BYTES
            || ! hash_equals(hash('sha256', $data), (string) ($body['sha256'] ?? ''))) {
            return [422, ['state' => 'invalid']];
        }
        $wire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($wire)
            ? DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $serverId)->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $holding = $this->mine($serverId, $copy);
        if ($holding === null) {
            return [200, ['state' => 'not_found']];
        }
        $file = $this->indexFile($copy);
        $this->files->ensure(dirname($file));
        if (file_put_contents($file.'.part', $data) !== strlen($data) || ! rename($file.'.part', $file)) {
            @unlink($file.'.part');

            return [500, ['state' => 'error']];
        }
        $check = (string) ($body['check'] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/', $check) && Schema::hasColumn('replication_holdings', 'claim_check')) {
            DB::table('replication_holdings')->where('id', $holding->id)->update(['claim_check' => $check, 'updated_at' => now()]);
        }

        return [200, ['state' => 'held']];
    }

    /** Gives the sealed list of parts back to the box that owns the copy. */
    private function indexFetch(string $serverId, string $copy): array
    {
        if ($this->mine($serverId, $copy) === null) {
            return [200, ['state' => 'missing']];
        }
        $file = $this->indexFile($copy);
        $data = is_file($file) ? @file_get_contents($file) : false;

        return is_string($data) && $data !== '' ? [200, ['state' => 'index', 'data' => base64_encode($data)]] : [200, ['state' => 'missing']];
    }

    /**
     * A new box of the same person takes over a copy. It shows the secret that only the key of
     * the copy gives, and it must have an approved link to this box that allows storage. From
     * then on only the new box reads, proves or deletes the copy.
     */
    private function claim(string $serverId, ?string $serverName, string $copy, array $body): array
    {
        $wire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($wire)
            ? DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $serverId)->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->where('status', 'holding')->first();
        $check = $holding !== null && Schema::hasColumn('replication_holdings', 'claim_check') ? (string) ($holding->claim_check ?? '') : '';
        $secret = (string) ($body['secret'] ?? '');
        if ($check === '' || ! preg_match('/^[0-9a-f]{64}$/', $secret) || ! hash_equals($check, hash('sha256', $secret))) {
            return [200, ['state' => 'not_found']];
        }
        DB::table('replication_holdings')->where('id', $holding->id)->update([
            'owner_server_id' => $serverId, 'owner_name' => $serverName !== null ? mb_substr($serverName, 0, 160) : null,
            'link_id' => $link->id, 'updated_at' => now(),
        ]);

        return [200, ['state' => 'claimed', 'parts' => (int) $holding->parts]];
    }

    /**
     * Work row W-1093: the owner's box asks whether this box keeps the copy the way the owner
     * chose it. A copy this box does not accept is noted with its reason and nothing of it is
     * kept. For an open copy the message carries the key of the copy, sealed to this box.
     */
    private function terms(string $serverId, ?string $serverName, string $copy, array $body): array
    {
        $terms = app(CopyTerms::class);
        if (! CopyTerms::ready()) {
            return [200, ['state' => 'accepted', 'accepts' => 'sealed']];
        }
        $mode = (string) ($body['sealing'] ?? '');
        if (! in_array($mode, CopyTerms::MODES, true)) {
            return [422, ['state' => 'invalid']];
        }
        $wire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($wire)
            ? DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $serverId)->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
        if ($holding !== null && (string) $holding->owner_server_id !== $serverId) {
            return [403, ['state' => 'refused']];
        }
        if (! $terms->acceptsMode($mode)) {
            $terms->refuse($copy, $link, $serverId, $serverName, $mode);

            return [200, ['state' => 'not_accepted', 'accepts' => $terms->word()]];
        }
        $key = $mode === 'open' && is_string($body['key'] ?? null) && strlen($body['key']) <= 1024 ? $body['key'] : null;
        if ($mode === 'open' && $key === null) {
            return [422, ['state' => 'invalid']];
        }
        $terms->accepted($copy);
        $values = ['sealing' => $mode, 'key_sealed' => $key, 'key_version' => $key !== null ? max(1, (int) ($body['version'] ?? 1)) : null, 'updated_at' => now()];
        if ($holding !== null) {
            DB::table('replication_holdings')->where('id', $holding->id)->update($values);
        } elseif ($mode === 'open') {
            try {
                DB::table('replication_holdings')->insert($values + [
                    'id' => (string) Str::uuid(), 'copy_wire_id' => $copy, 'owner_server_id' => $serverId,
                    'owner_name' => $serverName !== null ? mb_substr($serverName, 0, 160) : null, 'link_id' => $link->id,
                    'parts' => 0, 'bytes' => 0, 'status' => 'holding', 'created_at' => now(),
                ]);
            } catch (\Throwable) {
                DB::table('replication_holdings')->where('copy_wire_id', $copy)->update($values);
            }
        }

        return [200, ['state' => 'accepted', 'accepts' => $terms->word()]];
    }

    /**
     * Work row W-1093: one part of an open copy, opened with the key the owner gave this box.
     * Null for a closed copy: this box has no key for it.
     */
    public function opened(string $copy, string $part): ?string
    {
        $holding = CopyTerms::ready() ? DB::table('replication_holdings')->where('copy_wire_id', $copy)->where('status', 'holding')->first() : null;
        if ($holding === null || $holding->sealing !== 'open' || $holding->key_sealed === null) {
            return null;
        }
        try {
            $key = base64_decode(app(\App\Services\Federation\InstanceIdentityService::class)->openSealed((string) $holding->key_sealed), true);
        } catch (\Throwable) {
            return null;
        }
        $sealed = $this->read((string) $holding->owner_server_id, $copy, $part);
        if (! is_string($key) || strlen($key) !== 32 || $sealed === null) {
            return null;
        }

        return app(CopySeal::class)->open($key, $copy, $part, (int) $holding->key_version, $sealed);
    }

    private function indexFile(string $copy): string
    {
        return $this->copyFolder($copy).'/index.bin';
    }

    /** Stores one sealed part. The same part sent twice is stored once. */
    private function put(string $serverId, ?string $serverName, string $copy, array $body): array
    {
        $part = (string) ($body['part'] ?? '');
        $data = base64_decode((string) ($body['data'] ?? ''), true);
        if (! Str::isUuid($part) || $data === false || $data === '' || strlen($data) > CopySeal::MAX_SEALED_BYTES
            || ! hash_equals(hash('sha256', $data), (string) ($body['sha256'] ?? ''))) {
            return [422, ['state' => 'invalid']];
        }
        $wire = (string) ($body['link'] ?? '');
        $link = Str::isUuid($wire)
            ? DB::table('peer_links')->where('wire_id', $wire)->where('direction', 'incoming')->where('peer_server_id', $serverId)->first()
            : null;
        if ($link === null || ! $this->links->allows((string) $link->id, 'storage')) {
            return [403, ['state' => 'refused']];
        }
        $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
        if ($holding !== null && (string) $holding->owner_server_id !== $serverId) {
            return [403, ['state' => 'refused']];
        }
        // Work row W-1093: a part of a copy this box does not accept is not kept.
        if (CopyTerms::ready()) {
            $mode = in_array($body['sealing'] ?? null, CopyTerms::MODES, true) ? (string) $body['sealing'] : 'sealed';
            $terms = app(CopyTerms::class);
            if (! $terms->acceptsMode($mode) || ($mode === 'open' && ($holding === null || $holding->key_sealed === null))) {
                $terms->refuse($copy, $link, $serverId, $serverName, $mode);

                return [200, ['state' => 'not_accepted', 'accepts' => $terms->word()]];
            }
        }

        $file = $this->partFile($copy, $part);
        clearstatcache(true, $file);
        $old = is_file($file) ? (int) filesize($file) : null;
        $add = strlen($data) - (int) $old;
        $held = (int) DB::table('replication_holdings')->where('link_id', $link->id)->where('status', 'holding')->sum('bytes');
        $allowance = $this->allowance();
        if ($add > 0 && $add > $allowance->room($link, $held)) {
            // resource-offers lane (W-0506): the answer names why with a fixed code, never with text.
            $reason = $allowance instanceof OfferAllowance ? $allowance->reason() : null;

            return [507, ['state' => 'full'] + ($reason !== null ? ['reason' => $reason] : [])];
        }

        $this->files->ensure(dirname($file));
        if (file_put_contents($file.'.part', $data) !== strlen($data) || ! rename($file.'.part', $file)) {
            @unlink($file.'.part');

            return [500, ['state' => 'error']];
        }

        if ($holding === null) {
            try {
                DB::table('replication_holdings')->insert([
                    'id' => (string) Str::uuid(), 'copy_wire_id' => $copy, 'owner_server_id' => $serverId,
                    'owner_name' => $serverName !== null ? mb_substr($serverName, 0, 160) : null, 'link_id' => $link->id,
                    'parts' => 0, 'bytes' => 0, 'status' => 'holding', 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Throwable) {
                // Another part of the same copy made the row first.
            }
        }
        DB::table('replication_holdings')->where('copy_wire_id', $copy)->update([
            'parts' => DB::raw('parts + '.($old === null ? 1 : 0)), 'bytes' => DB::raw('bytes + '.$add),
            'link_id' => $link->id, 'status' => 'holding', 'deleted_at_holder' => null, 'updated_at' => now(),
        ]);

        return [200, ['state' => 'held', 'bytes' => strlen($data)]];
    }

    /** Answers one proof question: the hash of the nonce and a range of the part. */
    private function prove(string $serverId, string $copy, array $body): array
    {
        $data = $this->read($serverId, $copy, (string) ($body['part'] ?? ''));
        if ($data === null) {
            return [200, ['state' => 'missing']];
        }
        $hash = CopySeal::proofHash((string) ($body['nonce'] ?? ''), (int) ($body['offset'] ?? -1), (int) ($body['length'] ?? 0), $data);

        return $hash === null ? [422, ['state' => 'invalid']] : [200, ['state' => 'proof', 'hash' => $hash]];
    }

    /** Gives one sealed part back to its owner. */
    private function fetch(string $serverId, string $copy, array $body): array
    {
        $data = $this->read($serverId, $copy, (string) ($body['part'] ?? ''));

        return $data === null ? [200, ['state' => 'missing']] : [200, ['state' => 'part', 'data' => base64_encode($data)]];
    }

    /** Deletes the named parts of a copy. The owner sends this when data is gone from the store. */
    private function drop(string $serverId, string $copy, array $body): array
    {
        if ($this->mine($serverId, $copy) === null) {
            return [200, ['state' => 'not_found']];
        }
        $parts = 0;
        $bytes = 0;
        foreach (array_slice(array_values((array) ($body['parts'] ?? [])), 0, self::DROP_LIMIT) as $part) {
            if (! is_string($part) || ! Str::isUuid($part)) {
                continue;
            }
            $file = $this->partFile($copy, $part);
            clearstatcache(true, $file);
            if (is_file($file)) {
                $size = (int) filesize($file);
                if (@unlink($file)) {
                    $parts++;
                    $bytes += $size;
                }
            }
        }
        if ($parts > 0) {
            $row = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
            DB::table('replication_holdings')->where('copy_wire_id', $copy)->update([
                'parts' => max(0, (int) $row->parts - $parts), 'bytes' => max(0, (int) $row->bytes - $bytes), 'updated_at' => now(),
            ]);
        }

        return [200, ['state' => 'dropped', 'parts' => $parts]];
    }

    /** Deletes every part of a copy at the owner's word. */
    private function revoke(string $serverId, string $copy): array
    {
        $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
        if ($holding === null) {
            return [200, ['state' => 'not_found']];
        }
        if ((string) $holding->owner_server_id !== $serverId) {
            return [403, ['state' => 'refused']];
        }

        return $this->erase($holding) ? [200, ['state' => 'deleted']] : [500, ['state' => 'error']];
    }

    /**
     * Deletes the copies this box holds on links that no longer allow storage. The links are
     * checked in batches by key. Returns how many copies it deleted.
     */
    public function sweep(): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $gone = 0;
        $after = null;
        do {
            $rows = DB::table('replication_holdings')->where('status', 'holding')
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

    /**
     * What the Copies page shows of this side: the copies this box holds, as counts and sizes.
     * A node operator sees all of them. Another person sees those on links to them personally.
     *
     * @return list<array<string, mixed>>
     */
    public function view(User $by): array
    {
        if (! $this->ready()) {
            return [];
        }
        $q = DB::table('replication_holdings as h')->join('peer_links as l', 'l.id', '=', 'h.link_id')->where('h.status', 'holding');
        if (! ($by->is_operator ?? false)) {
            $q->where('l.kind', 'person')->where('l.target_id', (string) $by->id);
        }

        return $q->orderByDesc('h.updated_at')->limit(100)
            ->get(['h.*', 'l.requester_name', 'l.target_label'])
            ->map(fn ($h) => [
                'sealing' => (string) ($h->sealing ?? 'sealed'),
                'id' => (string) $h->id, 'node' => $h->owner_name, 'who' => $h->requester_name, 'for' => $h->target_label,
                'parts' => (int) $h->parts, 'bytes' => (int) $h->bytes, 'since' => $h->created_at, 'changed' => $h->updated_at,
            ])->values()->all();
    }

    /** The folder of the sealed parts of one copy. */
    public function copyFolder(string $copy): string
    {
        return rtrim((string) config('replication.root'), '/').'/held/'.$copy;
    }

    private function partFile(string $copy, string $part): string
    {
        return $this->copyFolder($copy).'/'.$part.'.bin';
    }

    /** The holding row of a copy when this box is the one that owns the copy. */
    private function mine(string $serverId, string $copy): ?object
    {
        $row = DB::table('replication_holdings')->where('copy_wire_id', $copy)->where('status', 'holding')->first();

        return $row !== null && (string) $row->owner_server_id === $serverId ? $row : null;
    }

    /** The bytes of one stored part, for the box that owns the copy only. */
    private function read(string $serverId, string $copy, string $part): ?string
    {
        if (! Str::isUuid($part) || $this->mine($serverId, $copy) === null) {
            return null;
        }
        $file = $this->partFile($copy, $part);
        $data = is_file($file) ? @file_get_contents($file) : false;

        return is_string($data) && $data !== '' ? $data : null;
    }

    /** Removes the parts of a copy from the disk and marks the row. */
    private function erase(object $holding): bool
    {
        $dir = $this->copyFolder((string) $holding->copy_wire_id);
        if (! $this->files->remove($dir)) {
            return false;
        }
        DB::table('replication_holdings')->where('id', $holding->id)->update([
            'parts' => 0, 'bytes' => 0, 'status' => 'deleted', 'deleted_at_holder' => now(), 'updated_at' => now(),
        ]);
        // Lane copies-restore: the takeover check of a deleted copy is forgotten. A key file of
        // the old key cannot take over a copy that is started again later.
        if (Schema::hasColumn('replication_holdings', 'claim_check')) {
            DB::table('replication_holdings')->where('id', $holding->id)->update(['claim_check' => null]);
        }

        return true;
    }

    private function allowance(): HoldingAllowance
    {
        // resource-offers lane (W-0506): accepted offers are the limit. OfferAllowance falls back to DiskShareAllowance on a node with no storage offer.
        return app()->bound(HoldingAllowance::class) ? app(HoldingAllowance::class) : app(OfferAllowance::class);
    }
}
