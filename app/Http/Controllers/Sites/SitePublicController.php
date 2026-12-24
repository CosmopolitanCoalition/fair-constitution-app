<?php

namespace App\Http\Controllers\Sites;

use App\Http\Controllers\Controller;
use App\Services\Sites\SitePublic;
use App\Services\Sites\Sites;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lane sites (W-0748): the public pages of a site on the node's own address, /site/<name>.
 * No sign-in is needed. A visitor reads only the published copy. The owner's analytics tag
 * loads only for a visitor who is not signed in on this node.
 */
class SitePublicController extends Controller
{
    public function __construct(private readonly SitePublic $public) {}

    public function front(Request $request, string $slug): Response
    {
        $site = $this->public->bySlug($slug);

        if ($site === null) {
            return $this->public->missing();
        }
        // W-1037: a WordPress address by number (?p=12, ?page_id=3) works here as on the owner's own host name.
        $query = $request->getQueryString();
        if ($query !== null && \App\Services\Sites\SiteRedirects::normalize('/?'.$query) !== null) {
            $old = $this->public->oldAddress($site, '/', $query, Sites::address($slug));
            if ($old->getStatusCode() === 301) {
                return $old;
            }
        }

        return $this->public->page($site, null, Sites::address($slug), $request->user() === null);
    }

    public function page(Request $request, string $slug, string $page): Response
    {
        $site = $this->public->bySlug($slug);

        if ($site === null) {
            return $this->public->missing();
        }
        $out = $this->public->page($site, $page, Sites::address($slug), $request->user() === null);

        // W-1034: a name the site has no page for may be an old address.
        return $out->getStatusCode() === 404 ? $this->public->oldAddress($site, '/'.$page, $request->getQueryString(), Sites::address($slug)) : $out;
    }

    /** W-1035: the sitemap of the site. */
    public function sitemap(string $slug): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->sitemap($site, Sites::address($slug));
    }

    /** W-1035: the robots file of the site. */
    public function robots(string $slug): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->robots($site, Sites::address($slug));
    }

    /** W-1034: an old address of the site goes where it is now. */
    public function old(Request $request, string $slug, string $path): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->oldAddress($site, '/'.$path, $request->getQueryString(), Sites::address($slug));
    }

    /** W-1048: the page of one event of the owner's calendar. */
    public function event(Request $request, string $slug, string $event): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->event($site, $event, Sites::address($slug), $request->user() === null);
    }

    /** W-1049: a visitor sends a form of the site. */
    public function form(Request $request, string $slug, string $block): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->formEntry($site, $block, $request, Sites::address($slug));
    }

    /** W-1051: one video of the owner's library, for the video block. */
    public function video(string $slug, string $file): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->video($site, $file);
    }

    public function file(string $slug, string $file): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->file($site, $file);
    }
}
