<?php

namespace App\Services\FirstStart;

use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Lane start-point (S3): the people backups a first start can bring back.
 *
 * The backup is the people backup that `backup:people` writes (PeopleBackup): a folder with
 * manifest.json and one sealed file per table. This class finds such folders and says what each
 * holds. It writes nothing to the tables. The restore is PeopleRestore, run by RestoreBackupJob.
 *
 * Two places a person picks at the first start:
 *   folder  the people backup folder of this box, and the folders under `cga.first_start.backup_roots`
 *           (an attached drive, /media and /mnt by default), at most three folders deep and at most
 *           MAX_VISITS folders in all. A person picks a found backup by its id; no path is ever typed.
 *   file    an archive of one backup folder (.tar, .tar.gz, .tgz or .zip) the person uploads. Each
 *           entry must be a plain file name the backup format uses; anything else refuses the whole
 *           archive. It is unpacked under storage/app/first-start/uploads/<id>.
 *
 * The third place, the household box after sign-in, is the copies restore that exists
 * (App\Services\Replication\CopyRestore, /settings/copies): it needs the person's account.
 */
class BackupFinder
{
    /** The most folders one listing opens. */
    private const MAX_VISITS = 2000;

    /** How deep under a root a backup folder may sit. */
    private const MAX_DEPTH = 3;

    /** The most backups one listing returns. */
    private const MAX_ROWS = 50;

    /** The most archive entries an upload may hold (one manifest and one file per table). */
    private const MAX_ENTRIES = 400;

    /** Uploaded backups kept at one time, and for how long. */
    private const KEEP_UPLOADS = 3;

    private const UPLOAD_HOURS = 24;

    public function __construct(private readonly BackupStore $store) {}

    /** The folder uploads are unpacked under. */
    public function uploadRoot(): string
    {
        return str_replace('\\', '/', storage_path('app/first-start/uploads'));
    }

    /**
     * Every people backup found in the folder places, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listFolders(): array
    {
        $roots = [$this->store->root('people')];
        foreach ((array) config('cga.first_start.backup_roots', []) as $root) {
            $roots[] = (string) $root;
        }
        $visits = 0;
        $found = [];
        foreach (array_unique($roots) as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/');
            if ($root === '' || ! is_dir($root) || is_link($root)) {
                continue;
            }
            $this->walk($root, 0, $visits, $found);
        }
        $rows = array_values(array_filter(array_map(fn (string $dir) => $this->describe($dir, 'folder'), array_unique($found))));
        usort($rows, fn ($a, $b) => strcmp((string) $b['made_at'], (string) $a['made_at']));

        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /** The backups unpacked from uploads that are still kept. */
    public function listUploads(): array
    {
        $this->pruneUploads();
        $rows = [];
        foreach (glob($this->uploadRoot().'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (($row = $this->describe(str_replace('\\', '/', $dir), 'file')) !== null) {
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['made_at'], (string) $a['made_at']));

        return $rows;
    }

    /** The folder of a listed backup, found again by its id. Null when no listed backup has that id. */
    public function resolve(string $id): ?string
    {
        if (! preg_match('/^[a-f0-9]{40}$/', $id)) {
            return null;
        }
        foreach ([...$this->listUploads(), ...$this->listFolders()] as $row) {
            if (hash_equals($row['id'], $id)) {
                return $row['dir'];
            }
        }

        return null;
    }

    /**
     * Unpacks one uploaded archive of a backup folder. Returns the listing row, or an error word:
     * archive (not an archive this box reads), entries (an entry that is not part of a backup),
     * no_backup (no manifest of a people backup).
     *
     * @return array{backup: ?array<string, mixed>, error: ?string}
     */
    public function unpack(UploadedFile $file): array
    {
        $this->pruneUploads();
        $name = strtolower((string) $file->getClientOriginalName());
        $ext = match (true) {
            str_ends_with($name, '.tar.gz'), str_ends_with($name, '.tgz') => '.tar.gz',
            str_ends_with($name, '.tar') => '.tar',
            str_ends_with($name, '.zip') => '.zip',
            default => null,
        };
        if ($ext === null) {
            return ['backup' => null, 'error' => 'archive'];
        }
        $id = (string) Str::uuid();
        $dir = $this->uploadRoot().'/'.$id;
        $this->store->ensure($dir);
        // PharData reads the type from the name, so the archive is kept under a name it knows.
        $archive = $this->uploadRoot().'/'.$id.$ext;
        try {
            $file->move($this->uploadRoot(), basename($archive));
            $error = $this->extract($archive, $dir);
        } catch (\Throwable) {
            $error = 'archive';
        } finally {
            @unlink($archive);
        }
        if ($error === null && ($row = $this->describe($dir, 'file')) !== null) {
            return ['backup' => $row, 'error' => null];
        }
        $this->store->remove($dir);

        return ['backup' => null, 'error' => $error ?? 'no_backup'];
    }

