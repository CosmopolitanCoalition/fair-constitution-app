<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Federation\BaselineFiles;
use App\Services\Node\BaselineBundle;
use App\Services\Node\MapBundleShare;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * W-0779 - GET /map-bundle/<name>: the map data and communities files of this box, for any box,
 * when the owner allows it (MapBundleShare). No sign-in, no cookie, read only.
 *
 * Only BUNDLE.json, MANIFEST.tsv, baseline_spec.tsv and the files the list names answer; every other
 * name is "not found". A download can stop and go on (byte ranges).
 *
 * Limits: the speed of one download, a budget of bytes for each minute for all downloads together
 * (then 429 with the seconds to wait, which BaselineFetch honours), a budget for one address of
 * twice the speed of one download and at most half of the budget for all, so one address cannot
 * use up the minute of everybody, and 600 requests a minute from one address (bootstrap/app.php).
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
        if (! $request->isMethod('HEAD') && ! $this->spend(min($want, $rate * 60), $rate, (string) $request->ip())) {
            return response('', 429, ['Retry-After' => (string) (60 - now()->second)]);
        }

        $headers = ['Content-Type' => 'application/octet-stream', 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'public, max-age=3600'];
        $inside = $this->insidePath($name);
        if ($request->server('CGA_MAP_BUNDLE_ACCEL') === '1' && $inside !== null) {
            // nginx answers the byte range of the request itself (docker/nginx/default.conf).
            return response('', 200, $headers + ['X-Accel-Redirect' => $inside, 'X-Accel-Limit-Rate' => (string) $rate]);
        }
        // Another web server: PHP answers one page, small enough for its memory, and the worker is
        // free again. Whoever downloads asks for the next page, as BaselineFetch does. A request
        // with no range for a file larger than one page gets the first page as a part (206): PHP
        // never sends a whole large file, because each such download held a worker to its end.
        $whole = $range === null && $entry['bytes'] <= BaselineFiles::pageBytes();
        $range ??= [0, $entry['bytes'] - 1];
        $want = $range[1] - $range[0] + 1;
        $part = $files->readRange($name, $range[0], $want);
        if ($part === null || $part['bytes'] === '') {
            return response('', 404);
        }

        if ($whole && strlen($part['bytes']) === $entry['bytes']) {
            return response($part['bytes'], 200, $headers);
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

    /**
     * Takes bytes from the budget of this minute: the one of all downloads, and the one of this
     * address. False when either is used up. A request is counted when it is accepted, not when its
     * bytes are sent, so without the second budget a few requests of one address closed the minute
     * for every other box.
     */
    private function spend(int $bytes, int $rate, string $address): bool
    {
        $total = (int) config('cga.baseline.public_total_bytes') * 60;
        if ($total <= 0) {
            return true;
        }
        $minute = now()->format('YmdHi');
        $all = self::BUDGET_KEY.$minute;
        $one = self::BUDGET_KEY.$minute.':'.substr(hash('sha256', $address), 0, 24);
        Cache::add($all, 0, 120);
        Cache::add($one, 0, 120);
        if ((int) Cache::get($all, 0) >= $total || (int) Cache::get($one, 0) >= min(intdiv($total, 2), $rate * 120)) {
            return false;
        }
        Cache::increment($all, $bytes);
        Cache::increment($one, $bytes);

        return true;
    }

    /** The path nginx knows the file by, or null when the folder is not under storage/app. */
    private function insidePath(string $name): ?string
    {
        $dir = (string) config('cga.baseline.dir');

        return preg_match('#^storage/app/([a-z0-9_-]{1,40})$#', $dir, $m) === 1 ? '/_map_bundle/'.$m[1].'/out/'.$name : null;
    }
}
