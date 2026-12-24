<?php

namespace App\Services\Node;

use App\Http\Controllers\SetupController;
use App\Jobs\Node\KeepMapFilesJob;
use App\Models\FederationPeer;
use App\Services\Federation\BaselineFiles;
use App\Services\Satellite\NodeKind;
use App\Services\Setup\Steps\S3_4;
use App\Services\Setup\Steps\S4_1;
use App\Support\RunsInFlight;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0793 - a box gets the map data and communities files it lacks, in the background, from any box
 * that has them. No page waits for it: the scheduler looks every five minutes (tick), and the work
 * runs on the queue.
 *
 * Operator ruling: every installer holds the map data and the communities of Earth. A light install
 * may leave them out, and then takes them from any public node.
 *
 * What it brings
 *   - a box with no map, whose installer said it holds the data: the files. They are loaded when
 *     the first setup is finished. During the first setup the owner's own answer loads them.
 *   - a box that holds only some files of its list, or one the check found damaged: the rest.
 *   - a box whose map came another way: the files, only when the owner chose to keep them.
 *
 * Where they come from, in this order
 *   1. a node this box trusts and is linked to (signed answers, BaselineFiles::listing)
 *   2. the address set on the page or in the settings file
 *   3. the public nodes this software starts from (config cga.federation_bootstrap_urls)
 *   4. a node a linked node named, and any other public node this box knows. No trust is needed for
 *      these, because their list must have the sha256 this box already trusts from 1, 2 or 3, from
 *      its own list, or from the pin. Every file is checked against that list.
 *
 * A source that fails waits ten minutes, then twice as long each time, up to a day, and the next one
 * gets its turn. The bytes already here stay, also when another source goes on with them. After the
 * owner stopped a run, nothing starts by itself until the owner asks again.
 */
class MapFilesKeeper
{
    /** The most other public nodes asked in one look. */
    private const MAX_OTHERS = 12;

    /** Answers of the first setup that say how the owner brings the data. Nothing starts beside them. */
    private const OWN_WAY = ['copy', 'restore', 'build', 'later'];

    /** A disk that was too full is looked at again after this many seconds. */
    private const SPACE_WAIT = 21600;

    /** The address the newest run of this class was started from, after its list was checked. */
    private const STARTED_FROM = 'map-files-keeper:started-from';

    /** Errors of a run that another source can mend. */
    private const SOURCE_ERRORS = ['unreachable', 'page_refused', 'page_invalid', 'bad_checksum', 'list_failed', 'bundle_failed', 'bundle_changed', 'not_trusted', 'manifest_missing', 'step_failed'];

    public function __construct(private readonly BaselineFetch $fetch, private readonly MapSources $sources) {}

    /**
     * The look of the scheduler: a few small reads, and at most one job. Returns what it found,
     * the same words the page shows (why()).
     */
    public function tick(): string
    {
        $why = $this->why();
        if ($why === 'files' || $why === 'load') {
            KeepMapFilesJob::dispatch();
        }
        // The files changed while they are offered: the check runs again, and then they are offered again.
        $share = app(MapBundleShare::class);
        if (MapBundleSettings::shares() && $this->fetch->running() === null && $share->published() === null
            && ! in_array(MapBundleSettings::row()->publish_state, ['queued', 'running', 'failed'], true)) {
            $share->check();
        }

        return $why;
    }

