<?php

namespace App\Services\Node;

use App\Jobs\Node\FetchBaselineJob;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Federation\BaselineFiles;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0794 - a fresh box fetches the map baseline files from a linked node, checks them, and hands
 * them to the load.
 *
 * Only the node operator starts a fetch: on the map data page, or with `php artisan baseline:fetch`.
 * The files come only from a trusted node this box is linked to. When the asked node does not hold
 * the files itself, its answer can name other nodes that do (serve_from). A named node this box is
 * linked to is fetched from. A named node this box is not linked to is never fetched from: the
 * state says to link to that node first. A relay through the box's own node is not built.
 *
 * One file is one unit of work. Within a file the fetch resumes from a byte cursor: the size of the
 * partial file on disk. A stop costs at most one page. Each finished file is checked against the
 * sha256 of the signed manifest. A wrong file is deleted and fetched again once; a second wrong
 * copy fails the run and names the file. When every file is here and checked, the files move into
 * the served folder (manifest last), the state is `fetched`, and the host step loads them
 * (BaselineLoad).
 *
 * W-0779: a fresh box with no linked box downloads the published community data bundle
 * (BaselineBundle, CGA_BASELINE_BUNDLE_URL) the same way: the checked list first, then pages with a
 * byte cursor, each file checked against the manifest. The run keeps the address (source_url).
 *
 * W-0793: MapFilesKeeper starts a run by itself for a box that must hold the files and lacks them.
 * Such a run can come from any public box: its list must then have the sha256 this box already
 * trusts. A run with files_only brings the files and loads nothing; it ends as `kept`. When the
 * box holds some files of the same list already (one is missing or damaged), those files are
 * checked and kept, and only the rest is downloaded.
 *
 * Stop is an escape hatch: it always works, whatever state the run is in.
 */
class BaselineFetch
{
    public const TABLE = 'baseline_fetches';

    public const LISTED = 'listed';

    public const FETCHING = 'fetching';

    public const FETCHED = 'fetched';

    public const LOADING = 'loading';

    public const LOADED = 'loaded';

    public const FAILED = 'failed';

    /** The files are here and checked, and nothing was asked to load them. */
    public const KEPT = 'kept';

    /** The longest and the shortest pause a busy source can ask for, in seconds. */
    private const PAUSE = [5, 120];

    /** So many pauses in a row, with no byte between them, end the run. */
    private const MAX_PAUSES = 60;

    /** The seconds to wait before the next step, when the source said it is busy. */
    public int $pause = 0;

    /** The states of a run that is still going. */
    public const RUNNING = [self::LISTED, self::FETCHING, self::FETCHED, self::LOADING];

    public const LIST_PATH = '/api/federation/baseline/list';

    public const FILE_PATH = '/api/federation/baseline/file';

    /** The lock file of the baseline folder. It sits beside the folders, so no fetch deletes it. */
    public const LOCK_FILE = 'fetch.lock';

    public function __construct(private readonly FederationClient $client) {}

    /** True when this box has the table this class writes. */
    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Starts a fetch from one linked node. `reason` names a refusal: `not_operator`, `not_ready`,
     * `busy`, `already_here`, `not_linked`, `silent`, `no_files`, `link_first`, `list_failed`
     * or `no_space`. With $queue the first step is queued; without it the caller runs the steps.
     * When the files are here already, no node is asked and $serverId may be empty: the run goes
     * to the load. This is also how a stopped or failed load starts again (loadResumable).
     *
     * @param  string|null  $url  a public address of the files, in place of a linked node
     * @param  string|null  $expect  the sha256 the list from that address must have
     * @param  bool  $filesOnly  bring the files and load nothing
     * @return array{ok: bool, reason: string|null, fetch: array<string, mixed>|null}
     */
    public function start(?User $by, string $serverId, bool $queue = true, ?string $url = null, ?string $expect = null, bool $filesOnly = false): array
    {
        if ($by !== null && ! $by->is_operator) {
            return ['ok' => false, 'reason' => 'not_operator', 'fetch' => null];
        }
        if (! self::available()) {
            return ['ok' => false, 'reason' => 'not_ready', 'fetch' => null];
        }
        // Wave V7: one writer at a time. The check for a running fetch, the staging of the list
        // and the new row happen under the lock of the baseline folder. A step of an earlier run
        // that still writes its last page (a stop and a quick start) holds the same lock, so this
        // start answers `busy` until that step ended. Two starts at the same moment make one run.
        $lock = self::writeLock();
        if ($lock === null) {
            return ['ok' => false, 'reason' => 'busy', 'fetch' => $this->running()];
        }
        try {
            [$result, $send] = $this->startLocked($by, $serverId, $url, $expect, $filesOnly);
        } finally {
            self::releaseLock($lock);
        }
        // The first step is sent after the lock is free: the step takes the same lock.
        if ($queue && $send !== null) {
            FetchBaselineJob::dispatch($send);
        }

        return $result;
    }

