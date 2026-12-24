<?php

namespace App\Services\Sites;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1037: the published pages of a large site.
 *
 * A small site keeps its whole published copy in sites.published, as before. A site with more than
 * INLINE pages keeps there only what every page needs: the settings, the menu, the names and titles
 * of the pages and the blocks that are looked up from another address (forms, calendars, video
 * lists, the news page). The full page is one row of site_published_pages, read when a visitor opens that page.
 *
 * The copy names a version ("stored"). A publish writes the rows of a new version in chunks and
 * then changes sites.published in one write, so a visitor never reads half a publish. The version
 * before stays until the publish after, for a visitor who is reading at that moment.
 */
class PublishedPages
{
    /** Up to this many pages the whole copy stays in one row. */
    public const INLINE = 20;

    /** Pages read and written at a time. */
    public const CHUNK = 50;

    /** The kinds of block another address looks up in the copy: a form entry, an event, a video, the news page. */
    private const KEPT_KINDS = ['form', 'events', 'videos', 'blog'];

    public static function ready(): bool
    {
        $app = app();
        if ($app->bound('sites.published_pages.ready')) {
            return true;
        }
        $ok = Schema::hasTable('site_published_pages');
        if ($ok) {
            $app->instance('sites.published_pages.ready', true);
        }

        return $ok;
    }

    /** What sites.published keeps of one page of a large site. */
    public static function outline(array $page): array
    {
        $blocks = array_values(array_filter((array) ($page['blocks'] ?? []), fn ($b) => is_array($b) && in_array($b['kind'] ?? '', self::KEPT_KINDS, true)));

        return array_diff_key(['blocks' => $blocks] + $page, ['seo' => 1]);
    }

    /**
     * Writes one chunk of pages of a new version.
     *
     * @param  array<string, array<string, mixed>>  $pages  slug => page
     */
    public function write(string $siteId, string $version, array $pages): void
    {
        $rows = [];
        foreach ($pages as $slug => $page) {
            $rows[] = ['id' => (string) Str::uuid(), 'site_id' => $siteId, 'version' => $version, 'slug' => (string) $slug, 'page' => json_encode($page), 'created_at' => now()];
        }
        if ($rows !== []) {
            DB::table('site_published_pages')->insert($rows);
        }
    }

    /** Removes every version except the ones named. */
    public function keepOnly(string $siteId, array $versions): void
    {
        if (self::ready()) {
            DB::table('site_published_pages')->where('site_id', $siteId)->when($versions !== [], fn ($q) => $q->whereNotIn('version', $versions))->delete();
        }
    }

    /** The full page of a copy, from the copy itself or from its row. Null when the copy has no such page. */
    public function page(object $site, array $copy, string $slug): ?array
    {
        $page = ((array) ($copy['pages'] ?? []))[$slug] ?? null;
        if (! is_array($page)) {
            return null;
        }
        $version = self::version($copy);
        if ($version === null) {
            return $page;
        }
        $row = self::ready() ? DB::table('site_published_pages')->where('site_id', $site->id)->where('version', $version)->where('slug', $slug)->value('page') : null;
        $full = is_string($row) ? json_decode($row, true) : null;

        return is_array($full) ? $full : null;
    }

    /** The version of the pages a large copy names, or null for a copy that holds its pages itself. */
    public static function version(?array $copy): ?string
    {
        $v = $copy['stored'] ?? null;

        return is_string($v) && Str::isUuid($v) ? $v : null;
    }
}
