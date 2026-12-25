<?php

namespace App\Services\Media\Details;

use App\Jobs\Media\LookUpMediaDetailsJob;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Music\MusicLibrary;
use App\Services\Music\TagReader;
use App\Services\Sharing\Audience;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane media-details (W-0727): the details store of a person's media library and the run that
 * fills it.
 *
 * The run has two parts, each made of small steps that are committed one at a time:
 *   finding  reads a bounded part of the media folder per step and notes the items: a film file,
 *            the folder of a show, the folder of an album. A new item is "pending".
 *   looking  looks up ONE pending item per step at the online catalogue, stores the details and
 *            downloads the art into the owner's folder beside the item. A small delay follows
 *            each call. When the catalogue asks the node to wait, the run waits and goes on later.
 * A kill costs one step. Start goes on from the last committed step.
 *
 * With no key for the catalogue nothing is called, and the library works as before.
 *
 * There are two catalogues. Films and shows come from the film catalogue with the owner's own
 * key. Albums and their artists come from a music catalogue that needs no key; the owner turns
 * it on, on the details page, because it sends the names of their albums. Each item is looked up
 * at the catalogue that knows its kind and is ready for this owner. A kind with no ready
 * catalogue is left alone.
 *
 * Who reads the details: the owner. The details of an album also reach the people the owner
 * opened their music to (the audience class "music"). Nobody else.
 */
class MediaDetails
{
    public const KINDS = ['film', 'show', 'album'];

    private const TABLE = 'media_details';

    private const RUNS = 'media_detail_runs';

    /** The states of a run that is going on. */
    private const ACTIVE = ['finding', 'looking', 'waiting'];

    /** How deep below the media folder the finding part looks. */
    private const DEPTH = 8;

    /** The most names one folder listing gives a step. */
    private const DIR_NAMES = 20000;

    /** How many times one item is tried before it is marked as failed. */
    private const TRIES = 3;

    /** The mark of an item that has its details but whose picture did not arrive. */
    private const NO_PICTURE = 'The picture did not arrive.';

    /** Seconds before a picture that did not arrive is asked for again. */
    private const PICTURE_WAIT = 10;

    /** The most items one page of the list gives. */
    private const PAGE = 60;

    public function __construct(
        private readonly PersonalMediaFolder $folder,
        private readonly Audience $audience,
        private readonly TagReader $tags,
    ) {}

    /** False on a node before its database update. Every read then answers empty. */
    public function ready(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasTable(self::RUNS);
    }

    /** The first catalogue: the one the key sentence names. A test binds another one to the interface. */
    public function provider(): DetailsProvider
    {
        return $this->providers()[0];
    }

    /**
     * Every catalogue of this node, in order. A catalogue bound to the interface (a test) stands
     * alone in place of the built-in ones.
     *
     * @return list<DetailsProvider>
     */
    public function providers(): array
    {
        return app()->bound(DetailsProvider::class) ? [app(DetailsProvider::class)] : [app(TmdbProvider::class), app(MusicBrainzProvider::class)];
    }

