<?php

namespace App\Services\Federation;

/**
 * W-0794 - the map baseline files of this node, and how they are served to a linked node.
 *
 * scripts/baseline/export_baseline.sh writes the baseline into one folder: NN_table.copy.zst for
 * each table of baseline_spec.tsv, and MANIFEST.tsv (order, table, rows, stored bytes, sha256,
 * with '#' header lines that name the source commit and the database snapshot). This class reads
 * that folder (config cga.baseline.dir, sub-folder out) and serves:
 *
 *   listing()    the manifest text, the spec text, the sha256 of the manifest and the source
 *                commit, signed by this node so the asking node can check where it came from
 *   readRange()  one byte range of one file. The file name must be a line of the manifest.
 *                Anything else is refused.
 *
 * The page size is derived from the memory limit of this container, with an env override. The
 * files are only read. Map data content is never changed here.
 */
class BaselineFiles
{
    public const MANIFEST = 'MANIFEST.tsv';

    public const SPEC = 'baseline_spec.tsv';

    /** The smallest and the largest page, in bytes. */
    public const MIN_PAGE = 1024 * 1024;

    public const MAX_PAGE = 16 * 1024 * 1024;

    /** A file name of a manifest line: NN_table.copy.zst. */
    public const NAME = '/^[0-9]{1,4}_[a-z0-9_]{1,63}\.copy\.zst$/';

    public function __construct(private readonly InstanceIdentityService $identity) {}

    /** The baseline folder (absolute). */
    public static function dir(): string
    {
        $dir = trim((string) config('cga.baseline.dir', 'storage/app/baseline'));
        if ($dir === '') {
            $dir = 'storage/app/baseline';
        }

        return rtrim(str_starts_with($dir, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $dir) === 1 ? $dir : base_path($dir), '/\\');
    }

    /** The folder this node serves and the load program reads. */
    public static function outDir(): string
    {
        return self::dir().'/out';
    }

    /** The folder a running fetch writes into. */
    public static function incomingDir(): string
    {
        return self::dir().'/incoming';
    }

    /** The folder of the load marks. */
    public static function loadDir(): string
    {
        return self::dir().'/load';
    }

