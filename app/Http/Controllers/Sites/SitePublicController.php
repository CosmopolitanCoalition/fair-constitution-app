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

        return $site === null ? $this->public->missing() : $this->public->page($site, null, Sites::address($slug), $request->user() === null);
    }

    public function page(Request $request, string $slug, string $page): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->page($site, $page, Sites::address($slug), $request->user() === null);
    }

    public function file(string $slug, string $file): Response
    {
        $site = $this->public->bySlug($slug);

        return $site === null ? $this->public->missing() : $this->public->file($site, $file);
    }
}
