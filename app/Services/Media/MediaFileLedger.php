<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * MediaFileLedger (W-0448): the integrity record of the video library and the
 * library's small settings.
 *
 * media_files holds, per library file, the size and SHA-256 the box recorded
 * when the file landed and the size and SHA-256 a source list promised. The
 * transfer writes it, the planner and the presence check read it. A file whose
 * size differs from its row is `short`; a file whose row is marked `bad` (a
 * failed checksum) is `bad`. Both are fetched again by the next run.
 *
 * Every method is safe before the migration runs: ready() is false, reads
 * return nothing and writes do nothing.
 */
class MediaFileLedger
{
    /** Bounded insert size for expectMany (never one unchunked statement). */
    private const INSERT_CHUNK = 500;

    /** The setting key of the download source address. */
    public const SOURCE_URL = 'source_url';

    /**
     * True when the ledger tables exist. Cached for 30 s per connection, so a
     * page that polls does not probe the schema on every request.
     */
    public function ready(): bool
    {
        $conn = (string) config('database.default');

        return (bool) Cache::remember(
            'cga:media:ledger:'.$conn,
            30,
            static fn (): bool => Schema::hasTable('media_files') && Schema::hasTable('media_settings')
        );
    }

    /** The fixed-width key of a root-relative dest. */
    public function key(string $dest): string
    {
        return hash('sha256', ltrim(str_replace('\\', '/', $dest), '/'));
    }

    /** One row by dest, or null. */
    public function find(string $dest): ?object
    {
        if (! $this->ready()) {
            return null;
        }

        return DB::table('media_files')->where('dest_key', $this->key($dest))->first();
    }

    /**
     * Every row, keyed by dest_key. The table holds at most one row per
     * catalog file, so the read is bounded by the catalog.
     *
     * @return array<string, object>
     */
    public function map(): array
    {
        if (! $this->ready()) {
            return [];
        }

        $out = [];
        foreach (DB::table('media_files')->orderBy('dest_key')->cursor() as $row) {
            $out[(string) $row->dest_key] = $row;
        }

        return $out;
    }

    /**
     * The state of one library file against its row (null when it has none):
     * missing (no file, or an empty one), bad (a failed checksum), short (the
     * size differs from the recorded or promised size), present.
     */
    public function verdict(?object $row, string $absPath): string
    {
        if (! is_file($absPath)) {
            return 'missing';
        }
        $size = (int) @filesize($absPath);
        if ($size <= 0) {
            return 'missing';
        }
        if ($row === null) {
            return 'present';
        }
        if ((string) $row->state === 'bad') {
            return 'bad';
        }
        $known = $row->bytes ?? $row->expected_bytes;
        if ($known !== null && (int) $known !== $size) {
            return 'short';
        }

        return 'present';
    }

    /**
     * Record what a source list promises for many files. New rows are inserted
     * in bounded chunks; a row whose promise changed is updated on its own.
     *
     * @param  list<array{dest: string, bytes: int|null, sha256: string|null}>  $rows
     */
    public function expectMany(array $rows): void
    {
        if ($rows === [] || ! $this->ready()) {
            return;
        }

        $have = $this->map();
        $now = now();
        $insert = [];

        foreach ($rows as $r) {
            $key = $this->key($r['dest']);
            $bytes = $r['bytes'];
            $sha = $r['sha256'] !== null ? strtolower($r['sha256']) : null;

            if (isset($have[$key])) {
                $old = $have[$key];
                $sameBytes = ($old->expected_bytes === null ? null : (int) $old->expected_bytes) === $bytes;
                if (! $sameBytes || (string) ($old->expected_sha256 ?? '') !== (string) ($sha ?? '')) {
                    DB::table('media_files')->where('dest_key', $key)->update([
                        'expected_bytes'  => $bytes,
                        'expected_sha256' => $sha,
                        'updated_at'      => $now,
                    ]);
                }

                continue;
            }

            $insert[] = [
                'id'              => (string) Str::uuid(),
                'dest_key'        => $key,
                'dest'            => ltrim(str_replace('\\', '/', $r['dest']), '/'),
                'expected_bytes'  => $bytes,
                'expected_sha256' => $sha,
                'bytes'           => null,
                'sha256'          => null,
                'state'           => 'sound',
                'landed_at'       => null,
                'verified_at'     => null,
                'created_at'      => $now,
                'updated_at'      => $now,
            ];
            // A list that names one file twice must not insert it twice.
            $have[$key] = (object) ['expected_bytes' => $bytes, 'expected_sha256' => $sha];

            if (count($insert) >= self::INSERT_CHUNK) {
                DB::table('media_files')->insert($insert);
                $insert = [];
            }
        }

        if ($insert !== []) {
            DB::table('media_files')->insert($insert);
        }
    }

    /** Record a file that landed and passed its checks: size, SHA-256, sound. */
    public function record(string $dest, int $bytes, ?string $sha256, bool $landed = true): void
    {
        if (! $this->ready()) {
            return;
        }

        $key = $this->key($dest);
        $now = now();
        $values = [
            'bytes'       => $bytes,
            'sha256'      => $sha256 !== null ? strtolower($sha256) : null,
            'state'       => 'sound',
            'verified_at' => $now,
            'updated_at'  => $now,
        ];
        if ($landed) {
            $values['landed_at'] = $now;
        }

        if (DB::table('media_files')->where('dest_key', $key)->update($values) > 0) {
            return;
        }

        DB::table('media_files')->insert($values + [
            'id'         => (string) Str::uuid(),
            'dest_key'   => $key,
            'dest'       => ltrim(str_replace('\\', '/', $dest), '/'),
            'landed_at'  => $landed ? $now : null,
            'created_at' => $now,
        ]);
    }

    /** Mark a file as damaged. The next run fetches it again. */
    public function markBad(string $dest): void
    {
        if (! $this->ready()) {
            return;
        }

        DB::table('media_files')->where('dest_key', $this->key($dest))->update([
            'state'       => 'bad',
            'verified_at' => now(),
            'updated_at'  => now(),
        ]);
    }

    // ── settings ───────────────────────────────────────────────────────────

    /** One saved setting, or null. */
    public function setting(string $key): ?string
    {
        if (! $this->ready()) {
            return null;
        }

        $value = DB::table('media_settings')->where('key', $key)->value('value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Save one setting. A null or empty value removes it (back to the default). */
    public function putSetting(string $key, ?string $value): void
    {
        if (! $this->ready()) {
            return;
        }

        if ($value === null || $value === '') {
            DB::table('media_settings')->where('key', $key)->delete();

            return;
        }

        $now = now();
        if (DB::table('media_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => $now]) > 0) {
            return;
        }

        DB::table('media_settings')->insert([
            'key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