    /**
     * The start, with the lock of the baseline folder held.
     *
     * @return array{0: array{ok: bool, reason: string|null, fetch: array<string, mixed>|null}, 1: string|null} the answer, and the id of the run whose first step must be sent
     */
    private function startLocked(?User $by, string $serverId, ?string $url, ?string $expect, bool $filesOnly): array
    {
        $no = fn (string $reason, ?array $fetch = null): array => [['ok' => false, 'reason' => $reason, 'fetch' => $fetch], null];
        $serverId = strtolower(trim($serverId));
        $running = $this->running();
        if ($running !== null) {
            if (! $filesOnly && $running['files_only'] && ! app(MapSources::class)->loaded()) {
                $this->loadAfter();

                return [['ok' => true, 'reason' => null, 'fetch' => $this->find((string) $running['id'])], null];
            }

            return $no('busy', $running);
        }
        // A load that started and did not finish has put rows in the first tables. The box then
        // holds a country row, but its map is not whole: that load goes on.
        if (! $filesOnly && app(MapSources::class)->loaded() && ! $this->loadResumable()) {
            return $no('already_here');
        }
        $summary = app(BaselineFiles::class)->summary();
        // A file the last check found damaged is fetched again, so the box does not count as whole.
        $whole = $summary !== null && MapBundleSettings::damaged() === null;
        if ($whole && $filesOnly) {
            return $no('already_here');
        }
        if ($whole) {
            // The files are here already (a fetch finished and its load did not). No node is
            // asked: the run goes straight to the load, which resumes from its own marks.
            $last = DB::table(self::TABLE)->orderByDesc('created_at')->first();
            if (! Str::isUuid($serverId) && $last !== null && $last->server_id !== null) {
                $serverId = strtolower((string) $last->server_id);
            }
            $name = $last !== null && strtolower((string) $last->server_id) === $serverId ? $last->node_name : null;
            $id = $this->insert($by, Str::isUuid($serverId) ? $serverId : null, $name, self::FETCHED, [
                'manifest_sha256' => $summary['manifest_sha256'], 'commit' => $summary['commit'],
                'files_total' => $summary['files'], 'files_done' => $summary['files'],
                'bytes_total' => $summary['bytes'], 'bytes_done' => $summary['bytes'], 'fetched_at' => now(),
            ]);

            return [['ok' => true, 'reason' => null, 'fetch' => $this->find($id)], null];
        }
        // W-0779: no node named and a published bundle is set: the download comes from the bundle.
        if ($url !== null || (! Str::isUuid($serverId) && BaselineBundle::configured() && self::bundleReady())) {
            return $this->startFromBundle($by, $url, $expect, $filesOnly);
        }
        if (! Str::isUuid($serverId) || ! $this->isLinked($by, $serverId)) {
            return $no('not_linked');
        }

        $read = app(RemoteRead::class)->read($serverId, 'map_data');
        if (! $read['ok'] || ! is_array($read['data'])) {
            return $no('silent');
        }
        $answer = MapSources::cleanAnswer($read['data']);
        $source = null;
        if ($answer['baseline_files']) {
            $source = $serverId;
        } else {
            foreach ($answer['serve_from'] as $holder) {
                if ($holder['server_id'] !== $serverId && $this->isLinked($by, $holder['server_id'])) {
                    $source = $holder['server_id'];
                    break;
                }
            }
            if ($source === null) {
                if ($answer['serve_from'] === []) {
                    return $no('no_files');
                }
                // The asked node names nodes that hold the files. This box is linked to none of them.
                $id = $this->insert($by, $serverId, $answer['node'], self::FAILED, [
                    'error' => 'link_first',
                    'link_first' => json_encode($answer['serve_from'], JSON_UNESCAPED_SLASHES),
                    'finished_at' => now(),
                ]);

                return $no('link_first', $this->find($id));
            }
        }

        $peer = $this->trustedPeer($source);
        $listing = $peer === null ? null : $this->fetchList($peer);
        if ($listing === null) {
            $id = $this->insert($by, $source, $peer?->name, self::FAILED, ['error' => 'list_failed', 'finished_at' => now()]);

            return $no('list_failed', $this->find($id));
        }

        $this->stage($listing);
        $files = $listing['parsed']['files'];
        // The sizes come from the other node. The files still to write must fit on this disk,
        // with the reserve left free, before the first page is asked for.
        if (! $this->fits($files)) {
            $id = $this->insert($by, $source, $peer->name, self::FAILED, ['error' => 'no_space', 'finished_at' => now(),
                'manifest_sha256' => $listing['manifest_sha256'], 'files_total' => count($files),
                'bytes_total' => array_sum(array_column($files, 'bytes'))]);

            return $no('no_space', $this->find($id));
        }
        $id = $this->insert($by, $source, $peer->name, self::LISTED, [
            'manifest_sha256' => $listing['manifest_sha256'],
            'commit' => $listing['parsed']['commit'],
            'files_total' => count($files),
            'bytes_total' => array_sum(array_column($files, 'bytes')),
        ] + self::filesOnly($filesOnly));
        $this->writeProgress($id, $files);

        return [['ok' => true, 'reason' => null, 'fetch' => $this->find($id)], $id];
    }

