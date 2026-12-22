<?php

namespace App\Services\NodeCare;

/**
 * W-0668 - takes one file out of a zip archive that is read in parts, so a drill for one small file
 * does not bring a whole archive back from the copy home.
 *
 * The list at the end of the archive is read first, then only the bytes of the one file. Stored and
 * deflated files are read, also in archives of the 64-bit form.
 */
class ZipEntry
{
    /** The end record is 22 bytes, and a comment of at most 65535 bytes can follow it. */
    private const TAIL = 65557;

    /** The largest list of files that is read into memory. */
    private const MAX_LIST = 33554432;

    /**
     * Writes the file $name of the archive to $target. Returns its SHA-256 and size, or null when
     * the archive does not hold it.
     *
     * @param  callable(int, int): string  $read  offset, length
     * @return array{sha256: string, bytes: int}|null
     */
    public static function extract(callable $read, int $size, string $name, string $target, int $step = 1048576): ?array
    {
        $entry = self::find($read, $size, $name);
        if ($entry === null) {
            return null;
        }
        $local = $read($entry['offset'], 30);
        if (strlen($local) !== 30 || substr($local, 0, 4) !== "PK\x03\x04") {
            throw new \RuntimeException(__('The archive in the copy does not read.'));
        }
        $l = unpack('vname/vextra', substr($local, 26, 4));
        $at = $entry['offset'] + 30 + $l['name'] + $l['extra'];
        $inflate = match ($entry['method']) {
            0 => null,
            8 => inflate_init(ZLIB_ENCODING_RAW),
            default => throw new \RuntimeException(__('The archive in the copy does not read.')),
        };
        $out = fopen($target, 'wb');
        if ($out === false) {
            throw new \RuntimeException(__('The scratch space cannot be written.'));
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            for ($left = $entry['packed']; $left > 0; $left -= strlen($piece)) {
                $piece = $read($at, min($left, $step));
                if ($piece === '') {
                    throw new \RuntimeException(__('The copy ends too soon.'));
                }
                $at += strlen($piece);
                $plain = $inflate === null ? $piece : @inflate_add($inflate, $piece, $left === strlen($piece) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                if ($plain === false) {
                    throw new \RuntimeException(__('The archive in the copy does not read.'));
                }
                fwrite($out, $plain);
                hash_update($hash, $plain);
                $bytes += strlen($plain);
            }
        } finally {
            fclose($out);
        }

        return ['sha256' => hash_final($hash), 'bytes' => $bytes];
    }

    /** @return array{offset: int, packed: int, method: int}|null */
    private static function find(callable $read, int $size, string $name): ?array
    {
        // The backup writes no comment, so the end record is almost always in the last few bytes.
        foreach ([512, self::TAIL] as $span) {
            $tailAt = max(0, $size - $span);
            $tail = $read($tailAt, $size - $tailAt);
            $end = strrpos($tail, "PK\x05\x06");
            if ($end !== false) {
                break;
            }
        }
        if ($end === false || strlen($tail) < $end + 22) {
            throw new \RuntimeException(__('The archive in the copy does not read.'));
        }
        $e = unpack('vcount/Vbytes/Voffset', substr($tail, $end + 10, 10));
        $listBytes = $e['bytes'];
        $listAt = $e['offset'];
        if ($e['count'] === 0xFFFF || $listBytes === 0xFFFFFFFF || $listAt === 0xFFFFFFFF) {
            // The 64-bit form: a locator of 20 bytes stands before the end record.
            $locator = $read($tailAt + $end - 20, 20);
            if (substr($locator, 0, 4) !== "PK\x06\x07") {
                throw new \RuntimeException(__('The archive in the copy does not read.'));
            }
            $wide = unpack('Pbytes/Poffset', substr($read(unpack('P', substr($locator, 8, 8))[1], 56), 40, 16));
            $listBytes = $wide['bytes'];
            $listAt = $wide['offset'];
        }
        if ($listBytes < 0 || $listBytes > self::MAX_LIST || $listAt < 0 || $listAt + $listBytes > $size) {
            throw new \RuntimeException(__('The archive in the copy does not read.'));
        }
        $list = $listBytes > 0 ? $read($listAt, $listBytes) : '';
        for ($p = 0; $p + 46 <= strlen($list) && substr($list, $p, 4) === "PK\x01\x02";) {
            $h = unpack('vmethod/x8/Vpacked/Vplain/vname/vextra/vcomment/x8/Voffset', substr($list, $p + 10, 36));
            if (substr($list, $p + 46, $h['name']) === $name) {
                return self::widen($h, substr($list, $p + 46 + $h['name'], $h['extra']));
            }
            $p += 46 + $h['name'] + $h['extra'] + $h['comment'];
        }

        return null;
    }

    /** The place and size of an entry, from its 64-bit extra field when the short fields are full. */
    private static function widen(array $h, string $extra): array
    {
        $out = ['offset' => $h['offset'], 'packed' => $h['packed'], 'method' => $h['method']];
        for ($p = 0; $p + 4 <= strlen($extra);) {
            $f = unpack('vid/vsize', substr($extra, $p, 4));
            if ($f['id'] === 1) {
                $at = $p + 4;
                foreach (['plain', 'packed', 'offset'] as $field) {
                    if ($h[$field] === 0xFFFFFFFF && $at + 8 <= strlen($extra)) {
                        $value = unpack('P', substr($extra, $at, 8))[1];
                        $at += 8;
                        if ($field !== 'plain') {
                            $out[$field] = $value;
                        }
                    }
                }
            }
            $p += 4 + $f['size'];
        }

        return $out;
    }
}
