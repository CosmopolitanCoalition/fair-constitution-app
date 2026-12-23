<?php

namespace App\Services\Sites;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1035: what a search engine and a link preview read of a node site.
 *
 * Before this row a public page had a title (the site title, or the page title and the site
 * title), the site description, og:title, og:site_name and og:type. This class adds:
 *   - a title and a description per page that the owner sets (else the page and site values);
 *   - a share card: og:image, og:url, og:description and the twitter card, with the picture the
 *     owner chose for the page, else for the site, else the first picture of the page;
 *   - structured data (schema.org microdata, so the page still loads no script) for the kind of
 *     the page: WebSite and the owner (Organization or Person) on the front page, then WebPage,
 *     AboutPage or ContactPage;
 *   - a canonical address, and "noindex" when the owner hides the site from search engines;
 *   - the sitemap (sitemap.xml) and the robots file (robots.txt) of the site.
 * Old addresses redirect through SiteRedirects (W-1034).
 *
 * The values are kept in the published copy, so a visitor reads what the owner published.
 */
class SiteSearch
{
    public const KINDS = ['page', 'about', 'contact'];

    private const SCHEMA_KIND = ['page' => 'WebPage', 'about' => 'AboutPage', 'contact' => 'ContactPage'];

    /** The key of the true answer in the container: it lives as long as the app does. */
    private const READY_KEY = 'sites.search.ready';

    /** True when this box has the columns of this row. Only a true answer is kept. */
    public static function ready(): bool
    {
        $app = app();
        if ($app->bound(self::READY_KEY)) {
            return true;
        }
        $ok = Schema::hasTable('site_pages') && Schema::hasColumn('site_pages', 'seo_title') && Schema::hasColumn('sites', 'share_file_id');
        if ($ok) {
            $app->instance(self::READY_KEY, true);
        }

        return $ok;
    }

    /** @return list<string> the page columns this row reads */
    public static function pageColumns(): array
    {
        return self::ready() ? ['seo_title', 'seo_description', 'share_file_id', 'page_kind'] : [];
    }

    /**
     * The search fields of a page from the editor, cleaned. Only the keys sent change.
     *
     * @param  list<string>  $fileIds  the pictures of the site
     * @return array<string, mixed>
     */
    public static function cleanPage(array $d, array $fileIds): array
    {
        if (! self::ready()) {
            return [];
        }
        $out = [];
        if (array_key_exists('seo_title', $d)) {
            $out['seo_title'] = self::line((string) ($d['seo_title'] ?? ''), 120) ?: null;
        }
        if (array_key_exists('seo_description', $d)) {
            $out['seo_description'] = self::line((string) ($d['seo_description'] ?? ''), 300) ?: null;
        }
        if (array_key_exists('share_file_id', $d)) {
            $out['share_file_id'] = self::file($d['share_file_id'], $fileIds);
        }
        if (array_key_exists('page_kind', $d)) {
            $kind = (string) ($d['page_kind'] ?? 'page');
            if (! in_array($kind, self::KINDS, true)) {
                throw new SiteRefused(__('Choose what kind of page this is.'));
            }
            $out['page_kind'] = $kind === 'page' ? null : $kind;
        }

        return $out;
    }

    /** The search fields of the site from the editor, cleaned. */
    public static function cleanSite(array $d, array $fileIds): array
    {
        if (! self::ready()) {
            return [];
        }
        $out = [];
        if (array_key_exists('share_file_id', $d)) {
            $out['share_file_id'] = self::file($d['share_file_id'], $fileIds);
        }
        if (array_key_exists('search_hidden', $d)) {
            $out['search_hidden'] = (bool) $d['search_hidden'];
        }

        return $out;
    }

    /** The search fields of one page row, for the copy and the editor. */
    public static function ofPage(object $p): array
    {
        return [
            'title' => (string) ($p->seo_title ?? ''),
            'description' => (string) ($p->seo_description ?? ''),
            'share' => isset($p->share_file_id) && $p->share_file_id !== null ? (string) $p->share_file_id : '',
            'kind' => in_array($p->page_kind ?? null, self::KINDS, true) ? (string) $p->page_kind : 'page',
        ];
    }

