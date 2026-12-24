<?php

namespace App\Services\Sites;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane sites (W-0748): the public front door of a site.
 *
 * A visitor reads only the published copy (sites.published). A site that is not published, a page
 * it does not have and a file it does not name all answer with the same plain "not found" page.
 * The page is made on the server from Blade, so a link preview reads the title and the short
 * description, and every value an owner wrote is printed escaped. The page loads no script of the
 * app. The only script it can load is the owner's own analytics tag (SiteAnalytics), and the
 * Content-Security-Policy header allows nothing else.
 */
class SitePublic
{
    public function __construct(
        private readonly SiteBlocks $blocks,
        private readonly SiteAnalytics $analytics,
    ) {}

    /** The published site with this name, or null. One read by the unique name. */
    public function bySlug(string $slug): ?object
    {
        if (preg_match(Sites::SLUG, $slug) !== 1 || ! Schema::hasTable('sites')) {
            return null;
        }

        return DB::table('sites')->where('slug', $slug)->whereNotNull('published_at')->first();
    }

    /** The published site with this id, or null. */
    public function byId(string $id): ?object
    {
        if (! Str::isUuid($id) || ! Schema::hasTable('sites')) {
            return null;
        }

        return DB::table('sites')->where('id', $id)->whereNotNull('published_at')->first();
    }

    /**
     * One page of the published copy. $withAnalytics is false for a visitor who is signed in on
     * this node, so the owner's tag never runs beside a signed-in session.
     */
    public function page(object $site, ?string $pageSlug, string $base, bool $withAnalytics): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        if ($site->published_at === null || ! is_array($copy)) {
            return $this->missing();
        }