    /** The catalogue that knows this kind and is ready for this owner (a key, or turned on), or null. */
    public function providerFor(string $userId, string $kind): ?DetailsProvider
    {
        foreach ($this->providers() as $p) {
            if (in_array($kind, $p->kinds(), true) && $p->hasKey($userId)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * The kinds that can be looked up for this owner now.
     *
     * @return list<string>
     */
    public function readyKinds(string $userId): array
    {
        $kinds = [];
        foreach ($this->providers() as $p) {
            if ($p->hasKey($userId)) {
                $kinds = [...$kinds, ...$p->kinds()];
            }
        }

        return array_values(array_unique($kinds));
    }

    /** False on a node before the database update that added the artist facts. They are then not kept. */
    private function keepsArtistInfo(): bool
    {
        return Schema::hasColumn(self::TABLE, 'artist_info');
    }

    /** Turns a source with no key on or off for this person. Returns null when done, else why not. */
    public function setSource(string $userId, string $id, bool $on): ?string
    {
        if (! in_array($id, DetailSources::IDS, true)) {
            return __('That source is not known.');
        }

        return app(DetailSources::class)->set($userId, $id, $on) ? null : __('Details are not set up on this box yet.');
    }

    /** Milliseconds between two catalogue calls. MEDIA_DETAILS_DELAY_MS sets it. */
    public static function delayMs(): int
    {
        return max(0, (int) config('media_details.delay_ms', 500));
    }

    /** The folder entries one finding step reads. It follows the memory the worker may use, like the music scan. */
    public static function chunkSize(): int
    {
        $set = (int) config('media_details.chunk', 0);

        return $set > 0 ? $set : MusicLibrary::chunkSize();
    }

    /**
     * The largest picture that is stored. It follows the memory the worker may use, so a small box
     * never holds a large picture. MEDIA_DETAILS_ART_MAX_BYTES sets it by hand.
     */
    public static function artMaxBytes(): int
    {
        $set = (int) config('media_details.art_max_bytes', 0);
        if ($set > 0) {
            return $set;
        }
        $limit = (string) ini_get('memory_limit');
        $mb = match (true) {
            $limit === '' || $limit === '-1' => 1024,
            str_ends_with(strtoupper($limit), 'G') => (int) $limit * 1024,
            str_ends_with(strtoupper($limit), 'M') => (int) $limit,
            str_ends_with(strtoupper($limit), 'K') => intdiv((int) $limit, 1024),
            default => intdiv((int) $limit, 1048576),
        };

        return max(1, min(16, intdiv(max(1, $mb), 16))) * 1048576;
    }

    /** The sentence the page and the run give when the owner has no key and no source turned on. */
    public function needKey(?string $kind = null): string
    {
        if ($kind === 'album' && ! app()->bound(DetailsProvider::class)) {
            return __('Album details are off. Turn on the album source on the details page.');
        }

        return __('Details need a key. Add your own key for :name under Connected services.', ['name' => $this->provider()->name()]);
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * Where the run of this person stands, with real counts and times only. The time left is null
     * until one lookup has finished, because before that there is nothing to measure.
     *
     * @return array<string, mixed>
     */
    public function progress(string $userId): array
    {
        $p = $this->provider();
        $kinds = $this->readyKinds($userId);
        $sources = [];
        foreach ($this->providers() as $one) {
            $sources[] = [
                'id' => $one->id(), 'name' => $one->name(), 'kinds' => $one->kinds(), 'on' => $one->hasKey($userId),
                // A source with no key is turned on and off on the details page. The other kind needs the owner's key.
                'switch' => in_array($one->id(), DetailSources::IDS, true), 'attribution' => $one->attribution(),
            ];
        }
        $out = [
            'state' => 'none', 'found' => 0, 'looked' => 0, 'left' => 0, 'elapsed' => null, 'seconds_left' => null,
            'resume_at' => null, 'message' => null, 'counts' => [],
            // "key": the first catalogue has the owner's key. "ready": at least one catalogue can be asked now.
            'key' => $p->hasKey($userId), 'ready' => $kinds !== [], 'kinds' => $kinds, 'sources' => $sources,
            'folder' => $this->folder->root($userId) !== null,
            'provider' => ['id' => $p->id(), 'name' => $p->name(), 'kinds' => $p->kinds(), 'attribution' => $p->attribution()],
        ];
        if (! $this->ready()) {
            return $out;
        }
        $out['counts'] = DB::table(self::TABLE)->where('user_id', $userId)->selectRaw('state, count(*) as n')->groupBy('state')
            ->pluck('n', 'state')->map(fn ($n) => (int) $n)->all();
        $out['left'] = $kinds === [] ? 0 : DB::table(self::TABLE)->where('user_id', $userId)->where('state', 'pending')->whereIn('kind', $kinds)->count();
        $run = DB::table(self::RUNS)->where('user_id', $userId)->first();
        if ($run === null) {
            return $out;
        }
        $looked = (int) $run->looked;
        $out['state'] = (string) $run->state;
        $out['found'] = (int) $run->found;
        $out['looked'] = $looked;
        $out['message'] = $run->message !== null ? (string) $run->message : null;
        $out['resume_at'] = $run->resume_at !== null ? Carbon::parse($run->resume_at)->toIso8601String() : null;
        if ($run->started_at !== null) {
            $end = $run->finished_at !== null ? Carbon::parse($run->finished_at) : now();
            $out['elapsed'] = max(0, $end->getTimestamp() - Carbon::parse($run->started_at)->getTimestamp());
        }
        if ($out['left'] === 0) {
            $out['seconds_left'] = 0;
        } elseif ($looked > 0) {
            $out['seconds_left'] = (int) round($out['left'] * ((int) $run->look_ms / $looked + self::delayMs()) / 1000);
        }

        return $out;
    }

    /**
     * One page of the person's own items, as the page shows them.
     *
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function items(string $userId, ?string $kind = null, int $offset = 0): array
    {
        if (! $this->ready()) {
            return ['total' => 0, 'items' => []];
        }
        $q = DB::table(self::TABLE)->where('user_id', $userId);
        if ($kind !== null && in_array($kind, self::KINDS, true)) {
            $q->where('kind', $kind);
        }
        $total = (clone $q)->count();
        $rows = $q->orderBy('kind')->orderBy('path')->offset(max(0, $offset))->limit(self::PAGE)->get()->all();

        return ['total' => $total, 'items' => array_map(fn ($r) => $this->present($r), $rows)];
    }

    /** One row by its id, or null. */
    public function row(string $id): ?object
    {
        if (! $this->ready() || ! Str::isUuid($id)) {
            return null;
        }

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /** May this person read the details of this item now? */
    public function mayRead(?string $viewerId, object $row): bool
    {
        if ($viewerId === null) {
            return false;
        }
        $owner = (string) $row->user_id;
        if ($owner === $viewerId) {
            return true;
        }

        return (string) $row->kind === 'album' && $this->audience->mayClass($viewerId, $owner, MusicLibrary::CLASS_NAME);
    }

    /** The row when this person may read it, else null. */
    public function readable(?string $viewerId, string $id): ?object
    {
        $row = $this->row($id);

        return $row !== null && $this->mayRead($viewerId, $row) ? $row : null;
    }

    /** The real path of the poster or the backdrop of an item this person may read, or null. */
    public function artFile(?string $viewerId, string $id, string $which): ?string
    {
        $row = $this->readable($viewerId, $id);
        if ($row === null || ! in_array($which, ['poster', 'backdrop'], true)) {
            return null;
        }
        $rel = $row->{$which.'_path'};
        $root = $rel === null ? null : $this->folder->root((string) $row->user_id);
        if ($root === null || is_link($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) $rel))) {
            return null;
        }
        $file = $this->folder->resolve($root, (string) $rel);

        return $file !== null && is_file($file) ? $file : null;
    }

    /** @return array<string, mixed> one item as the page shows it */
    public function present(object $r): array
    {
        $people = json_decode((string) ($r->people ?? ''), true);
        $info = json_decode((string) ($r->artist_info ?? ''), true);
        $v = $r->updated_at !== null ? '?v='.Carbon::parse($r->updated_at)->getTimestamp() : '';

        return [
            'id' => (string) $r->id,
            'kind' => (string) $r->kind,
            'path' => (string) $r->path,
            'name' => basename((string) $r->path),
            'state' => (string) $r->state,
            'query' => (string) $r->query_title,
            'query_year' => $r->query_year !== null ? (int) $r->query_year : null,
            'title' => $r->title !== null ? (string) $r->title : null,
            'year' => $r->year !== null ? (int) $r->year : null,
            'plot' => $r->plot !== null ? (string) $r->plot : null,
            'people' => is_array($people) ? array_values($people) : [],
            'artist' => $r->artist !== null ? (string) $r->artist : null,
            'artist_info' => is_array($info) && isset($info['name']) ? $info : null,
            'poster' => $r->poster_path !== null ? '/workspace/media/details/'.$r->id.'/art/poster'.$v : null,
            'backdrop' => $r->backdrop_path !== null ? '/workspace/media/details/'.$r->id.'/art/backdrop'.$v : null,
            'provider' => $r->provider !== null ? (string) $r->provider : null,
            'picked' => (string) $r->state === 'picked',
            'picture_late' => (string) ($r->error ?? '') === self::NO_PICTURE,
            'error' => $r->error !== null ? (string) $r->error : null,
        ];
    }

    // ── The run ──────────────────────────────────────────────────────────────────────────────

    /**
     * Starts the run, or goes on with a run that stopped or waits. Start always takes over: a run
     * that waits for the catalogue goes on now. Returns null when it started, else one sentence
     * that says why not. With no key nothing is called.
     */
    public function start(string $userId): ?string
    {
        if (! $this->ready()) {
            return __('Details are not set up on this box yet.');
        }
        if ($this->folder->root($userId) === null) {
            return __('Your media folder is not connected. Connect it under Connected services.');
        }
        if ($this->readyKinds($userId) === []) {
            return $this->needKey();
        }
        $now = now();
        $run = DB::table(self::RUNS)->where('user_id', $userId)->first();
        if ($run !== null && in_array((string) $run->state, [...self::ACTIVE, 'stopped'], true)) {
            $walk = json_decode((string) $run->pending, true);
            DB::table(self::RUNS)->where('user_id', $userId)->update([
                'state' => is_array($walk) && $walk !== [] ? 'finding' : 'looking',
                'resume_at' => null, 'message' => null, 'finished_at' => null, 'updated_at' => $now,
            ]);
        } else {
            // A new run tries again the items that failed before.
            DB::table(self::TABLE)->where('user_id', $userId)->where('state', 'failed')->update(['state' => 'pending', 'tries' => 0, 'updated_at' => $now]);
            DB::table(self::TABLE)->where('user_id', $userId)->whereIn('state', ['matched', 'picked'])->where('error', self::NO_PICTURE)->update(['tries' => 0]);
            $fresh = ['state' => 'finding', 'pending' => json_encode([['', 0, 0]]), 'found' => 0, 'looked' => 0, 'look_ms' => 0,
                'resume_at' => null, 'message' => null, 'started_at' => $now, 'finished_at' => null, 'updated_at' => $now];
            if ($run !== null) {
                DB::table(self::RUNS)->where('user_id', $userId)->update($fresh);
            } else {
                DB::table(self::RUNS)->insert($fresh + ['user_id' => $userId, 'created_at' => $now]);
            }
        }
        // Start takes over: a new chain gets a new mark, and a step job of an older chain (a delayed
        // job after a wait, or one queued before a stop) ends when it sees that the mark changed.
        $chain = (string) Str::uuid();
        Cache::put(self::chainKey($userId), $chain, now()->addDays(30));
        LookUpMediaDetailsJob::dispatch($userId, $chain);

        return null;
    }

    private static function chainKey(string $userId): string
    {
        return 'mdt:chain:'.$userId;
    }

    /** Is this chain of step jobs still the one Start made last? A chain with no mark, or a lost mark, goes on. */
    public function currentChain(string $userId, ?string $chain): bool
    {
        if ($chain === null) {
            return true;
        }
        $now = Cache::get(self::chainKey($userId));

        return $now === null || $now === $chain;
    }

    /** Stops the run after the step that runs now. Returns null when it stopped, else why not. */
    public function stop(string $userId): ?string
    {
        if (! $this->ready()) {
            return __('Details are not set up on this box yet.');
        }
        $n = DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)
            ->update(['state' => 'stopped', 'resume_at' => null, 'message' => __('Stopped. Start goes on from here.'), 'updated_at' => now()]);

        return $n > 0 ? null : __('No lookup is running.');
    }

    /**
     * One step of the run: one bounded part of the folder, or one item at the catalogue.
     * "more" is true while the run goes on. "wait_ms" is how long to wait before the next step.
     *
     * @return array{more: bool, wait_ms: int}
     */
    public function step(string $userId): array
    {
        $none = ['more' => false, 'wait_ms' => 0];
        if (! $this->ready()) {
            return $none;
        }
        // One step at a time per person. A second chain that meets the lock ends; the holder goes on.
        $lock = Cache::lock('mdt:step:'.$userId, 300);
        if (! $lock->get()) {
            return $none;
        }
        try {
            return $this->stepHeld($userId);
        } finally {
            $lock->release();
        }
    }

    /** @return array{more: bool, wait_ms: int} */
    private function stepHeld(string $userId): array
    {
        $none = ['more' => false, 'wait_ms' => 0];
        $run = DB::table(self::RUNS)->where('user_id', $userId)->first();
        if ($run === null || ! in_array((string) $run->state, self::ACTIVE, true)) {
            return $none;
        }
        $kinds = $this->readyKinds($userId);
        if ($kinds === []) {
            $this->halt($userId, 'stopped', $this->needKey());

            return $none;
        }
        if ((string) $run->state === 'waiting') {
            $at = $run->resume_at !== null ? Carbon::parse($run->resume_at) : now();
            $left = $at->getTimestamp() - now()->getTimestamp();
            if ($left > 0) {
                return ['more' => true, 'wait_ms' => $left * 1000];
            }
            DB::table(self::RUNS)->where('user_id', $userId)->update(['state' => 'looking', 'resume_at' => null, 'message' => null, 'updated_at' => now()]);
        }
        if ((string) $run->state === 'finding') {
            $this->findChunk($userId, $run);

            return ['more' => true, 'wait_ms' => 0];
        }

        $row = DB::table(self::TABLE)->where('user_id', $userId)->where('state', 'pending')->whereIn('kind', $kinds)
            ->orderBy('created_at')->orderBy('path')->orderBy('id')->first();
        if ($row === null && ($again = $this->pictureAgain($userId, $kinds)) !== null) {
            return $again;
        }
        if ($row === null) {
            DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)->update(['state' => 'done', 'message' => null, 'finished_at' => now(), 'updated_at' => now()]);

            return $none;
        }
        $p = $this->providerFor($userId, (string) $row->kind);
        if ($p === null) {
            return ['more' => true, 'wait_ms' => 0];
        }
        $t0 = hrtime(true);
        $out = $this->lookUp($userId, $row, $p);
        $ms = (int) ((hrtime(true) - $t0) / 1_000_000);
        if ($out['status'] === 'limited') {
            $wait = max(1, (int) ($out['retry_after'] ?? 10));
            // A stop pressed during the call stays a stop.
            DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)->update(['state' => 'waiting', 'resume_at' => now()->addSeconds($wait),
                'message' => __('The catalogue asked to wait. The lookup goes on by itself after the time shown.'), 'updated_at' => now()]);

            return ['more' => true, 'wait_ms' => $wait * 1000];
        }
        if ($out['status'] === 'no_key') {
            $this->halt($userId, 'stopped', $this->needKey((string) $row->kind));

            return $none;
        }
        if ($out['status'] === 'refused') {
            $this->halt($userId, 'stopped', __('The catalogue refused your key. Check it under Connected services, then press Start.'));

            return $none;
        }
        DB::table(self::RUNS)->where('user_id', $userId)->update([
            'looked' => (int) $run->looked + 1, 'look_ms' => (int) $run->look_ms + $ms, 'updated_at' => now(),
        ]);

        return ['more' => true, 'wait_ms' => self::delayMs()];
    }

