<?php

namespace App\Services\Sites\Import;

use App\Models\User;
use App\Services\Articles\ArticleRefused;
use App\Services\Articles\Articles;
use App\Services\Feed\PostMedia;
use App\Services\Sites\SiteBlocks;
use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SiteRedirects;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1034: brings a WordPress site into a draft node site.
 *
 * Input: the export file of WordPress (Tools > Export, all content) and the media folder
 * (wp-content/uploads). Output: the site of one owner, as a DRAFT:
 *   - every picture of the media folder the export names, as a file of the site;
 *   - every page as a page of the site, its Elementor layout or its HTML read into blocks
 *     (ElementorToBlocks, HtmlToBlocks). A site holds Sites::MAX_PAGES pages, so a page past that
 *     number becomes an article draft of the owner, and the report says so;
 *   - every post as an article draft of the owner (the Articles of lane long-posts);
 *   - the menu of WordPress as the menu of the site;
 *   - a redirect for each old address (page, post, picture, and /?p=<number>).
 * The importer never publishes. The site, its articles and its redirects stay drafts until the
 * owner publishes them. A published site keeps its published copy unchanged.
 *
 * The work is one step per item, each committed with the import row, so a stopped import goes on
 * from the next item on the next run (resume by the same file). The report lists every page and
 * post with what was mapped and what was not.
 */
class WordPressImport
{
    /** The kinds of item the importer reads. Other kinds are counted in the report. */
    private const CONTENT_TYPES = ['page', 'post'];

    /** W-1048: the item types of The Events Calendar, and the mark of an event this import made. */
    private const EVENT_TYPE = 'tribe_events';

    private const VENUE_TYPE = 'tribe_venue';

    private const EVENT_SOURCE = 'wordpress';

    private const MAX_VENUES = 2000;

    /** Item states of WordPress that are not content: a revision, the trash, an unsaved start. */
    private const SKIP_STATES = ['trash', 'auto-draft', 'inherit'];

    /** @var array<string, string> picture key => site file id */
    private array $media = [];

    /** @var array<string, string> picture key => local path */
    private array $local = [];

    /** @var array<string, string> old path => new target */
    private array $links = [];

    private string $oldHost = '';

    public function __construct(
        private readonly Sites $sites,
        private readonly SiteOwners $owners,
        private readonly SiteBlocks $blocks,
        private readonly SiteRedirects $redirects,
        private readonly WxrReader $reader,
    ) {}

    public function ready(): bool
    {
        return $this->sites->ready() && Schema::hasTable('site_imports') && $this->redirects->ready();
    }

