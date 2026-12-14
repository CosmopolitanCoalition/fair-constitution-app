<?php

namespace App\Console\Commands;

use App\Services\Feed\PostKinds;
use App\Services\Media\Worker\MediaWorkerSwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane post-kinds (W-0751). Writes the kind of every post that has none, in batches.
 *
 * Each batch is one committed step. A stop costs one batch at most. A new run goes on with the rows
 * that still have no kind, so the command picks up where it stopped. Each batch prints its count,
 * the time spent and the time left.
 *
 * With --probe a second pass reads the length and shape of videos whose kind is "video" (not known),
 * when the media worker is switched on. That pass keeps its place between runs; --fresh starts it again.
 *
 * Batch size: --chunk, else env CGA_POST_KIND_CHUNK, else a share of the PHP memory limit.
 */
class PostsKindsBackfillCommand extends Command
{
    protected $signature = 'posts:kinds
        {--chunk= : Posts per batch. Derived from the memory limit when not given}
        {--probe : Also read the length and shape of videos whose kind is not known, when the media worker is on}
        {--fresh : With --probe, start the probe pass from the oldest post again}
        {--max-batches=0 : Stop after this many batches. 0 runs to the end}';

    protected $description = 'Write the kind of each post (text, pictures, short video, long video), in resumable batches';

    /** Where the probe pass stands between runs. */
    public const PROBE_PLACE = 'posts:kinds:probe-after';

    private int $batches = 0;

    public function handle(PostKinds $kinds): int
    {
        if (! $kinds->ready()) {
            $this->error('This node needs a database update first. Run the migrations.');

            return self::FAILURE;
        }
        $chunk = $this->chunk();
        $max = max(0, (int) $this->option('max-batches'));

        $stopped = $this->fill($kinds, $chunk, $max);
        if (! $stopped && $this->option('probe')) {
            $stopped = $this->probePass($kinds, $chunk, $max);
        }
        $this->info($stopped ? 'Stopped after '.$this->batches.' batches. Run the command again to go on.' : 'Done.');

        return self::SUCCESS;
    }

    /** Pass one: rows with no kind. Answers true when it stopped at the batch limit. */
    private function fill(PostKinds $kinds, int $chunk, int $max): bool
    {
        $started = microtime(true);
        $total = DB::table('feed_posts')->whereNull('kind')->count();
        $this->line("Posts with no kind: $total. Batch size: $chunk.");
        $done = 0;
        while (true) {
            if ($max > 0 && $this->batches >= $max) {
                return true;
            }
            $ids = DB::table('feed_posts')->whereNull('kind')->orderBy('created_at')->orderBy('id')->limit($chunk)->pluck('id')->map(fn ($v) => (string) $v)->all();
            if ($ids === []) {
                return false;
            }
            $files = $this->filesOf($ids);
            $byKind = [];
            foreach ($ids as $id) {
                $byKind[PostKinds::derive($files[$id] ?? [])][] = $id;
            }
            DB::transaction(function () use ($byKind) {
                foreach ($byKind as $kind => $postIds) {
                    DB::table('feed_posts')->whereIn('id', $postIds)->whereNull('kind')->update(['kind' => $kind]);
                }
            });
            $this->batches++;
            $done += count($ids);
            $this->progress($done, $total, $started);
        }
    }

    /** Pass two: videos whose length or shape is not known. Answers true when it stopped at the batch limit. */
    private function probePass(PostKinds $kinds, int $chunk, int $max): bool
    {
        if (! $kinds->factsReady()) {
            return false;
        }
        if (! app(MediaWorkerSwitch::class)->on()) {
            $this->warn('The media worker is switched off. Videos keep the kind "video" until it is on.');

            return false;
        }
        if ($this->option('fresh')) {
            Cache::forget(self::PROBE_PLACE);
        }
        $started = microtime(true);
        $total = DB::table('feed_posts')->where('kind', 'video')->count();
        $this->line("Videos with no known length or shape: $total.");
        $done = 0;
        while (true) {
            if ($max > 0 && $this->batches >= $max) {
                return true;
            }
            $after = Cache::get(self::PROBE_PLACE);
            $q = DB::table('feed_posts')->where('kind', 'video');
            if (is_array($after) && count($after) === 2) {
                $q->where(fn ($w) => $w->where('created_at', '>', $after[0])
                    ->orWhere(fn ($x) => $x->where('created_at', '=', $after[0])->where('id', '>', $after[1])));
            }
            $rows = $q->orderBy('created_at')->orderBy('id')->limit($chunk)->get(['id', 'created_at']);
            if ($rows->isEmpty()) {
                Cache::forget(self::PROBE_PLACE);

                return false;
            }
            $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();
            $videos = DB::table('feed_post_files')->whereIn('post_id', $ids)->whereNull('deleted_at')->where('kind', 'video')
                ->where(fn ($w) => $w->whereNull('facts_from')->orWhere('facts_from', '!=', 'probe'))->limit(count($ids) * 2)->get(['id', 'post_id']);
            foreach ($videos as $v) {
                $kinds->keepFacts((string) $v->id);
            }
            foreach ($ids as $id) {
                $kinds->refresh($id);
            }
            $last = $rows->last();
            Cache::forever(self::PROBE_PLACE, [(string) $last->created_at, (string) $last->id]);
            $this->batches++;
            $done += count($ids);
            $this->progress($done, $total, $started);
        }
    }

    /**
     * The files of these posts, by post id. One query.
     *
     * @param  list<string>  $ids
     * @return array<string, list<object>>
     */
    private function filesOf(array $ids): array
    {
        if (! Schema::hasTable('feed_post_files')) {
            return [];
        }
        $out = [];
        foreach (DB::table('feed_post_files')->whereIn('post_id', $ids)->whereNull('deleted_at')->get() as $f) {
            $out[(string) $f->post_id][] = $f;
        }

        return $out;
    }

    private function progress(int $done, int $total, float $started): void
    {
        $elapsed = microtime(true) - $started;
        $left = $done > 0 && $total > $done ? ($elapsed / $done) * ($total - $done) : 0.0;
        $this->line(sprintf('  batch %d: %d of %d posts  %.1fs spent  about %.0fs left', $this->batches, min($done, $total), $total, $elapsed, $left));
    }

    /** The batch size: --chunk, env CGA_POST_KIND_CHUNK, else one post for each 64 KB of the memory limit, from 50 to 2000. */
    private function chunk(): int
    {
        $set = $this->option('chunk') ?? config('posts.kinds.backfill_chunk');
        if (is_numeric($set) && (int) $set > 0) {
            return (int) $set;
        }
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return 2000;
        }
        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= match ($unit) { 'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1 };

        return max(50, min(2000, intdiv($bytes, 64 * 1024)));
    }
}
