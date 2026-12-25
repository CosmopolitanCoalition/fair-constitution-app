<?php

namespace App\Services\OutsideArchive;

use App\Services\Import\ImportRunner;
use App\Services\Import\LocalSource;

/**
 * W-1114. One export file, opened to read: the zip a platform gives, or the folder it was unpacked
 * to on this box, or one file of it.
 *
 * A zip is never unpacked to the disk. Its table of contents is checked first. The whole file is
 * refused when a name leaves the folder (a "..", a leading slash, a drive letter, a NUL byte), when
 * it holds more files than the bound, or when it needs a password. A linked entry is left out. Each
 * file is then read as a stream, so the size of the export does not matter for the memory.
 */
final class ExportSource
{
    /** @var array<string, int> name => size, in name order */
    private array $names = [];

    /** @var array<string, true>|null the folders at the top, for a file named without them */
    private ?array $tops = null;

    private function __construct(private readonly ?\ZipArchive $zip, private readonly ?string $root) {}

    /** Opens a zip, a folder or one file. */
    public static function open(string $path): self
    {
        if (is_dir($path)) {
            return self::folder($path);
        }
        if (! is_file($path)) {
            throw new ExportRefused('gone');
        }
        $head = (string) @file_get_contents($path, false, null, 0, 4);
        if (! str_starts_with($head, "PK\x03\x04") && ! str_starts_with($head, "PK\x05\x06")) {
            // One file of an unpacked export, for example Shares.csv.
            if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['json', 'js', 'csv'], true)) {
                throw new ExportRefused('not_zip');
            }

            return self::folder($path);
        }
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new ExportRefused('not_zip');
        }
        $source = new self($zip, null);
        if ($zip->numFiles > max(1, (int) config('outside_archive.max_entries', 1000000))) {
            throw new ExportRefused('too_many');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw new ExportRefused('not_zip');
            }
            $name = (string) $stat['name'];
            if (self::unsafe($name)) {
                throw new ExportRefused('unsafe_name');
            }
            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new ExportRefused('locked');
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $system = $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $system, $attributes) && $system === \ZipArchive::OPSYS_UNIX && ((($attributes >> 16) & 0170000) === 0120000)) {
                continue; // a link, never followed
            }
            $source->names[$name] = (int) $stat['size'];
        }
        ksort($source->names, SORT_STRING);

        return $source;
    }

    /** True for a name that could point outside the export. */
    public static function unsafe(string $name): bool
    {
        return $name === '' || str_contains($name, "\0") || str_contains($name, '\\') || str_starts_with($name, '/')
            || preg_match('/^[A-Za-z]:/', $name) === 1 || preg_match('#(^|/)\.\.(/|$)#', $name) === 1;
    }

    private static function folder(string $path): self
    {
        $source = new self(null, $path);
        $listed = LocalSource::files($path, [], ImportRunner::maxFiles());
        if ($listed['more']) {
            throw new ExportRefused('too_many');
        }
        foreach ($listed['files'] as $rel) {
            $real = LocalSource::resolve($path, $rel);
            if ($real !== null) {
                $source->names[$rel] = (int) @filesize($real);
            }
        }

        return $source;
    }

    /** @return list<string> every file of the export, in name order */
    public function names(): array
    {
        return array_map('strval', array_keys($this->names));
    }

    /** @return list<string> the files whose name matches, in the natural order of their numbers */
    public function matching(string $pattern): array
    {
        $found = array_values(array_filter($this->names(), fn (string $n) => preg_match($pattern, $n) === 1));
        usort($found, fn (string $a, string $b) => strnatcmp($a, $b) ?: strcmp($a, $b));

        return $found;
    }

    public function size(string $name): int
    {
        return $this->names[$name] ?? 0;
    }

    /**
     * The file an export names by $path. Some exports put everything below one more folder, so the
     * path is tried as it is and then below each folder at the top. Null when it is not here.
     */
    public function find(string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (self::unsafe($path)) {
            return null;
        }
        if (isset($this->names[$path])) {
            return $path;
        }
        if ($this->tops === null) {
            $this->tops = [];
            foreach ($this->names() as $name) {
                $cut = strpos($name, '/');
                if ($cut !== false && count($this->tops) < 200) {
                    $this->tops[substr($name, 0, $cut + 1)] = true;
                }
            }
        }
        foreach (array_keys($this->tops) as $top) {
            if (isset($this->names[$top.$path])) {
                return $top.$path;
            }
        }

        return null;
    }

    /** @return resource the content of one file, to read once from the start */
    public function stream(string $name)
    {
        if ($this->zip !== null) {
            $stream = isset($this->names[$name]) ? $this->zip->getStream($name) : false;
        } else {
            $real = LocalSource::resolve((string) $this->root, $name);
            $stream = $real !== null ? @fopen($real, 'rb') : false;
        }
        if ($stream === false) {
            throw new ExportRefused('damaged');
        }

        return $stream;
    }

    /** A small file as text, or null when it is not there or is larger than $max. */
    public function text(string $name, int $max = 4194304): ?string
    {
        if (! isset($this->names[$name]) || $this->names[$name] > $max) {
            return null;
        }
        $stream = $this->stream($name);
        $text = stream_get_contents($stream, $max);
        fclose($stream);

        return $text === false ? null : $text;
    }

    public function close(): void
    {
        $this->zip?->close();
    }
}