        return $this->show($site, $copy, $pageSlug, $base, $withAnalytics ? $this->analytics->idFor($site) : null, false);
    }

    /** A page of a copy: the published copy, or the draft in the editor's preview. */
    public function show(object $site, array $copy, ?string $pageSlug, string $base, ?string $measurementId, bool $preview): Response
    {
        $pages = is_array($copy['pages'] ?? null) ? $copy['pages'] : [];
        $front = (string) ($copy['front'] ?? '');
        $slug = $pageSlug ?? $front;
        // W-1037: a page of a large site is one row of its own.
        $page = app(PublishedPages::class)->page($site, $copy, $slug);
        if ($page === null) {
            return $this->missing();
        }
        $ctx = new SiteContext(
            (string) $site->id, (string) $site->owner_type, (string) $site->owner_id, $base,
            array_map('strval', array_keys($pages)),
            array_values(array_filter((array) ($copy['files'] ?? []), 'is_string')),
            array_values(array_filter((array) ($copy['media'] ?? []), 'is_array')),
            $front,
            $preview,
        );
        $ctx->sizes = array_filter((array) ($copy['sizes'] ?? []), 'is_string'); // W-1102
        $menu = [];
        $mayRead = $this->memberReader($site, $preview); // W-1045: the menu shows a page for members to its members only.
        foreach ((array) ($copy['menu'] ?? []) as $item) {
            if (is_array($item) && isset($pages[$item['slug'] ?? '']) && $mayRead((string) ($pages[$item['slug']]['members'] ?? ''))) {
                $menu[] = ['title' => (string) ($item['title'] ?? ''), 'url' => $ctx->pageUrl((string) $item['slug']), 'current' => $item['slug'] === $slug];
            }
        }
        // W-1045: a page for members only. The editor's preview always shows it.
        if (! $preview && ! empty($page['members'])) {
            $refused = $this->forMembers($site, (string) $page['members'], $slug, $base, (string) ($copy['title'] ?? ''));
            if ($refused !== null) {
                return $refused;
            }
        }
        $theme = in_array($copy['theme'] ?? null, Sites::THEMES, true) ? $copy['theme'] : 'light';
        $nonce = base64_encode(random_bytes(16));
        $measurementId = $preview ? null : SiteAnalytics::validId($measurementId);

        // W-1035: the title, description, share card, canonical address and structured data.
        $head = app(SiteSearch::class)->head($site, $copy, $slug, $page, $ctx, request()->getSchemeAndHttpHost(), $preview);

        // Wave V: a form gets its address and its stamp (W-1049); an event for members makes the page private (W-1048).
        $blocks = app(SiteForms::class)->decorate($this->blocks->presentList($page['blocks'] ?? [], $ctx), $ctx, request());
        $hasForm = false;
        $personal = false;
        foreach ($blocks as $b) {
            $hasForm = $hasForm || ($b['kind'] === 'form' && ($b['data']['action'] ?? null) !== null);
            // A form carries a stamp with a time, so its page is never kept by a cache.
            // W-1050: the private address of a toolkit request never goes to an outside measurement service.
            $measurementId = ! empty($b['data']['asked']) ? null : $measurementId;
            $personal = $personal || ! empty($b['data']['private']) || ($b['kind'] === 'form' && ($b['data']['action'] ?? null) !== null);
        }

        $html = view('sites.page', [
            'head' => $head,
            'siteTitle' => (string) ($copy['title'] ?? ''),
            'description' => (string) ($copy['description'] ?? ''),
            'pageTitle' => (string) ($page['title'] ?? ''),
            'isFront' => $slug === $front,
            'home' => $ctx->pageUrl($front),
            'menu' => $menu,
            'blocks' => $blocks,
            'theme' => $theme,
            'accent' => Sites::ACCENTS[$copy['accent'] ?? ''] ?? Sites::ACCENTS['purple'],
            'nonce' => $nonce,
            'measurementId' => $measurementId,
            'preview' => $preview,
        ])->render();

        // W-1045: a page for members is never kept by a shared cache.
        $private = ! empty($page['members']) || $personal ? ['Cache-Control' => 'private, no-store'] : [];

        return response($html, 200, $this->headers($nonce, $measurementId, $hasForm) + ['Content-Type' => 'text/html; charset=UTF-8'] + $private);
    }

    /**
     * W-1048: the page of one event of a calendar the published copy shows. An event for members
     * answers like a page for members.
     */
    public function event(object $site, string $eventId, string $base, bool $withAnalytics): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        $events = app(SiteEvents::class);
        $found = $site->published_at !== null && is_array($copy) ? $events->published($site, $copy, $eventId) : null;
        if ($found === null) {
            return $this->missing();
        }
        $event = $found['event'];
        $path = SiteEvents::EVENT_PATH.'/'.$event->id;
        foreach ($found['rules'] as $rule) {
            $refused = $this->forMembers($site, $rule, $path, $base, (string) ($copy['title'] ?? ''));
            if ($refused !== null) {
                return $refused;
            }
        }
        $pages = is_array($copy['pages'] ?? null) ? $copy['pages'] : [];
        $front = (string) ($copy['front'] ?? '');
        $ctx = new SiteContext((string) $site->id, (string) $site->owner_type, (string) $site->owner_id, $base, array_map('strval', array_keys($pages)), [], [], $front);
        $mayRead = $this->memberReader($site, false);
        $menu = [];
        foreach ((array) ($copy['menu'] ?? []) as $item) {
            if (is_array($item) && isset($pages[$item['slug'] ?? '']) && $mayRead((string) ($pages[$item['slug']]['members'] ?? ''))) {
                $menu[] = ['title' => (string) ($item['title'] ?? ''), 'url' => $ctx->pageUrl((string) $item['slug']), 'current' => false];
            }
        }
        $zone = $events->zone($site);
        $when = SiteEvents::when($event, $zone);
        $start = \Carbon\CarbonImmutable::parse((string) $event->starts_at, 'UTC');
        $end = \Carbon\CarbonImmutable::parse((string) $event->ends_at, 'UTC');
        $siteTitle = (string) ($copy['title'] ?? '');
        $title = (string) $event->title;
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', TextMarks::plain((string) ($event->notes ?? ''), 6000)) ?: []), fn ($l) => $l !== ''));
        $url = request()->getSchemeAndHttpHost().$base.'/'.$path;
        $forMembers = $found['rules'] !== [];
        $nonce = base64_encode(random_bytes(16));
        $measurementId = $withAnalytics ? SiteAnalytics::validId($this->analytics->idFor($site)) : null;
        $props = ['name' => $title, 'startDate' => $start->toIso8601String(), 'endDate' => $end->toIso8601String(), 'url' => $url];
        if ((string) ($event->location ?? '') !== '') {
            $props['location'] = (string) $event->location;
        }

        $html = view('sites.page', [
            'head' => [
                'title' => $title.' - '.$siteTitle, 'description' => mb_substr($when.((string) ($event->location ?? '') !== '' ? ', '.$event->location : ''), 0, 300),
                'url' => $url, 'og_type' => 'website', 'image' => null, 'card' => 'summary',
                'hidden' => $forMembers || ! empty($copy['search_hidden']), 'items' => $forMembers ? [] : [['type' => 'Event', 'props' => $props]],
            ],
            'siteTitle' => $siteTitle,
            'description' => (string) ($copy['description'] ?? ''),
            'pageTitle' => $title,
            'isFront' => false,
            'home' => $ctx->pageUrl($front),
            'menu' => $menu,
            'blocks' => [['kind' => 'event', 'data' => [
                'when' => $when, 'date' => $start->setTimezone($zone)->toDateString(), 'location' => (string) ($event->location ?? ''),
                'members' => $forMembers, 'lines' => $lines, 'back' => $ctx->pageUrl($front), 'site' => $siteTitle,
            ]]],
            'theme' => in_array($copy['theme'] ?? null, Sites::THEMES, true) ? $copy['theme'] : 'light',
            'accent' => Sites::ACCENTS[$copy['accent'] ?? ''] ?? Sites::ACCENTS['purple'],
            'nonce' => $nonce,
            'measurementId' => $measurementId,
            'preview' => false,
        ])->render();

        return response($html, 200, $this->headers($nonce, $measurementId) + ['Content-Type' => 'text/html; charset=UTF-8']
            + ($forMembers ? ['Cache-Control' => 'private, no-store'] : []));
    }

    /** W-1049: a visitor sends a form of a published page. The answer leads back to that page. */
    public function formEntry(object $site, string $blockId, \Illuminate\Http\Request $request, string $base): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        if ($site->published_at === null || ! is_array($copy)) {
            return $this->missing();
        }

        return app(SiteForms::class)->submit($site, $copy, $blockId, $request, $base, $this->memberReader($site, false)) ?? $this->missing();
    }

    /** W-1051: one video file of a library the published copy shows. */
    public function video(object $site, string $fileId): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);

        return ($site->published_at !== null && is_array($copy) ? app(SiteVideos::class)->send($site, $copy, $fileId, $this->memberReader($site, false)) : null) ?? $this->missing();
    }

    /**
     * W-1034: an old address of a published site. Answers a permanent redirect to where it goes
     * now, or the plain "not found" page.
     */
    public function oldAddress(object $site, string $path, ?string $query, string $base): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        $to = is_array($copy) ? app(SiteRedirects::class)->target($site, $copy, $path, $query, $base) : null;

        // The address stays relative, so a visitor on the owner's own host name stays on it.
        return $to === null ? $this->missing() : new \Symfony\Component\HttpFoundation\RedirectResponse($to, 301, ['Cache-Control' => 'public, max-age=300']);
    }

    /**
     * W-1045: null when the visitor may read a page for members; else the answer. On the owner's
     * own host name no one is signed in, so the visitor goes to the same page on this node's own
     * address, where they can sign in.
     */
    private function forMembers(object $site, string $members, string $slug, string $base, string $siteTitle): ?Response
    {
        if ((string) $site->owner_type !== 'organization') {
            return null;
        }
        if ($base === '') {
            return new \Symfony\Component\HttpFoundation\RedirectResponse(rtrim((string) config('app.url'), '/').Sites::address((string) $site->slug).'/'.$slug, 302);
        }
        $levels = app(\App\Services\Organizations\OrgMemberLevels::class);
        $level = $members === 'members' ? null : $members;
        $viewer = request()->user();
        if ($viewer !== null && $levels->isMember((string) $viewer->getKey(), (string) $site->owner_id, $level)) {
            return null;
        }
        if ($viewer === null && request()->hasSession()) {
            // After the sign-in the person comes back to this page (CompletesSignIn: redirect()->intended()).
            request()->session()->put('url.intended', $base.'/'.$slug);
        }
        $nonce = base64_encode(random_bytes(16));
        $html = view('sites.members', [
            'nonce' => $nonce, 'siteTitle' => $siteTitle, 'signedIn' => $viewer !== null,
            'level' => $level === null ? null : $levels->levelName((string) $site->owner_id, $level),
            'login' => '/login',
        ])->render();

        return response($html, $viewer === null ? 401 : 403, $this->headers($nonce, null) + ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /**
     * W-1045: a check "may the visitor read a page for these members?" that reads each level once.
     *
     * @return callable(string): bool
     */
    private function memberReader(object $site, bool $preview): callable
    {
        $known = [];

        return function (string $members) use ($site, $preview, &$known): bool {
            if ($members === '' || $preview || (string) $site->owner_type !== 'organization') {
                return true;
            }
            if (! array_key_exists($members, $known)) {
                $viewer = request()->user();
                $known[$members] = $viewer !== null && app(\App\Services\Organizations\OrgMemberLevels::class)->isMember((string) $viewer->getKey(), (string) $site->owner_id, $members === 'members' ? null : $members);
            }

            return $known[$members];
        };
    }

    /** W-1035: the sitemap of a published site. */
    public function sitemap(object $site, string $base): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        if (! is_array($copy)) {
            return $this->missing();
        }

        return response(app(SiteSearch::class)->sitemap($site, $copy, request()->getSchemeAndHttpHost(), $base), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=300',
        ]);
    }

    /** W-1035: the robots file of a published site. */
    public function robots(object $site, string $base): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        if (! is_array($copy)) {
            return $this->missing();
        }

        return response(app(SiteSearch::class)->robots($copy, request()->getSchemeAndHttpHost(), $base), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'public, max-age=300',
        ]);
    }

    /** One picture the published copy names, or the plain "not found" page. */
    public function file(object $site, string $fileId): Response
    {
        $copy = json_decode((string) ($site->published ?? ''), true);
        $named = is_array($copy) ? (array) ($copy['files'] ?? []) : [];
        if (! Str::isUuid($fileId)) {
            return $this->missing();
        }
        if (! in_array(strtolower($fileId), $named, true)) {
            // W-1037: a picture that got another id when the site moved to this box.
            $to = app(SiteRedirects::class)->pictureOf((string) $site->id, strtolower($fileId));
            if ($to === null || ! in_array($to, $named, true)) {
                return $this->missing();
            }
            $fileId = $to;
        }

        return $this->send($site, strtolower($fileId), 'public, max-age=300');
    }

    /**
     * One picture of the site, for the editor and its preview. W-1102: with ?w=<width> in the
     * address the smaller copy of that width is sent, when the picture has one; else the picture.
     */
    public function send(object $site, string $fileId, string $cache = 'private, no-store'): Response
    {
        $file = DB::table('site_files')->where('site_id', $site->id)->where('id', $fileId)->first();
        $disk = Storage::disk((string) config('posts.files.disk', 'local'));
        if ($file === null || ! $disk->exists((string) $file->path)) {
            return $this->missing();
        }
        $path = (string) $file->path;
        $w = request()->query('w');
        if (is_string($w) && ctype_digit($w) && in_array((int) $w, SitePictureSizes::parse($file->widths ?? null), true) && $disk->exists(SitePictureSizes::path($path, (int) $w))) {
            $path = SitePictureSizes::path($path, (int) $w);
        }

        return $disk->response($path, null, [
            'Content-Type' => (string) $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => $cache,
        ]);
    }

    /** The same plain answer for a site, a page or a file that is not there or not published. */
    public function missing(): Response
    {
        $nonce = base64_encode(random_bytes(16));

        return response(view('sites.missing', ['nonce' => $nonce])->render(), 404, $this->headers($nonce, null) + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /** The headers of every public page. The policy allows the owner's analytics only when it is on. */
    private function headers(string $nonce, ?string $measurementId, bool $form = false): array
    {
        // Wave V: a page with a form posts to this site only (W-1049); a video of the site plays from this site only (W-1051).
        $formAction = $form ? "'self'" : "'none'";
        $script = "'none'";
        $connect = "'none'";
        $img = "'self'";
        if ($measurementId !== null) {
            $script = "'nonce-{$nonce}' https://www.googletagmanager.com";
            $connect = 'https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com';
            $img = "'self' https://*.google-analytics.com https://*.googletagmanager.com";
        }

        return [
            'Content-Security-Policy' => "default-src 'none'; script-src {$script}; connect-src {$connect}; img-src {$img}; media-src 'self'; style-src 'nonce-{$nonce}'; base-uri 'none'; form-action {$formAction}; frame-ancestors 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // The fixed words of the page follow the language of the reader (W-0983).
            'Vary' => 'Accept-Language',
        ];
    }
}
