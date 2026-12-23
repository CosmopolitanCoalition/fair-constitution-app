<?php

namespace App\Services\Backup;

/**
 * Writes one sealed table file of a people backup (W-0660, lane sec-rest). Lines go through gzip,
 * then into AES-256-GCM frames (see BackupSeal). No clear line is written to the disk. The file is
 * written beside its final name and renamed in at close, so a stop never leaves half a file.
 */
final class SealedWriter
{
    /** @var resource */
    private $fh;

    private \DeflateContext $deflate;

    private string $buffer = '';

    private int $index = 0;

    private int $lines = 0;

    public function __construct(private readonly string $file, private readonly string $fileKey, private readonly string $label)
    {
        $fh = @fopen("$file.part", 'wb');
        if ($fh === false) {
            throw new \RuntimeException(__('Cannot write the backup file: :file', ['file' => basename($file)]));
        }
        $this->fh = $fh;
        fwrite($this->fh, BackupSeal::MAGIC);
        $this->deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
    }

    public function line(string $text): void
    {
        $this->buffer .= deflate_add($this->deflate, $text."\n", ZLIB_NO_FLUSH);
        $this->lines++;
        $this->flushFull();
    }

    /** Ends the file: the rest goes into the last frame. Returns the number of lines written. */
    public function close(): int
    {
        $this->buffer .= deflate_add($this->deflate, '', ZLIB_FINISH);
        $this->flushFull();
        $this->frame($this->buffer, true);
        $this->buffer = '';
        fclose($this->fh);
        rename("{$this->file}.part", $this->file);

        return $this->lines;
    }

    /** Writes whole frames while more than one frame of bytes waits, so the last frame is never empty. */
    private function flushFull(): void
    {
        while (strlen($this->buffer) > BackupSeal::FRAME_BYTES) {
            $this->frame(substr($this->buffer, 0, BackupSeal::FRAME_BYTES), false);
            $this->buffer = substr($this->buffer, BackupSeal::FRAME_BYTES);
        }
    }

    private function frame(string $plain, bool $last): void
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->fileKey, OPENSSL_RAW_DATA, $iv, $tag, BackupSeal::aad($this->label, $this->index, $last), 16);
        if ($cipher === false) {
            throw new \RuntimeException(__('The backup file could not be sealed.'));
        }
        fwrite($this->fh, pack('N', strlen($cipher)).$iv.$tag.$cipher);
        $this->index++;
    }
}
