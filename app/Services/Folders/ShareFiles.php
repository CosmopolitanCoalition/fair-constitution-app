<?php

namespace App\Services\Folders;

use App\Services\Household\HouseholdFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane home-shares (W-0729): the shared folders on disk and the node's file pages, kept in step
 * by a bounded scan.
 *
 * The folders live on the private disk of household files:
 *
 *   folders/people/<person id>         a person's own folder
 *   folders/households/<household id>  a household's shared folder
 *
 * For a household, the scan does what the household files page does, the other way round:
 *
 *   a file written through the share    gets a household_files row, as an upload does. The person
 *                                       is found from the owner number of the file.
 *   a file changed through the share    gets its new size and change time on its row.
 *   a file removed through the share    its row is marked deleted, as a delete on the page does.
 *   a file uploaded on the page         is moved into the shared folder under its name.
 *   a file renamed on the page          is moved to its new name.
 *   a file deleted on the page          is already gone: the page deletes the file at its path.
 *
 * Each scan reads at most folders.scan_files files per folder, to folders.scan_depth levels. A
 * file changed in the last folders.settle_seconds is still being written and waits for the next
 * scan. Links and names that start with a dot are left alone.
 */
class ShareFiles
{
    public function __construct(private readonly HouseholdFiles $files) {}

    /** True when the disk is a folder on this box, so the file server can share it. */
    public function local(): bool
    {
        try {
            $path = Storage::disk($this->files->disk())->path('');
        } catch (\Throwable) {
            return false;
        }

        return is_string($path) && $path !== '' && is_dir($path);
    }

    /** The disk path of the folders root, for example folders. */
    public static function base(): string
    {
        return trim((string) config('folders.root', 'folders'), '/');
    }

    /** The full path of a disk path. */
    public function full(string $diskPath): string
    {
        return rtrim(Storage::disk($this->files->disk())->path(''), '/\\').'/'.ltrim($diskPath, '/');
    }

    /** Makes the folder of each share, so the file server finds it. The group may write. */
    public function ensure(array $node): void
    {
        if (! $this->local()) {
            return;
        }
        foreach (array_keys((array) ($node['logins'] ?? [])) as $userId) {
            $this->makeDir($this->full(self::base().'/people/'.$userId));
        }
        foreach ((array) ($node['households'] ?? []) as $h) {
            $this->makeDir($this->full(self::base().'/households/'.$h['id']));
        }
    }

    /**
     * One scan of every shared household folder.
     *
     * @return array{added: int, changed: int, removed: int, moved: int}
     */
    public function scan(array $node): array
    {
        $total = ['added' => 0, 'changed' => 0, 'removed' => 0, 'moved' => 0];
        if (! $this->local() || ! Schema::hasTable('household_files')) {
            return $total;
        }
        $byUid = [];
        foreach ((array) ($node['logins'] ?? []) as $userId => $l) {
            $byUid[(int) $l['uid']] = (string) $userId;
        }
        foreach ((array) ($node['households'] ?? []) as $h) {
            foreach ($this->scanHousehold((string) $h['id'], $byUid) as $k => $n) {
                $total[$k] += $n;
            }
        }

        return $total;
    }