    /**
     * After the last item: an item that has its details but not its picture is asked for once more,
     * after a pause. The picture server of a catalogue is often slow, and one late answer must not
     * leave an album with no cover. Null when no such item is left.
     *
     * @param  list<string>  $kinds
     * @return array{more: bool, wait_ms: int}|null
     */
    private function pictureAgain(string $userId, array $kinds): ?array
    {
        $row = DB::table(self::TABLE)->where('user_id', $userId)->whereIn('state', ['matched', 'picked'])->where('error', self::NO_PICTURE)
            ->where('tries', '<', self::TRIES)->whereNotNull('provider_ref')->whereIn('kind', $kinds)->orderBy('looked_at')->orderBy('id')->first();
        $p = $row !== null ? $this->providerFor($userId, (string) $row->kind) : null;
        if ($p === null) {
            return null;
        }
        $due = Carbon::parse($row->looked_at ?? $row->updated_at)->getTimestamp() + self::PICTURE_WAIT;
        $left = $due - now()->getTimestamp();
        if ($left > 0) {
            DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)->update(['state' => 'waiting', 'resume_at' => now()->addSeconds($left),
                'message' => __('A picture did not arrive. It is asked for again after the time shown.'), 'updated_at' => now()]);

            return ['more' => true, 'wait_ms' => $left * 1000];
        }
        $out = $this->apply($userId, $row, $p, (string) $row->provider_ref, (string) $row->state === 'picked', true);
        if ($out['status'] !== 'ok') {
            DB::table(self::TABLE)->where('id', $row->id)->update(['tries' => (int) $row->tries + 1, 'looked_at' => now(), 'updated_at' => now()]);
        }

