<?php

namespace App\Services\Feed;

use App\Models\User;
use App\Services\Broadcast\Broadcasts;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaWorkerSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane post-kinds (W-0751). The kind of a post, read from what the post holds. One post store, several views.
 *
 * The kinds:
 *   text         no file
 *   pictures     one or more pictures and no video
 *   short_video  one video and no other file, no longer than the set length, upright or square
 *   long_video   a video longer than the set length
 *   video        a video whose length or shape is not known, or a short video that is wider than it is tall
 *   sound        a sound file and no picture or video
 *
 * The kind is kept in feed_posts.kind. It is written when a post is saved, when a file is added or
 * removed, and by the backfill command (posts:kinds) for older posts.
 *
 * The length and the shape of a video come from facts kept on the file row (feed_post_files):
 * the probe program reads them when the media worker is switched on, and the author's browser
 * may send what it read before the upload. A probe answer replaces a browser answer.
 *
 * A view of the posts page reads one or more kinds. The live view is not a kind of post: it lists the
 * room broadcasts that are live now in rooms the person may enter.
 */
class PostKinds
{
    public const KINDS = ['text', 'pictures', 'short_video', 'long_video', 'video', 'sound', self::ARTICLE];

    /**
     * Desk join of lanes long-posts (W-0749) and post-kinds (W-0751): an article is a post of the
     * kind "article". That kind is set by Articles and is never derived from the files of the post,
     * so refresh() leaves such a row alone. An article shows in the All view and in no other view.
     */
    public const ARTICLE = 'article';

    /** The views of the posts page and the kinds each one reads. "all" reads every kind. */
    public const VIEWS = [
        'short' => ['short_video'],
        'pictures' => ['pictures'],
        'text' => ['text'],
        'long' => ['long_video', 'video'],
    ];

    /** The most live broadcasts one listing reads. */
    private const LIVE_LIMIT = 50;

    private ?bool $ready = null;

    private ?bool $factsReady = null;

