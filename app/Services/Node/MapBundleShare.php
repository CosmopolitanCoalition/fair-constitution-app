<?php

namespace App\Services\Node;

use App\Jobs\Node\PublishBaselineJob;
use App\Services\Federation\BaselineFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * W-0779 - this box offers its map data and communities files to every box, with no link and no
 * sign-in, at <the address of this box>/map-bundle (MapBundleController).
 *
 * The owner switches it on. Before the files are offered, each one is checked against the list and
 * BUNDLE.json is written (BaselineBundle::publish). The check reads every byte, so it runs on the
 * queue (PublishBaselineJob) and says after each file how far it is. The folder holds places,
 * borders, population and empty offices. It holds no person.
 */
class MapBundleShare
{
    public const PATH = '/map-bundle';

    /** True when any box may download the files here: switched on, checked, and still the same files. */
    public function open(): bool
    {
        return MapBundleSettings::shares() && $this->published() !== null;
    }

    /**
     * BUNDLE.json of the files this box holds now, or null when they were not checked yet.
     *
     * @return array{manifest_sha256: string, files: int, bytes: int, published_at: string|null}|null
     */
    public function published(): ?array
    {
        $path = BaselineFiles::outDir().'/'.BaselineBundle::DESCRIPTOR;
        $doc = is_file($path) && filesize($path) < 65536 ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($doc) || ! is_string($doc['manifest_sha256'] ?? null)) {
            return null;
        }
        $held = app(BaselineFiles::class)->summary();
        if ($held === null || ! hash_equals($held['manifest_sha256'], $doc['manifest_sha256']) || MapBundleSettings::damaged() !== null) {
            return null;
        }

        return ['manifest_sha256' => $held['manifest_sha256'], 'files' => $held['files'], 'bytes' => $held['bytes'],
            'published_at' => is_string($doc['published_at'] ?? null) ? $doc['published_at'] : null];
    }

    /** The public address other boxes use, or null when this box has no https address yet. */
    public function address(): ?string
    {
        $own = rtrim((string) SelfAddress::url(), '/');

        return str_starts_with(strtolower($own), 'https://') ? $own.self::PATH : null;
    }

    /**
     * Starts the check of the files. A new start replaces a check that runs or that died, so the
     * owner can always start it again.
     *
     * @return string|null why nothing started: not_ready or no_files
     */
    public function check(): ?string
    {
        if (! MapBundleSettings::available()) {
            return 'not_ready';
        }
        $held = app(BaselineFiles::class)->summary();
        if ($held === null) {
            return 'no_files';
        }
        $token = (string) Str::uuid();
        MapBundleSettings::save(['publish_state' => 'queued', 'publish_token' => $token, 'publish_done' => 0,
            'publish_total' => $held['files'], 'publish_error' => null, 'publish_file' => null, 'publish_at' => now()]);
        PublishBaselineJob::dispatch($token);

        return null;
    }

    /** Runs the check, for the job that holds the token of the newest start. */
    public function run(string $token): void
    {
        $mine = fn (): bool => (MapBundleSettings::row()->publish_token ?? null) === $token;
        if (! $mine()) {
            return;
        }
        MapBundleSettings::save(['publish_state' => 'running', 'publish_at' => now()]);
        $started = now();
        $result = app(BaselineBundle::class)->publish(function (int $done, int $total) use ($mine): bool {
            if (! $mine()) {
                return false;
            }
            MapBundleSettings::save(['publish_done' => $done, 'publish_total' => $total]);

            return true;
        });
        if ($result['reason'] === 'replaced' || ! $mine()) {
            return;
        }
        MapBundleSettings::save([
            'publish_state' => $result['ok'] ? 'done' : 'failed',
            'publish_error' => $result['ok'] ? null : $result['reason'],
            'publish_file' => $result['file'],
            // The time the check began: a file written later is not the file that was checked.
            'publish_at' => $started,
        ]);
        self::forget();
    }

    public function failed(string $token): void
    {
        if ((MapBundleSettings::row()->publish_token ?? null) === $token) {
            MapBundleSettings::save(['publish_state' => 'failed', 'publish_error' => 'step_failed', 'publish_file' => null]);
        }
    }

    /** The owner lets other boxes download here, or ends that at once. */
    public function allow(bool $owner, bool $on): ?string
    {
        if (! $owner) {
            return 'not_operator';
        }
        if (! MapBundleSettings::available()) {
            return 'not_ready';
        }
        MapBundleSettings::save(['share_public' => $on]);
        self::forget();

        return $on && $this->published() === null ? $this->check() : null;
    }

    /** What linked nodes are told changes at once (MapSources::serve). */
    private static function forget(): void
    {
        Cache::forget('node-read-serve:map_data');
    }
}
