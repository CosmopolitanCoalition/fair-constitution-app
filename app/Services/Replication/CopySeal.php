<?php

namespace App\Services\Replication;

use App\Services\Backup\BackupStore;
use App\Support\CredentialVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The key of a copy, the sealing of its parts, and the proof arithmetic (W-0505).
 *
 * Each copy has one 32-byte key. It is kept in credential_owner_keys under the owner type
 * "copy_key", wrapped by this box's own key, so the application key rotation covers it. The key
 * never leaves this box. A part is compressed, then sealed with AES-256-GCM. The copy id, the part
 * id and the key version are bound into the seal, so a part cannot be passed off as another.
 *
 * A proof question is a random 16-byte nonce and a range of the sealed part. The answer is the
 * SHA-256 of the nonce followed by the bytes of the range. A range that reaches the end of the
 * part continues at its start. The holder needs the bytes to answer. It never needs the key.
 */
class CopySeal
{
    public const KEY_OWNER_TYPE = 'copy_key';

    /** The first bytes of every sealed part. */
    private const MAGIC = 'CGR1';

    /** The largest part of data before sealing, whatever the box. */
    public const MAX_PART_BYTES = 4194304;

    /** The largest sealed part a holder takes. A part grows past the usual size when one row alone is larger than a part. */
    public const MAX_SEALED_BYTES = self::MAX_PART_BYTES * 4;

    public function __construct(private readonly BackupStore $box) {}

    /** True when this box has the table that keeps the keys. */
    public function ready(): bool
    {
        return Schema::hasTable('credential_owner_keys');
    }

    /** Bytes of data in one part: one sixty-fourth of the memory of this process, between 64 KB and 4 MB. */
    public function partBytes(): int
    {
        $set = (int) config('replication.part_bytes');
        $size = $set > 0 ? $set : intdiv($this->box->memoryBytes(), 64);

        return (int) max(65536, min(self::MAX_PART_BYTES, $size));
    }

    /** Rows read from a table in one query. */
    public function batchRows(): int
    {
        $set = (int) config('replication.batch_rows');

        return $set > 0 ? $set : $this->box->batchRows();
    }

    /** Makes a new key for the copy. A key the copy had before is replaced and cannot be read again. */
    public function newKey(string $copyId): void
    {
        $where = ['owner_type' => self::KEY_OWNER_TYPE, 'owner_id' => $copyId];
        $wrapped = CredentialVault::wrapOwnerKey(self::KEY_OWNER_TYPE, $copyId, random_bytes(32));
        if (DB::table('credential_owner_keys')->where($where)->exists()) {
            DB::table('credential_owner_keys')->where($where)->update(['wrapped_key' => $wrapped, 'updated_at' => now()]);

            return;
        }
        DB::table('credential_owner_keys')->insert($where + ['id' => (string) Str::uuid(), 'wrapped_key' => $wrapped, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The key of the copy, or null when this box cannot open it. */
    public function key(string $copyId): ?string
    {
        $row = DB::table('credential_owner_keys')->where('owner_type', self::KEY_OWNER_TYPE)->where('owner_id', $copyId)->first();
        $key = $row !== null ? CredentialVault::unwrapOwnerKey($row) : null;

        return $key !== null && strlen($key) === 32 ? $key : null;
    }

    // Lane copies-restore: a key the person brings back in a key file is kept the same way as a new key.
    /** Keeps a given key for the copy, wrapped by this box's own key. */
    public function putKey(string $copyId, string $key): void
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException(__('A copy key has 32 bytes.'));
        }
        $where = ['owner_type' => self::KEY_OWNER_TYPE, 'owner_id' => $copyId];
        $wrapped = CredentialVault::wrapOwnerKey(self::KEY_OWNER_TYPE, $copyId, $key);
        if (DB::table('credential_owner_keys')->where($where)->exists()) {
            DB::table('credential_owner_keys')->where($where)->update(['wrapped_key' => $wrapped, 'updated_at' => now()]);

            return;
        }
        DB::table('credential_owner_keys')->insert($where + ['id' => (string) Str::uuid(), 'wrapped_key' => $wrapped, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Removes the key of a copy that no longer exists. */
    public function forgetKey(string $copyId): void
    {
        DB::table('credential_owner_keys')->where('owner_type', self::KEY_OWNER_TYPE)->where('owner_id', $copyId)->delete();
    }

    /**
     * The id of a part: the same key, unit and number always give the same id. Two runs that send
     * the same part at the same time write one file on the holder and one row here. The id is a
     * keyed hash, so the holder learns nothing about the unit from it.
     */
    public function partId(string $key, string $unit, int $seq): string
    {
        $hex = substr(hash_hmac('sha256', 'part|'.$unit.'|'.$seq, $key), 0, 32);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /** Seals one part. The result is what the holder stores. */
    public function seal(string $key, string $copyId, string $partId, int $keyVersion, string $plain): string
    {
        $packed = gzcompress($plain, 6);
        if ($packed === false) {
            throw new \RuntimeException(__('The part could not be compressed.'));
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($packed, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::bound($copyId, $partId, $keyVersion), 16);
        if ($cipher === false) {
            throw new \RuntimeException(__('The part could not be sealed.'));
        }

        return self::MAGIC.$iv.$tag.$cipher;
    }

    /** Opens a sealed part, or gives null when the key, the ids or the bytes are not the right ones. */
    public function open(string $key, string $copyId, string $partId, int $keyVersion, string $sealed): ?string
    {
        if (strlen($sealed) < 32 || substr($sealed, 0, 4) !== self::MAGIC) {
            return null;
        }
        $packed = openssl_decrypt(substr($sealed, 32), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($sealed, 4, 12), substr($sealed, 16, 16), self::bound($copyId, $partId, $keyVersion));
        if ($packed === false) {
            return null;
        }
        $plain = @gzuncompress($packed);

        return $plain === false ? null : $plain;
    }

    /**
     * Makes proof questions for a sealed part, each with the answer only a box that holds the
     * bytes can give. The owner keeps them and asks each one once.
     *
     * @return list<array{0: string, 1: int, 2: int, 3: string}> nonce, offset, length, answer
     */
    public function mintProofs(string $sealed): array
    {
        $size = strlen($sealed);
        if ($size === 0) {
            return [];
        }
        $share = max(0.01, min(1.0, (float) config('replication.proof_share', 1.0)));
        $length = (int) max(1, min($size, (int) ceil($size * $share)));
        $count = max(1, min(64, (int) config('replication.proofs_per_part', 6)));
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $nonce = bin2hex(random_bytes(16));
            $offset = random_int(0, $size - 1);
            $out[] = [$nonce, $offset, $length, (string) self::proofHash($nonce, $offset, $length, $sealed)];
        }

        return $out;
    }

    /** The answer to one proof question, or null when the question does not fit the part. */
    public static function proofHash(string $nonce, int $offset, int $length, string $sealed): ?string
    {
        $size = strlen($sealed);
        if (! preg_match('/^[0-9a-f]{32}$/', $nonce) || $size === 0 || $offset < 0 || $offset >= $size || $length < 1 || $length > $size) {
            return null;
        }
        $range = substr($sealed, $offset, $length);
        if (strlen($range) < $length) {
            $range .= substr($sealed, 0, $length - strlen($range));
        }

        return hash('sha256', hex2bin($nonce).$range);
    }

    private static function bound(string $copyId, string $partId, int $keyVersion): string
    {
        return $copyId.'|'.$partId.'|'.$keyVersion;
    }
}