    /** True when feed_posts has the kind column. A box before its database update has none. */
    public function ready(): bool
    {
        try {
            return $this->ready ??= Schema::hasTable('feed_posts') && Schema::hasColumn('feed_posts', 'kind');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when feed_post_files keeps the length and the shape of a file. */
    public function factsReady(): bool
    {
        try {
            return $this->factsReady ??= Schema::hasTable('feed_post_files') && Schema::hasColumn('feed_post_files', 'duration_ms');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The longest short video, in seconds. Env CGA_POST_SHORT_MAX_SECONDS changes it. */
    public static function shortMaxSeconds(): int
    {
        return max(1, (int) config('posts.kinds.short_max_seconds', 90));
    }

    /**
     * The kinds a view reads. Null for "all" and for an unknown name.
     *
     * @return list<string>|null
     */
    public static function kindsOf(?string $view): ?array
    {
        return $view !== null ? (self::VIEWS[$view] ?? null) : null;
    }

    /** The column value for a new post or reply, which has no file yet. Empty when the column is absent. */
    public function forNewPost(): array
    {
        return $this->ready() ? ['kind' => 'text'] : [];
    }

    /**
     * The kind of a post from its files. Each file is an array or a row with kind and, for a video,
     * duration_ms, width and height when they are known.
     *
     * @param  iterable<array|object>  $files
     */
    public static function derive(iterable $files, ?int $shortMaxSeconds = null): string
    {
        $limitMs = ($shortMaxSeconds ?? self::shortMaxSeconds()) * 1000;
        $videos = [];
        $pictures = 0;
        $sounds = 0;
        foreach ($files as $f) {
            $f = (array) $f;
            $kind = (string) ($f['kind'] ?? '');
            if ($kind === 'video') {
                $videos[] = $f;
            } elseif ($kind === 'picture') {
                $pictures++;
            } elseif ($kind === 'sound') {
                $sounds++;
            }
        }
        if ($videos !== []) {
            $v = $videos[0];
            $ms = isset($v['duration_ms']) && $v['duration_ms'] !== null ? (int) $v['duration_ms'] : null;
            $w = isset($v['width']) && $v['width'] !== null ? (int) $v['width'] : null;
            $h = isset($v['height']) && $v['height'] !== null ? (int) $v['height'] : null;
            if ($ms !== null && $ms > $limitMs) {
                return 'long_video';
            }
            $alone = count($videos) === 1 && $pictures === 0 && $sounds === 0;
            if ($alone && $ms !== null && $ms > 0 && $w !== null && $h !== null && $w > 0 && $h >= $w) {
                return 'short_video';
            }

            return 'video';
        }
        if ($pictures > 0) {
            return 'pictures';
        }

        return $sounds > 0 ? 'sound' : 'text';
    }

    /** Reads the files of one post again and writes its kind. */
    public function refresh(string $postId): void
    {
        if (! $this->ready() || ! Str::isUuid($postId)) {
            return;
        }
        $files = Schema::hasTable('feed_post_files')
            ? DB::table('feed_post_files')->where('post_id', $postId)->whereNull('deleted_at')->limit(64)->get()->all()
            : [];
        DB::table('feed_posts')->where('id', $postId)
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', '!=', self::ARTICLE))
            ->update(['kind' => self::derive($files)]);
    }

    /**
     * Keeps the length and the shape of one file. $browser holds what the author's browser read:
     * seconds, width and height. When the media worker is on the probe program reads the file,
     * and its answer replaces the browser's.
     */
    public function keepFacts(string $fileId, array $browser = []): void
    {
        if (! $this->factsReady() || ! Str::isUuid($fileId)) {
            return;
        }
        $row = DB::table('feed_post_files')->where('id', $fileId)->whereNull('deleted_at')->first();
        if (! $row || (string) $row->kind !== 'video') {
            return;
        }
        $facts = $this->probe($row);
        if ($facts === null) {
            $facts = self::browserFacts($browser);
        }
        if ($facts !== null) {
            DB::table('feed_post_files')->where('id', $fileId)->update($facts);
        }
    }

    /**
     * The facts a browser sent, checked and turned into columns. Null when they are missing or out of range.
     *
     * @return array{duration_ms: int, width: int, height: int, facts_from: string}|null
     */
    public static function browserFacts(array $browser): ?array
    {
        $s = $browser['seconds'] ?? null;
        $w = $browser['width'] ?? null;
        $h = $browser['height'] ?? null;
        if (! is_numeric($s) || ! is_numeric($w) || ! is_numeric($h)) {
            return null;
        }
        $ms = (int) round((float) $s * 1000);
        $w = (int) $w;
        $h = (int) $h;
        if ($ms <= 0 || $ms > 86400000 || $w <= 0 || $h <= 0 || $w > 16384 || $h > 16384) {
            return null;
        }

        return ['duration_ms' => $ms, 'width' => $w, 'height' => $h, 'facts_from' => 'browser'];
    }

    /**
     * The length and the shape of a video file, read by the probe program through the one runner.
     * Null when the worker is off, the program is absent, the file is not on a local disk, or the
     * answer cannot be read.
     *
     * @return array{duration_ms: int, width: int, height: int, facts_from: string}|null
     */
    public function probe(object $row): ?array
    {
        try {
            if (! app(MediaWorkerSwitch::class)->on()) {
                return null;
            }
            $runner = app(MediaRunner::class);
            if (! $runner->has('ffprobe')) {
                return null;
            }
            $disk = Storage::disk(app(PostMedia::class)->disk());
            $file = $disk->path((string) $row->path);
            if (! is_file($file)) {
                return null;
            }
            $result = $runner->run(
                ['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries',
                    'stream=width,height:stream_tags=rotate:stream_side_data=rotation:format=duration', '-of', 'json', $file],
                dirname($file),
                self::probeSeconds(),
                fn (): bool => app(MediaWorkerSwitch::class)->on(),
            );
        } catch (\Throwable) {
            return null;
        }

        return $result->ok() ? self::fromProbe($result->output) : null;
    }

    /**
     * Reads the probe program's JSON answer. A turned video (90 or 270 degrees) swaps width and height.
     *
     * @return array{duration_ms: int, width: int, height: int, facts_from: string}|null
     */
    public static function fromProbe(string $json): ?array
    {
        $j = json_decode($json, true);
        if (! is_array($j)) {
            return null;
        }
        $s = is_array($j['streams'][0] ?? null) ? $j['streams'][0] : [];
        $w = (int) ($s['width'] ?? 0);
        $h = (int) ($s['height'] ?? 0);
        $turn = $s['tags']['rotate'] ?? ($s['side_data_list'][0]['rotation'] ?? 0);
        if (is_numeric($turn) && abs((int) $turn) % 180 === 90) {
            [$w, $h] = [$h, $w];
        }
        $seconds = $j['format']['duration'] ?? ($s['duration'] ?? null);
        $ms = is_numeric($seconds) ? (int) round((float) $seconds * 1000) : 0;
        if ($ms <= 0 || $w <= 0 || $h <= 0) {
            return null;
        }

        return ['duration_ms' => $ms, 'width' => $w, 'height' => $h, 'facts_from' => 'probe'];
    }

    /** The time limit of one probe: config posts.kinds.probe_seconds (env CGA_MEDIA_PROBE_SECONDS), else 20 seconds. */
    private static function probeSeconds(): int
    {
        $set = (int) config('posts.kinds.probe_seconds', 20);

        return $set > 0 ? $set : 20;
    }

    /**
     * The room broadcasts that are live now in rooms this person may enter, and the person's own.
     * Reads at most LIVE_LIMIT rows. Each room is checked once with the room's own door.
     *
     * @return list<array{id: string, title: string, by: string, framing: string, mine: bool, started_at: ?string, watch_url: ?string}>
     */
    public function live(User $user): array
    {
        if (! Broadcasts::ready() || ! Schema::hasTable('room_broadcasts')) {
            return [];
        }
        $uid = (string) $user->getKey();
        $cols = ['id', 'user_id', 'room', 'title', 'framing', 'on_node', 'started_at'];
        // Lane qr-short-links (W-0698): the short code of the watch address, where the column exists.
        if (\App\Support\ShortLinks::ready('broadcast')) {
            $cols[] = \App\Support\ShortLinks::COLUMN;
        }
        // The person's own live broadcasts first, through the (user_id, status) index, so a busy node never pushes them out.
        $own = DB::table('room_broadcasts')->where('user_id', $uid)->where('status', 'live')->orderByDesc('started_at')->orderByDesc('id')
            ->limit(self::LIVE_LIMIT)->get($cols);
        $others = DB::table('room_broadcasts')->where('status', 'live')->where('user_id', '!=', $uid)->orderByDesc('started_at')->orderByDesc('id')
            ->limit(self::LIVE_LIMIT)->get($cols);
        $rows = $own->concat($others)->take(self::LIVE_LIMIT);
        if ($rows->isEmpty()) {
            return [];
        }
        // The room's own door decides. A door that cannot be asked keeps the room out.
        $mayRead = function (string $room) use ($user): bool {
            try {
                return app(Broadcasts::class)->mayRead($user, $room);
            } catch (\Throwable) {
                return false;
            }
        };
        $mayEnter = [];
        $kept = [];
        foreach ($rows as $b) {
            $mine = (string) $b->user_id === $uid;
            $room = (string) ($b->room ?? '');
            if (! $mine) {
                if ($room === '') {
                    continue;
                }
                $mayEnter[$room] ??= $mayRead($room);
                if (! $mayEnter[$room]) {
                    continue;
                }
            }
            $kept[] = [$b, $mine];
        }
        $ids = array_values(array_unique(array_map(fn ($k) => (string) $k[0]->user_id, $kept)));
        $names = [];
        if ($ids !== []) {
            foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'name', 'display_name']) as $u) {
                $names[(string) $u->id] = (string) ($u->display_name ?: $u->name);
            }
        }

        return array_map(fn ($k) => [
            'id' => (string) $k[0]->id,
            'title' => (string) $k[0]->title,
            'by' => $names[(string) $k[0]->user_id] ?? '',
            'framing' => (string) $k[0]->framing === 'portrait' ? 'portrait' : 'landscape',
            'mine' => $k[1],
            'started_at' => $k[0]->started_at !== null ? (string) $k[0]->started_at : null,
            // Lane qr-short-links (W-0698): the watch address uses the short code when the row has one.
            'watch_url' => $k[0]->on_node ? \App\Support\ShortLinks::path('broadcast', (string) $k[0]->id, $k[0]->short_code ?? null) : null,
        ], $kept);
    }
}
