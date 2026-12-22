<?php

namespace App\Services\NodeCare;

/**
 * W-0668 - reads any part of one copy back from its copy home, as if the copy were a file here.
 *
 * Only the chunks that hold the asked bytes are fetched. Each chunk is checked against the checksum
 * this box kept, then opened with the backup key. One opened chunk is kept in memory at a time. A
 * drill reads a bounded number of chunks; a full read-back has no bound.
 */
class NodeCopyReader
{
    private string $key;

    private int $read = 0;

    private ?int $at = null;

    private string $plain = '';

    /** @var array<string, array{offset: int, bytes: int, sha256: string}>|null */
    private ?array $files = null;

    public function __construct(
        private readonly NodeCopies $copies,
        private readonly NodeCopyPack $pack,
        private readonly object $copy,
        string $backupKey,
        private readonly int $budget,
    ) {
        $this->key = NodeCopyPack::copyKey($backupKey, (string) $copy->wire_id);
    }

    /** How many chunks came back from the copy home so far. */
    public function chunksRead(): int
    {
        return $this->read;
    }

    /**
     * The files of the copy, in order, each with its place in the stream.
     *
     * @return array<string, array{offset: int, bytes: int, sha256: string}>
     */
    public function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }
        $total = (int) $this->copy->plain_bytes;
        $headerBytes = $this->pack->headerBytes($this->range(0, min(8, $total)));
        $header = $headerBytes === null || $headerBytes > $total ? null : $this->pack->header($this->range(0, $headerBytes));
        if ($header === null) {
            throw new \RuntimeException(__('The copy does not read.'));
        }
        $at = $header['start'];
        $this->files = [];
        foreach ($header['files'] as $f) {
            $this->files[$f['path']] = ['offset' => $at, 'bytes' => $f['bytes'], 'sha256' => $f['sha256']];
            $at += $f['bytes'];
        }

        return $this->files;
    }

    /** Bytes of the stream of the copy. */
    public function range(int $offset, int $length): string
    {
        $size = (int) $this->copy->chunk_bytes;
        $out = '';
        while ($length > 0) {
            $index = intdiv($offset, $size);
            $piece = substr($this->chunk($index), $offset - $index * $size, $length);
            if ($piece === '') {
                throw new \RuntimeException(__('The copy ends too soon.'));
            }
            $out .= $piece;
            $offset += strlen($piece);
            $length -= strlen($piece);
        }

        return $out;
    }

    /** Bytes of one file of the copy. A read past its end gives what is there. */
    public function read(string $path, int $offset, int $length): string
    {
        $f = $this->files()[$path] ?? throw new \RuntimeException(__('The copy does not hold this item.'));
        $length = min($length, $f['bytes'] - $offset);

        return $offset < 0 || $length <= 0 ? '' : $this->range($f['offset'] + $offset, $length);
    }

    public function has(string $path): bool
    {
        return isset($this->files()[$path]);
    }

    public function size(string $path): int
    {
        return $this->files()[$path]['bytes'] ?? 0;
    }

    /** Writes one file of the copy to $target and checks it against its checksum. */
    public function save(string $path, string $target): void
    {
        $f = $this->files()[$path] ?? throw new \RuntimeException(__('The copy does not hold this item.'));
        $fh = fopen($target.'.part', 'wb');
        if ($fh === false) {
            throw new \RuntimeException(__('The scratch space cannot be written.'));
        }
        $hash = hash_init('sha256');
        for ($at = 0; $at < $f['bytes']; $at += strlen($piece)) {
            $piece = $this->range($f['offset'] + $at, (int) min($f['bytes'] - $at, (int) $this->copy->chunk_bytes));
            fwrite($fh, $piece);
            hash_update($hash, $piece);
        }
        fclose($fh);
        if ($f['sha256'] !== '' && ! hash_equals($f['sha256'], hash_final($hash))) {
            @unlink($target.'.part');
            throw new \RuntimeException(__('A file in the copy does not match its checksum: :file', ['file' => $path]));
        }
        rename($target.'.part', $target);
    }

    private function chunk(int $index): string
    {
        if ($this->at === $index) {
            return $this->plain;
        }
        if (++$this->read > $this->budget) {
            throw new \RuntimeException(__('This item is too large for a drill. Choose a smaller one.'));
        }
        $sealed = $this->copies->fetchChunk($this->copy, $index);
        if ($sealed === null) {
            throw new \RuntimeException(__('The copy home did not give back a chunk, or it was changed there.'));
        }
        $plain = NodeCopyPack::open($this->key, (string) $this->copy->wire_id, $index, $index === (int) $this->copy->chunks - 1, $sealed);
        if ($plain === null) {
            throw new \RuntimeException(__('The copy does not open with this key. Enter the key you kept for this box.'));
        }
        [$this->at, $this->plain] = [$index, $plain];

        return $plain;
    }
}