    /**
     * One scan of one household's shared folder.
     *
     * @param  array<int, string>  $byUid  the person of each owner number
     * @return array{added: int, changed: int, removed: int, moved: int}
     */
    public function scanHousehold(string $householdId, array $byUid = []): array
    {
        $out = ['added' => 0, 'changed' => 0, 'removed' => 0, 'moved' => 0];
        if (! Str::isUuid($householdId)) {
            return $out;
        }
        $prefix = self::base().'/households/'.$householdId.'/';
        $dir = $this->full(rtrim($prefix, '/'));
        $this->makeDir($dir);
        $limit = max(1, (int) config('folders.scan_files', 2000));
        $onDisk = $this->walk($dir, $limit);
        $settled = time() - max(0, (int) config('folders.settle_seconds', 10));

        $rows = DB::table('household_files')->where('household_id', $householdId)->whereNull('deleted_at')->orderBy('created_at')->limit($limit)->get();
        foreach ($rows as $row) {
            $path = (string) $row->path;
            if (! str_starts_with($path, $prefix)) {
                // Uploaded on the page: move the bytes into the shared folder under the file's name.
                $source = $this->full($path);
                if (! is_file($source)) {
                    continue;
                }
                $name = $this->freeName($dir, HouseholdFiles::safeName((string) $row->name), $onDisk);
                if (@rename($source, $dir.'/'.$name)) {
                    @chmod($dir.'/'.$name, 0660);
                    DB::table('household_files')->where('id', $row->id)->update(['path' => $prefix.$name, 'name' => $name, 'updated_at' => now()]);
                    $onDisk[$name] = ['size' => (int) $row->bytes, 'mtime' => 0, 'owner' => null, 'claimed' => true];
                    $out['moved']++;
                }

                continue;
            }
            $rel = substr($path, strlen($prefix));
            if (! isset($onDisk[$rel])) {
                // Removed through the share. A folder too large to read whole keeps its rows.
                if (count($onDisk) < $limit && ! file_exists($dir.'/'.$rel)) {
                    DB::table('household_files')->where('id', $row->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
                    $out['removed']++;
                }

                continue;
            }
            $onDisk[$rel]['claimed'] = true;
            $wanted = (string) $row->name;
            if ($wanted !== $rel && HouseholdFiles::safeName($wanted) === $wanted && $wanted !== '') {
                // Renamed on the page: the file takes its new name in the shared folder.
                $name = $this->freeName($dir, $wanted, $onDisk);
                if (@rename($dir.'/'.$rel, $dir.'/'.$name)) {
                    DB::table('household_files')->where('id', $row->id)->update(['path' => $prefix.$name, 'name' => $name, 'updated_at' => now()]);
                    $onDisk[$name] = $onDisk[$rel] + ['claimed' => true];
                    unset($onDisk[$rel]);
                    $out['moved']++;
                }

                continue;
            }
            if ($onDisk[$rel]['size'] !== (int) $row->bytes && $onDisk[$rel]['mtime'] <= $settled) {
                DB::table('household_files')->where('id', $row->id)->update(['bytes' => $onDisk[$rel]['size'], 'updated_at' => now()]);
                $out['changed']++;
            }
        }

        // Written through the share: a new row, as an upload makes one.
        foreach ($onDisk as $rel => $f) {
            if (! empty($f['claimed']) || $f['mtime'] > $settled || strlen($prefix.$rel) > 255) {
                continue;
            }
            $name = mb_substr($rel, 0, 180);
            DB::table('household_files')->insert([
                'id' => (string) Str::uuid(), 'household_id' => $householdId, 'user_id' => $f['owner'] !== null ? ($byUid[$f['owner']] ?? null) : null,
                'name' => $name, 'mime' => HouseholdFiles::typeOf($name) ?? 'application/octet-stream', 'bytes' => $f['size'],
                'path' => $prefix.$rel, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $out['added']++;
        }

        return $out;
    }

    /**
     * The files of a person's own folder, for the page: relative name, size and change time.
     *
     * @return list<array{name: string, bytes: int, changed_at: int}>
     */
    public function personal(string $userId, int $limit = 200): array
    {
        if (! Str::isUuid($userId) || ! $this->local()) {
            return [];
        }
        $dir = $this->full(self::base().'/people/'.$userId);
        $out = [];
        foreach ($this->walk($dir, $limit) as $rel => $f) {
            $out[] = ['name' => (string) $rel, 'bytes' => $f['size'], 'changed_at' => $f['mtime']];
        }
        usort($out, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    /** The full path of one file in a person's own folder, or null when the name leaves the folder. */
    public function personalFile(string $userId, string $rel): ?string
    {
        if (! Str::isUuid($userId) || ! $this->local()) {
            return null;
        }
        $root = realpath($this->full(self::base().'/people/'.$userId));
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($root === false || $rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $rel) === 1) {
            return null;
        }
        $file = $root.'/'.$rel;
        if (is_link($file)) {
            return null;
        }
        $real = realpath($file);

        return $real !== false && is_file($real) && str_starts_with($real, $root.DIRECTORY_SEPARATOR) ? $real : null;
    }

    /**
     * The files under a folder: relative path => size, change time, owner number. Links, names
     * that start with a dot and the temporary files of office programs are left out.
     *
     * @return array<string, array{size: int, mtime: int, owner: ?int}>
     */
    private function walk(string $dir, int $limit): array
    {
        $out = [];
        if (! is_dir($dir)) {
            return $out;
        }
        $depth = max(1, (int) config('folders.scan_depth', 4));
        $queue = [['', 0]];
        while ($queue !== [] && count($out) < $limit) {
            [$rel, $level] = array_shift($queue);
            $here = $rel === '' ? $dir : $dir.'/'.$rel;
            foreach (@scandir($here) ?: [] as $name) {
                if ($name === '' || $name[0] === '.' || str_starts_with($name, '~$') || str_ends_with(strtolower($name), '.tmp')) {
                    continue;
                }
                $full = $here.'/'.$name;
                $child = $rel === '' ? $name : $rel.'/'.$name;
                if (is_link($full)) {
                    continue;
                }
                if (is_dir($full)) {
                    if ($level + 1 < $depth) {
                        $queue[] = [$child, $level + 1];
                    }

                    continue;
                }
                if (! is_file($full)) {
                    continue;
                }
                $owner = @fileowner($full);
                $out[$child] = ['size' => (int) @filesize($full), 'mtime' => (int) @filemtime($full), 'owner' => $owner === false ? null : (int) $owner];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    /** A name in the folder that no file has yet: "name", then "name (2)" and so on. */
    private function freeName(string $dir, string $name, array $onDisk): string
    {
        $end = HouseholdFiles::ending($name);
        $stem = $end !== '' ? substr($name, 0, -strlen($end) - 1) : $name;
        $candidate = $name;
        for ($i = 2; isset($onDisk[$candidate]) || file_exists($dir.'/'.$candidate); $i++) {
            $candidate = $stem.' ('.$i.')'.($end !== '' ? '.'.$end : '');
        }

        return $candidate;
    }

    private function makeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            @mkdir($dir, 02770, true);
        }
    }
}
