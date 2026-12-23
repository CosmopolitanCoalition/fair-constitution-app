<?php

namespace App\Services\NodeCare;

use App\Services\Backup\BackupStore;

/**
 * Lane node-watch-copies (W-0668) - one backup folder as one stream of bytes, cut into sealed chunks.
 *
 * The stream is a header, then every file of the backup one after the other. The header is eight
 * bytes that give its length, then JSON that names each file with its size and its SHA-256. The
 * stream is never written to the disk: a chunk is read from the files when it is sent.
 *
 * Each chunk is sealed with AES-256-GCM under a key made from the backup key of this node and the id
 * of the copy. The copy id, the number of the chunk and a last-chunk mark are bound into the seal, so
 * a chunk cannot be moved, dropped or passed off as part of another copy. The node that holds the
 * copy never has the key. It keeps the sealed bytes and their checksum only.
 */
class NodeCopyPack
{
    /** The first bytes of every sealed chunk. */
    private const MAGIC = 'CGC1';

    /** The largest chunk before sealing, whatever the box. */
    public const MAX_CHUNK_BYTES = 4194304;

    /** The largest sealed chunk a copy home takes. */
    public const MAX_SEALED_BYTES = self::MAX_CHUNK_BYTES + 64;

    /** The largest header a reader accepts. */
    private const MAX_HEADER_BYTES = 4194304;

    public function __construct(private readonly BackupStore $box) {}

    /** Bytes of one chunk: one sixty-fourth of the memory of this process, between 64 KB and 4 MB. */
    public function chunkBytes(): int
    {
        $set = (int) config('node_care.copies.chunk_bytes');
        if ($set > 0) {
            // A size the operator set. The small floor lets a test cut a small backup into many chunks.
            return max(1024, min(self::MAX_CHUNK_BYTES, $set));
        }

        return max(65536, min(self::MAX_CHUNK_BYTES, intdiv($this->box->memoryBytes(), 64)));
    }

    /**
     * The layout of the stream of one backup folder, or null when the folder is not a complete backup.
     *
     * @return array{header: string, files: list<array{path: string, bytes: int, sha256: string}>, total: int}|null
     */
    public function layout(string $dir): ?array
    {
        $files = $this->box->files($dir);
        if ($files === null || ! is_file("$dir/manifest.json")) {
            return null;
        }
        clearstatcache();
        $list = [['path' => 'manifest.json', 'bytes' => (int) filesize("$dir/manifest.json"), 'sha256' => (string) hash_file('sha256', "$dir/manifest.json")]];
        ksort($files, SORT_STRING);
        foreach ($files as $path => $info) {
            if (! $this->box->safePath((string) $path) || ! is_file("$dir/$path")) {
                return null;
            }
            $list[] = ['path' => (string) $path, 'bytes' => (int) filesize("$dir/$path"), 'sha256' => (string) $info['sha256']];
        }
        $json = (string) json_encode(['v' => 1, 'files' => $list], JSON_UNESCAPED_SLASHES);
        $header = pack('J', strlen($json)).$json;
        $total = strlen($header);
        foreach ($list as $f) {
            $total += $f['bytes'];
        }

        return ['header' => $header, 'files' => $list, 'total' => $total];
    }

    /** Bytes $offset to $offset + $length of the stream. The files are read in place, never copied. */
    public function read(array $layout, string $dir, int $offset, int $length): string
    {
        $out = '';
        $at = 0;
        $segments = [['header', strlen($layout['header'])]];
        foreach ($layout['files'] as $f) {
            $segments[] = [$f['path'], $f['bytes']];
        }
        foreach ($segments as [$name, $size]) {
            $end = $at + $size;
            if ($end > $offset && $at < $offset + $length) {
                $from = max(0, $offset - $at);
                $take = min($size - $from, $offset + $length - ($at + $from));
                if ($name === 'header') {
                    $out .= substr($layout['header'], $from, $take);
                } else {
                    $fh = @fopen("$dir/$name", 'rb');
                    if ($fh === false) {
                        throw new \RuntimeException(__('A file of the backup is gone: :name', ['name' => $name]));
                    }
                    fseek($fh, $from);
                    $piece = $take > 0 ? (string) fread($fh, $take) : '';
                    fclose($fh);
                    if (strlen($piece) !== $take) {
                        throw new \RuntimeException(__('A file of the backup changed: :name', ['name' => $name]));
                    }
                    $out .= $piece;
                }
            }
            $at = $end;
            if ($at >= $offset + $length) {
                break;
            }
        }

        return $out;
    }

    /**
     * The header at the start of a stream, once enough bytes are there.
     *
     * @return array{files: list<array{path: string, bytes: int, sha256: string}>, start: int}|null  start is where the first file begins
     */
    public function header(string $prefix): ?array
    {
        if (strlen($prefix) < 8) {
            return null;
        }
        $length = (int) unpack('J', substr($prefix, 0, 8))[1];
        if ($length < 2 || $length > self::MAX_HEADER_BYTES || strlen($prefix) < 8 + $length) {
            return null;
        }
        $data = json_decode(substr($prefix, 8, $length), true);
        if (! is_array($data) || ! is_array($data['files'] ?? null)) {
            return null;
        }
        $files = [];
        foreach ($data['files'] as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! $this->box->safePath($f['path']) || ! is_int($f['bytes'] ?? null) || $f['bytes'] < 0) {
                return null;
            }
            $files[] = ['path' => $f['path'], 'bytes' => $f['bytes'], 'sha256' => (string) ($f['sha256'] ?? '')];
        }

        return ['files' => $files, 'start' => 8 + $length];
    }

    /** The size the header needs, read from its first eight bytes, or null when they are not there yet. */
    public function headerBytes(string $prefix): ?int
    {
        return strlen($prefix) < 8 ? null : 8 + (int) unpack('J', substr($prefix, 0, 8))[1];
    }

    /** The key of one copy, made from the backup key of the node and the id of the copy. */
    public static function copyKey(string $backupKey, string $copyWire): string
    {
        return hash_hkdf('sha256', $backupKey, 32, 'cga-box-copy-v1|'.$copyWire);
    }

    /** Seals one chunk. The result is what the copy home stores. */
    public static function seal(string $key, string $copyWire, int $index, bool $last, string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::bound($copyWire, $index, $last), 16);
        if ($cipher === false) {
            throw new \RuntimeException(__('The chunk could not be sealed.'));
        }

        return self::MAGIC.$iv.$tag.$cipher;
    }

    /** Opens one sealed chunk, or gives null when the key, the ids or the bytes are not the right ones. */
    public static function open(string $key, string $copyWire, int $index, bool $last, string $sealed): ?string
    {
        if (strlen($sealed) < 32 || substr($sealed, 0, 4) !== self::MAGIC) {
            return null;
        }
        $plain = openssl_decrypt(substr($sealed, 32), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($sealed, 4, 12), substr($sealed, 16, 16), self::bound($copyWire, $index, $last));

        return $plain === false ? null : $plain;
    }

    /** The checksum of a whole copy: the SHA-256 of the checksums of its chunks, in order. */
    public static function whole(array $chunkHashes): string
    {
        return hash('sha256', implode("\n", $chunkHashes));
    }

    private static function bound(string $copyWire, int $index, bool $last): string
    {
        return $copyWire.'|'.$index.'|'.($last ? '1' : '0');
    }
}
