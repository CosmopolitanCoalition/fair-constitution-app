<?php

namespace App\Services\Sites;

use App\Models\User;
use App\Services\Feed\PostMedia;
use App\Services\Household\HouseholdFiles;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane sites (W-0748): websites on a node. A site extends the profile of its owner: a person, a
 * household, an organization or the community of this node. Each owner has at most one site.
 *
 * The rows hold the draft. Publishing copies the draft into sites.published, and a visitor reads
 * only that copy. So a draft is never public, and unpublishing takes the site away at once.
 * Every method that changes a site checks that the person edits it (SiteOwners) and refuses with
 * SiteRefused and one plain sentence.
 */
class Sites
{
    public const THEMES = ['light', 'dark'];

    /** The accent colours a site can use. Each is a colour of the shared design tokens. */
    public const ACCENTS = [
        'purple' => '#643264',
        'gold' => '#946622',
        'indigo' => '#3f5bc4',
        'sky' => '#2d7dba',
        'teal' => '#1f8a7a',
        'magenta' => '#9a3492',
    ];

    /** The name of a site in its address: 3 to 40 small letters, digits and dashes. */
    public const SLUG = '/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/';

    /** The name of a page in its address: 1 to 40 small letters, digits and dashes. */
    public const PAGE_SLUG = '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/';

    /** Page names the address of a site uses for other things. */
    private const RESERVED_PAGES = ['files'];

    /** The most pictures the editor gets at a time. The others come by a search or by "show more". */
    public const FILES_SHOWN = 200;

    /** The most old addresses the editor gets at a time. */
    public const REDIRECTS_SHOWN = 200;

    /** The most pictures the media list of a published site holds. */
    private const MAX_MEDIA = 60;

    /** No picture named yet: the share pictures of the pages, then the pictures of their blocks. */
    private const NAMES_NONE = ['share' => [], 'blocks' => []];

    /** The picture types a site keeps, by the first bytes of the file. */
    private const SIGNATURES = [
        'image/png' => "\x89PNG\r\n\x1A\n",
        'image/jpeg' => "\xFF\xD8\xFF",
        'image/gif' => 'GIF8',
    ];

    public function __construct(
        private readonly SiteOwners $owners,
        private readonly SiteBlocks $blocks,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('sites') && Schema::hasTable('site_pages') && Schema::hasTable('site_files') && Schema::hasTable('site_hosts');
    }

    /**
     * The owners this person edits a site for, each with its site when it has one.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(User $by): array
    {
        $out = [];
        foreach ($this->owners->editable($by) as $owner) {
            $site = $this->ready() ? DB::table('sites')->where('owner_type', $owner['type'])->where('owner_id', $owner['id'])
                ->first(['id', 'slug', 'title', 'published_at']) : null;
            $out[] = [
                'owner' => $owner,
                'site' => $site === null ? null : [
                    'id' => (string) $site->id, 'slug' => (string) $site->slug, 'title' => (string) $site->title,
                    'published' => $site->published_at !== null, 'address' => self::address((string) $site->slug),
                ],
            ];
        }

        return $out;
    }

    /** The public path of a site on the node's own address. */
    public static function address(string $slug): string
    {
        return '/site/'.$slug;
    }

