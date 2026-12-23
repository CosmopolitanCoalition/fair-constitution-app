<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Envelope encryption for owned credentials (AES-256-GCM).
 *
 *   node key  (derived from the application key)  wraps  each owner's key
 *   owner key (one per person or organization)    wraps  each credential's data key
 *   data key  (one per credential)                seals  the secret
 *
 * A change of owner re-wraps the data key. The secret itself is not re-encrypted. Giving an owner's
 * key to another node later means wrapping that one key for the node. Rows sealed by the first
 * scheme (SecretVault, "v1.") still open and are re-sealed here when they are next written.
 */
class CredentialVault
{
    /** @return array{ciphertext: string, wrapped_key: string} */
    public static function seal(string $ownerType, string $ownerId, string $credentialId, string $plain): array
    {
        $dataKey = random_bytes(32);

        return [
            'ciphertext' => 'v2.'.self::enc($dataKey, $plain, $credentialId),
            'wrapped_key' => self::enc(self::ownerKey($ownerType, $ownerId), $dataKey, $credentialId),
        ];
    }

    /** The secret of a user_secrets row, or null when it cannot be opened. */
    public static function open(object $row): ?string
    {
        $sealed = (string) $row->ciphertext;
        if (str_starts_with($sealed, 'v1.')) {
            return SecretVault::open((string) $row->user_id, $sealed);
        }
        $dataKey = self::dataKey($row);

        return $dataKey === null ? null : self::dec($dataKey, substr($sealed, 3), (string) $row->id);
    }

    /**
     * The row's columns under a new owner. A v1 row is sealed afresh. A v2 row keeps its ciphertext.
     *
     * @return array{ciphertext: string, wrapped_key: string}|null
     */
    public static function rewrap(object $row, string $ownerType, string $ownerId): ?array
    {
        if (str_starts_with((string) $row->ciphertext, 'v1.')) {
            $plain = self::open($row);

            return $plain === null ? null : self::seal($ownerType, $ownerId, (string) $row->id, $plain);
        }
        $dataKey = self::dataKey($row);

        return $dataKey === null ? null : [
            'ciphertext' => (string) $row->ciphertext,
            'wrapped_key' => self::enc(self::ownerKey($ownerType, $ownerId), $dataKey, (string) $row->id),
        ];
    }

    /** An owner key row's plain key under the application key now in config. Used by key rotation. */
    public static function unwrapOwnerKey(object $ownerKeyRow): ?string
    {
        return self::dec(self::nodeKey(), (string) $ownerKeyRow->wrapped_key, $ownerKeyRow->owner_type.':'.$ownerKeyRow->owner_id);
    }

    public static function wrapOwnerKey(string $ownerType, string $ownerId, string $plainKey): string
    {
        return self::enc(self::nodeKey(), $plainKey, $ownerType.':'.$ownerId);
    }

    // ── Lane credential-homes (W-0681): the owner key travels to the homes the owner chose ──────────

    /** The plain owner key of this owner on this node. It is made when the owner has none. */
    public static function plainOwnerKey(string $ownerType, string $ownerId): string
    {
        return self::ownerKey($ownerType, $ownerId);
    }

    /** The secret of a sealed row, opened with an owner key given by the caller (a home opens its copy this way). */
    public static function openWithOwnerKey(object $row, string $ownerKey): ?string
    {
        $sealed = (string) ($row->ciphertext ?? '');
        if (strlen($ownerKey) !== 32 || ! str_starts_with($sealed, 'v2.') || empty($row->wrapped_key)) {
            return null;
        }
        $dataKey = self::dec($ownerKey, (string) $row->wrapped_key, (string) $row->id);
        if ($dataKey === null || strlen($dataKey) !== 32) {
            return null;
        }

        return self::dec($dataKey, substr($sealed, 3), (string) $row->id);
    }

    /**
     * Seals a secret under an owner key given by the caller. A home that renews a token seals the new
     * one this way, so the origin and the other homes open it with the same owner key.
     *
     * @return array{ciphertext: string, wrapped_key: string}
     */
    public static function sealWithOwnerKey(string $ownerKey, string $credentialId, string $plain): array
    {
        if (strlen($ownerKey) !== 32) {
            throw new \RuntimeException(__('The owner key is not valid.'));
        }
        $dataKey = random_bytes(32);

        return [
            'ciphertext' => 'v2.'.self::enc($dataKey, $plain, $credentialId),
            'wrapped_key' => self::enc($ownerKey, $dataKey, $credentialId),
        ];
    }

    private static function dataKey(object $row): ?string
    {
        if (! str_starts_with((string) $row->ciphertext, 'v2.') || empty($row->wrapped_key) || empty($row->owner_id)) {
            return null;
        }
        $key = self::dec(self::ownerKey((string) $row->owner_type, (string) $row->owner_id), (string) $row->wrapped_key, (string) $row->id);

        return $key !== null && strlen($key) === 32 ? $key : null;
    }

    private static function ownerKey(string $ownerType, string $ownerId): string
    {
        $where = ['owner_type' => $ownerType, 'owner_id' => $ownerId];
        $row = DB::table('credential_owner_keys')->where($where)->first();
        if (! $row) {
            DB::table('credential_owner_keys')->insertOrIgnore($where + [
                'id' => (string) Str::uuid(), 'wrapped_key' => self::wrapOwnerKey($ownerType, $ownerId, random_bytes(32)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = DB::table('credential_owner_keys')->where($where)->first();
        }
        $key = $row ? self::unwrapOwnerKey($row) : null;
        if ($key === null || strlen($key) !== 32) {
            throw new \RuntimeException(__('The owner key cannot be opened.'));
        }

        return $key;
    }

    private static function nodeKey(): string
    {
        $app = (string) config('app.key');
        if (str_starts_with($app, 'base64:')) {
            $app = base64_decode(substr($app, 7), true) ?: $app;
        }

        return hash_hkdf('sha256', $app, 32, 'cga-credential-kek-v1');
    }

    private static function enc(string $key, string $plain, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false) {
            throw new \RuntimeException(__('The value could not be sealed.'));
        }

        return base64_encode($iv.$tag.$cipher);
    }

    private static function dec(string $key, string $sealed, string $aad): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $aad);

        return $plain === false ? null : $plain;
    }
}
