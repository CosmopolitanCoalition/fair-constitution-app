<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineBundle;
use App\Services\Node\MapBundleShare;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0779 - GET /map-bundle/<name>: the map data and communities files of this box, for any box,
 * when the owner allows it (MapBundleShare). No sign-in, no cookie, read only.
 *
 * Only BUNDLE.json, MANIFEST.tsv, baseline_spec.tsv and the files the list names answer; every other
 * name is "not found". A download can stop and go on (byte ranges).
 *
 * Limits: the speed of one download, a budget of bytes for each minute for all downloads together
 * (then 429 with the seconds to wait, which BaselineFetch honours), and 600 requests a minute from
 * one address (bootstrap/app.php).
 */
class MapBundleController extends Controller
{
    private const BUDGET_KEY = 'map-bundle-bytes:';

    public function file(Request $request, MapBundleShare $share, BaselineFiles $files, string $name): Response
    {
        if (! $share->open()) {
            return response('', 404);
        }
        $texts = [BaselineBundle::DESCRIPTOR => 'application/json', BaselineFiles::MANIFEST => 'text/plain; charset=utf-8', BaselineFiles::SPEC => 'text/plain; charset=utf-8'];
        $path = BaselineFiles::outDir().'/'.$name;
        if (isset($texts[$name])) {
            return is_file($path)
                ? response((string) file_get_contents($path), 200, ['Content-Type' => $texts[$name], 'Cache-Control' => 'no-cache'])
                : response('', 404);
        }
        $entry = collect($files->manifest()['parsed']['files'] ?? [])->firstWhere('name', $name);
        if ($entry === null || ! is_file($path)) {
            return response('', 404);
        }

        $rate = max(65536, (int) config('cga.baseline.public_rate_bytes'));
        $range = self::range((string) $request->header('Range'), $entry['bytes']);
        if ($range === false) {
            return response('', 416, ['Content-Range' => 'bytes */'.$entry['bytes']]);
        }
        $want = $range === null ? $entry['bytes'] : $range[1] - $range[0] + 1;
        // One download uses at most one minute of its own speed from the budget of this minute.
        if (! $request->isMethod('HEAD') && ! $this->spend(min($want, $rate * 60))) {
            return response('', 429, ['Retry-After' => (string) (60 - now()->second)]);
        }

        $headers = ['Content-Type' => 'application/octet-stream', 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'public, max-age=3600'];
        $inside = $this->insidePath($name);
        if ($request->server('CGA_MAP_BUNDLE_ACCEL') === '1' && $inside !== null) {
            // nginx answers the byte range of the request itself (docker/nginx/default.conf).
            return response('', 200, $headers + ['X-Accel-Redirect' => $inside, 'X-Accel-Limit-Rate' => (string) $rate]);
        }
        if ($range === null) {
            return new BinaryFileResponse($path, 200, $headers);
        }
        // Another web server: PHP answers one page of the range, small enough for its memory.
        // Whoever downloads asks for the next one, as BaselineFetch does.
        $part = $files->readRange($name, $range[0], $want);
        if ($part === null || $part['bytes'] === '') {
            return response('', 404);
        }

        return response($part['bytes'], 206, $headers + [
            'Content-Range' => sprintf('bytes %d-%d/%d', $range[0], $range[0] + strlen($part['bytes']) - 1, $entry['bytes']),
        ]);
    }

    /**
     * The first and last byte of a Range header with one range. Null when there is no such header
     * (the whole file). False when the file has no such bytes.
     *
     * @return array{0: int, 1: int}|false|null
     */
    private static function range(string $header, int $size): array|false|null
    {
        if (preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        [$from, $to] = $m[1] === '' ? [max(0, $size - (int) $m[2]), $size - 1] : [(int) $m[1], $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2])];

        return $from >= $size || $to < $from ? false : [$from, $to];
    }

    /** Takes bytes from the budget of this minute. False when the budget is used up. */
    private function spend(int $bytes): bool
    {
        $total = (int) config('cga.baseline.public_total_bytes') * 60;
        if ($total <= 0) {
            return true;
        }
        $key = self::BUDGET_KEY.now()->format('YmdHi');
        Cache::add($key, 0, 120);
        if ((int) Cache::get($key, 0) >= $total) {
            return false;
        }
        Cache::increment($key, $bytes);

        return true;
    }

    /** The path nginx knows the file by, or null when the folder is not under storage/app. */
    private function insidePath(string $name): ?string
    {
        $dir = (string) config('cga.baseline.dir');

        return preg_match('#^storage/app/([a-z0-9_-]{1,40})$#', $dir, $m) === 1 ? '/_map_bundle/'.$m[1].'/out/'.$name : null;
    }
}
