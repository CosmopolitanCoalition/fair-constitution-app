<?php

namespace App\Services\Backup;

/**
 * Restore of a whole-database backup (`backup:database`) into a new, empty scratch database, with a
 * count of every table (W-0513). The live database is never written.
 *
 * The steps are those the manifest names: the schema before the rows, the rows of each table, then
 * the rules and indexes. Each file is opened into a work folder just before it is loaded and is
 * removed after, so the disk holds one clear file at a time. The rows are counted before the rules
 * are made. A rule that cannot be made is not a lost row: a backup without the simulated people
 * holds rows that point at them. Such rules are listed as notes.
 */
class DatabaseRestore
{
    public function __construct(private readonly BackupStore $store, private readonly ScratchDatabase $scratch) {}

    /**
     * @param  string|null  $key  the backup key; null: the key of this box
     * @param  callable(string): void|null  $progress  one line of text
     * @return array{problems: list<string>, notes: list<string>, tables: array<string, array{want: int, loaded: int}>, made: bool}
     */
    public function run(string $dir, string $into, ?string $key = null, bool $fresh = false, bool $allowUnsealed = false, ?callable $progress = null): array
    {
        $out = ['problems' => [], 'notes' => [], 'tables' => [], 'made' => false];
        $m = $this->store->manifest($dir);
        if ($m === null || ($m['kind'] ?? '') !== 'database') {
            return ['problems' => [__('No database backup in this folder.')]] + $out;
        }
        $folder = SealedFolder::of($m, $key);
        $problem = $folder->problem($allowUnsealed);
        $out['problems'] = $problem !== null ? [$problem] : $this->store->check($dir);
        if ($out['problems'] === [] && ! is_array($m['schema'] ?? null)) {
            $out['problems'][] = __('This backup holds the rows without the tables (it was made without pg_dump). It cannot be restored into an empty database.');
        }
        if ($out['problems']) {
            return $out;
        }
        $this->scratch->guard($into);
        $work = $this->store->root('restore-work').'/'.basename($dir).'-'.bin2hex(random_bytes(4));
        $started = microtime(true);
        $written = (array) ($m['written'] ?? []);
        $weights = array_map(fn ($t) => max(1, (int) ($m['files'][$t['file']]['bytes'] ?? 1)), $written);
        $total = array_sum($weights);
        $done = 0;
        $n = 0;
        $open = fn (string $stored) => $folder->clear($dir, preg_replace('/\.sealed$/', '', $stored), $work);
        try {
            $this->scratch->make($into, basename($dir), $fresh);
            $out['made'] = true;
            // A server that has an extension of its own already answers with an error for that line only.
            $out['notes'] = $this->scratch->sql($into, $open('schema-pre.sql'), false);
            $progress && $progress('schema: loaded');
            foreach ($written as $table => $info) {
                $table = (string) $table;
                $file = $open((string) $info['file']);
                if (($info['method'] ?? '') === 'pg_dump') {
                    $this->scratch->load($into, $file, ['--data-only']);
                } else {
                    $this->scratch->rows($into, $table, $file, $this->store->batchRows());
                }
                BackupSeal::isSealed($m) && @unlink($file);
                $loaded = $this->scratch->counts($into, [$table])[$table];
                $want = $info['rows'] ?? null;
                $out['tables'][$table] = ['want' => (int) $want, 'loaded' => $loaded];
                if ($want === null || $loaded !== (int) $want) {
                    $out['problems'][] = $want === null ? __(':table: the backup names no row count.', ['table' => $table]) : trans_choice('{1} :table: the backup names :want row and :loaded came back.|[2,*] :table: the backup names :want rows and :loaded came back.', (int) $want, ['table' => $table, 'want' => $want, 'loaded' => $loaded]);
                }
                $done += $weights[$table];
                $progress && $progress(sprintf('%s: %d rows, table %d of %d, %s', $table, $loaded, ++$n, count($written), BackupStore::pace($started, $done, $total)));
            }
            $this->scratch->raiseSequences($into, array_keys($written));
            array_push($out['notes'], ...$this->scratch->sql($into, $open('schema-post.sql'), false));
            $progress && $progress(sprintf('rules and indexes: made, %d could not be made, %.1fs', count($out['notes']), microtime(true) - $started));
        } catch (\RuntimeException $e) {
            $out['problems'][] = mb_substr($e->getMessage(), 0, 500);
        } finally {
            $this->store->remove($work);
        }

        return $out;
    }

    public function drop(string $into): void
    {
        $this->scratch->drop($into);
    }
}