    /**
     * What one backup folder holds, without reading its rows. Null when it is not a people backup.
     *
     * @return array<string, mixed>|null
     */
    public function describe(string $dir, string $place): ?array
    {
        $m = $this->store->manifest($dir);
        if ($m === null || ! is_array($m['tables'] ?? null) || $m['tables'] === []) {
            return null;
        }
        $tables = [];
        $rows = 0;
        foreach ($m['tables'] as $table => $info) {
            $n = (int) (is_array($info) ? ($info['rows'] ?? 0) : 0);
            $tables[] = ['table' => (string) $table, 'rows' => $n];
            $rows += $n;
        }
        $sealed = BackupSeal::isSealed($m);
        $own = BackupSeal::configuredKey();

        return [
            'id' => sha1($place.'|'.$dir),
            'place' => $place,
            'dir' => $dir,
            'label' => basename($dir),
            'made_at' => is_string($m['made_at'] ?? null) ? $m['made_at'] : null,
            'people' => (int) ($m['people'] ?? 0),
            'households' => (int) (is_array($m['tables']['households'] ?? null) ? ($m['tables']['households']['rows'] ?? 0) : 0),
            'rows' => $rows,
            'tables' => $tables,
            'bytes' => $this->store->bytes($dir),
            'sealed' => $sealed,
            // True when the backup key of this box opens it. Else the person gives the key of the box that made it.
            'key_fits' => ! $sealed || ($own !== null && hash_equals((string) ($m['seal']['key_id'] ?? ''), BackupSeal::keyId($own))),
        ];
    }

    /** The public part of a listing row: what the screen shows. The folder path stays on the box. */
    public static function shown(array $row): array
    {
        unset($row['dir']);

        return $row;
    }

    // ── Parts ───────────────────────────────────────────────────────────────

    private function walk(string $dir, int $depth, int &$visits, array &$found): void
    {
        if (++$visits > self::MAX_VISITS || count($found) >= self::MAX_ROWS) {
            return;
        }
        if (is_file("$dir/manifest.json")) {
            $found[] = $dir;

            return;
        }
        if ($depth >= self::MAX_DEPTH) {
            return;
        }
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $child = "$dir/$name";
            // Links are not followed, so a listing never leaves the roots.
            if (! is_link($child) && is_dir($child)) {
                $this->walk($child, $depth + 1, $visits, $found);
            }
        }
    }

    /**
     * Copies the entries of an archive into $dir. Every entry is a plain name the backup format uses
     * (manifest.json or <table>.jsonl.gz), at the top or inside one top folder. Returns an error word or null.
     */
    private function extract(string $archive, string $dir): ?string
    {
        $phar = new \PharData($archive);
        $entries = [];
        $count = 0;
        foreach (new \RecursiveIteratorIterator($phar, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if (++$count > self::MAX_ENTRIES) {
                return 'entries';
            }
            if ($entry->isDir()) {
                continue;
            }
            $inner = ltrim(substr(str_replace('\\', '/', $entry->getPathname()), strlen('phar://'.str_replace('\\', '/', $archive))), '/');
            $parts = explode('/', $inner);
            if (count($parts) > 2) {
                return 'entries';
            }
            $base = end($parts);
            if ($base !== 'manifest.json' && ! preg_match('/^[a-z0-9_]+\.jsonl\.gz$/', $base)) {
                return 'entries';
            }
            if (isset($entries[$base])) {
                return 'entries';
            }
            $entries[$base] = $entry->getPathname();
        }
        if (! isset($entries['manifest.json'])) {
            return 'no_backup';
        }
        foreach ($entries as $base => $path) {
            $in = fopen($path, 'rb');
            $out = fopen("$dir/$base", 'wb');
            if ($in === false || $out === false) {
                return 'archive';
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        }

        return null;
    }

    /** Removes uploads older than UPLOAD_HOURS, and all but the newest KEEP_UPLOADS. */
    private function pruneUploads(): void
    {
        $dirs = glob($this->uploadRoot().'/*', GLOB_ONLYDIR) ?: [];
        usort($dirs, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach ($dirs as $i => $dir) {
            if ($i >= self::KEEP_UPLOADS || filemtime($dir) < time() - self::UPLOAD_HOURS * 3600) {
                $this->store->remove($dir);
            }
        }
    }
}
