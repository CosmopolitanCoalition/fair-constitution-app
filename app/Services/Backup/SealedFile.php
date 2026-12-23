<?php

namespace App\Services\Backup;

/**
 * One sealed file of a backup of files, chat or the whole database (W-1039, W-0511, W-0513).
 *
 * The bytes go in frames of 64 KB, each sealed with AES-256-GCM. Each frame carries the backup id,
 * the file's path, its number and a last-frame mark as authenticated data (BackupSeal::aad), so a
 * frame that is changed, moved, dropped, cut short or copied from another file does not open.
 * Every frame but the last is full, so the place of each frame is known. A reader can therefore
 * open any part of a large archive without reading the whole of it. One frame is in memory at a
 * time.
 *
 * The clear file has the name without the ending ".sealed". The path inside the seal is the clear
 * name, so a renamed sealed file does not open either.
 */
final class SealedFile
{
    public const MAGIC = "CGA-SEALED-FILE-1\n";

    public const SUFFIX = '.sealed';

    /** Clear bytes per frame. */
    public const FRAME = 65536;

    /** What a frame adds to its clear bytes: the length, the nonce and the tag. */
    private const HEAD = 32;

    private readonly string $fileKey;

    private readonly int $frames;

    private readonly int $size;

    private ?int $at = null;

    private string $plain = '';

    /**
     * @param  \Closure(int, int): string  $source  offset, length: bytes of the sealed file
     * @param  int  $stored  the size of the sealed file
     */
    public function __construct(private readonly \Closure $source, int $stored, string $key, private readonly string $label)
    {
        $body = $stored - strlen(self::MAGIC);
        $this->frames = (int) ceil($body / (self::FRAME + self::HEAD));
        $this->size = $body - $this->frames * self::HEAD;
        if ($body < self::HEAD || $this->size < ($this->frames - 1) * self::FRAME || ($source)(0, strlen(self::MAGIC)) !== self::MAGIC) {
            throw self::refused($label);
        }
        $this->fileKey = BackupSeal::fileKey($key, $label);
    }

    /** Bytes of the clear file. */
    public function size(): int
    {
        return $this->size;
    }

    /** Clear bytes from $offset on. A read past the end gives what is there. */
    public function read(int $offset, int $length): string
    {
        $length = min($length, $this->size - $offset);
        $out = '';
        while ($offset >= 0 && $length > 0) {
            $index = intdiv($offset, self::FRAME);
            $piece = substr($this->frame($index), $offset - $index * self::FRAME, $length);
            $out .= $piece;
            $offset += strlen($piece);
            $length -= strlen($piece);
        }

        return $out;
    }

    private function frame(int $index): string
    {
        if ($this->at === $index) {
            return $this->plain;
        }
        $last = $index === $this->frames - 1;
        $bytes = $last ? $this->size - $index * self::FRAME : self::FRAME;
        $raw = ($this->source)(strlen(self::MAGIC) + $index * (self::FRAME + self::HEAD), self::HEAD + $bytes);
        if (strlen($raw) !== self::HEAD + $bytes || unpack('N', substr($raw, 0, 4))[1] !== $bytes) {
            throw self::refused($this->label);
        }
        $plain = openssl_decrypt(substr($raw, self::HEAD), 'aes-256-gcm', $this->fileKey, OPENSSL_RAW_DATA, substr($raw, 4, 12), substr($raw, 16, 16),
            BackupSeal::aad($this->label, $index, $last));
        if ($plain === false) {
            throw self::refused($this->label);
        }
        [$this->at, $this->plain] = [$index, $plain];

        return $plain;
    }

    /**
     * Seals the file $from into $to. It is written beside its name and renamed in, so a stop never
     * leaves half a sealed file. The clear file is left where it is.
     *
     * @return array{bytes: int, sha256: string}  of the sealed file
     */
    public static function seal(string $from, string $to, string $key, string $label): array
    {
        $in = @fopen($from, 'rb');
        $out = @fopen("$to.part", 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException(__('Cannot write the backup file: :to', ['to' => basename($to)]));
        }
        $fileKey = BackupSeal::fileKey($key, $label);
        $hash = hash_init('sha256');
        $bytes = 0;
        $put = function (string $text) use ($out, $hash, &$bytes, $to) {
            if (fwrite($out, $text) !== strlen($text)) {
                throw new \RuntimeException(__('The disk took only a part of the backup file: :to', ['to' => basename($to)]));
            }
            hash_update($hash, $text);
            $bytes += strlen($text);
        };
        try {
            $put(self::MAGIC);
            $index = 0;
            $piece = self::take($in);
            do {
                $next = strlen($piece) === self::FRAME ? self::take($in) : '';
                $last = $next === '';
                $iv = random_bytes(12);
                $tag = '';
                $cipher = openssl_encrypt($piece, 'aes-256-gcm', $fileKey, OPENSSL_RAW_DATA, $iv, $tag, BackupSeal::aad($label, $index, $last), 16);
                if ($cipher === false) {
                    throw new \RuntimeException(__('The backup file could not be sealed.'));
                }
                $put(pack('N', strlen($cipher)).$iv.$tag.$cipher);
                $piece = $next;
                $index++;
            } while (! $last);
        } finally {
            fclose($in);
            fclose($out);
        }
        rename("$to.part", $to);

        return ['bytes' => $bytes, 'sha256' => hash_final($hash)];
    }

    /** Opens the sealed file $from into the clear file $to, frame by frame. */
    public static function open(string $from, string $to, string $key, string $label): void
    {
        $in = @fopen($from, 'rb');
        $out = @fopen("$to.part", 'wb');
        if ($in === false || $out === false) {
            throw new \RuntimeException(__('Cannot read the backup file: :from', ['from' => basename($from)]));
        }
        try {
            $file = new self(function (int $offset, int $length) use ($in) {
                fseek($in, $offset);

                return (string) stream_get_contents($in, $length);
            }, (int) filesize($from), $key, $label);
            for ($at = 0; $at < $file->size(); $at += self::FRAME) {
                $piece = $file->read($at, self::FRAME);
                if (fwrite($out, $piece) !== strlen($piece)) {
                    throw new \RuntimeException(__('The disk took only a part of the file: :to', ['to' => basename($to)]));
                }
            }
            // An empty file has one empty frame. It is opened too, so its seal is checked.
            $file->size() === 0 && $file->frame(0);
        } catch (\RuntimeException $e) {
            fclose($out);
            $out = null;
            @unlink("$to.part");
            throw $e;
        } finally {
            fclose($in);
            is_resource($out) && fclose($out);
        }
        rename("$to.part", $to);
    }

    /** One frame of clear bytes. A short read of the file is filled up, so only the last frame is short. */
    private static function take($in): string
    {
        $out = '';
        while (strlen($out) < self::FRAME && ! feof($in)) {
            $piece = fread($in, self::FRAME - strlen($out));
            if ($piece === false || $piece === '') {
                break;
            }
            $out .= $piece;
        }

        return $out;
    }

    private static function refused(string $label): \RuntimeException
    {
        return new \RuntimeException(__(':label: the sealed file does not open. It was changed, or the key is wrong.', ['label' => basename($label)]));
    }
}
