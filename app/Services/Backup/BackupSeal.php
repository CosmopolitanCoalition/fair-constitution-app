<?php

namespace App\Services\Backup;

/**
 * The seal of a people backup (W-0660, lane sec-rest).
 *
 * Each table file of a people backup is gzip JSON lines, sealed with AES-256-GCM in frames of one
 * megabyte. Each frame carries the backup id, the table name, its number and a last-frame mark as
 * authenticated data. A frame that is changed, moved, dropped, cut short or copied from another
 * table or backup does not open. The manifest carries an HMAC under a key made from the same
 * backup key, so a changed list of files is refused too.
 *
 * The backup key is BACKUP_SEAL_KEY when it is set, else the APP_KEY of the box that made the
 * backup. The key is never written into the backup. The manifest holds only a short key id, which
 * tells a restore whether the key it was given is the right one and reveals nothing of the key.
 * A restore takes the key from the box's own settings, from a key file outside the backup folder,
 * or from the operator at the prompt.
 */
final class BackupSeal
{
    public const MAGIC = "CGA-SEALED-BACKUP-1\n";

    /** Compressed bytes per sealed frame. */
    public const FRAME_BYTES = 1048576;

    /** The key text must hold at least this many bytes after a base64: prefix is decoded. */
    public const MIN_KEY_BYTES = 16;

    private const INFO = 'cga-backup-seal-v1';

    /** The backup key of this box: BACKUP_SEAL_KEY, else APP_KEY. Null when neither is set. */
    public static function configuredKey(): ?string
    {
        $text = trim((string) config('backup.seal_key'));

        return self::keyFromText($text !== '' ? $text : (string) config('app.key'));
    }

    /**
     * A key as the operator writes it: "base64:..." (the form of APP_KEY) or plain text of at least
     * 16 bytes. Null when the text is too short to be a key.
     */
    public static function keyFromText(string $text): ?string
    {
        $text = trim($text);
        if (str_starts_with($text, 'base64:')) {
            $raw = base64_decode(substr($text, 7), true);
            $text = $raw === false ? '' : $raw;
        }
        if (strlen($text) < self::MIN_KEY_BYTES) {
            return null;
        }

        return hash_hkdf('sha256', $text, 32, self::INFO);
    }

    /** A short id of a key. It shows whether a key fits a backup and cannot be turned back into the key. */
    public static function keyId(string $key): string
    {
        return substr(hash_hmac('sha256', 'cga-backup-key-id', $key), 0, 16);
    }

    public static function newBackupId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** The seal facts a manifest carries. No key is among them. */
    public static function facts(string $key, string $backupId): array
    {
        return ['version' => 1, 'cipher' => 'aes-256-gcm', 'frame_bytes' => self::FRAME_BYTES, 'backup_id' => $backupId, 'key_id' => self::keyId($key)];
    }

    public static function isSealed(?array $manifest): bool
    {
        return is_array($manifest['seal'] ?? null) && is_string($manifest['seal']['backup_id'] ?? null);
    }

    /** The manifest with its HMAC added. */
    public static function signManifest(array $manifest, string $key): array
    {
        unset($manifest['mac']);
        $manifest['mac'] = self::mac($manifest, $key);

        return $manifest;
    }

    /** Null when the manifest is sealed, fits the key and is unchanged. Else the problem in plain words. */
    public static function checkManifest(array $manifest, string $key): ?string
    {
        if (! self::isSealed($manifest) || ! is_string($manifest['mac'] ?? null)) {
            return __('This backup is not sealed.');
        }
        if (! hash_equals((string) ($manifest['seal']['key_id'] ?? ''), self::keyId($key))) {
            return __('The key does not belong to this backup. Give the key of the box that made it.');
        }
        $mac = (string) $manifest['mac'];
        unset($manifest['mac']);

        return hash_equals(self::mac($manifest, $key), $mac) ? null : __('The list of files of this backup was changed. The backup is refused.');
    }

    /** The name a sealed table file is bound to: the backup and the table. */
    public static function label(string $backupId, string $table): string
    {
        return $backupId.'/'.$table;
    }

    /** The authenticated data of one frame. */
    public static function aad(string $label, int $index, bool $last): string
    {
        return $label.'|'.$index.'|'.($last ? '1' : '0');
    }