    /** @return array<string, bool> the mark of a run that loads nothing */
    private static function filesOnly(bool $filesOnly): array
    {
        return $filesOnly && Schema::hasColumn(self::TABLE, 'files_only') ? ['files_only' => true] : [];
    }

    /**
     * A person asked for the community data while a run brings the files only: the same run loads
     * them when they are here. Nothing is downloaded twice.
     */
    public function loadAfter(): void
    {
        if (self::available() && Schema::hasColumn(self::TABLE, 'files_only') && ! app(MapSources::class)->loaded()) {
            DB::table(self::TABLE)->whereIn('state', [self::LISTED, self::FETCHING])->where('files_only', true)
                ->update(['files_only' => null, 'updated_at' => now()]);
        }
    }

    /**
     * W-0779: starts a download of the published community data bundle, with the lock of the
     * baseline folder held. The list is checked (BaselineBundle::listing) before any file page.
     *
     * @return array{0: array{ok: bool, reason: string|null, fetch: array<string, mixed>|null}, 1: string|null}
     */
    private function startFromBundle(?User $by, ?string $address, ?string $expect, bool $filesOnly): array
    {
        $url = $address ?? (string) BaselineBundle::url();
        $listing = app(BaselineBundle::class)->listing($address, $expect);
        if ($listing === null) {
            $id = $this->insert($by, null, null, self::FAILED, ['source_url' => $url, 'error' => 'bundle_failed', 'finished_at' => now()]);

            return [['ok' => false, 'reason' => 'bundle_failed', 'fetch' => $this->find($id)], null];
        }
        $this->stage($listing);
        $files = $listing['parsed']['files'];
        if (! $this->fits($files)) {
            $id = $this->insert($by, null, null, self::FAILED, ['source_url' => $url, 'error' => 'no_space', 'finished_at' => now(),
                'manifest_sha256' => $listing['manifest_sha256'], 'files_total' => count($files),
                'bytes_total' => array_sum(array_column($files, 'bytes'))]);

            return [['ok' => false, 'reason' => 'no_space', 'fetch' => $this->find($id)], null];
        }
        $id = $this->insert($by, null, null, self::LISTED, [
            'source_url' => $url,
            'manifest_sha256' => $listing['manifest_sha256'],
            'commit' => $listing['parsed']['commit'],
            'files_total' => count($files),
            'bytes_total' => array_sum(array_column($files, 'bytes')),
        ] + self::filesOnly($filesOnly));
        $this->writeProgress($id, $files);

        return [['ok' => true, 'reason' => null, 'fetch' => $this->find($id)], $id];
    }

