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
    /** The most redirects one site keeps. */
    public const MAX = 5000;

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
        $exists = DB::table('site_redirects')->where('site_id', $siteId)->where('from_path', $from)->exists();
        if (! $exists && DB::table('site_redirects')->where('site_id', $siteId)->count() >= self::MAX) {
            return false;
        }
        if ($exists) {
            DB::table('site_redirects')->where('site_id', $siteId)->where('from_path', $from)
                ->update(['to_path' => $to, 'import_id' => $importId, 'live' => false, 'updated_at' => now()]);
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

    /** @return list<array{id: string, from: string, to: string, live: bool}> */
    public function list(string $siteId): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('site_redirects')->where('site_id', $siteId)->orderBy('from_path')->limit(self::MAX)
            ->get(['id', 'from_path', 'to_path', 'live'])
            ->map(fn ($r) => ['id' => (string) $r->id, 'from' => (string) $r->from_path, 'to' => (string) $r->to_path, 'live' => (bool) $r->live])
            ->values()->all();
    }

    /** Makes every redirect of the site live. Called when the owner publishes. */
    public function publishAll(string $siteId): void
    {
        if ($this->ready()) {
            DB::table('site_redirects')->where('site_id', $siteId)->where('live', false)->update(['live' => true, 'updated_at' => now()]);
        }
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
        $to = DB::table('site_redirects')->where('site_id', $site->id)->where('from_path', $from)->where('live', true)->value('to_path');
        if (! is_string($to)) {
            return null;
        }
        if (str_starts_with($to, 'page:')) {
            $slug = substr($to, 5);
            if (! isset(((array) ($copy['pages'] ?? []))[$slug])) {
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