    /** The key of one table file, made from the backup key and the file's label. */
    public static function fileKey(string $key, string $label): string
    {
        return hash_hkdf('sha256', $key, 32, 'cga-backup-file-v1|'.$label);
    }

    public static function writer(string $file, string $key, string $label): SealedWriter
    {
        return new SealedWriter($file, self::fileKey($key, $label), $label);
    }

    /**
     * The lines of a sealed table file, without line ends. Throws when the file does not open:
     * it was changed, cut short, copied from another table or backup, or the key is wrong.
     *
     * @return \Generator<int, string>
     */
    public static function lines(string $file, string $key, string $label): \Generator
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException(__('Cannot read the backup file: :file', ['file' => basename($file)]));
        }
        try {
            if (self::readExact($fh, strlen(self::MAGIC)) !== self::MAGIC) {
                throw self::refused($file);
            }
            $fileKey = self::fileKey($key, $label);
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            $rest = '';
            $index = 0;
            $head = self::readExact($fh, 4);
            if ($head === '') {
                throw self::refused($file);
            }
            while ($head !== '') {
                if (strlen($head) !== 4) {
                    throw self::refused($file);
                }
                $length = (int) unpack('N', $head)[1];
                if ($length > self::FRAME_BYTES + 1024) {
                    throw self::refused($file);
                }
                $body = self::readExact($fh, 28 + $length);
                if (strlen($body) !== 28 + $length) {
                    throw self::refused($file);
                }
                // The frame after this one is read first: when there is none, this frame must carry the last mark.
                $head = self::readExact($fh, 4);
                $last = $head === '';
                $plain = openssl_decrypt(substr($body, 28), 'aes-256-gcm', $fileKey, OPENSSL_RAW_DATA, substr($body, 0, 12), substr($body, 12, 16), self::aad($label, $index, $last));
                if ($plain === false) {
                    throw self::refused($file);
                }
                $index++;
                $out = @inflate_add($inflate, $plain, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH);
                if ($out === false) {
                    throw self::refused($file);
                }
                $parts = explode("\n", $rest.$out);
                $rest = (string) array_pop($parts);
                foreach ($parts as $line) {
                    yield $line;
                }
            }
            if ($rest !== '') {
                yield $rest;
            }
        } finally {
            fclose($fh);
        }
    }

    /**
     * The lines of one table of a backup folder. A sealed backup is opened with $key. An old backup
     * without a seal is read as plain gzip.
     *
     * @return \Generator<int, string>
     */
    public static function tableLines(string $dir, string $table, ?array $manifest, ?string $key): \Generator
    {
        $file = "$dir/$table.jsonl.gz";
        if (self::isSealed($manifest)) {
            if ($key === null) {
                throw new \RuntimeException(__('No backup key is set. Give the key of the box that made the backup.'));
            }
            yield from self::lines($file, $key, self::label((string) $manifest['seal']['backup_id'], $table));

            return;
        }
        $gz = @gzopen($file, 'rb');
        if ($gz === false) {
            throw new \RuntimeException(__('Cannot read the backup file: :file', ['file' => basename($file)]));
        }
        try {
            while (($line = gzgets($gz)) !== false) {
                $line = rtrim($line, "\n");
                if ($line !== '') {
                    yield $line;
                }
            }
        } finally {
            gzclose($gz);
        }
    }

    private static function mac(array $manifest, string $key): string
    {
        $text = (string) json_encode(self::canon($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $text, hash_hkdf('sha256', $key, 32, 'cga-backup-manifest-v1'));
    }

    /** The same array with every map sorted by key, so the HMAC does not depend on key order. */
    private static function canon(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => self::canon($v), $value);
    }

    /** @param resource $fh */
    private static function readExact($fh, int $bytes): string
    {
        $out = '';
        while (strlen($out) < $bytes && ! feof($fh)) {
            $piece = fread($fh, $bytes - strlen($out));
            if ($piece === false || $piece === '') {
                break;
            }
            $out .= $piece;
        }

        return $out;
    }

    private static function refused(string $file): \RuntimeException
    {
        return new \RuntimeException(__(':file: the sealed file does not open. It was changed, or the key is wrong.', ['file' => basename($file)]));
    }
}