    /**
     * Why the box brings files now, or why it does not:
     *   files, load   it brings the files, or loads the ones that are here
     *   running       a run goes now
     *   whole         nothing is missing
     *   off           the owner, or the installer, did not ask for it
     *   stopped       the owner stopped the last run
     *   satellite     the main box holds the data
     *   chosen        the owner brings the data another way, or later
     *   raw           the raw map sources are here, and this box builds its map from them
     *   no_space      the disk is too full
     *   load_failed   the files are here and their load failed; the owner looks at it
     */
    public function why(): string
    {
        if (! BaselineFetch::available() || ! MapBundleSettings::available()) {
            return 'off';
        }
        if ($this->fetch->running() !== null) {
            return 'running';
        }
        if (NodeKind::isSatellite()) {
            return 'satellite';
        }
        $need = $this->need();
        if ($need === null) {
            return 'whole';
        }
        // The owner asked for the files (getNow): the box goes on until they are here, from every source it knows.
        $asked = MapBundleSettings::row()->auto_since ?? null;
        if (! MapBundleSettings::auto() && $asked === null) {
            return 'off';
        }
        $last = DB::table(BaselineFetch::TABLE)->orderByDesc('created_at')->first();
        if ($last !== null && $last->state === BaselineFetch::FAILED) {
            $ended = strtotime((string) ($last->finished_at ?? $last->updated_at));
            if ($last->error === 'stopped' && $ended >= strtotime((string) ($asked ?? '1970-01-01'))) {
                return 'stopped';
            }
            if ($last->error === 'no_space' && now()->getTimestamp() - $ended < self::SPACE_WAIT) {
                return 'no_space';
            }
            if ($need === 'load' && ! in_array($last->error, ['stopped', 'no_space', ...self::SOURCE_ERRORS], true)) {
                return 'load_failed';
            }
        }
        if (! $this->sources->loaded()) {
            // A copy or a build that runs writes the same tables. An answer of the first setup is a
            // plan only, so a later request of the owner goes before it.
            if (app(MapSourceCopy::class)->open() !== null || ($asked === null && in_array($this->answer(), self::OWN_WAY, true))) {
                return 'chosen';
            }
            if ($this->building() || ($asked === null && $this->sources->here()['state'] === 'files')) {
                return 'raw';
            }
        }

        return $need;
    }

    /** What is missing: `files`, `load` (the files are here and the map is not), or null. */
    public function need(): ?string
    {
        $files = app(BaselineFiles::class);
        $loaded = $this->sources->loaded();
        if ($files->summary() !== null && MapBundleSettings::damaged() === null) {
            return $loaded || ! $this->mayLoad() ? null : 'load';
        }
        // A list with no complete set of files beside it: this box held them, and lost some.
        $partly = $files->manifest() !== null;

        return ! $loaded || $partly || MapBundleSettings::keepsFiles() ? 'files' : null;
    }

    /**
     * One look on the queue: picks a source and starts the run, or starts the load.
     *
     * @return string|null why nothing started
     */
    public function look(): ?string
    {
        $why = $this->why();
        if (! in_array($why, ['files', 'load'], true)) {
            return $why;
        }
        if ($why === 'files') {
            $this->noteFailure();
        }
        $reason = $why === 'load' ? $this->load() : $this->bring($this->sources->loaded() || ! $this->mayLoad());
        MapBundleSettings::save(['look_result' => $reason, 'look_at' => now()]);

        return $reason;
    }

    /**
     * The owner asks now, on the page, in the guide or by voice. The search runs on the queue, so
     * nobody waits for another box. It asks every source, also one that waits after a failure, and
     * it takes back an earlier stop. The box then goes on by itself until the files are here.
     *
     * @return string|null why nothing starts, or null
     */
    public function ask(bool $owner): ?string
    {
        if (! $owner) {
            return 'not_operator';
        }
        if (! BaselineFetch::available() || ! MapBundleSettings::available()) {
            return 'not_ready';
        }
        if ($this->fetch->running() !== null) {
            return 'busy';
        }
        if (NodeKind::isSatellite()) {
            return 'satellite';
        }
        if (! $this->sources->loaded() && (app(MapSourceCopy::class)->open() !== null || $this->building())) {
            return 'chosen';
        }
        $need = $this->need();
        // A map that came another way: the owner asked for the files, so the box keeps them from now on.
        $keep = $need === null && app(BaselineFiles::class)->summary() === null;
        if ($need === null && ! $keep) {
            return 'already_here';
        }
        MapBundleSettings::save(['auto_since' => now(), 'sources' => null, 'look_result' => null, 'look_at' => null] + ($keep ? ['keep_files' => true] : []));
        KeepMapFilesJob::dispatch();

        return null;
    }

