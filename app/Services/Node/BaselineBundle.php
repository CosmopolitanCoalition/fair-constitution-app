<?php

namespace App\Services\Node;

use App\Services\Federation\BaselineFiles;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * W-0779 - the published community data bundle.
 *
 * A box that holds the map baseline (BaselineFiles::outDir: MANIFEST.tsv, baseline_spec.tsv and the
 * NN_table.copy.zst files, written by scripts/baseline/export_baseline.sh) publishes it with
 * `php artisan baseline:publish`. The command checks every file against the manifest, measures the
 * bytes on disk, and writes BUNDLE.json beside the files: the sha256 of the manifest, the number of
 * files and the measured bytes. The folder is then copied as it is to any web host that answers
 * byte ranges (a plain static host). No person data is in the folder: the spec names map tables only.
 *
 * A box can also offer its own checked folder to every box, at <its address>/map-bundle
 * (MapBundleShare). The owner switches that on.
 *
 * A fresh box with no linked box downloads the bundle from an address: the one saved on the page
 * (MapBundleSettings), else CGA_BASELINE_BUNDLE_URL. MapFilesKeeper names other addresses too.
 * Trust: the manifest must have the sha256 of CGA_BASELINE_BUNDLE_SHA256 when that is set, else the
 * sha256 that BUNDLE.json names; every file must have the sha256 of its manifest line; the spec must
 * equal this repository's own spec (BaselineFiles::checkSpec), so the load builds its commands only
 * from this repository. The address must be https. BaselineFetch runs the download in pages, with a
 * byte cursor, the same as a fetch from a linked node.
 */
class BaselineBundle
{
    public const DESCRIPTOR = 'BUNDLE.json';

    public const PROTOCOL = 'cga-baseline-bundle';

    /** The largest BUNDLE.json, manifest and spec this box reads. */
    private const MAX_TEXT = 4 * 1024 * 1024;

    /** How long the page keeps the measured size of the bundle, in seconds. */
    private const DESCRIBE_SECONDS = 3600;

    /** How long a host that did not answer is left alone by the page, in seconds. */
    private const SILENT_SECONDS = 120;

    /** A host may send this box on to another address, but only over https. */
    private const REDIRECTS = ['allow_redirects' => ['max' => 3, 'protocols' => ['https']]];

    private static function timeout(): int
    {
        return max(5, (int) config('cga.baseline.page_timeout_seconds', 120));
    }

    /** The address of the published bundle (a folder, no slash at the end), or null when none is set or it is not https. */
    public static function url(): ?string
    {
        return self::cleanUrl(MapBundleSettings::savedUrl() ?? (string) config('cga.baseline.bundle_url', ''));
    }

    /** The address of a folder as this class reads it, or null when it is not an https address. */
    public static function cleanUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || strlen($url) > 300 || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null || ! str_starts_with(strtolower($url), 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $url;
    }

    /** True when a published bundle address is set. */
    public static function configured(): bool
    {
        return self::url() !== null;
    }

    /** The pinned sha256 of the manifest, or null. */
    public static function pin(): ?string
    {
        // The pin belongs to its address: an address saved on the page has the pin saved with it.
        $saved = MapBundleSettings::savedUrl() !== null ? (string) (MapBundleSettings::row()->manifest_sha256 ?? '') : null;
        $pin = strtolower(trim($saved ?? (string) config('cga.baseline.bundle_manifest_sha256', '')));

        return preg_match('/^[0-9a-f]{64}$/', $pin) === 1 ? $pin : null;
    }