    /**
     * The head of one public page: the title, the description, the share card, the canonical
     * address and the structured data. $origin is the scheme and host the visitor used.
     *
     * @param  array<string, mixed>  $copy  the published copy (or the draft in the preview)
     * @param  list<array{kind: string, data: array<string, mixed>}>  $blocks  the blocks the page shows
     * @return array<string, mixed>
     */
    public function head(object $site, array $copy, string $slug, array $page, SiteContext $ctx, string $origin, bool $preview): array
    {
        $siteTitle = (string) ($copy['title'] ?? '');
        $isFront = $slug === (string) ($copy['front'] ?? '');
        $seo = is_array($page['seo'] ?? null) ? $page['seo'] : [];
        $pageTitle = (string) ($page['title'] ?? '');
        $title = trim((string) ($seo['title'] ?? '')) !== '' ? (string) $seo['title'] : ($isFront ? $siteTitle : $pageTitle.' - '.$siteTitle);
        $description = trim((string) ($seo['description'] ?? '')) !== '' ? (string) $seo['description'] : (string) ($copy['description'] ?? '');
        $url = $origin.$ctx->pageUrl($slug);

        $image = null;
        foreach ([(string) ($seo['share'] ?? ''), (string) ($copy['share'] ?? '')] as $id) {
            if ($id !== '' && $ctx->hasFile($id)) {
                $image = $origin.$ctx->fileUrl($id);
                break;
            }
        }
        if ($image === null) {
            foreach ((array) ($page['blocks'] ?? []) as $b) {
                $file = is_array($b) && in_array($b['kind'] ?? '', ['picture'], true) ? ($b['data']['file'] ?? null) : null;
                if (is_string($file) && $ctx->hasFile($file)) {
                    $image = $origin.$ctx->fileUrl($file);
                    break;
                }
            }
        }

        $kind = in_array($seo['kind'] ?? null, self::KINDS, true) ? (string) $seo['kind'] : 'page';
        // Structured data as schema.org microdata: the page loads no script, not even a data block.
        $items = [];
        $clean = fn (array $props) => array_filter($props, fn ($v) => $v !== null && $v !== '');
        if ($isFront) {
            $items[] = ['type' => 'WebSite', 'props' => $clean(['name' => $siteTitle, 'url' => $url, 'description' => $description])];
            $items[] = ['type' => (string) $site->owner_type === 'user' ? 'Person' : 'Organization', 'props' => $clean(['name' => $siteTitle, 'url' => $url, 'image' => $image])];
        }
        $items[] = ['type' => self::SCHEMA_KIND[$kind], 'props' => $clean([
            'name' => $isFront ? $siteTitle : $pageTitle, 'url' => $url, 'description' => $description, 'image' => $image,
            'dateModified' => $site->published_at !== null && ! $preview ? \Illuminate\Support\Carbon::parse($site->published_at)->toIso8601String() : null,
        ])];

        return [
            'title' => mb_substr($title, 0, 200),
            'description' => mb_substr($description, 0, 300),
            'url' => $url,
            'image' => $image,
            'card' => $image !== null ? 'summary_large_image' : 'summary',
            'hidden' => $preview || ! empty($copy['search_hidden']),
            'items' => $items,
            'og_type' => $isFront ? 'website' : 'article',
            // W-1107: the verification marks of the search services, on the front page of the published copy only.
            'verify' => $isFront && ! $preview ? SiteSearchServices::tags($copy) : [],
        ];
    }

    /** The sitemap of a published site: every page of the published copy. */
    public function sitemap(object $site, array $copy, string $origin, string $base): string
    {
        $ctx = new SiteContext((string) $site->id, (string) $site->owner_type, (string) $site->owner_id, $base,
            array_map('strval', array_keys((array) ($copy['pages'] ?? []))), [], [], (string) ($copy['front'] ?? ''));
        $day = $site->published_at !== null ? substr((string) \Illuminate\Support\Carbon::parse($site->published_at)->toIso8601String(), 0, 10) : null;
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        if (empty($copy['search_hidden'])) {
            foreach ((array) ($copy['pages'] ?? []) as $slug => $page) {
                if (! empty($page['members'])) {
                    continue; // W-1045: a page for members only is not listed
                }
                $out .= '  <url><loc>'.htmlspecialchars($origin.$ctx->pageUrl((string) $slug), ENT_XML1).'</loc>'.($day !== null ? '<lastmod>'.$day.'</lastmod>' : '').'</url>'."\n";
            }
        }

        return $out.'</urlset>'."\n";
    }

    /** The robots file of a published site. */
    public function robots(array $copy, string $origin, string $base): string
    {
        if (! empty($copy['search_hidden'])) {
            return "User-agent: *\nDisallow: /\n";
        }

        return __("User-agent: *\nAllow: /\n\nSitemap: :origin:base", ['origin' => $origin, 'base' => $base])."/sitemap.xml\n";
    }

    private static function line(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain($text, $max * 2))), 0, $max);
    }

    private static function file(mixed $id, array $fileIds): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = is_string($id) && Str::isUuid($id) ? strtolower($id) : '';
        if (! in_array($id, $fileIds, true)) {
            throw new SiteRefused(__('Choose a picture of this site for the share card.'));
        }

        return $id;
    }
}
