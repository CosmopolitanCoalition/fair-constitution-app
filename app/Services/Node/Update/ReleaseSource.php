<?php

namespace App\Services\Node\Update;

use Illuminate\Support\Facades\Http;

/**
 * W-0650, lane node-update - the newest released version, read from the public code source the
 * installer uses. It is read only when the owner presses Check, or by the daily check the owner
 * switched on. A release is a tag v<version> with a RELEASE.json file (scripts/release/make_release.py).
 * Every value read here is data from outside: each is checked for its type and cut to a size.
 */
class ReleaseSource
{
    public const TAG = '/^v[0-9][0-9A-Za-z.\-]{0,39}$/';

    private const REPOSITORY = '/^[A-Za-z0-9_.\-]{1,100}\/[A-Za-z0-9_.\-]{1,100}$/';

    /**
     * The newest release that is not a draft and not a test release. ok is false when the source
     * could not be read or the release has no usable release file. tag is null when no release exists.
     *
     * @return array{ok: bool, tag: ?string, version: ?string, name: ?string, notes: string, url: ?string, published_at: ?string,
     *     migrations: list<string>, irreversible: list<string>, assets: bool, error: ?string}
     */
    public function newest(): array
    {
        $out = ['ok' => false, 'tag' => null, 'version' => null, 'name' => null, 'notes' => '', 'url' => null, 'published_at' => null,
            'migrations' => [], 'irreversible' => [], 'assets' => false, 'error' => null];
        $repo = (string) config('node_update.repository');
        if (preg_match(self::REPOSITORY, $repo) !== 1) {
            return ['error' => __('The code source of this box is not set.')] + $out;
        }
        $seconds = max(3, (int) config('node_update.http_seconds', 20));
        try {
            $res = Http::timeout($seconds)->acceptJson()->withHeaders(['User-Agent' => 'statecraft-node-update'])
                ->get(sprintf((string) config('node_update.releases_url'), $repo), ['per_page' => 20]);
        } catch (\Throwable) {
            return ['error' => __('The code source did not answer. Check the internet connection of this box.')] + $out;
        }
        if (! $res->successful() || ! is_array($res->json())) {
            return ['error' => __('The code source gave no list of releases (answer :status).', ['status' => $res->status()])] + $out;
        }
        $release = null;
        foreach (array_slice($res->json(), 0, 20) as $r) {
            if (is_array($r) && ($r['draft'] ?? true) === false && ($r['prerelease'] ?? true) === false
                && is_string($r['tag_name'] ?? null) && preg_match(self::TAG, $r['tag_name']) === 1) {
                $release = $r;
                break;
            }
        }
        if ($release === null) {
            return ['ok' => true, 'error' => null] + $out;
        }
        $tag = $release['tag_name'];
        $out = array_merge($out, [
            'tag' => $tag,
            'name' => is_string($release['name'] ?? null) ? mb_substr($release['name'], 0, 200) : null,
            'notes' => is_string($release['body'] ?? null) ? mb_substr($release['body'], 0, 20000) : '',
            'url' => is_string($release['html_url'] ?? null) && str_starts_with($release['html_url'], 'https://') ? mb_substr($release['html_url'], 0, 300) : null,
            'published_at' => is_string($release['published_at'] ?? null) ? mb_substr($release['published_at'], 0, 40) : null,
        ]);
        try {
            $file = Http::timeout($seconds)->withHeaders(['User-Agent' => 'statecraft-node-update'])
                ->get(sprintf((string) config('node_update.release_file_url'), $repo, $tag));
        } catch (\Throwable) {
            return ['error' => __('The release file of :tag could not be read.', ['tag' => $tag])] + $out;
        }
        $m = $file->successful() ? json_decode((string) $file->body(), true) : null;
        if (! is_array($m) || ($m['version'] ?? null) !== substr($tag, 1)) {
            return ['error' => __('The release :tag has no release file, so this box cannot install it.', ['tag' => $tag])] + $out;
        }
        $out['version'] = substr($tag, 1);
        $out['migrations'] = self::names($m['migrations'] ?? []);
        $out['irreversible'] = self::names($m['irreversible'] ?? []);
        $out['assets'] = is_array($m['assets'] ?? null) && is_string($m['assets']['name'] ?? null);
        if ($out['notes'] === '' && is_string($m['notes'] ?? null)) {
            $out['notes'] = mb_substr($m['notes'], 0, 20000);
        }
        $out['ok'] = true;

        return $out;
    }

    /** @return list<string> */
    private static function names(mixed $list): array
    {
        if (! is_array($list)) {
            return [];
        }

        return array_values(array_map(fn ($s) => mb_substr($s, 0, 200), array_slice(array_filter($list, 'is_string'), 0, 200)));
    }
}