    /**
     * Reads a manifest text. Returns null when the text is not a manifest.
     *
     * @return array{files: list<array{order: string, table: string, rows: int, bytes: int, sha256: string, name: string}>, commit: string|null, snapshot: string|null}|null
     */
    public static function parseManifest(string $text): ?array
    {
        $files = [];
        $commit = null;
        $snapshot = null;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                if ($commit === null && preg_match('/source code ([0-9a-f]{7,40})\b/', $line, $m) === 1) {
                    $commit = $m[1];
                }
                if ($snapshot === null && preg_match('/snapshot ([0-9A-F]+-[0-9A-F]+-[0-9]+)/', $line, $m) === 1) {
                    $snapshot = $m[1];
                }

                continue;
            }
            $cells = explode("\t", $line);
            if (count($cells) !== 5) {
                return null;
            }
            [$order, $table, $rows, $bytes, $sha] = $cells;
            $name = $order.'_'.$table.'.copy.zst';
            if (preg_match(self::NAME, $name) !== 1 || ! ctype_digit($rows) || ! ctype_digit($bytes) || preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
                return null;
            }
            $files[] = ['order' => $order, 'table' => $table, 'rows' => (int) $rows, 'bytes' => (int) $bytes, 'sha256' => $sha, 'name' => $name];
        }
        if ($files === []) {
            return null;
        }

        return ['files' => $files, 'commit' => $commit, 'snapshot' => $snapshot];
    }

    /** A table name of a spec line. */
    public const TABLE = '/^[a-z_][a-z0-9_]{0,62}$/';

    /** A column list of a spec line: quoted plain names, comma and space between them. */
    public const COLUMNS = '/^"[a-z_][a-z0-9_]{0,62}"(, "[a-z_][a-z0-9_]{0,62}")*$/';

    /** The spec of this repository: the only tables and columns a load may write. */
    public static function referenceSpecPath(): string
    {
        $path = trim((string) config('cga.baseline.reference_spec', ''));

        return $path !== '' ? $path : base_path('scripts/baseline/baseline_spec.tsv');
    }

    /**
     * The load order, table and column list of each line of a spec text, or null when a line is
     * not a spec line. The fourth cell (the export query) is not read: the load does not use it.
     *
     * @return list<array{0: string, 1: string, 2: string}>|null
     */
    public static function specLines(string $text): ?array
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $cells = explode("\t", $line);
            if (count($cells) !== 4 || preg_match('/^[0-9]{1,4}$/', $cells[0]) !== 1
                || preg_match(self::TABLE, $cells[1]) !== 1 || preg_match(self::COLUMNS, $cells[2]) !== 1) {
                return null;
            }
            $lines[] = [$cells[0], $cells[1], $cells[2]];
        }

        return $lines === [] ? null : $lines;
    }

    /**
     * Checks the spec a linked node sent against the spec of this repository and against the
     * manifest. The load builds its commands from the spec, so a spec from another node is never
     * used: every line must equal a line of this repository's spec (order, table, columns), and
     * the manifest must name the same tables. Returns this repository's own spec text to write, or
     * null when the spec is refused.
     *
     * @param  list<array{order: string, table: string}>  $files  the parsed manifest lines
     */
    public static function checkSpec(string $remote, array $files): ?string
    {
        $path = self::referenceSpecPath();
        $own = is_file($path) ? str_replace("\r\n", "\n", (string) file_get_contents($path)) : '';
        $ownLines = self::specLines($own);
        $remoteLines = self::specLines($remote);
        if ($ownLines === null || $remoteLines === null || $remoteLines !== $ownLines) {
            return null;
        }
        $specTables = array_map(fn (array $l): string => $l[0].'_'.$l[1], $ownLines);
        $manifestTables = array_map(fn (array $f): string => $f['order'].'_'.$f['table'], $files);
        sort($specTables);
        sort($manifestTables);

        return $specTables === $manifestTables ? $own : null;
    }

    /** True when this node holds a complete baseline: a manifest and every file it names, at its size. */
    public function available(): bool
    {
        return $this->summary() !== null;
    }

    /**
     * The manifest facts of the served folder, or null when the folder holds no complete baseline.
     * The check reads file sizes only. The sha256 of each file is checked by the node that fetches
     * it and by the load program.
     *
     * @return array{manifest_sha256: string, commit: string|null, files: int, bytes: int}|null
     */
    public function summary(): ?array
    {
        $parsed = $this->manifest();
        if ($parsed === null) {
            return null;
        }
        $bytes = 0;
        foreach ($parsed['parsed']['files'] as $file) {
            $path = self::outDir().'/'.$file['name'];
            if (! is_file($path) || filesize($path) !== $file['bytes']) {
                return null;
            }
            $bytes += $file['bytes'];
        }

        return ['manifest_sha256' => $parsed['sha256'], 'commit' => $parsed['parsed']['commit'], 'files' => count($parsed['parsed']['files']), 'bytes' => $bytes];
    }

    /**
     * The manifest of the served folder: its text, its sha256 and its parsed lines.
     *
     * @return array{text: string, sha256: string, parsed: array{files: list<array<string, mixed>>, commit: string|null, snapshot: string|null}}|null
     */
    public function manifest(): ?array
    {
        $path = self::outDir().'/'.self::MANIFEST;
        if (! is_file($path) || filesize($path) > 1024 * 1024) {
            return null;
        }
        $text = (string) file_get_contents($path);
        $parsed = self::parseManifest($text);

        return $parsed === null ? null : ['text' => $text, 'sha256' => hash('sha256', $text), 'parsed' => $parsed];
    }

    /**
     * What this node answers when a linked node asks for the list. Null when this node holds no
     * complete baseline. `payload` is the exact text that is signed.
     *
     * @return array{payload: string, signature: string, server_id: string}|null
     */
    public function listing(): ?array
    {
        $manifest = $this->manifest();
        if ($manifest === null || $this->summary() === null) {
            return null;
        }
        $specPath = self::outDir().'/'.self::SPEC;
        $spec = is_file($specPath) && filesize($specPath) <= 4 * 1024 * 1024 ? (string) file_get_contents($specPath) : '';
        if ($spec === '') {
            return null;
        }
        $serverId = $this->identity->serverId();
        $payload = json_encode([
            'protocol' => 'cga-baseline-list',
            'version' => 1,
            'server_id' => $serverId,
            'issued_at' => now()->timestamp,
            'manifest' => $manifest['text'],
            'manifest_sha256' => $manifest['sha256'],
            'spec' => $spec,
            'spec_sha256' => hash('sha256', $spec),
            'commit' => $manifest['parsed']['commit'],
            'page_bytes' => self::pageBytes(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return ['payload' => $payload, 'signature' => $this->identity->sign($payload), 'server_id' => $serverId];
    }

    /**
     * One byte range of one file of the manifest. Null when the name is not a line of the
     * manifest, or the file is missing. An offset at or past the end gives no bytes.
     *
     * @return array{bytes: string, total_bytes: int, sha256: string}|null
     */
    public function readRange(string $name, int $offset, int $len): ?array
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $manifest = $this->manifest();
        if ($manifest === null) {
            return null;
        }
        $entry = null;
        foreach ($manifest['parsed']['files'] as $file) {
            if ($file['name'] === $name) {
                $entry = $file;
                break;
            }
        }
        if ($entry === null) {
            return null;
        }
        $path = self::outDir().'/'.$entry['name'];
        if (! is_file($path)) {
            return null;
        }
        $total = (int) filesize($path);
        $offset = max(0, $offset);
        $len = max(0, min($len, self::pageBytes(), max(0, $total - $offset)));
        $bytes = '';
        if ($len > 0) {
            $fh = fopen($path, 'rb');
            if ($fh === false) {
                return null;
            }
            fseek($fh, $offset);
            $bytes = (string) fread($fh, $len);
            fclose($fh);
        }

        return ['bytes' => $bytes, 'total_bytes' => $total, 'sha256' => $entry['sha256']];
    }

    /**
     * The page size. An env override wins (CGA_BASELINE_PAGE_BYTES). Otherwise one sixty-fourth
     * of the memory limit of this container (cgroup v2, then v1, then the host memory), and never
     * more than one eighth of the PHP memory limit, so a page always fits in memory. Clamped to
     * 1 MB to 16 MB.
     */
    public static function pageBytes(): int
    {
        $override = config('cga.baseline.page_bytes');
        if (is_numeric($override) && (int) $override > 0) {
            return max(64 * 1024, min(self::MAX_PAGE * 4, (int) $override));
        }
        $limit = self::memoryLimit();
        $page = $limit > 0 ? intdiv($limit, 64) : self::MAX_PAGE;
        $php = self::phpMemoryLimit();
        if ($php > 0) {
            $page = min($page, intdiv($php, 8));
        }

        return max(self::MIN_PAGE, min(self::MAX_PAGE, $page));
    }

    /** The memory limit of this container, in bytes, or 0 when it cannot be read. */
    private static function memoryLimit(): int
    {
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $raw = @is_readable($file) ? trim((string) @file_get_contents($file)) : '';
            if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0 && (int) $raw < PHP_INT_MAX / 2) {
                return (int) $raw;
            }
        }
        $info = @is_readable('/proc/meminfo') ? (string) @file_get_contents('/proc/meminfo') : '';
        if (preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $info, $m) === 1) {
            return (int) $m[1] * 1024;
        }

        return 0;
    }

    /** The PHP memory limit, in bytes, or 0 when there is none. */
    private static function phpMemoryLimit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $n = (int) $raw;
        $unit = strtolower(substr($raw, -1));

        return match ($unit) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