    /**
     * True when this box may take the files from this address without a link: the public nodes of
     * the software, and every node this box knows by a public https address.
     */
    public function knows(string $url): bool
    {
        // The address the newest run started from, after its list was checked. A node that a
        // linked node named is in no list of this box, so its run ended at the first step.
        if (Cache::get(self::STARTED_FROM) === $url) {
            return true;
        }
        foreach ([...$this->frontDoors(), ...$this->others([])] as $source) {
            if ($source['url'] === $url) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything the page, the guide and the assistant say about the map data files of this box.
     *
     * @return array<string, mixed>
     */
    public function state(bool $owner): array
    {
        $files = app(BaselineFiles::class);
        $held = $files->summary();
        $row = MapBundleSettings::row();
        $share = app(MapBundleShare::class);
        $url = BaselineBundle::url();
        $published = $share->published();
        $found = $owner && $held === null && $url !== null ? rescue(fn () => app(BaselineBundle::class)->describe(), null, false) : null;

        return [
            'ready' => MapBundleSettings::available() && BaselineFetch::available(),
            'can' => $owner,
            'loaded' => $this->sources->loaded(),
            'installed' => MapBundleSettings::installed(),
            'held' => $held === null ? null : ['files' => $held['files'], 'bytes' => $held['bytes']],
            'damaged' => MapBundleSettings::damaged(),
            'why' => $this->why(),
            'asked' => ($row->auto_since ?? null) !== null,
            'look' => ($row->look_at ?? null) === null ? null : ['result' => $row->look_result, 'at' => \Illuminate\Support\Carbon::parse($row->look_at)->toIso8601String()],
            'fetch' => $this->fetch->state(),
            'share' => [
                'on' => MapBundleSettings::shares(),
                'open' => $share->open(),
                'address' => $share->address(),
                'published' => $published === null ? null : ['files' => $published['files'], 'bytes' => $published['bytes'], 'at' => $published['published_at']],
                'check' => ['state' => $row->publish_state ?? null, 'done' => (int) ($row->publish_done ?? 0), 'total' => (int) ($row->publish_total ?? 0),
                    'error' => $row->publish_error ?? null, 'file' => $row->publish_file ?? null],
                'rate_bytes' => (int) config('cga.baseline.public_rate_bytes'),
            ],
            // The address and the choices are the owner's. Other people read the state only.
            'choices' => $owner ? [
                'url' => $row->bundle_url ?? '', 'file_url' => MapBundleSettings::savedUrl() === null ? $url : null,
                'sha256' => $row->manifest_sha256 ?? '',
                'auto' => MapBundleSettings::auto(), 'keep_files' => MapBundleSettings::keepsFiles(),
                'found' => $found === null ? null : ['files' => $found['files'], 'bytes' => $found['bytes']],
            ] : null,
        ];
    }

    /** The state in one or two plain sentences, for the guide and the spoken answer. */
    public function words(): string
    {
        $held = app(BaselineFiles::class)->summary();
        $gb = fn (int $bytes): string => \App\Support\ReaderLanguage::number($bytes / 1073741824, 1);
        $lines = [];
        $lines[] = $this->sources->loaded() ? __('This box holds the map and the communities of Earth.') : __('This box does not hold the map and the communities of Earth yet.');
        $run = $this->fetch->running();
        if ($run !== null) {
            $lines[] = in_array($run['state'], [BaselineFetch::FETCHED, BaselineFetch::LOADING], true)
                ? __('The files are here. The box takes them in now.')
                : __('The files arrive now: :done of :total GB.', ['done' => $gb($run['bytes_done']), 'total' => $gb($run['bytes_total'])]);
        } elseif ($held !== null) {
            $lines[] = __('It keeps the files for other boxes: :gb GB.', ['gb' => $gb($held['bytes'])]);
        }
        $lines[] = app(MapBundleShare::class)->open() ? __('Any box may download them here.') : __('Other boxes cannot download them here without a link.');

        return implode(' ', $lines);
    }

    /** A reason nothing started, as a sentence. Null when something started. */
    public static function refusal(?string $reason): ?string
    {
        return match ($reason) {
            null => null,
            'not_operator' => __('Only the owner of this box can change this.'),
            'busy' => __('The files are already on their way.'),
            'already_here' => __('This box already holds these files.'),
            'satellite' => __('This is a satellite box. Its main box holds the map data.'),
            'chosen' => __('Another way of getting the map data runs now. Wait for it to finish, or stop it first.'),
            'no_space' => __('This box does not have enough free disk space for these files.'),
            'no_earth' => __('This box has no address row for Earth yet. Apply the database updates, then try again.'),
            'no_files' => __('This box holds no complete files, so there is nothing to offer yet.'),
            'not_ready' => __('This box needs a database update first.'),
            default => __('No box that holds the files answered. This box tries again by itself.'),
        };
    }

    // ── inside ──────────────────────────────────────────────────────────────────────────────

    /** Starts the load of the files that are here. The first two steps of the map setup are recorded first, as the setup does. */
    private function load(): ?string
    {
        if (! $this->foundation()) {
            return 'no_earth';
        }
        $result = $this->fetch->start(null, '');

        return $result['ok'] ? null : (string) $result['reason'];
    }

    /** Finds a source that answers, and starts the run from it. */
    private function bring(bool $filesOnly): ?string
    {
        if (! $filesOnly && ! $this->foundation()) {
            return 'no_earth';
        }
        $held = app(BaselineFiles::class)->manifest();
        $pin = BaselineBundle::pin();
        // A box whose map is loaded needs exactly the files of its own list. An empty box takes any trusted list.
        $trusted = ($this->sources->loaded() ? $held['sha256'] ?? null : null) ?? $pin;
        $bundle = app(BaselineBundle::class);
        $linked = $this->sources->linkedToBox();
        $reason = 'no_source';

        foreach ($linked as $node) {
            if ($node['state'] === 'silent' || ! ($node['baseline_files'] ?? false)) {
                continue;
            }
            $trusted ??= $node['manifest_sha256'];
            if ($trusted !== null && $node['manifest_sha256'] !== $trusted) {
                continue;
            }
            $key = 'node:'.$node['server_id'];
            if (MapBundleSettings::waiting($key)) {
                $reason = 'waiting';

                continue;
            }
            $result = $this->fetch->start(null, $node['server_id'], true, null, null, $filesOnly);
            if ($result['ok']) {
                return null;
            }
            $reason = (string) $result['reason'];
            if (in_array($reason, ['no_space', 'busy', 'already_here'], true)) {
                return $reason;
            }
            MapBundleSettings::failed($key);
        }

        $own = BaselineBundle::url();
        $doors = $own === null ? [] : [['url' => $own, 'pinned' => true]];
        $seen = [];
        foreach ([...$doors, ...$this->frontDoors(), ...$this->others($linked)] as $source) {
            $key = 'address:'.$source['url'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (MapBundleSettings::waiting($key)) {
                $reason = $reason === 'no_source' ? 'waiting' : $reason;

                continue;
            }
            // Any box can hold a public address. Without a sha256 from a source this box trusts,
            // only the set address and the nodes of this software are asked.
            $expect = $trusted ?? $source['sha256'] ?? null;
            if ($expect === null && ! ($source['pinned'] ?? false)) {
                continue;
            }
            $found = $bundle->describe($source['url'], $expect, true);
            if ($found === null) {
                MapBundleSettings::failed($key);

                continue;
            }
            $trusted ??= $found['manifest_sha256'];
            Cache::forever(self::STARTED_FROM, $source['url']);
            $result = $this->fetch->start(null, '', true, $source['url'], $found['manifest_sha256'], $filesOnly);
            if ($result['ok']) {
                return null;
            }
            $reason = (string) $result['reason'];
            if (in_array($reason, ['no_space', 'busy', 'already_here'], true)) {
                return $reason;
            }
            MapBundleSettings::failed($key);
        }

        return $reason;
    }

    /** The run that ended last with a fault of its source: that source waits its turn. */
    private function noteFailure(): void
    {
        $last = DB::table(BaselineFetch::TABLE)->orderByDesc('created_at')->first();
        if ($last === null || $last->state !== BaselineFetch::FAILED || ! in_array($last->error, self::SOURCE_ERRORS, true)) {
            return;
        }
        $url = $last->source_url ?? null;
        if ($url !== null || $last->server_id !== null) {
            MapBundleSettings::failed($url !== null ? 'address:'.$url : 'node:'.strtolower((string) $last->server_id), (string) $last->id);
        }
    }

    /** @return list<array{url: string, pinned: bool}> the public nodes this software starts from, without this box itself */
    private function frontDoors(): array
    {
        $out = [];
        foreach ((array) config('cga.federation_bootstrap_urls', []) as $url) {
            $address = $this->publicAddress((string) $url);
            if ($address !== null) {
                $out[] = ['url' => $address, 'pinned' => true];
            }
        }

        return $out;
    }

    /**
     * Every other public node this box can name: the ones a linked node said hold the files, then
     * the known nodes with a public https address.
     *
     * @param  list<array<string, mixed>>  $linked
     * @return list<array{url: string, sha256: string|null}>
     */
    private function others(array $linked): array
    {
        $out = [];
        foreach ($linked as $node) {
            foreach ($node['serve_from'] ?? [] as $holder) {
                // The naming node signed its answer, so the sha256 in it is one this box trusts.
                $address = ($holder['public_bundle'] ?? false) ? $this->publicAddress($holder['url']) : null;
                if ($address !== null) {
                    $out[$address] = ['url' => $address, 'sha256' => $holder['manifest_sha256'] ?? null];
                }
            }
        }
        try {
            $known = FederationPeer::query()->whereNotNull('url')->orderByDesc('last_heartbeat_at')->limit(self::MAX_OTHERS)->pluck('url');
        } catch (\Throwable) {
            $known = [];
        }
        foreach ($known as $url) {
            $address = $this->publicAddress((string) $url);
            if ($address !== null) {
                $out[$address] ??= ['url' => $address, 'sha256' => null];
            }
        }

        return array_slice(array_values($out), 0, self::MAX_OTHERS);
    }

    /** The map bundle address of a node, when the node has a public https address and is not this box. */
    private function publicAddress(string $node): ?string
    {
        $url = BaselineBundle::cleanUrl($node);
        if ($url === null || ! SelfAddress::isPublic($url) || SelfAddress::isThisMachine($url)
            || strtolower($url) === strtolower(rtrim((string) SelfAddress::url(), '/'))) {
            return null;
        }

        return $url.MapBundleShare::PATH;
    }

    /** May a load start by itself? After the first setup, on a box that does not read its communities from another box. */
    private function mayLoad(): bool
    {
        try {
            $done = DB::table('instance_settings')->whereNull('deleted_at')->whereNotNull('setup_completed_at')->exists();
        } catch (\Throwable) {
            return false;
        }

        return $done && (S3_4::answers()['community_tools'] ?? null) !== FirstRun::COMMUNITY_LINKED;
    }

    private function answer(): ?string
    {
        $answer = S3_4::answers()['community_data'] ?? null;

        return is_array($answer) && is_string($answer['choice'] ?? null) ? $answer['choice'] : null;
    }

    /** True while this box builds its map from the raw sources. */
    private function building(): bool
    {
        try {
            return Schema::hasTable('geodata_runs') && RunsInFlight::active('geodata');
        } catch (\Throwable) {
            return false;
        }
    }

    private function foundation(): bool
    {
        return S4_1::foundationCanBeRecorded() && app(SetupController::class)->recordSilentFoundation()['ok'];
    }
}
