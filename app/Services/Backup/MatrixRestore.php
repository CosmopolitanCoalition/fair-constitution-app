<?php

namespace App\Services\Backup;

/**
 * Restore of a chat backup (`backup:matrix`) into scratch databases, with a count of every table
 * (W-0511). The live chat databases are never written.
 *
 * Each chat database of the backup goes into its own new database, named <scratch>_<database>. The
 * seal and the hash of every file are checked first. The sealed files are opened into a work
 * folder, loaded with pg_restore, and removed. Then the rows of each table are counted and compared
 * with the counts the backup took in the snapshot of the dump.
 */
class MatrixRestore
{
    public function __construct(private readonly BackupStore $store, private readonly ScratchDatabase $scratch) {}

    /**
     * @param  string|null  $key  the backup key; null: the key of this box
     * @param  callable(string): void|null  $progress  one line of text
     * @return array{problems: list<string>, databases: array<string, array{into: string, tables: array<string, array{want: int, loaded: int}>}>}
     */
    public function run(string $dir, string $into, ?string $key = null, bool $fresh = false, bool $allowUnsealed = false, ?callable $progress = null): array
    {
        $out = ['problems' => [], 'databases' => []];
        $m = $this->store->manifest($dir);
        if ($m === null || ($m['kind'] ?? '') !== 'matrix') {
            return ['problems' => [__('No chat backup in this folder.')]] + $out;
        }
        $folder = SealedFolder::of($m, $key);
        $problem = $folder->problem($allowUnsealed);
        $out['problems'] = $problem !== null ? [$problem] : $this->store->check($dir);
        if ($out['problems']) {
            return $out;
        }
        foreach ((array) ($m['databases'] ?? []) as $db => $info) {
            $this->scratch->guard("{$into}_$db");
            if (($info['method'] ?? '') !== 'pg_dump') {
                $out['problems'][] = __(':db: this backup holds the rows without the tables (it was made without pg_dump). Load it into a chat server of the same version.', ['db' => $db]);
            } elseif (! is_array($info['table_rows'] ?? null)) {
                $out['problems'][] = __(':db: this backup names no row counts, so a restore cannot be compared.', ['db' => $db]);
            }
        }
        if ($out['problems']) {
            return $out;
        }
        $work = $this->store->root('restore-work').'/'.basename($dir).'-'.bin2hex(random_bytes(4));
        $started = microtime(true);
        try {
            foreach ((array) $m['databases'] as $db => $info) {
                $name = "{$into}_$db";
                $this->scratch->make($name, basename($dir), $fresh);
                $out['databases'][(string) $db] = ['into' => $name, 'tables' => []];
                foreach (array_keys((array) $m['files']) as $stored) {
                    if (str_starts_with((string) $stored, "$db/")) {
                        $folder->clear($dir, preg_replace('/\.sealed$/', '', (string) $stored), $work);
                    }
                }
                $archive = is_dir("$work/$db") ? "$work/$db" : "$dir/$db";
                $progress && $progress(sprintf('%s: loading into %s', $db, $name));
                $this->scratch->load($name, $archive, ['--jobs='.$this->store->jobs()], fn () => $progress && $progress(sprintf('  %s: loading, %.0fs', $db, microtime(true) - $started)));
                $this->store->remove("$work/$db");
                $have = $this->scratch->counts($name);
                $lines = [];
                foreach ((array) $info['table_rows'] as $table => $want) {
                    $loaded = $have[$table] ?? -1;
                    $lines[(string) $table] = ['want' => (int) $want, 'loaded' => $loaded];
                    if ($loaded !== (int) $want) {
                        $out['problems'][] = $loaded < 0 ? __(':db.:table: the table is not there.', ['db' => $db, 'table' => $table]) : trans_choice('{1} :db.:table: the backup names :want row and :loaded came back.|[2,*] :db.:table: the backup names :want rows and :loaded came back.', (int) $want, ['db' => $db, 'table' => $table, 'want' => $want, 'loaded' => $loaded]);
                    }
                }
                $out['databases'][(string) $db] = ['into' => $name, 'tables' => $lines];
                $progress && $progress(sprintf('%s: %d tables, %d rows, %.1fs', $db, count($lines), array_sum(array_column($lines, 'loaded')), microtime(true) - $started));
            }
        } catch (\RuntimeException $e) {
            $out['problems'][] = $e->getMessage();
        } finally {
            $this->store->remove($work);
        }

        return $out;
    }

    /** Removes the scratch databases of a restore. */
    public function drop(array $out): void
    {
        foreach ($out['databases'] as $info) {
            $this->scratch->drop($info['into']);
        }
    }
}
