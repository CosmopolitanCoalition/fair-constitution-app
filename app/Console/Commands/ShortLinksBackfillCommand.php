<?php

namespace App\Console\Commands;

use App\Support\ShortLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane qr-short-links (W-0698): gives each existing shareable page row its short code.
 *
 * Bounded: it reads one chunk of ids at a time, in id order, from the place where the last chunk
 * stopped. Resumable: the last id of each finished chunk is kept in the cache, so a stop costs at
 * most one chunk. Visible: one line per chunk with the count, the time so far and the time left.
 * A row that has a code keeps it, so a second run changes nothing.
 *
 * The chunk size comes from the PHP memory limit of this host, or from SHORTLINKS_BACKFILL_CHUNK.
 */
class ShortLinksBackfillCommand extends Command
{
    protected $signature = 'shortlinks:backfill
        {--kind=* : Only these kinds (election, bill, case, organization, room, broadcast)}
        {--chunk= : Rows per chunk (default: from the host)}
        {--chunks= : Stop after this many chunks (the next run goes on from there)}
        {--fresh : Forget where the last run stopped and start again from the first row}';

    protected $description = 'Give each shareable page (election, bill, case, organization, room, broadcast) its short address code.';

    /** The cache key that holds the last finished id of a kind. */
    public static function cursorKey(string $kind): string
    {
        return 'shortlinks:backfill:'.$kind;
    }

    public function handle(): int
    {
        $kinds = array_values(array_filter((array) $this->option('kind'))) ?: array_keys(ShortLinks::KINDS);
        foreach ($kinds as $kind) {
            if (! isset(ShortLinks::KINDS[$kind])) {
                $this->error("Unknown kind: {$kind}");

                return self::FAILURE;
            }
        }
        $chunk = $this->chunkSize();
        $limit = $this->option('chunks') !== null ? max(1, (int) $this->option('chunks')) : null;
        $this->info("Chunk size: {$chunk} rows.");

        foreach ($kinds as $kind) {
            if ($this->option('fresh')) {
                Cache::forget(self::cursorKey($kind));
            }
            if (! ShortLinks::ready($kind)) {
                $this->line("{$kind}: no short code column on this box. Run the migrations first. Skipped.");

                continue;
            }
            $done = $this->fill($kind, $chunk, $limit);
            if (! $done) {
                $this->warn("{$kind}: stopped after the chunk limit. Run the command again to go on.");

                return self::SUCCESS;
            }
        }
        $this->info('All kinds are done.');

        return self::SUCCESS;
    }

    /** Fills one kind. Returns true when the kind is done, false when the chunk limit stopped it. */
    private function fill(string $kind, int $chunk, ?int $limit): bool
    {
        $table = ShortLinks::table($kind);
        $cursor = Cache::get(self::cursorKey($kind));
        $total = $this->estimate($table);
        $started = microtime(true);
        $seen = 0;
        $filled = 0;
        $chunks = 0;
        $this->line($cursor ? "{$kind}: going on after id {$cursor}." : "{$kind}: starting from the first row.");

        while (true) {
            if ($limit !== null && $chunks >= $limit) {
                return false;
            }
            $rows = DB::table($table)
                ->when($cursor, fn ($q) => $q->where('id', '>', $cursor))
                ->orderBy('id')
                ->limit($chunk)
                ->get(['id', ShortLinks::COLUMN]);
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                if (empty($row->{ShortLinks::COLUMN}) && ShortLinks::assign($kind, (string) $row->id) !== null) {
                    $filled++;
                }
            }
            $seen += $rows->count();
            $chunks++;
            $cursor = (string) $rows->last()->id;
            Cache::forever(self::cursorKey($kind), $cursor);

            $elapsed = microtime(true) - $started;
            $left = $total > $seen && $seen > 0 ? ($elapsed / $seen) * ($total - $seen) : 0.0;
            $this->line(sprintf('%s: chunk %d, %d rows read, %d codes given, about %d rows in all, %s so far, about %s left.',
                $kind, $chunks, $seen, $filled, $total, $this->clock($elapsed), $this->clock($left)));
        }

        Cache::forget(self::cursorKey($kind));
        $this->info("{$kind}: done. {$filled} codes given.");

        return true;
    }

    /** About how many rows the table holds. On PostgreSQL the planner's count, so no scan. */
    private function estimate(string $table): int
    {
        if (DB::getDriverName() === 'pgsql') {
            $n = DB::selectOne('SELECT reltuples::bigint AS n FROM pg_class WHERE relname = ?', [$table]);

            return max(0, (int) ($n->n ?? 0));
        }

        return (int) DB::table($table)->count();
    }

    /** Rows per chunk: the option, the setting, or a share of the PHP memory limit. */
    private function chunkSize(): int
    {
        $given = $this->option('chunk') ?? env('SHORTLINKS_BACKFILL_CHUNK');
        if ($given !== null && (int) $given > 0) {
            return (int) $given;
        }
        $limit = $this->bytes((string) ini_get('memory_limit'));
        // One row read and written costs well under 4 KB. A chunk takes at most a sixty-fourth of the limit.
        $rows = $limit > 0 ? intdiv($limit, 64 * 4096) : 5000;

        return max(100, min(5000, $rows));
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private function clock(float $seconds): string
    {
        $s = (int) round($seconds);

        return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
    }
}
