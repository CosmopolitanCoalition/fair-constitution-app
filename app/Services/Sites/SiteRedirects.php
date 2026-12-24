<?php

namespace App\Services\Sites;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1034 and W-1035: the old addresses of a site and where each goes now.
 *
 * A redirect is written by the WordPress import or by the owner. It waits as a draft and goes
 * live when the owner publishes the site (Sites::publish calls publishAll). A visitor reads only a
 * live redirect of a published site, one read by the unique pair (site, old path).
 *
 * An old path is kept in one form: lower case, starting with "/", with no "/" at the end. The
 * query keys p, page_id and attachment_id of WordPress are kept (/?p=12), every other query is not.
 */
class SiteRedirects
{
    /** Old addresses made live in one write. */
    private const CHUNK = 1000;

    /** The most steps from an old address to the page it names now (a page can be renamed more than once). */
    private const HOPS = 8;

    /** The key of the true answer in the container: it lives as long as the app does. */
    private const READY_KEY = 'sites.redirects.ready';

    public function ready(): bool
    {
        // Only a true answer is kept: a box that gets the table later sees it without a restart.
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('site_redirects');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /** The one form of an old address, or null when it is not a path a site can hold. */
    public static function normalize(string $pathOrUrl): ?string
    {
        $parts = parse_url(trim($pathOrUrl));
        if (! is_array($parts)) {
            return null;
        }
        $path = '/'.trim(strtolower(rawurldecode((string) ($parts['path'] ?? ''))), '/');
        $keep = '';
        if (isset($parts['query'])) {
            parse_str((string) $parts['query'], $q);
            foreach (['p', 'page_id', 'attachment_id'] as $k) {
                if (isset($q[$k]) && is_string($q[$k]) && ctype_digit($q[$k])) {
                    $keep = '?'.$k.'='.$q[$k];
                    break;
                }
            }
        }
        $out = $path.$keep;
        if (strlen($out) > 255 || preg_match('/[\x00-\x1F\x7F]/', $out) === 1 || $out === '/') {
            return null;
        }

        return $out;
    }

    /** A target is page:<name>, file:<id> or a web address. */
    public static function validTarget(string $to): bool
    {
        if (preg_match('/^page:'.trim(Sites::PAGE_SLUG, '/^$').'$/', $to) === 1) {
            return true;
        }
        if (preg_match('/^file:[0-9a-f-]{36}$/', $to) === 1) {
            return true;
        }

        return strlen($to) <= 255 && SafeLink::clean($to) !== null && SafeLink::external($to);
    }

    /** Writes or changes one redirect as a draft. Answers false when the path or target is refused. */
    public function put(string $siteId, string $from, string $to, ?string $importId = null): bool
    {
        $from = self::normalize($from);
        if ($from === null || ! self::validTarget($to) || ! $this->ready()) {
            return false;
        }
        $old = DB::table('site_redirects')->where('site_id', $siteId)->where('from_path', $from)->first(['id', 'to_path']);
        if ($old !== null) {
            // The same goal again changes nothing, so a live address stays live.
            if ((string) $old->to_path !== $to) {
                DB::table('site_redirects')->where('id', $old->id)->update(['to_path' => $to, 'import_id' => $importId, 'live' => false, 'updated_at' => now()]);
            }
        } else {
            DB::table('site_redirects')->insert([
                'id' => (string) Str::uuid(), 'site_id' => $siteId, 'from_path' => $from, 'to_path' => $to,
                'import_id' => $importId, 'live' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return true;
    }

    public function remove(string $siteId, string $id): void
    {
        if ($this->ready() && Str::isUuid($id)) {
            DB::table('site_redirects')->where('site_id', $siteId)->where('id', strtolower($id))->delete();
        }
    }

    /** W-1037: the owner renamed a page. Its old address leads to the new one, also from a link that named the old name. */
    public function renamed(string $siteId, string $oldSlug, string $newSlug): void
    {
        if (! $this->ready()) {
            return;
        }
        // An address that has a page of its own again needs no redirect.
        DB::table('site_redirects')->where('site_id', $siteId)->where('from_path', '/'.$newSlug)->where('to_path', 'like', 'page:%')->delete();
        $this->put($siteId, '/'.$oldSlug, 'page:'.$newSlug);
    }

    /** The picture an old picture address of the site leads to, or null. */
    public function pictureOf(string $siteId, string $oldFileId): ?string
    {
        $to = $this->ready() ? DB::table('site_redirects')->where('site_id', $siteId)->where('from_path', '/files/'.$oldFileId)->where('live', true)->value('to_path') : null;

        return is_string($to) && str_starts_with($to, 'file:') ? substr($to, 5) : null;
    }

    public function count(string $siteId): int
    {
        return $this->ready() ? DB::table('site_redirects')->where('site_id', $siteId)->count() : 0;
    }

    /** @return list<array{id: string, from: string, to: string, live: bool}> one part of the list, by address */
    public function list(string $siteId, int $limit, string $q = '', int $from = 0): array
    {
        if (! $this->ready()) {
            return [];
        }
        $query = DB::table('site_redirects')->where('site_id', $siteId)->orderBy('from_path');
        if (trim($q) !== '') {
            $query->whereRaw("lower(from_path) like ? escape '!'", [Sites::like($q)]);
        }

        return $query->offset($from)->limit($limit)->get(['id', 'from_path', 'to_path', 'live'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'from' => (string) $r->from_path, 'to' => (string) $r->to_path, 'live' => (bool) $r->live])
            ->values()->all();
    }

    /** Makes every redirect of the site live, in chunks. Called when the owner publishes. */
    public function publishAll(string $siteId): void
    {
        if (! $this->ready()) {
            return;
        }
        do {
            $ids = DB::table('site_redirects')->where('site_id', $siteId)->where('live', false)->limit(self::CHUNK)->pluck('id')->all();
            if ($ids !== []) {
                DB::table('site_redirects')->whereIn('id', $ids)->update(['live' => true, 'updated_at' => now()]);
            }
        } while (count($ids) === self::CHUNK);
    }

    /**
     * W-1037: the forms an old address is asked in. WordPress answers one item at several addresses:
     * a resized copy of a picture, the feed, the phone page (amp) and the later parts of a long page.
     *
     * @return list<string> the address itself first
     */
    public static function variants(string $from): array
    {
        $out = [$from];
        $plain = $from;
        for ($i = 0; $i < 3; $i++) {
            $next = (string) preg_replace('#(?:/(?:feed|amp|embed|trackback|rss2?|atom)|/page/\d{1,4}|/comment-page-\d{1,4})$#', '', $plain);
            if ($next === $plain || $next === '') {
                break;
            }
            $out[] = $plain = $next;
        }
        if (preg_match('/\.(?:jpe?g|png|gif|webp)(?:\.webp)?$/', $from) === 1) {
            $one = (string) preg_replace('/(\.(?:jpe?g|png|gif))\.webp$/', '$1', $from);
            $original = (string) preg_replace('/-(?:\d{2,5}x\d{2,5}|scaled|rotated)(\.[a-z]{3,4})$/', '$1', $one);
            array_push($out, $one, $original, (string) preg_replace('/(\.[a-z]{3,4})$/', '-scaled$1', $original));
        }

        return array_values(array_unique($out));
    }

    /**
     * W-1037: the lists of a WordPress site (a category, a tag, a writer, a month) are no pages of
     * their own here. Their addresses lead to the page with the news list, else to the front page.
     * Only a site that came from WordPress answers them.
     */
    private function listAddress(string $siteId, array $copy, string $path): ?string
    {
        if (preg_match('#^/(?:(?:category|tag|author)/.+|\d{4}(?:/\d{2}){0,2})$#', $path) !== 1
            || ! DB::table('site_redirects')->where('site_id', $siteId)->where('live', true)->where('from_path', 'like', '/?p%')->exists()) {
            return null;
        }
        foreach ((array) ($copy['pages'] ?? []) as $slug => $page) {
            if (empty($page['members']) && in_array('blog', array_column((array) ($page['blocks'] ?? []), 'kind'), true)) {
                return 'page:'.$slug;
            }
        }
        $front = (string) ($copy['front'] ?? '');

        return $front === '' ? null : 'page:'.$front;
    }

    /**
     * Where a visitor to an old address of a published site goes, or null. $base is the address
     * every link of the site starts with; $copy is the published copy.
     */
    public function target(object $site, array $copy, string $path, ?string $query, string $base): ?string
    {
        if (! $this->ready() || $site->published_at === null) {
            return null;
        }
        $from = self::normalize($path.($query !== null && $query !== '' ? '?'.$query : ''));
        if ($from === null) {
            return null;
        }
        $pages = (array) ($copy['pages'] ?? []);
        $read = fn (array $paths) => DB::table('site_redirects')->where('site_id', $site->id)->whereIn('from_path', $paths)->where('live', true)->pluck('to_path', 'from_path')->all();
        $tries = self::variants($from);
        $found = $read($tries);
        $to = null;
        foreach ($tries as $i => $try) {
            if (isset($found[$try])) {
                $to = (string) $found[$try];
                break;
            }
            // The feed or a later part of a page that kept its name.
            if ($i > 0 && isset($pages[substr($try, 1)])) {
                $to = 'page:'.substr($try, 1);
                break;
            }
        }
        $to ??= $this->listAddress((string) $site->id, $copy, end($tries) ?: $from);
        if ($to === null) {
            return null;
        }
        // A page that was renamed after the redirect was written is found by its own redirect.
        for ($hop = 0; $hop < self::HOPS && str_starts_with($to, 'page:') && ! isset($pages[substr($to, 5)]); $hop++) {
            $next = $read(['/'.substr($to, 5)])['/'.substr($to, 5)] ?? null;
            if (! is_string($next)) {
                return null;
            }
            $to = $next;
        }
        if (str_starts_with($to, 'page:')) {
            $slug = substr($to, 5);
            if (! isset($pages[$slug])) {
                return null;
            }

            return $slug === (string) ($copy['front'] ?? '') ? ($base === '' ? '/' : $base) : $base.'/'.$slug;
        }
        if (str_starts_with($to, 'file:')) {
            $id = substr($to, 5);

            return in_array($id, (array) ($copy['files'] ?? []), true) ? $base.'/files/'.$id : null;
        }

        return SafeLink::clean($to);
    }
}