    /** True when the table keeps the address of a bundle download (migration 2027_01_23_200000). */
    public static function bundleReady(): bool
    {
        try {
            return Schema::hasColumn(self::TABLE, 'source_url');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One bounded step: pages of the files in order, until the step time is used up. Returns true
     * when more remains and the next step should run.
     */
    public function step(string $id): bool
    {
        if (! self::available()) {
            return false;
        }
        // Wave V7: only one step writes into the baseline folder. A second step (a stop and a
        // quick start while the first step still reads a page) waits for the lock, and comes back
        // later when the lock is still held. It never appends to a file another step writes.
        $wait = config('cga.baseline.lock_wait_seconds');
        $wait = is_numeric($wait) ? max(0, (int) $wait) : min(10, max(1, (int) config('cga.baseline.step_seconds', 30)));
        $lock = self::writeLock($wait);
        if ($lock === null) {
            return in_array(DB::table(self::TABLE)->where('id', $id)->value('state'), [self::LISTED, self::FETCHING], true);
        }
        try {
            return $this->stepLocked($id);
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * Takes the lock of the baseline folder: an exclusive lock of the operating system on one file
     * (flock). The system frees it when the process ends, also when the process is killed, so no
     * lock is ever left behind and no time limit is needed. Waits at most $waitSeconds. Null when
     * another process holds the lock. On a disk that has no file locks the fetch runs as before.
     *
     * @return resource|null
     */
    public static function writeLock(int $waitSeconds = 0)
    {
        @mkdir(BaselineFiles::dir(), 0775, true);
        $handle = @fopen(BaselineFiles::dir().'/'.self::LOCK_FILE, 'c');
        if ($handle === false) {
            // The folder cannot be written. The step itself reports that as a disk problem.
            return fopen('php://memory', 'r');
        }
        $deadline = microtime(true) + $waitSeconds;
        while (true) {
            $wouldBlock = 0;
            if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return $handle;
            }
            if (! $wouldBlock) {
                // This disk has no file locks. The fetch goes on without one.
                return $handle;
            }
            if (microtime(true) >= $deadline) {
                fclose($handle);

                return null;
            }
            usleep(200000);
        }
    }

    /** @param  resource  $lock */
    public static function releaseLock($lock): void
    {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** One step, with the lock of the baseline folder held. */
    private function stepLocked(string $id): bool
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null || ! in_array($row->state, [self::LISTED, self::FETCHING], true)) {
            return false;
        }
        $this->pause = 0;
        // W-0779: a bundle download has an address and no node. The address must still be one this
        // box takes the files from: the one set, or a public box MapFilesKeeper knows.
        $bundleUrl = isset($row->source_url) && $row->source_url !== null ? (string) $row->source_url : null;
        $peer = null;
        if ($bundleUrl !== null) {
            if (BaselineBundle::url() !== $bundleUrl && ! app(MapFilesKeeper::class)->knows($bundleUrl)) {
                $this->fail($id, 'bundle_changed');

                return false;
            }
        } else {
            $peer = $this->trustedPeer((string) $row->server_id);
            if ($peer === null) {
                $this->fail($id, 'not_trusted');

                return false;
            }
        }
        $manifestText = @file_get_contents(BaselineFiles::incomingDir().'/'.BaselineFiles::MANIFEST);
        $parsed = is_string($manifestText) ? BaselineFiles::parseManifest($manifestText) : null;
        if ($parsed === null || ! hash_equals((string) $row->manifest_sha256, hash('sha256', $manifestText))) {
            $this->fail($id, 'manifest_missing');

            return false;
        }
        if ($row->state === self::LISTED) {
            $progress = $this->progress($parsed['files']);
            DB::table(self::TABLE)->where('id', $id)->where('state', self::LISTED)->update([
                'state' => self::FETCHING, 'started_at' => $row->started_at ?? now(), 'rate_started_at' => now(),
                'rate_bytes_from' => $progress['bytes_done'], 'updated_at' => now(),
            ]);
        }

        $deadline = microtime(true) + max(1, (int) config('cga.baseline.step_seconds', 30));
        $retried = json_decode((string) ($row->retried ?? '[]'), true);
        $retried = is_array($retried) ? $retried : [];
        $page = BaselineFiles::pageBytes();
        $timeout = max(5, (int) config('cga.baseline.page_timeout_seconds', 120));
        @mkdir(BaselineFiles::incomingDir(), 0775, true);
        if (! $this->fits($parsed['files'])) {
            $this->fail($id, 'no_space');

            return false;
        }

        foreach ($parsed['files'] as $file) {
            $final = BaselineFiles::incomingDir().'/'.$file['name'];
            if (is_file($final) && filesize($final) === $file['bytes']) {
                continue;
            }
            $part = $final.'.part';
            while (true) {
                clearstatcache(true, $part);
                $have = is_file($part) ? (int) filesize($part) : 0;
                if ($have > $file['bytes']) {
                    // Pages never pass the size of the list, so this is a partial file of an
                    // earlier run. It is deleted and fetched again once, like a wrong file.
                    @unlink($part);
                    $have = 0;
                    if (in_array($file['name'], $retried, true)) {
                        $this->fail($id, 'page_invalid', $file['name']);

                        return false;
                    }
                    $retried[] = $file['name'];
                    DB::table(self::TABLE)->where('id', $id)->update(['retried' => json_encode($retried), 'updated_at' => now()]);
                }
                if ($have < $file['bytes']) {
                    if (microtime(true) >= $deadline) {
                        $this->writeProgress($id, $parsed['files'], $file['name'], $have);

                        return true;
                    }
                    // A stop between two pages ends the step. The bytes on disk stay for the next run.
                    if (DB::table(self::TABLE)->where('id', $id)->value('state') !== self::FETCHING) {
                        $this->writeProgress($id, $parsed['files'], $file['name'], $have, false);

                        return false;
                    }
                    // A page is at most the asked length and never passes the size of the list.
                    $max = min($page, $file['bytes'] - $have);
                    try {
                        $response = $bundleUrl !== null
                            ? app(BaselineBundle::class)->page($file['name'], $have, $max, $timeout, $bundleUrl)
                            : $this->client->get((string) $peer->url, self::FILE_PATH, [
                                'name' => $file['name'], 'offset' => $have, 'len' => $page,
                            ], $timeout, ['stream' => true]);
                    } catch (\Throwable) {
                        $this->fail($id, 'unreachable', $file['name']);

                        return false;
                    }
                    // The source is busy (its limit for each minute). The run waits and goes on. Many
                    // pauses in a row with no byte between them end it, so another source gets a turn.
                    if (in_array($response->status(), [429, 503], true) && $this->mayPause($id, $response)) {
                        $this->writeProgress($id, $parsed['files'], $file['name'], $have);

                        return true;
                    }
                    // A bundle host answers a range (206), or the whole file from its first byte (200).
                    if (! $response->successful() || ($bundleUrl !== null && $response->status() !== 206 && ! ($response->status() === 200 && $have === 0))) {
                        $this->fail($id, 'page_refused', $file['name']);

                        return false;
                    }
                    $total = $bundleUrl !== null ? BaselineBundle::totalOf($response) : (int) $response->header('X-Baseline-Total-Bytes');
                    $chunk = self::readAtMost($response, $max + 1);
                    if ($chunk === null || $chunk === '' || strlen($chunk) > $max || $total !== $file['bytes']) {
                        $this->fail($id, 'page_invalid', $file['name']);

                        return false;
                    }
                    // The page is written only at the byte it was asked for. If the file changed
                    // while the page came in, the page is dropped and asked for again.
                    clearstatcache(true, $part);
                    if ((is_file($part) ? (int) filesize($part) : 0) !== $have) {
                        continue;
                    }
                    $fh = fopen($part, 'ab');
                    if ($fh === false) {
                        $this->fail($id, 'disk', $file['name']);

                        return false;
                    }
                    fwrite($fh, $chunk);
                    fflush($fh);
                    fclose($fh);
                    Cache::forget(self::pauseKey($id));
                    $this->writeProgress($id, $parsed['files'], $file['name'], $have + strlen($chunk));

                    continue;
                }

                // The whole file is here. It is checked against the signed manifest before it counts.
                if (hash_equals($file['sha256'], (string) hash_file('sha256', $part))) {
                    rename($part, $final);
                    break;
                }
                @unlink($part);
                if (in_array($file['name'], $retried, true)) {
                    $this->fail($id, 'bad_checksum', $file['name']);

                    return false;
                }
                $retried[] = $file['name'];
                DB::table(self::TABLE)->where('id', $id)->update(['retried' => json_encode($retried), 'updated_at' => now()]);
            }
            $this->writeProgress($id, $parsed['files']);
        }

        return $this->finishFetch($id, $parsed['files']);
    }

    private static function pauseKey(string $id): string
    {
        return 'baseline-fetch-pauses:'.$id;
    }

    /** Notes one pause a busy source asked for. False when it asked too often in a row. */
    private function mayPause(string $id, \Illuminate\Http\Client\Response $response): bool
    {
        $count = (int) Cache::get(self::pauseKey($id), 0) + 1;
        if ($count > self::MAX_PAUSES) {
            Cache::forget(self::pauseKey($id));

            return false;
        }
        Cache::put(self::pauseKey($id), $count, 86400);
        $asked = $response->header('Retry-After');
        $this->pause = max(self::PAUSE[0], min(self::PAUSE[1], ctype_digit((string) $asked) ? (int) $asked : 30));

        return true;
    }

    /**
     * Stops the run, whatever state it is in. A running run ends as failed with the reason
     * `stopped`; the files already here stay, and a new start resumes from them. A run that is
     * not running is left as it is. A host load that runs sees the stop and ends its program.
     *
     * @return array{ok: bool, reason: string|null, fetch: array<string, mixed>|null}
     */
    public function stop(?User $by): array
    {
        if ($by !== null && ! $by->is_operator) {
            return ['ok' => false, 'reason' => 'not_operator', 'fetch' => null];
        }
        if (! self::available()) {
            return ['ok' => true, 'reason' => null, 'fetch' => null];
        }
        DB::table(self::TABLE)->whereIn('state', self::RUNNING)
            ->update(['state' => self::FAILED, 'error' => 'stopped', 'finished_at' => now(), 'updated_at' => now()]);
        $latest = DB::table(self::TABLE)->orderByDesc('created_at')->first();

        return ['ok' => true, 'reason' => null, 'fetch' => $latest === null ? null : $this->shape($latest)];
    }

    /**
     * W-0779: sends the next step of a download whose worker is gone (the box restarted, or the
     * worker was killed). The queue holds the lost message for hours, so the page would say
     * "Downloading" with nothing running. A step that lives is never doubled: it writes its
     * progress after each page, and it holds the lock of the baseline folder, also while it checks
     * a long file. The download goes on from the bytes on disk. No download means one small read.
     */
    public function wake(): bool
    {
        if (! self::available()) {
            return false;
        }
        $row = DB::table(self::TABLE)->whereIn('state', [self::LISTED, self::FETCHING])->orderByDesc('created_at')->first(['id', 'updated_at']);
        if ($row === null) {
            return false;
        }
        $quiet = max(1, (int) config('cga.baseline.step_seconds', 30)) + max(5, (int) config('cga.baseline.page_timeout_seconds', 120)) + 60;
        if (now()->getTimestamp() - strtotime((string) $row->updated_at) < $quiet) {
            return false;
        }
        $lock = self::writeLock();
        if ($lock === null) {
            return false;
        }
        self::releaseLock($lock);
        // The time is written first, so the next look comes one quiet time later.
        DB::table(self::TABLE)->where('id', $row->id)->update(['updated_at' => now()]);
        FetchBaselineJob::dispatch((string) $row->id);

        return true;
    }

    /** Marks a running fetch as failed. */
    public function fail(string $id, string $reason, ?string $file = null): void
    {
        if (! self::available()) {
            return;
        }
        DB::table(self::TABLE)->where('id', $id)->whereIn('state', self::RUNNING)->update([
            'state' => self::FAILED, 'error' => mb_substr($reason, 0, 60), 'error_file' => $file === null ? null : mb_substr($file, 0, 80),
            'finished_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The state the page shows (the Downloads card reads it). `state` is absent, listed,
     * fetching, fetched, loading, loaded or failed.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $row = self::available() ? DB::table(self::TABLE)->orderByDesc('created_at')->first() : null;
        if ($row !== null) {
            // `resumable`: a stopped or failed load of the files here can start again.
            return $this->shape($row) + ['resumable' => $this->loadResumable()];
        }
        $summary = app(BaselineFiles::class)->summary();
        $state = $summary === null ? 'absent' : (app(MapSources::class)->loaded() ? self::LOADED : self::FETCHED);

        return [
            'id' => null, 'state' => $state,
            'files_total' => $summary['files'] ?? 0, 'files_done' => $summary['files'] ?? 0,
            'bytes_total' => $summary['bytes'] ?? 0, 'bytes_done' => $summary['bytes'] ?? 0,
            'started_at' => null, 'eta_seconds' => null, 'source_node' => null, 'source_url' => null, 'error' => null, 'error_file' => null,
            'link_first' => [], 'manifest_sha256' => $summary['manifest_sha256'] ?? null, 'load' => null, 'resumable' => false,
        ];
    }

    /**
     * True when a load of the files here started and did not finish: a run of this manifest was
     * claimed by the host step, no run of it is loaded, and no run goes now. A stopped or failed
     * load, or one left in `loading` and then stopped, can then start again from the files here.
     * A map that came from anywhere else never counts: no run of these files was ever claimed.
     */
    public function loadResumable(): bool
    {
        if (! self::available()) {
            return false;
        }
        $summary = app(BaselineFiles::class)->summary();
        if ($summary === null) {
            return false;
        }
        $sha = (string) $summary['manifest_sha256'];
        $last = DB::table(self::TABLE)->orderByDesc('created_at')->first();
        if ($last === null || $last->state !== self::FAILED) {
            return false;
        }
        $runs = DB::table(self::TABLE)->where('manifest_sha256', $sha);

        return (clone $runs)->whereNotNull('load_claimed_at')->exists()
            && ! (clone $runs)->where('state', self::LOADED)->exists();
    }

    /** @return array<string, mixed>|null the running fetch, or null */
    public function running(): ?array
    {
        if (! self::available()) {
            return null;
        }
        $row = DB::table(self::TABLE)->whereIn('state', self::RUNNING)->orderByDesc('created_at')->first();

        return $row === null ? null : $this->shape($row);
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (! self::available()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row === null ? null : $this->shape($row);
    }

    /**
     * True when this box may fetch from the node: a node this box trusts, and linked. A person
     * on the page must be linked to it. From the command line, any active link of this box counts.
     */
    public function isLinked(?User $by, string $serverId): bool
    {
        if ($this->trustedPeer($serverId) === null) {
            return false;
        }
        if ($by !== null) {
            foreach (app(NodeCapability::class)->linkedNodes($by) as $node) {
                if (strtolower($node['server_id']) === strtolower($serverId)) {
                    return true;
                }
            }

            return false;
        }
        try {
            return Schema::hasTable('peer_links')
                && DB::table('peer_links')->where('status', 'active')->where('peer_server_id', strtolower($serverId))->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The disk space a fetch leaves free beyond the files it still has to write. A config value
     * wins (CGA_BASELINE_FREE_RESERVE_BYTES). Otherwise one twentieth of the disk that holds the
     * baseline folder: the database is on the same disk, and the load needs room too.
     */
    public static function reserveBytes(): int
    {
        $override = config('cga.baseline.free_reserve_bytes');
        if (is_numeric($override) && (int) $override >= 0) {
            return (int) $override;
        }
        $total = @disk_total_space(self::existingDir());

        return is_float($total) || is_int($total) ? (int) ($total / 20) : 0;
    }

    // ── inside ──────────────────────────────────────────────────────────────────────────────

    /** The baseline folder, or the nearest folder above it that exists (for the disk numbers). */
    private static function existingDir(): string
    {
        $dir = BaselineFiles::incomingDir();
        while (! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return $dir;
    }

    /**
     * True when the bytes the files still need fit on the disk with the reserve left free. When
     * the free space cannot be read, the fetch is refused: the sizes come from another node.
     *
     * @param  list<array<string, mixed>>  $files
     */
    private function fits(array $files): bool
    {
        $need = array_sum(array_column($files, 'bytes')) - $this->progress($files)['bytes_done'];
        $free = @disk_free_space(self::existingDir());
        if (! is_float($free) && ! is_int($free)) {
            return false;
        }

        return $free >= max(0, $need) + self::reserveBytes();
    }

    /**
     * Reads the body of a streamed answer, at most $limit bytes. The rest is never read into
     * memory. Null when the body cannot be read.
     */
    public static function readAtMost(\Illuminate\Http\Client\Response $response, int $limit): ?string
    {
        try {
            $stream = $response->toPsrResponse()->getBody();
            $out = '';
            while (strlen($out) < $limit && ! $stream->eof()) {
                $part = $stream->read(min(1024 * 1024, $limit - strlen($out)));
                if ($part === '') {
                    break;
                }
                $out .= $part;
            }
            $stream->close();

            return $out;
        } catch (\Throwable) {
            return null;
        }
    }

    private function trustedPeer(string $serverId): ?FederationPeer
    {
        try {
            $peer = FederationPeer::query()->where('server_id', strtolower($serverId))->first();
        } catch (\Throwable) {
            return null;
        }
        if ($peer === null || ! $peer->isTrusted() || trim((string) $peer->public_key) === '' || trim((string) $peer->url) === '') {
            return null;
        }

        return $peer;
    }

    /**
     * Asks the node for its signed list and checks it: the signature with the key this box holds
     * for that node, the node id, the manifest sha256 and every manifest line.
     *
     * @return array{manifest: string, manifest_sha256: string, spec: string, parsed: array{files: list<array<string, mixed>>, commit: string|null, snapshot: string|null}}|null
     */
    private function fetchList(FederationPeer $peer): ?array
    {
        try {
            $response = $this->client->get((string) $peer->url, self::LIST_PATH, [], max(5, (int) config('cga.baseline.page_timeout_seconds', 120)));
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $envelope = $response->json();
        if (! is_array($envelope) || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)) {
            return null;
        }
        if (! InstanceIdentityService::verify((string) $peer->public_key, $envelope['payload'], $envelope['signature'])) {
            return null;
        }
        $doc = json_decode($envelope['payload'], true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== 'cga-baseline-list'
            || strtolower((string) ($doc['server_id'] ?? '')) !== strtolower((string) $peer->server_id)
            || ! is_string($doc['manifest'] ?? null) || ! is_string($doc['spec'] ?? null) || $doc['spec'] === ''
            || ! hash_equals((string) ($doc['manifest_sha256'] ?? ''), hash('sha256', $doc['manifest']))) {
            return null;
        }
        $parsed = BaselineFiles::parseManifest($doc['manifest']);
        if ($parsed === null) {
            return null;
        }
        // The load builds its commands from the spec. The spec of the other node is never used:
        // it must equal this repository's spec, and the spec written is this repository's own.
        $spec = BaselineFiles::checkSpec($doc['spec'], $parsed['files']);
        if ($spec === null) {
            return null;
        }

        return ['manifest' => $doc['manifest'], 'manifest_sha256' => $doc['manifest_sha256'], 'spec' => $spec, 'parsed' => $parsed];
    }

    /**
     * Writes the manifest and the spec into the staging folder. A staging folder of another
     * baseline is emptied first; the files of the same baseline stay, so a new start resumes.
     *
     * @param  array{manifest: string, manifest_sha256: string, spec: string}  $listing
     */
    private function stage(array $listing): void
    {
        $dir = BaselineFiles::incomingDir();
        @mkdir($dir, 0775, true);
        $old = @file_get_contents($dir.'/'.BaselineFiles::MANIFEST);
        if (is_string($old) && ! hash_equals($listing['manifest_sha256'], hash('sha256', $old))) {
            foreach (glob($dir.'/*') ?: [] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        file_put_contents($dir.'/'.BaselineFiles::SPEC, $listing['spec']);
        file_put_contents($dir.'/'.BaselineFiles::MANIFEST, $listing['manifest']);
        $this->adopt($listing);
    }

    /**
     * The box holds files of this same list already, but not all of them, or one is damaged. Each
     * file that has the size of its line is taken over as a download that is complete: a second
     * name for the same bytes, so nothing is copied. The step then checks its sha256 like every
     * other file, and a damaged one is downloaded again.
     *
     * @param  array{manifest_sha256: string, parsed: array{files: list<array<string, mixed>>}}  $listing
     */
    private function adopt(array $listing): void
    {
        $held = app(BaselineFiles::class)->manifest();
        if ($held === null || ! hash_equals($listing['manifest_sha256'], $held['sha256'])) {
            return;
        }
        foreach ($listing['parsed']['files'] as $file) {
            $from = BaselineFiles::outDir().'/'.$file['name'];
            $to = BaselineFiles::incomingDir().'/'.$file['name'];
            clearstatcache(true, $from);
            if (! is_file($to) && is_file($from) && filesize($from) === $file['bytes']) {
                // A disk without second names gives false: the file is then downloaded, and the
                // part that is here already stays.
                @unlink($to.'.held');
                if (@link($from, $to.'.held')) {
                    @unlink($to.'.part');
                    @rename($to.'.held', $to.'.part');
                }
            }
        }
    }

    /**
     * Every file is here and checked: move them into the served folder, the manifest last, and
     * hand the run to the load.
     *
     * @param  list<array<string, mixed>>  $files
     */
    private function finishFetch(string $id, array $files): bool
    {
        $in = BaselineFiles::incomingDir();
        $out = BaselineFiles::outDir();
        @mkdir($out, 0775, true);
        foreach ($files as $file) {
            if (! @rename($in.'/'.$file['name'], $out.'/'.$file['name'])) {
                $this->fail($id, 'disk', $file['name']);

                return false;
            }
            // Two names of the same bytes (adopt): the move leaves both, so the second name goes here.
            clearstatcache(true, $in.'/'.$file['name']);
            if (is_file($in.'/'.$file['name'])) {
                @unlink($in.'/'.$file['name']);
            }
        }
        @rename($in.'/'.BaselineFiles::SPEC, $out.'/'.BaselineFiles::SPEC);
        if (! @rename($in.'/'.BaselineFiles::MANIFEST, $out.'/'.BaselineFiles::MANIFEST)) {
            $this->fail($id, 'disk', BaselineFiles::MANIFEST);

            return false;
        }
        // The new files have no published description yet. The description of older files says nothing about them.
        @unlink($out.'/'.BaselineBundle::DESCRIPTOR);
        // Every file was checked against the list a moment ago, so an older finding about a damaged file is over.
        if (MapBundleSettings::damaged() !== null || (MapBundleSettings::row()->publish_state ?? null) === 'failed') {
            MapBundleSettings::save(['publish_state' => null, 'publish_error' => null, 'publish_file' => null]);
        }
        // W-0793: read again now. A person can have asked for the load while the files came in.
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        $kept = (bool) ($row->files_only ?? false);
        DB::table(self::TABLE)->where('id', $id)->where('state', self::FETCHING)->update(($kept ? ['finished_at' => now()] : []) + [
            'state' => $kept ? self::KEPT : self::FETCHED, 'files_done' => count($files), 'bytes_done' => array_sum(array_column($files, 'bytes')),
            'current_file' => null, 'cursor_bytes' => 0, 'fetched_at' => now(), 'updated_at' => now(),
        ]);

        return false;
    }

    /**
     * The bytes and files on disk for this manifest.
     *
     * @param  list<array<string, mixed>>  $files
     * @return array{files_done: int, bytes_done: int}
     */
    private function progress(array $files): array
    {
        $done = 0;
        $bytes = 0;
        foreach ($files as $file) {
            $final = BaselineFiles::incomingDir().'/'.$file['name'];
            clearstatcache(true, $final);
            if (is_file($final) && filesize($final) === $file['bytes']) {
                $done++;
                $bytes += $file['bytes'];

                continue;
            }
            clearstatcache(true, $final.'.part');
            if (is_file($final.'.part')) {
                $bytes += min($file['bytes'], (int) filesize($final.'.part'));
            }
        }

        return ['files_done' => $done, 'bytes_done' => $bytes];
    }

    /** @param  list<array<string, mixed>>  $files */
    private function writeProgress(string $id, array $files, ?string $current = null, int $cursor = 0, bool $onlyRunning = true): void
    {
        $progress = $this->progress($files);
        $query = DB::table(self::TABLE)->where('id', $id);
        if ($onlyRunning) {
            $query->whereIn('state', [self::LISTED, self::FETCHING]);
        }
        $query->update($progress + ['current_file' => $current, 'cursor_bytes' => $cursor, 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $extra */
    private function insert(?User $by, ?string $serverId, ?string $name, string $state, array $extra): string
    {
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert($extra + [
            'id' => $id,
            'server_id' => $serverId,
            'node_name' => $name === null ? null : mb_substr($name, 0, 160),
            'requested_by' => $by?->id,
            'state' => $state,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array<string, mixed> one run as the page shows it */
    private function shape(object $row): array
    {
        $state = (string) $row->state;
        $eta = null;
        if ($state === self::FETCHING && $row->rate_started_at !== null) {
            $seconds = max(0, now()->getTimestamp() - strtotime((string) $row->rate_started_at));
            $moved = (int) $row->bytes_done - (int) $row->rate_bytes_from;
            if ($seconds >= 1 && $moved > 0) {
                $eta = (int) ceil(max(0, (int) $row->bytes_total - (int) $row->bytes_done) / ($moved / $seconds));
            }
        }
        $linkFirst = json_decode((string) ($row->link_first ?? '[]'), true);

        return [
            'id' => (string) $row->id,
            'state' => $state,
            'files_total' => (int) $row->files_total,
            'files_done' => (int) $row->files_done,
            'bytes_total' => (int) $row->bytes_total,
            'bytes_done' => (int) $row->bytes_done,
            'started_at' => $row->started_at !== null ? (string) $row->started_at : null,
            'eta_seconds' => $eta,
            'source_node' => $row->server_id === null ? null : ['server_id' => (string) $row->server_id, 'name' => $row->node_name],
            // W-0779: the address of the published bundle, for a download from it.
            'source_url' => isset($row->source_url) ? $row->source_url : null,
            'files_only' => (bool) ($row->files_only ?? false),
            'error' => $row->error,
            'error_file' => $row->error_file,
            'link_first' => is_array($linkFirst) ? $linkFirst : [],
            'manifest_sha256' => $row->manifest_sha256,
            'load' => in_array($state, [self::LOADING, self::LOADED], true) ? BaselineLoad::marks((int) $row->files_total) : null,
        ];
    }
}