    /**
     * Makes or finds the import row of this file for this owner. A row of the same file that did
     * not finish is answered again, so the next run goes on where the last one stopped.
     */
    public function start(User $by, string $ownerType, string $ownerId, string $xmlPath, string $sourceName): string
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for site imports yet.'));
        }
        if (! $this->owners->mayEdit($by, $ownerType, $ownerId)) {
            throw new SiteRefused(__('You cannot make a site for that owner.'));
        }
        $channel = $this->reader->channel($xmlPath);
        if ($channel['wp_ns'] === '') {
            throw new SiteRefused(__('This file is not a WordPress export.'));
        }
        $sha = (string) hash_file('sha256', $xmlPath);
        $open = DB::table('site_imports')->where('kind', 'wordpress')->where('created_by', (string) $by->getKey())
            ->where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('source_sha256', $sha)
            ->whereIn('state', ['uploading', 'queued', 'running', 'failed'])->orderByDesc('created_at')->value('id');
        if (is_string($open)) {
            return $open;
        }
        $id = (string) Str::uuid();
        DB::table('site_imports')->insert([
            'id' => $id, 'kind' => 'wordpress', 'site_id' => null, 'owner_type' => $ownerType, 'owner_id' => $ownerId,
            'source_name' => mb_substr($sourceName, 0, 180), 'source_sha256' => $sha, 'state' => 'queued',
            'report' => json_encode(self::emptyReport()), 'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * Runs (or goes on with) one import. $progress gets (done, total, what) after each item.
     *
     * @param  callable(int, int, string): void|null  $progress
     * @return array<string, mixed> the report
     */
    public function run(string $importId, User $by, string $xmlPath, ?string $mediaDir, ?string $slug = null, ?callable $progress = null): array
    {
        $row = DB::table('site_imports')->where('id', $importId)->where('kind', 'wordpress')->first();
        if ($row === null || (string) $row->created_by !== (string) $by->getKey()) {
            throw new SiteRefused(__('That import was not found.'));
        }
        $report = json_decode((string) ($row->report ?? ''), true) ?: self::emptyReport();
        if ((string) $row->state === 'done') {
            return $report;
        }
        try {
            return $this->work($row, $report, $by, $xmlPath, $mediaDir, $slug, $progress);
        } catch (\Throwable $e) {
            DB::table('site_imports')->where('id', $importId)->update([
                'state' => 'failed', 'message' => mb_substr($e instanceof SiteRefused ? $e->getMessage() : __('The import stopped: :error', ['error' => $e->getMessage()]), 0, 300), 'updated_at' => now(),
            ]);
            throw $e;
        }
    }

    /** The report as stored, for the page that shows it. */
    public function view(User $by, string $importId): ?array
    {
        if (! Schema::hasTable('site_imports') || ! Str::isUuid($importId)) {
            return null;
        }
        $row = DB::table('site_imports')->where('id', strtolower($importId))->where('created_by', (string) $by->getKey())->first();
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id, 'kind' => (string) $row->kind, 'state' => (string) $row->state,
            'site_id' => $row->site_id !== null ? (string) $row->site_id : null,
            'source' => (string) $row->source_name, 'done' => (int) $row->done_items, 'total' => (int) $row->total_items,
            'message' => (string) ($row->message ?? ''),
            'report' => json_decode((string) ($row->report ?? ''), true) ?: self::emptyReport(),
        ];
    }

    /** @return array<string, mixed> */
    public static function emptyReport(): array
    {
        return ['done' => [], 'media' => [], 'pages' => [], 'items' => [], 'media_not_mapped' => [], 'menu' => null, 'other' => [], 'home_page_id' => null, 'events' => [], 'events_calendar_id' => null];
    }

    private function work(object $row, array $report, User $by, string $xmlPath, ?string $mediaDir, ?string $slug, ?callable $progress): array
    {
        $channel = $this->reader->channel($xmlPath);
        $this->oldHost = strtolower((string) parse_url($channel['link'], PHP_URL_HOST));
        $site = $this->siteFor($row, $report, $by, $channel, $slug);

        // Pass 1: the index. Only titles, names, addresses and picture addresses are kept.
        $attachments = [];
        $content = [];
        $menuItems = [];
        $other = [];
        $events = [];
        $venues = [];
        foreach ($this->reader->items($xmlPath) as $item) {
            $type = (string) $item['type'];
            if ($type === 'attachment') {
                if ($item['attachment_url'] !== '') {
                    $attachments[(int) $item['id']] = ['url' => (string) $item['attachment_url'], 'link' => (string) $item['link']];
                }
            } elseif ($type === 'nav_menu_item') {
                $menu = '';
                foreach ($item['categories'] as $c) {
                    if ($c['domain'] === 'nav_menu') {
                        $menu = $c['slug'];
                    }
                }
                $menuItems[] = [
                    'menu' => $menu, 'order' => (int) $item['order'], 'title' => (string) $item['title'],
                    'kind' => (string) ($item['meta']['_menu_item_type'] ?? ''), 'object' => (string) ($item['meta']['_menu_item_object'] ?? ''),
                    'object_id' => (int) ($item['meta']['_menu_item_object_id'] ?? 0), 'url' => (string) ($item['meta']['_menu_item_url'] ?? ''),
                    'parent' => (int) ($item['meta']['_menu_item_menu_item_parent'] ?? 0),
                ];
            } elseif (in_array($type, self::CONTENT_TYPES, true) && ! in_array($item['status'], self::SKIP_STATES, true)) {
                $content[(int) $item['id']] = [
                    'type' => $type, 'title' => (string) $item['title'], 'name' => (string) $item['name'], 'link' => (string) $item['link'],
                    'status' => (string) $item['status'], 'order' => (int) $item['order'], 'parent' => (int) $item['parent'],
                ];
            } elseif ($type === self::EVENT_TYPE && ! in_array($item['status'], self::SKIP_STATES, true)) {
                // W-1048: an event of The Events Calendar. Only its number is kept here.
                $events[(int) $item['id']] = true;
            } elseif ($type === self::VENUE_TYPE) {
                if (count($venues) < self::MAX_VENUES) {
                    $venues[(int) $item['id']] = mb_substr(trim(implode(', ', array_filter([
                        html_entity_decode((string) $item['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        (string) ($item['meta']['_VenueAddress'] ?? ''), (string) ($item['meta']['_VenueCity'] ?? ''),
                    ], fn ($v) => trim($v) !== ''))), 0, 200);
                }
            } elseif ($type !== '') {
                $other[$type] = ($other[$type] ?? 0) + 1;
            }
        }
        $report['other'] = $other;
        $report['events'] ??= [];
        $total = count($attachments) + count($content) + count($events) + 1;
        DB::table('site_imports')->where('id', $row->id)->update(['state' => 'running', 'total_items' => $total, 'message' => null, 'updated_at' => now()]);

        $this->indexMedia($mediaDir, $attachments);
        $plan = $this->plan($site, $report, $content, $menuItems);

        $done = count($report['done']);
        $tell = function (string $what) use (&$done, $total, $progress) {
            if ($progress !== null) {
                $progress($done, $total, $what);
            }
        };

        // The pictures, one committed step each.
        foreach ($attachments as $wpId => $a) {
            $key = 'a'.$wpId;
            if (isset($report['done'][$key])) {
                continue;
            }
            $this->picture($by, $site, $report, $wpId, $a);
            $report['done'][$key] = true;
            $done++;
            $this->save($row->id, $report, $done);
            $tell(__('picture :name', ['name' => basename((string) parse_url($a['url'], PHP_URL_PATH))]));
        }
        foreach ($report['media'] as $k => $id) {
            $this->media[$k] = $id;
        }

        // The pages and the posts, one committed step each. The content is read again, one item at a time.
        foreach ($this->reader->items($xmlPath) as $item) {
            $wpId = (int) $item['id'];
            if (! isset($content[$wpId])) {
                continue;
            }
            $key = 'c'.$wpId;
            if (isset($report['done'][$key])) {
                continue;
            }
            $site = DB::table('sites')->where('id', $site->id)->first();
            $entry = $plan[$wpId]['as'] === 'page'
                ? $this->page($by, $site, $report, $item, $plan[$wpId])
                : $this->article($by, $site, $item, $plan[$wpId]);
            $report['items'][] = $entry;
            $report['done'][$key] = true;
            $done++;
            $this->save($row->id, $report, $done);
            $tell($item['type'].' '.$item['title']);
        }

        // W-1048: the events, one committed step each, into a calendar of the owner of the site.
        if ($events !== []) {
            foreach ($this->reader->items($xmlPath) as $item) {
                $wpId = (int) $item['id'];
                $key = 'e'.$wpId;
                if (! isset($events[$wpId]) || (string) $item['type'] !== self::EVENT_TYPE || isset($report['done'][$key])) {
                    continue;
                }
                DB::transaction(function () use ($row, $by, $site, &$report, $item, $venues, $key, &$done) {
                    $report['events'][] = $this->event($by, $site, $report, $item, $venues);
                    $report['done'][$key] = true;
                    $done++;
                    $this->save($row->id, $report, $done);
                });
                $tell(__('event :name', ['name' => $item['title']]));
            }
        }

        // The menu, last: it names the pages made above.
        if (! isset($report['done']['menu'])) {
            $site = DB::table('sites')->where('id', $site->id)->first();
            $report['menu'] = $this->menu($by, $site, $report, $menuItems, $plan);
            $report['done']['menu'] = true;
            $done++;
            $this->save($row->id, $report, $done);
            $tell('menu');
        }

        DB::table('site_imports')->where('id', $row->id)->update(['state' => 'done', 'updated_at' => now()]);

        return $report;
    }

    /** The site of the owner, made as a draft when the owner has none. */
    private function siteFor(object $row, array &$report, User $by, array $channel, ?string $slug): object
    {
        if ($row->site_id !== null) {
            $site = DB::table('sites')->where('id', $row->site_id)->first();
            if ($site !== null) {
                return $site;
            }
        }
        $site = DB::table('sites')->where('owner_type', $row->owner_type)->where('owner_id', $row->owner_id)->first();
        if ($site === null) {
            $slug = $slug !== null && trim($slug) !== '' ? $slug : $this->freeSiteSlug((string) ($this->oldHost ?: $channel['title']));
            $title = trim(html_entity_decode($channel['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: __('Imported site');
            $siteId = $this->sites->create($by, (string) $row->owner_type, (string) $row->owner_id, $slug, mb_substr($title, 0, 120));
            $site = DB::table('sites')->where('id', $siteId)->first();
            // The empty front page the new site starts with takes the first page of the import.
            $report['home_page_id'] = (string) $site->front_page_id;
            $description = trim(html_entity_decode($channel['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($description !== '') {
                DB::table('sites')->where('id', $siteId)->update(['description' => mb_substr($description, 0, 300)]);
            }
        }
        DB::table('site_imports')->where('id', $row->id)->update(['site_id' => $site->id, 'report' => json_encode($report), 'updated_at' => now()]);

        return $site;
    }

    private function freeSiteSlug(string $from): string
    {
        $base = trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($from))), '-');
        $base = substr($base !== '' ? $base : 'imported-site', 0, 34);
        $base = rtrim($base, '-');
        if (strlen($base) < 3) {
            $base = 'site-'.$base;
        }
        $slug = $base;
        for ($i = 2; DB::table('sites')->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /**
     * Which item becomes a page and which an article, the name of each page, and the old address of
     * each item. The plan is the same on every run, so a resumed run makes the same names.
     *
     * @return array<int, array<string, mixed>>
     */
    private function plan(object $site, array $report, array $content, array $menuItems): array
    {
        $pages = array_filter($content, fn ($c) => $c['type'] === 'page');
        uasort($pages, fn ($a, $b) => [$a['parent'], $a['order']] <=> [$b['parent'], $b['order']]);
        $inMenu = array_column(array_filter($menuItems, fn ($m) => $m['kind'] === 'post_type'), 'object_id');
        // The front page: the page at the old site's own address, else the page named home, else the first page.
        $front = null;
        foreach ($pages as $id => $p) {
            if ((self::path($p['link']) ?? '/') === '/' || $p['name'] === 'home') {
                $front = $id;
                break;
            }
        }
        $front ??= array_key_first($pages);
        // Pages of the menu first, so the pages a visitor finds stay pages when the site is full.
        $ordered = [];
        if ($front !== null) {
            $ordered[$front] = $pages[$front];
        }
        foreach ($inMenu as $id) {
            if (isset($pages[$id])) {
                $ordered[$id] = $pages[$id];
            }
        }
        $ordered += $pages;

        $taken = DB::table('site_pages')->where('site_id', $site->id)->pluck('slug')->map(fn ($v) => (string) $v)->all();
        $room = Sites::MAX_PAGES - count($taken) + ($report['home_page_id'] !== null ? 1 : 0);
        if ($report['home_page_id'] !== null) {
            $taken = array_values(array_diff($taken, ['home']));
        }
        // A page made on an earlier run keeps its name.
        foreach ($report['pages'] as $made) {
            $taken = array_values(array_diff($taken, [(string) $made['slug']]));
        }
        $plan = [];
        foreach ($ordered as $id => $p) {
            $old = self::path($p['link']);
            if ($room > 0) {
                $slug = (string) ($report['pages'][(string) $id]['slug'] ?? $this->freePageSlug($p['name'] !== '' ? $p['name'] : $p['title'], $taken));
                $taken[] = $slug;
                $room--;
                $plan[$id] = ['as' => 'page', 'slug' => $slug, 'old' => $old, 'front' => $id === $front];
                if ($old !== null) {
                    $this->links[$old] = 'page:'.$slug;
                }
            } else {
                $plan[$id] = ['as' => 'article', 'old' => $old, 'front' => false, 'why' => __('the site holds up to :max pages, so this page is an article draft', ['max' => Sites::MAX_PAGES])];
            }
        }
        foreach ($content as $id => $c) {
            if ($c['type'] === 'post') {
                $plan[$id] = ['as' => 'article', 'old' => self::path($c['link']), 'front' => false];
            }
        }

        return $plan;
    }

    private function freePageSlug(string $from, array $taken): string
    {
        $base = trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9-]+/', '-', Str::slug($from))), '-');
        $base = rtrim(substr($base, 0, 34), '-');
        if (preg_match(Sites::PAGE_SLUG, $base) !== 1 || $base === 'files') {
            $base = 'page';
        }
        $slug = $base;
        for ($i = 2; in_array($slug, $taken, true) || $slug === 'files'; $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    /** The old address of an item as a path, or null. */
    private static function path(string $link): ?string
    {
        if ($link === '') {
            return null;
        }
        $p = parse_url($link);
        $path = '/'.trim(strtolower(rawurldecode((string) ($p['path'] ?? ''))), '/');

        return isset($p['query']) ? SiteRedirects::normalize($link) : $path;
    }

    /** Lists the files of the media folder by their path under uploads and by their name. Bounded. */
    private function indexMedia(?string $mediaDir, array $attachments): void
    {
        $this->local = [];
        if ($mediaDir === null || ! is_dir($mediaDir)) {
            return;
        }
        $root = rtrim(str_replace('\\', '/', (string) realpath($mediaDir)), '/');
        $byName = [];
        $seen = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (++$seen > 200000) {
                break; // a media folder this large is not a WordPress uploads folder
            }
            if ($f->isFile() && ! $f->isLink()) {
                $rel = strtolower(substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1));
                $byName[$rel] = $f->getPathname();
                $byName[basename($rel)] ??= $f->getPathname();
            }
        }
        foreach ($attachments as $a) {
            $key = self::pictureKey($a['url']);
            $rel = self::uploadsPath($a['url']);
            $path = $byName[$rel] ?? $byName[basename($rel)] ?? null;
            if ($path !== null) {
                $this->local[$key] = $path;
            }
        }
    }

    /** The path under wp-content/uploads, lower case. */
    private static function uploadsPath(string $url): string
    {
        $path = strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
        $at = strpos($path, '/uploads/');

        return ltrim($at === false ? $path : substr($path, $at + 9), '/');
    }

    /** One key for a picture and its resized copies (photo-300x200.jpg, photo-scaled.jpg = photo.jpg). */
    public static function pictureKey(string $url): string
    {
        $rel = self::uploadsPath($url);

        return (string) preg_replace('/-(?:\d{2,5}x\d{2,5}|scaled|rotated|e\d{10,})(\.[a-z0-9]{2,5})$/', '$1', $rel);
    }

    private function picture(User $by, object $site, array &$report, int $wpId, array $a): void
    {
        $key = self::pictureKey($a['url']);
        $name = basename((string) parse_url($a['url'], PHP_URL_PATH));
        $path = $this->local[$key] ?? null;
        if ($path === null) {
            $report['media_not_mapped'][] = ['name' => $name, 'why' => __('not in the media folder')];

            return;
        }
        $type = PostMedia::typeOf($name);
        if ($type === null || $type[0] !== 'picture') {
            $report['media_not_mapped'][] = ['name' => $name, 'why' => __('a site keeps pictures only')];

            return;
        }
        try {
            $id = $this->sites->upload($by, $site, new UploadedFile($path, $name, null, null, true), false);
        } catch (SiteRefused $e) {
            $report['media_not_mapped'][] = ['name' => $name, 'why' => $e->getMessage()];

            return;
        }
        $report['media'][$key] = $id;
        $this->media[$key] = $id;
        $old = SiteRedirects::normalize($a['url']);
        if ($old !== null) {
            $this->redirects->put((string) $site->id, $old, 'file:'.$id, null);
        }
        if ($a['link'] !== '' && ($p = self::path($a['link'])) !== null && $p !== '/') {
            $this->redirects->put((string) $site->id, $p, 'file:'.$id, null);
        }
        $this->redirects->put((string) $site->id, '/?attachment_id='.$wpId, 'file:'.$id, null);
    }

    /** A link of the content: an address of the old site that names an imported page becomes page:<name>. */
    private function link(string $href): string
    {
        $host = strtolower((string) parse_url($href, PHP_URL_HOST));
        if ($host !== '' && $host !== $this->oldHost && $host !== 'www.'.$this->oldHost && 'www.'.$host !== $this->oldHost) {
            return $href;
        }
        $path = self::path($href);

        return $path !== null && isset($this->links[$path]) ? $this->links[$path] : $href;
    }

    /** @return array<string, mixed> the report line of the page */
    private function page(User $by, object $site, array &$report, array $item, array $plan): array
    {
        $converted = $this->convert($item, fn (string $url) => $this->media[self::pictureKey($url)] ?? null);
        $ctx = new SiteContext(
            (string) $site->id, (string) $site->owner_type, (string) $site->owner_id, '',
            array_values(array_unique(array_merge(DB::table('site_pages')->where('site_id', $site->id)->pluck('slug')->map(fn ($v) => (string) $v)->all(), array_map(fn ($l) => substr($l, 5), array_filter($this->links, fn ($l) => str_starts_with($l, 'page:')))))),
            $this->sites->files($site)->pluck('id')->map(fn ($v) => (string) $v)->all(),
        );
        [$blocks, $mapped, $notMapped] = $this->clean($converted['blocks'], $converted['not_mapped'], $ctx);
        $title = $this->title($item);
        $slug = (string) $plan['slug'];
        $pageId = $report['pages'][(string) $item['id']]['id'] ?? null;
        DB::transaction(function () use ($by, $site, &$report, $item, $plan, $title, $slug, $blocks, &$pageId) {
            if ($pageId === null && $plan['front'] && $report['home_page_id'] !== null) {
                $pageId = (string) $report['home_page_id'];
                $report['home_page_id'] = null;
            }
            if ($pageId === null) {
                $pageId = $this->sites->addPage($by, $site, $title, $slug);
            }
            // The blocks were cleaned one by one above, with every page of the plan known.
            DB::table('site_pages')->where('id', $pageId)->update(['title' => $title, 'slug' => $slug, 'blocks' => json_encode($blocks), 'updated_at' => now()]);
            if ($plan['front']) {
                DB::table('sites')->where('id', $site->id)->update(['front_page_id' => $pageId, 'updated_at' => now()]);
            }
            $report['pages'][(string) $item['id']] = ['id' => $pageId, 'slug' => $slug];
            $this->oldAddresses($site, $item, 'page:'.$slug, $plan);
        });

        return [
            'id' => (int) $item['id'], 'type' => (string) $item['type'], 'title' => $title, 'state' => (string) $item['status'],
            'as' => 'page', 'old' => $plan['old'], 'new' => $plan['front'] ? '/' : '/'.$slug,
            'source' => $converted['source'], 'mapped' => $mapped, 'not_mapped' => $notMapped,
        ];
    }

    /** @return array<string, mixed> the report line of the article */
    private function article(User $by, object $site, array $item, array $plan): array
    {
        $articles = app(Articles::class);
        $title = $this->title($item);
        $writer = in_array((string) $site->owner_type, ['user', 'organization'], true) ? [(string) $site->owner_type, (string) $site->owner_id] : ['user', (string) $by->getKey()];
        if (! $articles->ready()) {
            return ['id' => (int) $item['id'], 'type' => (string) $item['type'], 'title' => $title, 'state' => (string) $item['status'], 'as' => 'none',
                'old' => $plan['old'], 'new' => null, 'source' => 'none', 'mapped' => [], 'not_mapped' => [__('this box has no articles yet')]];
        }
        try {
            $postId = $articles->create($by, $writer[0], $writer[1], $title);
        } catch (ArticleRefused $e) {
            return ['id' => (int) $item['id'], 'type' => (string) $item['type'], 'title' => $title, 'state' => (string) $item['status'], 'as' => 'none',
                'old' => $plan['old'], 'new' => null, 'source' => 'none', 'mapped' => [], 'not_mapped' => [$e->getMessage()]];
        }
        // A picture of a post becomes a picture of the article (one copy per article).
        $own = [];
        $pictureFor = function (string $url) use ($by, $postId, &$own): ?string {
            $key = self::pictureKey($url);
            if (isset($own[$key])) {
                return $own[$key];
            }
            $path = $this->local[$key] ?? null;
            if ($path === null) {
                return null;
            }
            $added = app(PostMedia::class)->add((string) $by->getKey(), $postId, new UploadedFile($path, basename($path), null, null, true));

            return isset($added['id']) ? ($own[$key] = (string) $added['id']) : null;
        };
        $converted = $this->convert($item, $pictureFor);
        $row = DB::table('feed_posts')->where('id', $postId)->first();
        $ctx = new SiteContext('', $writer[0], $writer[1], '', [], $articles->pictureIds($postId));
        [$blocks, $mapped, $notMapped] = $this->clean($converted['blocks'], $converted['not_mapped'], $ctx, Articles::KINDS);
        if (isset($plan['why'])) {
            array_unshift($notMapped, $plan['why']);
        }
        $excerpt = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $item['excerpt'])));
        $articles->save($by, $row, ['blocks' => $blocks] + ($excerpt !== '' ? ['summary' => mb_substr($excerpt, 0, 400)] : []));
        $slug = (string) DB::table('feed_posts')->where('id', $postId)->value('article_slug');
        $address = rtrim((string) config('app.url'), '/').'/articles/'.$slug;
        DB::transaction(fn () => $this->oldAddresses($site, $item, $address, $plan));

        return [
            'id' => (int) $item['id'], 'type' => (string) $item['type'], 'title' => $title, 'state' => (string) $item['status'],
            'as' => 'article', 'article_id' => $postId, 'old' => $plan['old'], 'new' => '/articles/'.$slug,
            'source' => $converted['source'], 'mapped' => $mapped, 'not_mapped' => $notMapped,
        ];
    }

    /** The redirects of one item: its address, and /?p=<number> or /?page_id=<number>. */
    private function oldAddresses(object $site, array $item, string $to, array $plan): void
    {
        $id = (string) $site->id;
        if ($plan['old'] !== null && $plan['old'] !== '/') {
            $this->redirects->put($id, $plan['old'], $to, null);
        }
        $this->redirects->put($id, ($item['type'] === 'page' ? '/?page_id=' : '/?p=').(int) $item['id'], $to, null);
        if ($item['type'] === 'page') {
            $this->redirects->put($id, '/?p='.(int) $item['id'], $to, null);
        }
    }

    /**
     * The blocks of one item, from its Elementor layout when it has one, else from its HTML.
     *
     * @return array{blocks: list<array<string, mixed>>, not_mapped: list<string>, source: string}
     */
    private function convert(array $item, callable $picture): array
    {
        $data = $item['meta']['_elementor_data'] ?? null;
        $link = fn (string $href) => $this->link($href);
        if (($item['meta']['_elementor_edit_mode'] ?? '') === 'builder' && ElementorToBlocks::looksLikeElementor($data)) {
            $out = (new ElementorToBlocks)->convert((string) $data, $picture, $link);

            return ['blocks' => $out['blocks'], 'not_mapped' => $out['not_mapped'], 'source' => 'elementor'];
        }
        $out = (new HtmlToBlocks)->convert((string) $item['content'], $picture, $link);

        return ['blocks' => $out['blocks'], 'not_mapped' => $out['not_mapped'], 'source' => 'html'];
    }

    /**
     * Each block cleaned through the block registry, one by one. A block the registry refuses is
     * named in "not mapped" with the reason, and the page keeps the others.
     *
     * @param  list<string>|null  $kinds  the kinds allowed (an article allows fewer)
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>, 2: list<string>}
     */
    private function clean(array $blocks, array $notMapped, SiteContext $ctx, ?array $kinds = null): array
    {
        $out = [];
        $mapped = [];
        foreach ($blocks as $b) {
            $kind = (string) ($b['kind'] ?? '');
            if ($kinds !== null && ! in_array($kind, $kinds, true)) {
                $notMapped[] = __('a :kind (an article has no :kind block)', ['kind' => $kind]);

                continue;
            }
            if (count($out) >= SiteBlocks::MAX_BLOCKS) {
                $notMapped[] = __('the blocks after number :max (a page holds :max)', ['max' => SiteBlocks::MAX_BLOCKS]);
                break;
            }
            try {
                $clean = $this->blocks->cleanList([$b], $ctx);
            } catch (SiteRefused $e) {
                $notMapped[] = 'a '.$kind.': '.preg_replace('/^Block 1: /', '', $e->getMessage());

                continue;
            }
            $out[] = $clean[0];
            $mapped[$kind] = ($mapped[$kind] ?? 0) + 1;
        }

        return [$out, $mapped, array_values(array_unique($notMapped))];
    }

    private function menu(User $by, object $site, array $report, array $menuItems, array $plan): array
    {
        $pageIds = [];
        foreach ($report['pages'] as $wpId => $p) {
            $pageIds[(int) $wpId] = (string) $p['id'];
        }
        $front = null;
        foreach ($plan as $wpId => $p) {
            if ($p['front'] && isset($pageIds[$wpId])) {
                $front = $pageIds[$wpId];
            }
        }
        // The menu of WordPress with the most items is the site menu.
        $counts = [];
        foreach ($menuItems as $m) {
            $counts[$m['menu']] = ($counts[$m['menu']] ?? 0) + 1;
        }
        arsort($counts);
        $chosen = array_key_first($counts);
        $items = array_values(array_filter($menuItems, fn ($m) => $m['menu'] === $chosen));
        usort($items, fn ($a, $b) => $a['order'] <=> $b['order']);
        $menu = [];
        $notMapped = [];
        foreach ($items as $m) {
            if ($m['kind'] === 'post_type' && isset($pageIds[$m['object_id']])) {
                if (! in_array($pageIds[$m['object_id']], $menu, true)) {
                    $menu[] = $pageIds[$m['object_id']];
                }
                if ($m['parent'] !== 0) {
                    $notMapped[] = __(':item: a sub-menu item, shown in the one menu row', ['item' => $m['title'] !== '' ? $m['title'] : __('an item')]);
                }

                continue;
            }
            $what = $m['title'] !== '' ? $m['title'] : ($m['url'] !== '' ? $m['url'] : $m['object']);
            $notMapped[] = $what.': '.match ($m['kind']) {
                'custom' => __('a link to an address (the site menu names pages of the site)'),
                'taxonomy' => __('a category or tag list'),
                default => __('a post or an item that is not a page of the site'),
            };
        }
        if ($items === []) {
            // No menu in the export: every imported page, in the order of the plan.
            foreach ($plan as $wpId => $p) {
                if ($p['as'] === 'page' && isset($pageIds[$wpId])) {
                    $menu[] = $pageIds[$wpId];
                }
            }
        }
        $all = DB::table('site_pages')->where('site_id', $site->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $menu = array_values(array_filter($menu, fn ($id) => in_array($id, $all, true)));
        $front ??= (string) $site->front_page_id;
        if ($menu !== [] && in_array($front, $all, true)) {
            $this->sites->saveMenu($by, $site, $menu, $front);
        }
        // An empty front page the import did not use is removed when the import made other pages.
        if ($report['home_page_id'] !== null && count($all) > 1 && $front !== $report['home_page_id']) {
            $this->sites->removePage($by, DB::table('sites')->where('id', $site->id)->first(), (string) $report['home_page_id']);
        }

        return ['name' => (string) ($chosen ?? ''), 'pages' => count($menu), 'not_mapped' => array_values(array_unique($notMapped))];
    }

    /**
     * W-1048: one event of The Events Calendar becomes one event in a calendar of the owner. The
     * calendar is made at the first event and named after the site. A second run of the same
     * export changes the event it made before and makes no second one.
     *
     * @param  array<int, string>  $venues  the place of each venue of the export
     * @return array{from: string, title: string, to: string, why: string}
     */
    private function event(User $by, object $site, array &$report, array $item, array $venues): array
    {
        $title = $this->title($item);
        $entry = ['from' => (string) $item['link'], 'title' => $title, 'to' => '', 'why' => ''];
        if ((string) $item['status'] !== 'publish') {
            return ['why' => __('The event was not published on the old site. It was left out.')] + $entry;
        }
        if (! \App\Services\Sites\SiteEvents::ready()) {
            return ['why' => __('This box has no calendars yet. The event was left out.')] + $entry;
        }
        $meta = $item['meta'];
        $zone = in_array((string) ($meta['_EventTimezone'] ?? ''), timezone_identifiers_list(), true) ? (string) $meta['_EventTimezone'] : 'UTC';
        $read = function (string $utcKey, string $localKey) use ($meta, $zone): ?\Carbon\CarbonImmutable {
            foreach ([[$utcKey, 'UTC'], [$localKey, $zone]] as [$k, $z]) {
                $v = trim((string) ($meta[$k] ?? ''));
                if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $v) === 1) {
                    try {
                        return \Carbon\CarbonImmutable::parse($v, $z)->utc();
                    } catch (\Throwable) {
                        return null;
                    }
                }
            }

            return null;
        };
        $starts = $read('_EventStartDateUTC', '_EventStartDate');
        $ends = $read('_EventEndDateUTC', '_EventEndDate');
        if ($starts === null) {
            return ['why' => __('The export gives no start time for this event. It was left out.')] + $entry;
        }
        if ($ends === null || $ends->lessThan($starts)) {
            $ends = $starts->addHour();
        }
        $notes = trim((string) preg_replace('/\n{3,}/', "\n\n", \App\Services\Sites\TextMarks::plain(html_entity_decode(strip_tags(
            (string) preg_replace('/<\/(p|div|h[1-6]|li)>|<br\s*\/?>/i', "\n", (string) preg_replace('/<!--.*?-->/s', '', (string) $item['content']))), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 6000)));
        $place = $venues[(int) ($meta['_EventVenueID'] ?? 0)] ?? '';
        $now = now();
        $values = [
            'title' => mb_substr($title, 0, 200), 'starts_at' => $starts->format('Y-m-d H:i:s'), 'ends_at' => $ends->format('Y-m-d H:i:s'),
            'all_day' => in_array(strtolower((string) ($meta['_EventAllDay'] ?? '')), ['yes', '1', 'true'], true),
            'location' => $place !== '' ? $place : null, 'notes' => $notes !== '' ? $notes : null, 'status' => 'confirmed', 'deleted_at' => null, 'updated_at' => $now,
        ];
        $externalId = mb_substr($this->oldHost.':'.(int) $item['id'], 0, 200);
        // The event an earlier import of the same old site made for this owner, in any of the owner's calendars.
        $known = DB::table('personal_events')->where('external_source', self::EVENT_SOURCE)->where('external_id', $externalId);
        if ((string) $site->owner_type === 'user') {
            $known->where('user_id', (string) $site->owner_id);
        } else {
            $known->whereIn('calendar_id', array_column(app(\App\Services\Sites\SiteEvents::class)->calendars((string) $site->owner_type, (string) $site->owner_id), 'id'));
        }
        $known = $known->first(['id', 'calendar_id']);
        if ($known !== null) {
            DB::table('personal_events')->where('id', $known->id)->update($values);
            $report['events_calendar_id'] ??= (string) $known->calendar_id;
        } else {
            $calendarId = $this->eventsCalendar($by, $site, $report);
            if ($calendarId === null) {
                return ['why' => __('The owner of this site has no calendar on this box. The event was left out.')] + $entry;
            }
            DB::table('personal_events')->insert($values + [
                'id' => (string) Str::uuid(), 'calendar_id' => $calendarId, 'user_id' => (string) $site->owner_type === 'user' ? (string) $site->owner_id : null,
                'external_source' => self::EVENT_SOURCE, 'external_id' => $externalId, 'created_at' => $now,
            ]);
        }

        return ['to' => 'calendar', 'why' => ''] + $entry;
    }

    /** The calendar of the owner the events of this import go into. Made once; its id is kept in the report. */
    private function eventsCalendar(User $by, object $site, array &$report): ?string
    {
        $events = app(\App\Services\Sites\SiteEvents::class);
        $kept = (string) ($report['events_calendar_id'] ?? '');
        if ($kept !== '' && $events->owns((string) $site->owner_type, (string) $site->owner_id, $kept)) {
            return $kept;
        }
        $owner = match ((string) $site->owner_type) {
            'user' => ['user_id' => (string) $site->owner_id],
            'household' => ['user_id' => (string) $by->getKey(), 'household_id' => (string) $site->owner_id],
            'organization' => ['user_id' => null, 'organization_id' => (string) $site->owner_id],
            default => null,
        };
        if ($owner === null) {
            return null;
        }
        foreach (['household_id', 'organization_id'] as $column) {
            if (isset($owner[$column]) && ! \Illuminate\Support\Facades\Schema::hasColumn('personal_calendars', $column)) {
                return null;
            }
        }
        $id = (string) Str::uuid();
        DB::table('personal_calendars')->insert($owner + [
            'id' => $id, 'name' => mb_substr(__(':title events', ['title' => trim((string) $site->title)]), 0, 80),
            'source' => (string) $site->owner_type === 'organization' ? \App\Services\Organizations\OrgAssets::CALENDAR_SOURCE : 'native',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $report['events_calendar_id'] = $id;
    }

    private function title(array $item): string
    {
        $t = trim(html_entity_decode((string) $item['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return mb_substr($t !== '' ? $t : __('Untitled'), 0, 120);
    }

    private function save(string $id, array $report, int $done): void
    {
        DB::table('site_imports')->where('id', $id)->update(['report' => json_encode($report), 'done_items' => $done, 'updated_at' => now()]);
    }
}
