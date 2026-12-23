<?php

namespace App\Http\Middleware;

use App\Services\Sites\SiteHosts;
use App\Services\Sites\SitePublic;
use App\Services\Sites\Sites;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane sites (W-0748): serves a site at the owner's own verified host name.
 *
 * This runs before the routes, for every request. A request to this node's own address, to
 * localhost or to an IP address passes on at once, with no database read. A request to another
 * host name reads site_hosts once (SiteHosts::siteFor reuses the answer for a minute). When a site
 * holds that host, this class answers the request itself and nothing else of the app runs: no
 * session, no sign-in, no app page. Only the published pages and pictures of that one site are
 * served there. Every other path answers "not found".
 *
 * W-1037: when the site has a main host name, a request at any other host name of the site is
 * answered with a permanent redirect to the same path at the main host name. A name under a
 * whole-domain entry is answered the same way.
 */
class ServeSiteHost
{
    /** Requests one visitor makes to a site host in one minute. */
    private const PER_MINUTE = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        if ($this->ownHost($host)) {
            return $next($request);
        }
        $served = app(SiteHosts::class)->servedAt($host);
        if ($served === null) {
            return $next($request);
        }
        $siteId = $served['site_id'];
        // W-1037: every other host name of the site goes to the main host name, with the same path and query.
        if ($served['redirect_to'] !== null && in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $query = $request->getQueryString();

            return response('', 301, ['Location' => 'https://'.$served['redirect_to'].'/'.ltrim($request->getPathInfo(), '/').($query !== null && $query !== '' ? '?'.$query : ''), 'Cache-Control' => 'public, max-age=3600']);
        }

        // W-0983: a site host has no session and no account, so the browser names the language of the fixed words.
        app()->setLocale(SetLocale::negotiate((string) $request->header('Accept-Language', '')) ?? 'en');
        $public = app(SitePublic::class);
        // W-1049: the one address that takes a POST is a form of the site.
        $formBlock = $request->isMethod('POST') && preg_match('#^forms/([0-9a-fA-F-]{36})$#', trim($request->path(), '/'), $fm) === 1 ? $fm[1] : null;
        if ($formBlock === null && ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return response('', 405, ['Allow' => 'GET, HEAD']);
        }
        $key = 'site-host:'.$host.':'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            return response(__('Too many requests. Try again in a minute.'), 429, ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '60']);
        }
        RateLimiter::hit($key, 60);

        $site = $public->byId($siteId);
        if ($site === null) {
            return $public->missing();
        }
        if ($formBlock !== null) {
            return $public->formEntry($site, $formBlock, $request, '');
        }
        $path = trim($request->path(), '/');
        if ($path === '') {
            // W-1034: a WordPress address by number (/?p=12, /?page_id=3) goes where it is now.
            $query = $request->getQueryString();
            if ($query !== null && \App\Services\Sites\SiteRedirects::normalize('/?'.$query) !== null) {
                $old = $public->oldAddress($site, '/', $query, '');
                if ($old->getStatusCode() === 301) {
                    return $old;
                }
            }

            return $public->page($site, null, '', true);
        }
        // W-1035: the sitemap and the robots file at the root of the owner's own host name.
        if ($path === 'sitemap.xml') {
            return $public->sitemap($site, '');
        }
        if ($path === 'robots.txt') {
            return $public->robots($site, '');
        }
        if (preg_match('#^files/([0-9a-fA-F-]{36})$#', $path, $m) === 1) {
            return $public->file($site, $m[1]);
        }
        // Wave V: an event page (W-1048) and a video of the owner's library (W-1051).
        if (preg_match('#^events/([0-9a-fA-F-]{36})$#', $path, $m) === 1) {
            return $public->event($site, $m[1], '', true);
        }
        if (preg_match('#^videos/([0-9a-fA-F-]{36})$#', $path, $m) === 1) {
            return $public->video($site, $m[1]);
        }
        if (preg_match(Sites::PAGE_SLUG, $path) === 1) {
            $page = $public->page($site, $path, '', true);
            if ($page->getStatusCode() !== 404) {
                return $page;
            }
        }

        // W-1034: an old address of the site (a WordPress page, post or picture) goes where it is now.
        return $public->oldAddress($site, '/'.$path, $request->getQueryString(), '');
    }

    /** This node's own names: they never serve a site, so they never read the table. */
    private function ownHost(string $host): bool
    {
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $app = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $app !== '' && $host === $app;
    }
}