        return ['more' => true, 'wait_ms' => $out['retry_after'] !== null ? max(1, (int) $out['retry_after']) * 1000 : self::delayMs()];
    }

    /** Marks a run that cannot go on, so the page does not show it as running. */
    public function halt(string $userId, string $state, string $why): void
    {
        if ($this->ready()) {
            DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)
                ->update(['state' => $state, 'resume_at' => null, 'message' => mb_substr($why, 0, 250), 'updated_at' => now()]);
        }
    }

    /** Reads one bounded part of the folder and notes the items in it. The place in the folder is committed with the step. */
    private function findChunk(string $userId, object $run): void
    {
        $root = $this->folder->root($userId);
        if ($root === null) {
            $this->halt($userId, 'failed', __('The media folder is not connected.'));

            return;
        }
        $pending = json_decode((string) $run->pending, true);
        $pending = is_array($pending) ? $pending : [];
        $budget = self::chunkSize();
        $looked = 0;
        $found = 0;
        $albums = [];
        while ($pending !== [] && $looked < $budget) {
            [$rel, $depth, $offset] = array_pad((array) $pending[0], 3, 0);
            $rel = (string) $rel;
            $dir = $rel === '' ? $root : $this->folder->resolve($root, $rel);
            $names = $dir !== null && is_dir($dir) ? (@scandir($dir) ?: []) : [];
            $names = array_slice($names, 0, self::DIR_NAMES);
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);
            $i = (int) $offset;
            for (; $i < count($names) && $looked < $budget; $i++) {
                $name = (string) $names[$i];
                $looked++;
                if ($name === '' || $name[0] === '.' || ! mb_check_encoding($name, 'UTF-8') || strlen($rel.'/'.$name) > 1000) {
                    continue;
                }
                $full = $dir.DIRECTORY_SEPARATOR.$name;
                if (is_link($full)) {
                    continue;
                }
                $child = ltrim($rel.'/'.$name, '/');
                if (is_dir($full)) {
                    if ((int) $depth < self::DEPTH) {
                        $pending[] = [$child, (int) $depth + 1, 0];
                    }

                    continue;
                }
                $kind = PersonalMediaFolder::kind($name);
                if ($kind === 'video') {
                    $found += $this->noteVideo($userId, $root, $child) ? 1 : 0;
                } elseif ($kind === 'audio' && $rel !== '' && ! isset($albums[$rel])) {
                    $albums[$rel] = $full;
                }
            }
            if ($i >= count($names)) {
                array_shift($pending);
            } else {
                $pending[0] = [$rel, (int) $depth, $i];
            }
        }
        foreach ($albums as $rel => $file) {
            $found += $this->noteAlbum($userId, $root, (string) $rel, $file) ? 1 : 0;
        }
        DB::table(self::RUNS)->where('user_id', $userId)->update(['pending' => json_encode($pending), 'found' => (int) $run->found + $found, 'updated_at' => now()]);
        // A stop pressed during the step stays a stop. The place in the folder is kept either way.
        DB::table(self::RUNS)->where('user_id', $userId)->whereIn('state', self::ACTIVE)->update(['state' => $pending === [] ? 'looking' : 'finding']);
    }

    /** Notes a video file: a film, or the show its episode belongs to. Samples and trailers are left out. */
    private function noteVideo(string $userId, string $root, string $rel): bool
    {
        $base = pathinfo($rel, PATHINFO_FILENAME);
        if (preg_match('/(^|[\W_])(sample|trailer)([\W_]|$)/i', $base)) {
            return false;
        }
        $dirRel = str_contains($rel, '/') ? substr($rel, 0, (int) strrpos($rel, '/')) : '';
        if (NameCleaner::isEpisode($base)) {
            $parts = $dirRel === '' ? [] : explode('/', $dirRel);
            if ($parts !== [] && NameCleaner::isSeasonFolder((string) end($parts))) {
                array_pop($parts);
            }
            if ($parts === []) {
                // Episodes in the top folder have no show folder. They make one show per show name,
                // not one per episode file. The first episode found carries the row and its art.
                $p = NameCleaner::parse(NameCleaner::showName($base));
                $words = implode(' ', MusicLibrary::words($p['title']));
                if ($words === '') {
                    return false;
                }

                return $this->note($userId, $root, 'show', $rel, $p['title'], $p['year'], null, 'show:#top:'.$words);
            }
            $p = NameCleaner::parse((string) end($parts));

            return $this->note($userId, $root, 'show', implode('/', $parts), $p['title'], $p['year'], null);
        }
        $p = NameCleaner::parse($base);
        if ($dirRel !== '') {
            $folder = NameCleaner::parse(basename($dirRel));
            // A film in its own folder: "The Long Road (1999)/movie.mkv". The folder says more.
            if (NameCleaner::isGeneric($p['title']) || ($p['year'] === null && $folder['year'] !== null)) {
                $p = $folder;
            }
        }

        return $this->note($userId, $root, 'film', $rel, $p['title'], $p['year'], null);
    }

    /** Notes the folder of an album. The tags of one of its files give the album name and the artist. */
    private function noteAlbum(string $userId, string $root, string $rel, string $file): bool
    {
        $tags = $this->tags->read($file);
        $p = NameCleaner::parse(basename($rel));
        $title = $tags['album'] !== null && trim((string) $tags['album']) !== '' ? (string) $tags['album'] : $p['title'];
        $artist = $tags['artist'] !== null && trim((string) $tags['artist']) !== '' ? (string) $tags['artist']
            : (str_contains($rel, '/') ? basename(substr($rel, 0, (int) strrpos($rel, '/'))) : null);

        return $this->note($userId, $root, 'album', $rel, $title, $p['year'], $artist);
    }

    /** Keeps a new item as pending. An item that is known keeps its row and its state. */
    private function note(string $userId, string $root, string $kind, string $path, string $title, ?int $year, ?string $artist, ?string $keySource = null): bool
    {
        $key = hash('sha256', $keySource ?? $kind.':'.$path);
        if (DB::table(self::TABLE)->where('user_id', $userId)->where('item_key', $key)->exists()) {
            return false;
        }
        $item = (object) ['path' => $path];
        $now = now();
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'item_key' => $key, 'kind' => $kind, 'path' => $path,
            'query_title' => mb_substr(trim($title) !== '' ? $title : basename($path), 0, 200), 'query_year' => $year, 'state' => 'pending',
            'artist' => $artist !== null ? mb_substr($artist, 0, 300) : null,
            'poster_path' => $this->localArt($root, $item, 'poster'), 'poster_downloaded' => false,
            'backdrop_path' => $this->localArt($root, $item, 'backdrop'), 'backdrop_downloaded' => false,
            'tries' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return true;
    }

    // ── One lookup ───────────────────────────────────────────────────────────────────────────

    /** @return array{status: string, retry_after: ?int} */
    private function lookUp(string $userId, object $row, DetailsProvider $p): array
    {
        $year = $row->query_year !== null ? (int) $row->query_year : null;
        $s = $p instanceof ArtistAwareProvider
            ? $p->searchWithArtist($userId, (string) $row->kind, (string) $row->query_title, $year, $row->artist !== null ? (string) $row->artist : null)
            : $p->search($userId, (string) $row->kind, (string) $row->query_title, $year);
        if (in_array($s['status'], ['limited', 'no_key', 'refused'], true)) {
            return ['status' => $s['status'], 'retry_after' => $s['retry_after']];
        }
        if ($s['status'] !== 'ok') {
            return $this->failRow($row, __('The catalogue did not answer.'));
        }
        $best = self::best($s['results'], (string) $row->query_title, $row->query_year !== null ? (int) $row->query_year : null);
        if ($best === null) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['state' => 'none', 'tries' => 0, 'error' => null, 'looked_at' => now(), 'updated_at' => now()]);

            return ['status' => 'ok', 'retry_after' => null];
        }

        return $this->apply($userId, $row, $p, (string) $best['ref'], false);
    }

    /**
     * Reads the details of one result, stores the art beside the item and keeps the row. A picture
     * this node stored for an earlier match is removed first, so a new match never keeps old art.
     * A picture that did not arrive leaves a mark on the row, and the run asks for it again at its end.
     * "again" is that second ask: a details call that fails then leaves the row as it is.
     *
     * @return array{status: string, retry_after: ?int}
     */
    private function apply(string $userId, object $row, DetailsProvider $p, string $ref, bool $picked, bool $again = false): array
    {
        $d = $p->details($userId, (string) $row->kind, $ref);
        if (in_array($d['status'], ['limited', 'no_key', 'refused'], true)) {
            return ['status' => $d['status'], 'retry_after' => $d['retry_after']];
        }
        if ($d['status'] !== 'ok' || ! is_array($d['details'])) {
            return $picked || $again ? ['status' => 'failed', 'retry_after' => null] : $this->failRow($row, __('The catalogue did not give the details.'));
        }
        $details = $d['details'];
        $root = $this->folder->root($userId);
        $poster = [$row->poster_path, (bool) $row->poster_downloaded, false];
        $backdrop = [$row->backdrop_path, (bool) $row->backdrop_downloaded, false];
        if ($root !== null) {
            $poster = $this->storeArt($userId, $root, $row, 'poster', $details['poster_url'] ?? null, $p);
            $backdrop = $this->storeArt($userId, $root, $row, 'backdrop', $details['backdrop_url'] ?? null, $p);
        }
        $late = $poster[2] || $backdrop[2];
        $artist = $details['artist'] ?? null;
        $info = $details['artist_info'] ?? null;
        $more = $this->keepsArtistInfo() ? ['artist_info' => is_array($info) ? json_encode($info) : null] : [];
        DB::table(self::TABLE)->where('id', $row->id)->update($more + [
            'state' => $picked ? 'picked' : 'matched', 'provider' => $p->id(), 'provider_ref' => mb_substr($ref, 0, 64),
            'title' => mb_substr((string) ($details['title'] ?? ''), 0, 300) ?: null,
            'year' => isset($details['year']) && is_int($details['year']) ? $details['year'] : null,
            'plot' => isset($details['plot']) && is_string($details['plot']) ? mb_substr($details['plot'], 0, 4000) : null,
            'people' => json_encode(array_values(array_slice((array) ($details['people'] ?? []), 0, 20))),
            'artist' => is_string($artist) && $artist !== '' ? mb_substr($artist, 0, 300) : $row->artist,
            'poster_path' => $poster[0], 'poster_downloaded' => $poster[1],
            'backdrop_path' => $backdrop[0], 'backdrop_downloaded' => $backdrop[1],
            'tries' => $late && $again ? (int) $row->tries + 1 : 0, 'error' => $late ? self::NO_PICTURE : null, 'looked_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => 'ok', 'retry_after' => null];
    }

    /** @return array{status: string, retry_after: ?int} */
    private function failRow(object $row, string $why): array
    {
        $tries = (int) $row->tries + 1;
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'state' => $tries >= self::TRIES ? 'failed' : 'pending', 'tries' => $tries, 'error' => $why, 'looked_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => 'failed', 'retry_after' => null];
    }

    /**
     * The result that fits the name and the year best. The same name counts most, a year within
     * one counts next. On a tie the catalogue's own order decides.
     *
     * @param  list<array{ref: string, title: string, year: ?int, summary: ?string}>  $results
     * @return array{ref: string, title: string, year: ?int, summary: ?string}|null
     */
    public static function best(array $results, string $title, ?int $year): ?array
    {
        $want = implode(' ', MusicLibrary::words($title));
        $best = null;
        $bestScore = -1;
        foreach ($results as $r) {
            $same = implode(' ', MusicLibrary::words((string) $r['title'])) === $want;
            $near = $year !== null && $r['year'] !== null && abs((int) $r['year'] - $year) <= 1;
            $score = ($same ? 2 : 0) + ($near ? 1 : 0);
            if ($score > $bestScore) {
                $best = $r;
                $bestScore = $score;
            }
        }

        return $best;
    }

    // ── Art in the owner's folder ────────────────────────────────────────────────────────────

    /**
     * Where the art of an item sits: the real folder, its path inside the media folder, the names
     * that count as art already there, and the name this node writes. A film file gets
     * "<name>-poster.jpg" and "<name>-fanart.jpg" beside it. A show or album folder gets
     * "folder.jpg" and "fanart.jpg" inside it. The media page already shows these names.
     *
     * @return array{dir: string, dir_rel: string, local: list<string>, ours: string}|null
     */
    private function artPlace(string $root, object $item, string $which): ?array
    {
        $abs = $this->folder->resolve($root, (string) $item->path);
        if ($abs === null) {
            return null;
        }
        if (is_file($abs)) {
            $path = (string) $item->path;
            $dirRel = str_contains($path, '/') ? substr($path, 0, (int) strrpos($path, '/')) : '';
            $base = pathinfo($abs, PATHINFO_FILENAME);

            return $which === 'poster'
                ? ['dir' => dirname($abs), 'dir_rel' => $dirRel, 'local' => [$base.'-poster.jpg', $base.'-thumb.jpg'], 'ours' => $base.'-poster.jpg']
                : ['dir' => dirname($abs), 'dir_rel' => $dirRel, 'local' => [$base.'-fanart.jpg'], 'ours' => $base.'-fanart.jpg'];
        }
        if (! is_dir($abs)) {
            return null;
        }

        return $which === 'poster'
            ? ['dir' => $abs, 'dir_rel' => (string) $item->path, 'local' => ['folder.jpg', 'poster.jpg', 'cover.jpg'], 'ours' => 'folder.jpg']
            : ['dir' => $abs, 'dir_rel' => (string) $item->path, 'local' => ['fanart.jpg'], 'ours' => 'fanart.jpg'];
    }

    /** The art that is already beside the item, as a path inside the media folder, or null. */
    private function localArt(string $root, object $item, string $which): ?string
    {
        $place = $this->artPlace($root, $item, $which);
        foreach ($place['local'] ?? [] as $name) {
            $f = $place['dir'].DIRECTORY_SEPARATOR.$name;
            if (is_file($f) && ! is_link($f)) {
                return ltrim($place['dir_rel'].'/'.$name, '/');
            }
        }

        return null;
    }

    /**
     * Stores one picture beside the item and gives its path and whether this node wrote it. Art
     * that was there before stays and is used. A picture that is too large or is not a JPEG is
     * not stored. The third value is true when the picture server did not answer in time or was
     * busy, so the picture is worth asking for again. An address with no picture is not.
     *
     * @return array{0: ?string, 1: bool, 2: bool}
     */
    private function storeArt(string $userId, string $root, object $row, string $which, ?string $url, DetailsProvider $p): array
    {
        $col = $which.'_path';
        $mine = $which.'_downloaded';
        if ($row->{$mine} && $row->{$col} !== null) {
            $this->removeOurs($root, (string) $row->{$col});
        }
        $local = $this->localArt($root, $row, $which);
        if ($local !== null) {
            return [$local, false, false];
        }
        $place = $this->artPlace($root, $row, $which);
        if ($place === null || $url === null || $url === '') {
            return [null, false, false];
        }
        $got = $p->art($userId, $url);
        $bytes = $got['bytes'] ?? null;
        if (in_array($got['status'], ['unreachable', 'limited'], true)) {
            return [null, false, true];
        }
        if ($got['status'] !== 'ok' || ! is_string($bytes) || strlen($bytes) > self::artMaxBytes() || ! str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return [null, false, false];
        }
        $target = $place['dir'].DIRECTORY_SEPARATOR.$place['ours'];
        if (file_exists($target) || is_link($target)) {
            return [null, false, false];
        }
        // Written beside the target, then moved in one step, so a stop never leaves half a picture.
        $part = $target.'.part';
        if (@file_put_contents($part, $bytes) !== strlen($bytes) || ! @rename($part, $target)) {
            @unlink($part);

            return [null, false, false];
        }

        return [ltrim($place['dir_rel'].'/'.$place['ours'], '/'), true, false];
    }

    /** Removes a picture this node wrote. A link, or a path that leaves the folder, is left alone. */
    private function removeOurs(string $root, string $rel): void
    {
        if (is_link($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel))) {
            return;
        }
        $file = $this->folder->resolve($root, $rel);
        if ($file !== null && is_file($file)) {
            @unlink($file);
        }
    }

    // ── The wrong-match action ───────────────────────────────────────────────────────────────

    /** The person's own row, or null. */
    public function own(string $userId, string $id): ?object
    {
        $row = $this->row($id);

        return $row !== null && (string) $row->user_id === $userId ? $row : null;
    }

    /**
     * Other results for one of the person's items, for a search the person typed or for the name
     * the run used. Gives the results, or one sentence that says why there are none.
     *
     * @return list<array{ref: string, title: string, year: ?int, summary: ?string}>|string
     */
    public function candidates(string $userId, object $row, ?string $query): array|string
    {
        $p = $this->providerFor($userId, (string) $row->kind);
        if ($p === null) {
            return $this->notReady($userId, (string) $row->kind);
        }
        $q = trim((string) $query);
        $parsed = $q !== '' ? NameCleaner::parse($q) : ['title' => (string) $row->query_title, 'year' => $row->query_year !== null ? (int) $row->query_year : null];
        // A search the person typed is used as it is. The run's own search also names the artist of an album.
        $s = $q === '' && $p instanceof ArtistAwareProvider
            ? $p->searchWithArtist($userId, (string) $row->kind, $parsed['title'], $parsed['year'], $row->artist !== null ? (string) $row->artist : null)
            : $p->search($userId, (string) $row->kind, $parsed['title'], $parsed['year']);

        return $s['status'] === 'ok' ? $s['results'] : $this->said($s['status'], $s['retry_after']);
    }

    /** Why an item of this kind cannot be looked up now: no catalogue knows the kind, or the one that does is not ready. */
    private function notReady(string $userId, string $kind): string
    {
        foreach ($this->providers() as $p) {
            if (in_array($kind, $p->kinds(), true)) {
                return $p->id() === $this->provider()->id() ? $this->needKey() : $this->needKey($kind);
            }
        }

        return __('The catalogue has no details for this kind of item.');
    }

    /** Puts the result the person picked in place of the match. Returns null when done, else why not. */
    public function pick(string $userId, object $row, string $ref): ?string
    {
        $p = $this->providerFor($userId, (string) $row->kind);
        if ($p === null) {
            return $this->notReady($userId, (string) $row->kind);
        }
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $ref)) {
            return __('That result is not known.');
        }
        $out = $this->apply($userId, $row, $p, $ref, true);

        return $out['status'] === 'ok' ? null : $this->said($out['status'], $out['retry_after']);
    }

    /**
     * Clears the details of an item, and the pictures this node stored for it. Art that was there
     * before stays. The run does not look the item up again; the person can still pick a result.
     */
    public function clear(string $userId, object $row): void
    {
        $root = $this->folder->root($userId);
        if ($root !== null) {
            foreach (['poster', 'backdrop'] as $which) {
                if ($row->{$which.'_downloaded'} && $row->{$which.'_path'} !== null) {
                    $this->removeOurs($root, (string) $row->{$which.'_path'});
                }
            }
        }
        DB::table(self::TABLE)->where('id', $row->id)->update(($this->keepsArtistInfo() ? ['artist_info' => null] : []) + [
            'state' => 'cleared', 'provider' => null, 'provider_ref' => null, 'title' => null, 'year' => null, 'plot' => null, 'people' => null,
            'artist' => (string) $row->kind === 'album' ? $row->artist : null,
            'poster_path' => $root !== null ? $this->localArt($root, $row, 'poster') : null, 'poster_downloaded' => false,
            'backdrop_path' => $root !== null ? $this->localArt($root, $row, 'backdrop') : null, 'backdrop_downloaded' => false,
            'tries' => 0, 'error' => null, 'updated_at' => now(),
        ]);
    }

    /** One sentence for a catalogue answer that is not a success. */
    private function said(string $status, ?int $retryAfter): string
    {
        return match ($status) {
            'limited' => trans_choice('{1} The catalogue asks to wait. Try again in :value second.|[2,*] The catalogue asks to wait. Try again in :value seconds.', (int) (max(1, (int) $retryAfter)), ['value' => max(1, (int) $retryAfter)]),
            'no_key' => $this->needKey(),
            'refused' => __('The catalogue refused your key. Check it under Connected services.'),
            default => __('The catalogue did not answer. Try again later.'),
        };
    }
}