    /** Makes the site of an owner with one empty front page. Returns the id of the site. */
    public function create(User $by, string $ownerType, string $ownerId, string $slug, string $title): string
    {
        $this->needReady();
        if (! $this->owners->mayEdit($by, $ownerType, $ownerId)) {
            throw new SiteRefused(__('You cannot make a site for that owner.'));
        }
        if (DB::table('sites')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->exists()) {
            throw new SiteRefused(__('This owner has a site already.'));
        }
        $slug = $this->siteSlug($slug);
        $title = $this->title($title, __('Write a title for the site.'));
        $siteId = (string) Str::uuid();
        $pageId = (string) Str::uuid();
        try {
            DB::transaction(function () use ($siteId, $pageId, $ownerType, $ownerId, $slug, $title, $by) {
                DB::table('sites')->insert([
                    'id' => $siteId, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'slug' => $slug, 'title' => $title,
                    'theme' => 'light', 'accent' => 'purple', 'menu' => json_encode([$pageId]), 'front_page_id' => $pageId,
                    'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('site_pages')->insert([
                    'id' => $pageId, 'site_id' => $siteId, 'slug' => 'home', 'title' => __('Home'), 'blocks' => json_encode([]),
                    'position' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (QueryException) {
            throw new SiteRefused(__('That site name is taken. Choose another.'));
        }

        return $siteId;
    }

    /** The site, when this person edits it. */
    public function site(User $by, string $id): object
    {
        $this->needReady();
        $site = Str::isUuid($id) ? DB::table('sites')->where('id', strtolower($id))->first() : null;
        if ($site === null || ! $this->owners->mayEdit($by, (string) $site->owner_type, (string) $site->owner_id)) {
            throw new SiteRefused(__('That site was not found.'));
        }

        return $site;
    }

    /** Everything the editor shows for one site. */
    public function view(User $by, object $site): array
    {
        // W-1037: a large site sends its pages without their blocks. The editor asks for the one it opens.
        $large = $this->isLarge($site);
        $pages = $this->pages($site, ! $large);
        $files = $this->files($site);
        $published = json_decode((string) ($site->published ?? ''), true);
        $changed = $site->published_at !== null && ($large ? $this->changedSince($site) : $published !== $this->build($site, $pages, $files));

        return [
            'id' => (string) $site->id,
            'slug' => (string) $site->slug,
            'address' => self::address((string) $site->slug),
            'title' => (string) $site->title,
            'description' => (string) ($site->description ?? ''),
            'theme' => (string) $site->theme,
            'accent' => (string) $site->accent,
            'menu' => $this->menuIds($site),
            'front_page_id' => (string) $site->front_page_id,
            'owner' => ['type' => (string) $site->owner_type, 'label' => $this->owners->label((string) $site->owner_type, (string) $site->owner_id)],
            'published' => $site->published_at !== null,
            'published_at' => $site->published_at === null ? null : (string) $site->published_at,
            'changed' => $changed,
            'large' => $large,
            'pages' => $pages->map(fn ($p) => $this->pageView($p, ! $large))->values()->all(),
            // W-1045: who may see a page: everyone, the members of the organization, or the members of a level.
            'members_ready' => self::membersReady() && (string) $site->owner_type === 'organization',
            'levels' => (string) $site->owner_type === 'organization' ? app(\App\Services\Organizations\OrgMemberLevels::class)->levels((string) $site->owner_id) : [],
            // W-1035: the share card of the site, the search engine choice, the old addresses.
            'share_file_id' => (string) ($site->share_file_id ?? ''),
            'search_hidden' => (bool) ($site->search_hidden ?? false),
            'search_ready' => SiteSearch::ready(),
            'page_kinds' => SiteSearch::KINDS,
            'redirects' => app(SiteRedirects::class)->list((string) $site->id, self::REDIRECTS_SHOWN),
            'redirects_total' => app(SiteRedirects::class)->count((string) $site->id),
            'files' => $files->take(self::FILES_SHOWN)->map(fn ($f) => $this->fileView($site, $f))->values()->all(),
            'files_total' => $files->count(),
            'kinds' => $this->blocks->kinds(),
            'themes' => self::THEMES,
            'accents' => array_keys(self::ACCENTS),
            'limits' => ['blocks' => SiteBlocks::MAX_BLOCKS, 'picture_max_mb' => PostMedia::limits()['picture_max_mb']],
        ];
    }

    /** One page as the editor shows it. */
    private function pageView(object $p, bool $withBlocks = true): array
    {
        return [
            'id' => (string) $p->id, 'slug' => (string) $p->slug, 'title' => (string) $p->title,
            'blocks' => $withBlocks ? (json_decode((string) $p->blocks, true) ?: []) : null,
            'seo' => SiteSearch::ofPage($p), // W-1035
            'members_only' => isset($p->members_only) && $p->members_only !== null ? (string) $p->members_only : '', // W-1045
        ];
    }

    private function fileView(object $site, object $f): array
    {
        return [
            'id' => (string) $f->id, 'name' => (string) $f->name, 'bytes' => (int) $f->bytes, 'in_media' => (bool) $f->in_media,
            'url' => '/settings/sites/'.$site->id.'/preview/files/'.$f->id,
        ];
    }

    /** W-1037: one page with its blocks, and the pictures the page names, for the editor of a large site. */
    public function onePage(object $site, string $pageId): array
    {
        $page = $this->page($site, $pageId);
        $view = $this->pageView($page);
        $named = $this->blocks->filesOf($view['blocks']);
        if ($view['seo']['share'] !== '') {
            $named[] = $view['seo']['share'];
        }
        $files = $named === [] ? collect() : DB::table('site_files')->where('site_id', $site->id)->whereIn('id', array_values(array_unique($named)))
            ->get(['id', 'name', 'bytes', 'in_media']);

        return ['page' => $view, 'files' => $files->map(fn ($f) => $this->fileView($site, $f))->values()->all()];
    }

    /**
     * W-1037: the pictures or the old addresses of a site whose name holds these letters, one part at a
     * time. "from" is the number of rows the editor has already.
     *
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    public function findRows(object $site, string $what, string $q, int $from): array
    {
        $from = max(0, $from);
        if ($what === 'redirects') {
            $rows = app(SiteRedirects::class)->list((string) $site->id, self::REDIRECTS_SHOWN + 1, $q, $from);

            return ['rows' => array_slice($rows, 0, self::REDIRECTS_SHOWN), 'more' => count($rows) > self::REDIRECTS_SHOWN];
        }
        $query = DB::table('site_files')->where('site_id', $site->id)->orderBy('created_at')->orderBy('id');
        if (trim($q) !== '') {
            $query->whereRaw("lower(name) like ? escape '!'", [self::like($q)]);
        }
        $rows = $query->offset($from)->limit(self::FILES_SHOWN + 1)->get(['id', 'name', 'bytes', 'in_media'])->map(fn ($f) => $this->fileView($site, $f))->values()->all();

        return ['rows' => array_slice($rows, 0, self::FILES_SHOWN), 'more' => count($rows) > self::FILES_SHOWN];
    }

    /** The words of a search as a "holds these letters" pattern, with its marks escaped by "!". */
    public static function like(string $q): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim(mb_substr($q, 0, 120)))).'%';
    }

    /** W-1037: more pages than one published copy holds. */
    public function isLarge(object $site): bool
    {
        return PublishedPages::ready() && DB::table('site_pages')->where('site_id', $site->id)->count() > PublishedPages::INLINE;
    }

    /** Did the site, a page or a picture change after the last publish? For a large site, by the dates. */
    private function changedSince(object $site): bool
    {
        $at = (string) $site->published_at;

        return (string) $site->updated_at > $at
            || DB::table('site_pages')->where('site_id', $site->id)->where('updated_at', '>', $at)->exists()
            || DB::table('site_files')->where('site_id', $site->id)->where('updated_at', '>', $at)->exists();
    }

    /** Changes the title, the short description, the theme, the accent or the name in the address. */
    public function saveSettings(User $by, object $site, array $d): void
    {
        $theme = (string) ($d['theme'] ?? $site->theme);
        $accent = (string) ($d['accent'] ?? $site->accent);
        if (! in_array($theme, self::THEMES, true)) {
            throw new SiteRefused(__('Choose a light or a dark look.'));
        }
        if (! array_key_exists($accent, self::ACCENTS)) {
            throw new SiteRefused(__('Choose one of the colours on the list.'));
        }
        $update = [
            'title' => $this->title((string) ($d['title'] ?? $site->title), __('Write a title for the site.')),
            'description' => $this->text((string) (array_key_exists('description', $d) ? $d['description'] : $site->description), 300) ?: null,
            'theme' => $theme, 'accent' => $accent, 'updated_at' => now(),
        ];
        // W-1035: the share card picture and the search engine choice.
        $update += SiteSearch::cleanSite($d, $this->fileIds($site));
        if (isset($d['slug']) && $d['slug'] !== $site->slug) {
            $update['slug'] = $this->siteSlug((string) $d['slug']);
        }
        try {
            DB::table('sites')->where('id', $site->id)->update($update);
        } catch (QueryException) {
            throw new SiteRefused(__('That site name is taken. Choose another.'));
        }
    }

    /** Adds a page at the end of the site and, when asked, of its menu. Returns the id of the page. */
    public function addPage(User $by, object $site, string $title, ?string $slug, bool $inMenu = true): string
    {
        $title = $this->title($title, __('Write a title for the page.'));
        if ($slug === null || trim($slug) === '') {
            // The editor sends only the title. The name in the address is made from it and is always free.
            $slug = $this->freePageSlug($site, $title);
        } else {
            $slug = $this->pageSlug($slug);
            if (DB::table('site_pages')->where('site_id', $site->id)->where('slug', $slug)->exists()) {
                throw new SiteRefused(__('This site has a page with that name already.'));
            }
        }
        $id = (string) Str::uuid();
        $position = (int) DB::table('site_pages')->where('site_id', $site->id)->max('position') + 1;
        DB::table('site_pages')->insert([
            'id' => $id, 'site_id' => $site->id, 'slug' => $slug, 'title' => $title, 'blocks' => json_encode([]),
            'position' => $position, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inMenu) {
            $menu = $this->menuIds($site);
            $menu[] = $id;
            DB::table('sites')->where('id', $site->id)->update(['menu' => json_encode($menu), 'updated_at' => now()]);
        }

        return $id;
    }

    /** Saves the title, the name and the blocks of one page. The blocks are cleaned through the registry. */
    public function savePage(User $by, object $site, string $pageId, array $d): void
    {
        $page = $this->page($site, $pageId);
        $title = $this->title((string) ($d['title'] ?? $page->title), __('Write a title for the page.'));
        $slug = $this->pageSlug((string) ($d['slug'] ?? $page->slug));
        if ($slug !== $page->slug && DB::table('site_pages')->where('site_id', $site->id)->where('slug', $slug)->exists()) {
            throw new SiteRefused(__('This site has a page with that name already.'));
        }
        $blocks = array_key_exists('blocks', $d)
            ? $this->blocks->cleanList($d['blocks'], $this->editorContext($site))
            : (json_decode((string) $page->blocks, true) ?: []);
        DB::table('site_pages')->where('id', $page->id)->update([
            'title' => $title, 'slug' => $slug, 'blocks' => json_encode($blocks), 'updated_at' => now(),
        ] + SiteSearch::cleanPage($d, $this->fileIds($site)) // W-1035
          + $this->membersOnly($site, $d)); // W-1045
        if ($slug !== (string) $page->slug) {
            // W-1037: a visitor with the old address of the page goes to its new one after the next publish.
            app(SiteRedirects::class)->renamed((string) $site->id, (string) $page->slug, $slug);
        }
    }

    /** Removes a page. The last page stays. The front page moves to the first page of the menu. */
    public function removePage(User $by, object $site, string $pageId): void
    {
        $page = $this->page($site, $pageId);
        if (DB::table('site_pages')->where('site_id', $site->id)->count() <= 1) {
            throw new SiteRefused(__('A site keeps at least one page.'));
        }
        DB::table('site_pages')->where('id', $page->id)->delete();
        $menu = array_values(array_filter($this->menuIds($site), fn ($id) => $id !== (string) $page->id));
        $front = (string) $site->front_page_id;
        if ($front === (string) $page->id) {
            $front = $menu[0] ?? (string) DB::table('site_pages')->where('site_id', $site->id)->orderBy('position')->value('id');
        }
        DB::table('sites')->where('id', $site->id)->update(['menu' => json_encode($menu), 'front_page_id' => $front, 'updated_at' => now()]);
    }

    /** Sets the order of the menu and the front page. Every id must be a page of the site. */
    public function saveMenu(User $by, object $site, array $menu, string $front): void
    {
        $ids = DB::table('site_pages')->where('site_id', $site->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $clean = [];
        foreach ($menu as $id) {
            $id = is_string($id) ? strtolower($id) : '';
            if (! in_array($id, $ids, true)) {
                throw new SiteRefused(__('The menu names a page this site does not have.'));
            }
            if (! in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }
        $front = strtolower($front);
        if (! in_array($front, $ids, true)) {
            throw new SiteRefused(__('Choose a page of this site as the front page.'));
        }
        DB::table('sites')->where('id', $site->id)->update(['menu' => json_encode($clean), 'front_page_id' => $front, 'updated_at' => now()]);
    }

    /** Copies the draft into the published copy. From now on a visitor reads this copy. */
    public function publish(User $by, object $site): void
    {
        // One publish of a site at a time: a second one waits here, so it never removes the pages the
        // first one still writes. A visitor reads the copy before and waits for nothing.
        DB::transaction(function () use (&$site) {
            $site = DB::table('sites')->where('id', $site->id)->lockForUpdate()->first() ?? throw new SiteRefused(__('That site was not found.'));
            $before = PublishedPages::version(json_decode((string) ($site->published ?? ''), true) ?: null);
            $version = null;
            if ($this->isLarge($site)) {
                $version = (string) Str::uuid();
                $copy = $this->storeLarge($site, $version);
            } else {
                $copy = $this->build($site, $this->pages($site), $this->files($site));
            }
            $now = now();
            DB::table('sites')->where('id', $site->id)->update(['published' => json_encode($copy), 'published_at' => $now, 'updated_at' => $now]);
            app(PublishedPages::class)->keepOnly((string) $site->id, array_values(array_filter([$version, $before])));
        });
        // W-1034: the old addresses the owner kept go live with the site.
        app(SiteRedirects::class)->publishAll((string) $site->id);
        // W-1053: the edge cache of the owner drops its copies of the pages. A failure never stops the publish.
        if (app(SiteEdgeCache::class)->wanted($site)) {
            rescue(fn () => \App\Jobs\Sites\PurgeSiteEdge::dispatch((string) $site->id), null, false);
        }
    }

    /** W-1037: writes the pages of a large site in chunks and answers the short copy that names them. */
    private function storeLarge(object $site, string $version): array
    {
        $store = app(PublishedPages::class);
        $outline = [];
        $named = self::NAMES_NONE;
        $rows = $this->pages($site, false);
        foreach ($rows->pluck('id')->chunk(PublishedPages::CHUNK) as $ids) {
            $part = [];
            $full = $this->pageQuery($site, true)->whereIn('id', $ids->all())->get()->keyBy('id');
            foreach ($ids as $id) {
                if (isset($full[$id])) {
                    $page = $this->pageCopy($full[$id], $named);
                    $part[(string) $full[$id]->slug] = $page;
                    $outline[(string) $full[$id]->slug] = PublishedPages::outline($page);
                }
            }
            $store->write((string) $site->id, $version, $part);
        }
        $copy = $this->assemble($site, $rows, $outline, $named, $this->files($site));
        $copy['sizes'] = array_intersect_key($copy['sizes'], array_flip($copy['files']));

        return ['stored' => $version] + $copy;
    }

    /** The draft for the editor's preview. A large site reads the blocks of the one page that is shown. */
    public function previewCopy(object $site, ?string $slug): array
    {
        if (! $this->isLarge($site)) {
            return $this->build($site, $this->pages($site), $this->files($site));
        }
        $rows = $this->pages($site, false);
        $files = $this->files($site);
        $none = self::NAMES_NONE;
        $out = [];
        foreach ($rows as $p) {
            $out[(string) $p->slug] = $this->pageCopy($p, $none);
        }
        $copy = $this->assemble($site, $rows, $out, ['share' => [], 'blocks' => $files->pluck('id', 'id')->all()], $files);
        $open = $slug ?? $copy['front'];
        $row = $this->pageQuery($site, true)->where('slug', $open)->first();
        if ($row !== null) {
            $copy['pages'][$open] = $this->pageCopy($row, $none);
        }

        return $copy;
    }

    /** Takes the site off the web at once. The draft stays. */
    public function unpublish(User $by, object $site): void
    {
        DB::table('sites')->where('id', $site->id)->update(['published' => null, 'published_at' => null, 'updated_at' => now()]);
        app(PublishedPages::class)->keepOnly((string) $site->id, []);
    }

    /** Removes the site with its pages, pictures and host names. */
    public function remove(User $by, object $site): void
    {
        $files = DB::table('site_files')->where('site_id', $site->id)->pluck('path')->all();
        $hosts = DB::table('site_hosts')->where('site_id', $site->id)->pluck('host')->all();
        DB::transaction(function () use ($site) {
            DB::table('site_hosts')->where('site_id', $site->id)->delete();
            DB::table('site_files')->where('site_id', $site->id)->delete();
            DB::table('site_pages')->where('site_id', $site->id)->delete();
            app(PublishedPages::class)->keepOnly((string) $site->id, []); // W-1037
            if (app(SiteRedirects::class)->ready()) {
                DB::table('site_redirects')->where('site_id', $site->id)->delete();
            }
            // Wave V: the form entries and the rules of events leave with the site.
            app(SiteForms::class)->removeAll((string) $site->id);
            app(SiteToolkits::class)->removeAll((string) $site->id); // W-1050
            app(Move\SiteMoves::class)->forgetSite((string) $site->id); // W-1037
            Import\WordPressImport::forgetSite((string) $site->id); // W-1037
            if (SiteEvents::rulesReady()) {
                DB::table('site_event_rules')->where('site_id', $site->id)->delete();
            }
            DB::table('sites')->where('id', $site->id)->delete();
        });
        foreach ($files as $path) {
            Storage::disk($this->disk())->delete((string) $path);
        }
        // W-1102: the smaller copies of the pictures are in the folder of the site.
        Storage::disk($this->disk())->deleteDirectory('sites/'.$site->id);
        foreach ($hosts as $host) {
            SiteHosts::forget((string) $host);
        }
    }

    /** Keeps one picture for the site. The type is read from the name and from the first bytes. A moved site keeps the ids of its pictures ($keepId). */
    public function upload(User $by, object $site, UploadedFile $file, bool $inMedia, ?string $keepId = null): string
    {
        $name = HouseholdFiles::safeName((string) $file->getClientOriginalName());
        $type = PostMedia::typeOf($name);
        if ($type === null || $type[0] !== 'picture') {
            throw new SiteRefused(__('A site keeps pictures: JPEG, PNG, GIF or WebP.'));
        }
        $maxMb = PostMedia::limits()['picture_max_mb'];
        $bytes = (int) $file->getSize();
        if ($bytes <= 0 || $bytes > $maxMb * 1024 * 1024) {
            throw new SiteRefused(__('This picture is too large. The limit is :max_mb MB.', ['max_mb' => $maxMb]));
        }
        $real = $file->getRealPath();
        $head = is_string($real) && $real !== '' ? (string) @file_get_contents($real, false, null, 0, 16) : '';
        $mime = $this->sniff($head);
        if ($mime === null || $mime !== $type[1]) {
            throw new SiteRefused(__('This file is not the picture its name says.'));
        }
        $this->needRoom($bytes);
        $sha = hash_file('sha256', (string) $real);
        if (! is_string($sha)) {
            throw new SiteRefused(__('The picture could not be read. Try again.'));
        }
        $id = $keepId ?? (string) Str::uuid();
        $stored = $file->storeAs('sites/'.$site->id, $id, ['disk' => $this->disk()]);
        if (! is_string($stored) || $stored === '') {
            throw new SiteRefused(__('The picture could not be saved. Try again.'));
        }
        // W-1102: a large picture gets smaller copies now, so a page can serve the one that fits.
        $sizes = SitePictureSizes::ready() ? app(SitePictureSizes::class)->make($this->disk(), $stored) : null;
        try {
            DB::table('site_files')->insert([
                'id' => $id, 'site_id' => $site->id, 'name' => $name, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => $sha,
                'path' => $stored, 'in_media' => $inMedia, 'created_by' => (string) $by->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ] + ($sizes !== null ? ['width' => $sizes['width'], 'widths' => $sizes['widths'] !== [] ? implode(',', $sizes['widths']) : null] : []));
        } catch (\Throwable $e) {
            Storage::disk($this->disk())->delete($stored);
            if ($sizes !== null) {
                app(SitePictureSizes::class)->remove($this->disk(), $stored, implode(',', $sizes['widths']));
            }
            throw $e;
        }

        return $id;
    }

    /** W-1037: a site has no fixed number of pictures. The free space of the disk is the limit. */
    public function needRoom(int $bytes): void
    {
        $disk = Storage::disk($this->disk());
        if (config('filesystems.disks.'.$this->disk().'.driver') !== 'local') {
            return;
        }
        $folder = $disk->path('');
        while (! is_dir($folder) && dirname($folder) !== $folder) {
            $folder = dirname($folder);
        }
        if (! \App\Services\Import\FileCopy::fits($folder, $bytes)) {
            throw new SiteNoRoom(__('The disk of this box has no room for more files. Free some space, then try again.'));
        }
    }

    /** Shows or hides a picture in the media list of the site. */
    public function setInMedia(User $by, object $site, string $fileId, bool $inMedia): void
    {
        $file = $this->file($site, $fileId);
        DB::table('site_files')->where('id', $file->id)->update(['in_media' => $inMedia, 'updated_at' => now()]);
    }

    /** Removes a picture. A block that showed it shows nothing in its place. */
    public function removeFile(User $by, object $site, string $fileId): void
    {
        $file = $this->file($site, $fileId);
        DB::table('site_files')->where('id', $file->id)->delete();
        DB::table('sites')->where('id', $site->id)->update(['updated_at' => now()]);
        Storage::disk($this->disk())->delete((string) $file->path);
        app(SitePictureSizes::class)->remove($this->disk(), (string) $file->path, $file->widths ?? null); // W-1102: its smaller copies
    }

    /** One file of the site, or a refusal. */
    public function file(object $site, string $fileId): object
    {
        $file = Str::isUuid($fileId) ? DB::table('site_files')->where('site_id', $site->id)->where('id', strtolower($fileId))->first() : null;
        if ($file === null) {
            throw new SiteRefused(__('That picture was not found.'));
        }

        return $file;
    }

    /**
     * The copy a visitor reads: the settings, the menu, the pages with their blocks, the files the
     * blocks name and the media list. The editor's preview shows the same copy, not yet saved.
     */
    public function build(object $site, $pages, $files): array
    {
        $out = [];
        $named = self::NAMES_NONE;
        foreach ($pages as $p) {
            $out[(string) $p->slug] = $this->pageCopy($p, $named);
        }

        return $this->assemble($site, $pages, $out, $named, $files);
    }

    /** One page of the copy. The pictures it names are added to $named. */
    private function pageCopy(object $p, array &$named): array
    {
        $page = ['title' => (string) $p->title, 'blocks' => json_decode((string) ($p->blocks ?? ''), true) ?: []];
        if (isset($p->members_only) && $p->members_only !== null) {
            $page['members'] = (string) $p->members_only; // W-1045: for members only
        }
        if (SiteSearch::ready()) {
            $page['seo'] = SiteSearch::ofPage($p); // W-1035
            if ($page['seo']['share'] !== '') {
                $named['share'][$page['seo']['share']] = true;
            }
        }
        foreach ($this->blocks->filesOf($page['blocks']) as $id) {
            $named['blocks'][$id] = true;
        }

        return $page;
    }

    /**
     * The copy around its pages.
     *
     * @param  array<string, array<string, mixed>>  $out  slug => page
     * @param  array{share: array<string, mixed>, blocks: array<string, mixed>}  $named  the pictures the pages name, by their ids
     */
    private function assemble(object $site, $rows, array $out, array $named, $files): array
    {
        $byId = [];
        foreach ($rows as $p) {
            $byId[(string) $p->id] = $p;
        }
        $menu = [];
        foreach ($this->menuIds($site) as $id) {
            if (isset($byId[$id])) {
                $menu[] = ['slug' => (string) $byId[$id]->slug, 'title' => (string) $byId[$id]->title];
            }
        }
        $front = isset($byId[(string) $site->front_page_id]) ? (string) $byId[(string) $site->front_page_id]->slug : (string) (array_key_first($out) ?? '');
        $have = $files->pluck('id')->map(fn ($v) => (string) $v)->all();
        $named = array_merge(array_keys($named['share']), ! empty($site->share_file_id) ? [(string) $site->share_file_id] : [], array_keys($named['blocks']));
        $media = $files->where('in_media', true)->take(self::MAX_MEDIA)
            ->map(fn ($f) => ['id' => (string) $f->id, 'name' => (string) $f->name])->values()->all();

        return [
            'title' => (string) $site->title,
            'description' => (string) ($site->description ?? ''),
            'theme' => (string) $site->theme,
            'accent' => (string) $site->accent,
            'front' => $front,
            'menu' => $menu,
            'pages' => $out,
            'files' => array_values(array_unique(array_merge(array_values(array_intersect($named, $have)), array_column($media, 'id')))),
            'media' => $media,
            // W-1102: the width of each picture that has smaller copies, and the widths of the copies.
            'sizes' => $files->filter(fn ($f) => ($f->widths ?? null) !== null && ($f->width ?? null) !== null)
                ->mapWithKeys(fn ($f) => [(string) $f->id => (int) $f->width.':'.(string) $f->widths])->all(),
        ] + (SiteSearch::ready() ? [
            // W-1035: the share card picture of the site and the search engine choice.
            'share' => (string) ($site->share_file_id ?? ''),
            'search_hidden' => (bool) ($site->search_hidden ?? false),
        ] : []) + (SiteSearchServices::ready() ? SiteSearchServices::copyOf($site) : []); // W-1107: the marks of the search services
    }

    /** The pages of a site in order. A large site reads them without their blocks. */
    public function pages(object $site, bool $withBlocks = true)
    {
        return $this->pageQuery($site, $withBlocks)->orderBy('position')->orderBy('created_at')->get();
    }

    private function pageQuery(object $site, bool $withBlocks): \Illuminate\Database\Query\Builder
    {
        return DB::table('site_pages')->where('site_id', $site->id)->select(array_merge($withBlocks ? ['id', 'slug', 'title', 'blocks', 'position'] : ['id', 'slug', 'title', 'position'],
            SiteSearch::pageColumns(), self::membersReady() ? ['members_only'] : []));
    }

    /** The pictures of a site, oldest first. */
    public function files(object $site)
    {
        return DB::table('site_files')->where('site_id', $site->id)->orderBy('created_at')->orderBy('id')
            ->get(array_merge(['id', 'name', 'mime', 'bytes', 'in_media', 'path'], SitePictureSizes::ready() ? ['width', 'widths'] : []));
    }

    /** @return list<string> the ids of the pictures of a site */
    public function fileIds(object $site): array
    {
        return DB::table('site_files')->where('site_id', $site->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    public function disk(): string
    {
        return (string) config('posts.files.disk', 'local');
    }

    /** The context the editor cleans blocks in: every page and picture of the site. */
    private function editorContext(object $site): SiteContext
    {
        return new SiteContext(
            (string) $site->id, (string) $site->owner_type, (string) $site->owner_id, '',
            DB::table('site_pages')->where('site_id', $site->id)->pluck('slug')->map(fn ($v) => (string) $v)->all(),
            $this->fileIds($site),
        );
    }

    private function page(object $site, string $pageId): object
    {
        $page = Str::isUuid($pageId) ? DB::table('site_pages')->where('site_id', $site->id)->where('id', strtolower($pageId))->first() : null;
        if ($page === null) {
            throw new SiteRefused(__('That page was not found.'));
        }

        return $page;
    }

    /** @return list<string> */
    private function menuIds(object $site): array
    {
        $menu = json_decode((string) ($site->menu ?? ''), true);

        return is_array($menu) ? array_values(array_filter(array_map(fn ($v) => is_string($v) ? $v : '', $menu))) : [];
    }

    private function siteSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        if (preg_match(self::SLUG, $slug) !== 1) {
            throw new SiteRefused(__('The site name in the address uses 3 to 40 small letters, digits and dashes.'));
        }
        if (DB::table('sites')->where('slug', $slug)->exists()) {
            throw new SiteRefused(__('That site name is taken. Choose another.'));
        }

        return $slug;
    }

    private function pageSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        if (preg_match(self::PAGE_SLUG, $slug) !== 1 || in_array($slug, self::RESERVED_PAGES, true)) {
            throw new SiteRefused(__('The page name in the address uses small letters, digits and dashes. It cannot be "files".'));
        }

        return $slug;
    }

    /**
     * A page name made from a title: small letters, digits and dashes, at most 34 characters, then
     * "-2", "-3" and so on when the site has the name already. A title with no such letters gives "page".
     */
    private function freePageSlug(object $site, string $title): string
    {
        $base = (string) preg_replace('/[^a-z0-9-]+/', '', Str::slug($title));
        $base = trim((string) preg_replace('/-+/', '-', substr($base, 0, 34)), '-');
        if (preg_match(self::PAGE_SLUG, $base) !== 1 || in_array($base, self::RESERVED_PAGES, true)) {
            $base = 'page';
        }
        $taken = DB::table('site_pages')->where('site_id', $site->id)->pluck('slug')->map(fn ($v) => (string) $v)->all();
        $slug = $base;
        $taken = array_flip($taken);
        for ($i = 2; isset($taken[$slug]) || in_array($slug, self::RESERVED_PAGES, true); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private function title(string $text, string $missing): string
    {
        $text = $this->text($text, 120);
        if ($text === '') {
            throw new SiteRefused($missing);
        }

        return $text;
    }

    private function text(string $text, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', TextMarks::plain($text, $max * 2))), 0, $max);
    }

    /** The picture type the first bytes show, or null. */
    private function sniff(string $head): ?string
    {
        foreach (self::SIGNATURES as $mime => $start) {
            if (str_starts_with($head, $start)) {
                return $mime;
            }
        }
        if (strlen($head) >= 12 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /** W-1045: true when this box has the column of pages for members. Only a true answer is kept. */
    public static function membersReady(): bool
    {
        $app = app();
        if ($app->bound('sites.members.ready')) {
            return true;
        }
        $ok = Schema::hasTable('site_pages') && Schema::hasColumn('site_pages', 'members_only');
        if ($ok) {
            $app->instance('sites.members.ready', true);
        }

        return $ok;
    }

    /**
     * W-1045: who may see a page of an organization's site. Empty for everyone, "members" for every
     * active member, or the id of a level of the organization.
     *
     * @return array<string, ?string>
     */
    private function membersOnly(object $site, array $d): array
    {
        if (! array_key_exists('members_only', $d) || ! self::membersReady()) {
            return [];
        }
        $value = trim((string) ($d['members_only'] ?? ''));
        if ($value === '') {
            return ['members_only' => null];
        }
        if ((string) $site->owner_type !== 'organization') {
            throw new SiteRefused(__('Only the site of an organization has pages for members.'));
        }
        if ($value === 'members') {
            return ['members_only' => 'members'];
        }
        $value = strtolower($value);
        if (app(\App\Services\Organizations\OrgMemberLevels::class)->levelName((string) $site->owner_id, $value) === null) {
            throw new SiteRefused(__('Choose a level of this organization.'));
        }

        return ['members_only' => $value];
    }

    private function needReady(): void
    {
        if (! $this->ready()) {
            throw new SiteRefused(__('This box is not ready for sites yet.'));
        }
    }
}