    /**
     * Publishes the baseline of this box: checks each file of the served folder against its
     * manifest line, measures the bytes on disk, and writes BUNDLE.json. Null with a reason when
     * the folder holds no complete baseline or a file differs from its manifest line.
     *
     * @param  (callable(int, int): bool)|null  $progress  told after each file (done, total); false ends the check
     * @return array{ok: bool, reason: string|null, bundle: array<string, mixed>|null, file: string|null}
     */
    public function publish(?callable $progress = null): array
    {
        $files = app(BaselineFiles::class);
        $manifest = $files->manifest();
        if ($manifest === null) {
            return ['ok' => false, 'reason' => 'no_baseline', 'bundle' => null, 'file' => null];
        }
        $specPath = BaselineFiles::outDir().'/'.BaselineFiles::SPEC;
        $spec = is_file($specPath) ? (string) file_get_contents($specPath) : '';
        if ($spec === '') {
            return ['ok' => false, 'reason' => 'no_spec', 'bundle' => null, 'file' => null];
        }
        $bytes = 0;
        foreach ($manifest['parsed']['files'] as $index => $file) {
            $path = BaselineFiles::outDir().'/'.$file['name'];
            clearstatcache(true, $path);
            if (! is_file($path) || filesize($path) !== $file['bytes']) {
                return ['ok' => false, 'reason' => 'size', 'bundle' => null, 'file' => $file['name']];
            }
            if (! hash_equals($file['sha256'], (string) hash_file('sha256', $path))) {
                return ['ok' => false, 'reason' => 'checksum', 'bundle' => null, 'file' => $file['name']];
            }
            $bytes += (int) filesize($path);
            if ($progress !== null && ! $progress($index + 1, count($manifest['parsed']['files']))) {
                return ['ok' => false, 'reason' => 'replaced', 'bundle' => null, 'file' => null];
            }
        }
        $bundle = [
            'protocol' => self::PROTOCOL,
            'version' => 1,
            'manifest_sha256' => $manifest['sha256'],
            'spec_sha256' => hash('sha256', $spec),
            'commit' => $manifest['parsed']['commit'],
            'files' => count($manifest['parsed']['files']),
            // Measured: the sum of the file sizes on disk, each file checked against its manifest line.
            'bytes' => $bytes,
            'published_at' => now()->toIso8601String(),
        ];
        file_put_contents(BaselineFiles::outDir().'/'.self::DESCRIPTOR, json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return ['ok' => true, 'reason' => null, 'bundle' => $bundle, 'file' => null];
    }

    /**
     * The measured size of the published bundle, as BUNDLE.json states it, for the page. Kept for
     * an hour. Null when no address is set, the host does not answer, or the pin does not match.
     *
     * @param  string|null  $url  another address than the one set, for example a public node
     * @param  string|null  $expect  the sha256 the manifest must have; null for the pin of the set address
     * @return array{url: string, bytes: int, files: int, manifest_sha256: string, commit: string|null}|null
     */
    public function describe(?string $url = null, ?string $expect = null, bool $fresh = false): ?array
    {
        $expect = $url === null ? self::pin() : $expect;
        $url ??= self::url();
        if ($url === null) {
            return null;
        }
        $key = 'baseline-bundle:'.hash('sha256', $url.'|'.($expect ?? ''));
        $cached = $fresh ? null : Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        // A host that did not answer is not asked again by every read of the page: the card reads
        // its state every few seconds, and each question to a silent host holds a worker.
        if (! $fresh && Cache::has($key.':silent')) {
            return null;
        }
        $bundle = $this->descriptor($url, $expect, min(15, self::timeout()));
        if ($bundle === null) {
            Cache::put($key.':silent', true, self::SILENT_SECONDS);

            return null;
        }
        Cache::forget($key.':silent');
        $out = ['url' => $url, 'bytes' => $bundle['bytes'], 'files' => $bundle['files'], 'manifest_sha256' => $bundle['manifest_sha256'], 'commit' => $bundle['commit']];
        Cache::put($key, $out, self::DESCRIBE_SECONDS);

        return $out;
    }

    /**
     * The checked list of the bundle: the manifest, its sha256 and this repository's spec. The same
     * shape as the list of a linked node. Null when any check fails.
     *
     * @param  string|null  $url  another address than the one set
     * @param  string|null  $expect  the sha256 the manifest must have; null for the pin of the set address
     * @return array{manifest: string, manifest_sha256: string, spec: string, parsed: array{files: list<array<string, mixed>>, commit: string|null, snapshot: string|null}}|null
     */
    public function listing(?string $url = null, ?string $expect = null): ?array
    {
        $expect = $url === null ? self::pin() : $expect;
        $url ??= self::url();
        if ($url === null) {
            return null;
        }
        $bundle = $this->descriptor($url, $expect, self::timeout());
        if ($bundle === null) {
            return null;
        }
        $manifest = $this->text($url.'/'.BaselineFiles::MANIFEST, self::timeout());
        $spec = $this->text($url.'/'.BaselineFiles::SPEC, self::timeout());
        if ($manifest === null || $spec === null) {
            return null;
        }
        $sha = hash('sha256', $manifest);
        if (! hash_equals($bundle['manifest_sha256'], $sha)) {
            return null;
        }
        $parsed = BaselineFiles::parseManifest($manifest);
        if ($parsed === null || count($parsed['files']) !== $bundle['files'] || array_sum(array_column($parsed['files'], 'bytes')) !== $bundle['bytes']) {
            return null;
        }
        $checked = BaselineFiles::checkSpec($spec, $parsed['files']);
        if ($checked === null) {
            return null;
        }

        return ['manifest' => $manifest, 'manifest_sha256' => $sha, 'spec' => $checked, 'parsed' => $parsed];
    }

    /**
     * Asks the host for one byte range of one file of the manifest. The answer is the streamed
     * response; the caller reads at most the page and checks the total.
     */
    public function page(string $name, int $offset, int $len, int $timeout, ?string $url = null): Response
    {
        return Http::timeout($timeout)->withOptions(['stream' => true] + self::REDIRECTS)
            ->withHeaders(['Range' => 'bytes='.$offset.'-'.($offset + max(1, $len) - 1)])
            ->get(($url ?? self::url()).'/'.rawurlencode($name));
    }

    /**
     * The total size of the file a range answer names: the number after the slash of
     * Content-Range on a 206, or the body length of a 200 (a host that sends the whole file).
     * Null when the answer names no total.
     */
    public static function totalOf(Response $response): ?int
    {
        if ($response->status() === 206) {
            return preg_match('#^bytes\s+\d+-\d+/(\d+)$#i', trim((string) $response->header('Content-Range')), $m) === 1 ? (int) $m[1] : null;
        }
        $length = $response->header('Content-Length');

        return $response->status() === 200 && is_numeric($length) ? (int) $length : null;
    }

    /** @return array{manifest_sha256: string, files: int, bytes: int, commit: string|null}|null */
    private function descriptor(string $url, ?string $pin, int $timeout): ?array
    {
        $text = $this->text($url.'/'.self::DESCRIPTOR, $timeout);
        $doc = $text === null ? null : json_decode($text, true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== self::PROTOCOL
            || ! is_string($doc['manifest_sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $doc['manifest_sha256']) !== 1
            || ! is_int($doc['files'] ?? null) || $doc['files'] < 1 || ! is_int($doc['bytes'] ?? null) || $doc['bytes'] < 1) {
            return null;
        }
        if ($pin !== null && ! hash_equals($pin, $doc['manifest_sha256'])) {
            return null;
        }
        $commit = is_string($doc['commit'] ?? null) && preg_match('/^[0-9a-f]{7,40}$/', $doc['commit']) === 1 ? $doc['commit'] : null;

        return ['manifest_sha256' => $doc['manifest_sha256'], 'files' => $doc['files'], 'bytes' => $doc['bytes'], 'commit' => $commit];
    }

    /** A small text file of the bundle, or null. */
    private function text(string $url, int $timeout): ?string
    {
        // The host can be any public box, so the answer is read up to the largest size and no further.
        try {
            $response = Http::timeout($timeout)->withOptions(['stream' => true] + self::REDIRECTS)->get($url);
        } catch (\Throwable) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $body = BaselineFetch::readAtMost($response, self::MAX_TEXT + 1);

        return $body === null || $body === '' || strlen($body) > self::MAX_TEXT ? null : $body;
    }
}
