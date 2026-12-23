<?php

namespace App\Services\Replication;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The sealed list of the parts of a copy (W-0505, lane copies-restore).
 *
 * The list names each part, its place in the store, and the hash of its sealed bytes. It is
 * sealed with the key of the copy, like a part, so the holder cannot read it or change it
 * without the change being found. It is given to the holder once the person has taken a key
 * file, and again after each full walk that changed it. A new box of the same person reads it
 * back with the key from the key file and checks every part against it.
 *
 * With the list goes the hash of the takeover secret. The secret comes from the key of the
 * copy. A new box that holds the key shows the secret, and the holder lets it take the copy over.
 */
class CopyIndex
{
    /** The unit name the id of the list is made from. No table has this name. */
    public const UNIT = '_index';

    /** Part rows read in one query. */
    private const ROW_BATCH = 500;

    public function __construct(private readonly CopySeal $seal) {}

    public function ready(): bool
    {
        return Schema::hasTable('replication_copies') && Schema::hasTable('replication_parts') && Schema::hasColumn('replication_copies', 'index_sha') && $this->seal->ready();
    }

    /** The secret that lets a new box of the owner take the copy over. Only the key gives it. */
    public function claimSecret(string $key, string $copyId): string
    {
        return hash_hmac('sha256', 'claim|'.$copyId, $key);
    }

    /** The id the list is stored under. */
    public function indexId(string $key): string
    {
        return $this->seal->partId($key, self::UNIT, 0);
    }

    /**
     * The parts of the copy as this box records them, in unit and number order. Each entry is
     * [part id, unit, number, hash of the sealed bytes, key version]. Null when a part is bad or
     * not sent yet, because then the copy is not whole.
     *
     * @return list<array{0: string, 1: string, 2: int, 3: string, 4: int}>|null
     */
    public function localManifest(string $copyId): ?array
    {
        if (DB::table('replication_parts')->where('copy_id', $copyId)->where('state', '!=', 'held')->exists()) {
            return null;
        }
        $out = [];
        $after = null;
        do {
            $rows = DB::table('replication_parts')->where('copy_id', $copyId)
                ->when($after !== null, fn ($q) => $q->where('id', '>', $after))
                ->orderBy('id')->limit(self::ROW_BATCH)->get(['id', 'unit', 'seq', 'cipher_sha', 'key_version']);
            foreach ($rows as $row) {
                $after = (string) $row->id;
                $out[] = [(string) $row->id, (string) $row->unit, (int) $row->seq, (string) $row->cipher_sha, (int) $row->key_version];
            }
        } while ($rows->count() === self::ROW_BATCH);
        usort($out, fn ($a, $b) => [$a[1], $a[2]] <=> [$b[1], $b[2]]);

        return $out;
    }

    /** Gives the list to the holder when the person has taken a key file and the list changed. */
    public function refresh(string $copyId): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $copy = DB::table('replication_copies')->where('id', $copyId)->first();
        if ($copy === null || $copy->status !== 'active' || ($copy->key_exported_at ?? null) === null) {
            return false;
        }

        return $this->send($copy, false);
    }

    /** Seals the list and gives it to the holder. With $force it is sent even when it did not change. */
    public function send(object $copy, bool $force): bool
    {
        $copyId = (string) $copy->id;
        $key = $this->seal->key($copyId);
        $parts = $key !== null ? $this->localManifest($copyId) : null;
        if ($key === null || $parts === null || $parts === []) {
            return false;
        }
        $plain = (string) json_encode([
            'v' => 1, 'copy' => $copyId, 'owner_type' => (string) $copy->owner_type, 'owner_id' => (string) $copy->owner_id,
            'store' => (string) $copy->store, 'key_version' => (int) $copy->key_version, 'parts' => $parts,
        ], JSON_UNESCAPED_SLASHES);
        $sha = hash('sha256', $plain);
        if (! $force && hash_equals((string) ($copy->index_sha ?? ''), $sha)) {
            return true;
        }
        $indexId = $this->indexId($key);
        $sealed = $this->seal->seal($key, $copyId, $indexId, (int) $copy->key_version, $plain);
        $answer = $this->transport()->send((string) $copy->holder_server_id, [
            'type' => 'index', 'copy' => $copyId, 'link' => (string) $copy->link_wire_id, 'part' => $indexId,
            'sha256' => hash('sha256', $sealed), 'data' => base64_encode($sealed),
            'check' => hash('sha256', $this->claimSecret($key, $copyId)),
        ]);
        if (is_array($answer) && ($answer['state'] ?? null) === 'held') {
            DB::table('replication_copies')->where('id', $copyId)->update(['index_sha' => $sha, 'updated_at' => now()]);

            return true;
        }

        return false;
    }

    /**
     * Reads the list back from the holder and opens it with the key. The list is checked: it
     * must name this copy, and every entry must have the right shape.
     *
     * @return array{0: ?array<string, mixed>, 1: ?string} the list, or null and one sentence
     */
    public function fetch(object $copy, string $key): array
    {
        $copyId = (string) $copy->id;
        $answer = $this->transport()->send((string) $copy->holder_server_id, ['type' => 'index_fetch', 'copy' => $copyId]);
        if (! is_array($answer)) {
            return [null, __('The other box did not answer. Try again later.')];
        }
        $data = ($answer['state'] ?? null) === 'index' ? base64_decode((string) ($answer['data'] ?? ''), true) : false;
        if (! is_string($data) || $data === '') {
            return [null, __('The other box has no list of the parts of this copy. Nothing was restored.')];
        }
        $plain = $this->seal->open($key, $copyId, $this->indexId($key), (int) $copy->key_version, $data);
        $index = $plain !== null ? json_decode($plain, true) : null;
        if (! is_array($index) || ($index['v'] ?? null) !== 1 || ($index['copy'] ?? null) !== $copyId || ! is_array($index['parts'] ?? null)
            || ! Str::isUuid((string) ($index['owner_id'] ?? ''))) {
            return [null, __('The list of the parts of this copy was changed on the other box. Nothing was restored.')];
        }
        $parts = [];
        foreach ($index['parts'] as $p) {
            if (! is_array($p) || count($p) !== 5 || ! is_string($p[0]) || ! Str::isUuid($p[0]) || ! is_string($p[1]) || ! is_int($p[2])
                || ! is_string($p[3]) || ! preg_match('/^[0-9a-f]{64}$/', $p[3]) || ! is_int($p[4])) {
                return [null, __('The list of the parts of this copy was changed on the other box. Nothing was restored.')];
            }
            $parts[] = [$p[0], $p[1], $p[2], $p[3], $p[4]];
        }
        $index['parts'] = $parts;

        return [$index, null];
    }

    /** The one way a replication message leaves this box: the bound fake in a test, else the signed peer channel. */
    public function transport(): ReplicationTransport
    {
        return app()->bound(ReplicationTransport::class) ? app(ReplicationTransport::class) : app(PeerChannelTransport::class);
    }
}
