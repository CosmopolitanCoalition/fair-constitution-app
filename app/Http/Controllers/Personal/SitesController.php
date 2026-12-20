<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Sites\SiteAnalytics;
use App\Services\Sites\SiteHosts;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SitePublic;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Sites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Lane sites (W-0748): the site editor at /settings/sites.
 *
 * Every signed-in person opens the page. It lists the owners the person edits a site for: the
 * person, the households they head, the organizations they act for and, for the node operator,
 * the community. Each write answers with the whole editor data again, or with one plain
 * sentence and status 422. A site the person does not edit answers "not found".
 */
class SitesController extends Controller
{
    public function __construct(
        private readonly Sites $sites,
        private readonly SiteHosts $hosts,
        private readonly SiteAnalytics $analytics,
        private readonly SitePublic $public,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Personal/Sites', ['view' => $this->listView($request->user())]);
    }

    public function list(Request $request): JsonResponse
    {
        return response()->json($this->listView($request->user()));
    }

    public function create(Request $request): JsonResponse
    {
        $d = $request->validate([
            'owner_type' => 'required|string|in:'.implode(',', SiteOwners::TYPES), 'owner_id' => 'required|uuid',
            'slug' => 'required|string|max:40', 'title' => 'required|string|max:200',
        ]);

        return $this->attempt(fn () => ['id' => $this->sites->create($request->user(), $d['owner_type'], strtolower($d['owner_id']), $d['slug'], $d['title'])]
            + $this->listView($request->user()));
    }

    public function edit(Request $request, string $id): Response
    {
        try {
            $site = $this->sites->site($request->user(), $id);
        } catch (SiteRefused) {
            abort(404);
        }

        return Inertia::render('Personal/SiteEditor', ['site' => $this->editorView($request->user(), $site)]);
    }

    public function data(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, fn () => null);
    }

    public function settings(Request $request, string $id): JsonResponse
    {
        $d = $request->validate([
            'title' => 'sometimes|required|string|max:200', 'description' => 'sometimes|nullable|string|max:600',
            'theme' => 'sometimes|required|string|max:8', 'accent' => 'sometimes|required|string|max:12', 'slug' => 'sometimes|required|string|max:40',
            'share_file_id' => 'sometimes|nullable|string|max:40', 'search_hidden' => 'sometimes|boolean', // W-1035
        ]);

        return $this->act($request, $id, fn ($site) => $this->sites->saveSettings($request->user(), $site, $d));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->sites->remove($request->user(), $this->sites->site($request->user(), $id));

            return $this->listView($request->user());
        });
    }

    public function addPage(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['title' => 'required|string|max:200', 'slug' => 'nullable|string|max:40']);

        return $this->act($request, $id, fn ($site) => ['page_id' => $this->sites->addPage($request->user(), $site, $d['title'], $d['slug'] ?? null)]);
    }

    public function savePage(Request $request, string $id, string $page): JsonResponse
    {
        $d = $request->validate(['title' => 'sometimes|required|string|max:200', 'slug' => 'sometimes|required|string|max:40', 'blocks' => 'sometimes|nullable|array',
            // W-1035: the search title, description, share picture and kind of the page.
            'seo_title' => 'sometimes|nullable|string|max:240', 'seo_description' => 'sometimes|nullable|string|max:600',
            'share_file_id' => 'sometimes|nullable|string|max:40', 'page_kind' => 'sometimes|nullable|string|max:12',
            'members_only' => 'sometimes|nullable|string|max:40']); // W-1045

        return $this->act($request, $id, fn ($site) => $this->sites->savePage($request->user(), $site, $page, $d));
    }

    public function removePage(Request $request, string $id, string $page): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => $this->sites->removePage($request->user(), $site, $page));
    }

    public function menu(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['menu' => 'present|array|max:40', 'menu.*' => 'string|max:40', 'front_page_id' => 'required|uuid']);

        return $this->act($request, $id, fn ($site) => $this->sites->saveMenu($request->user(), $site, $d['menu'], $d['front_page_id']));
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => $this->sites->publish($request->user(), $site));
    }

    /** Takes the site off the web. It has no throttle, so it always works when it is needed. */
    public function unpublish(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => $this->sites->unpublish($request->user(), $site));
    }

    /** The draft as a visitor would see it after publishing. No analytics tag runs here. */
    public function preview(Request $request, string $id, ?string $page = null): HttpResponse
    {
        try {
            $site = $this->sites->site($request->user(), $id);
        } catch (SiteRefused) {
            return $this->public->missing();
        }
        $copy = $this->sites->build($site, $this->sites->pages($site), $this->sites->files($site));

        return $this->public->show($site, $copy, $page, '/settings/sites/'.$site->id.'/preview', null, true);
    }

    /** One picture of the site, for the editor and the preview. */
    public function previewFile(Request $request, string $id, string $file): HttpResponse
    {
        try {
            $site = $this->sites->site($request->user(), $id);
        } catch (SiteRefused) {
            return $this->public->missing();
        }

        return $this->public->send($site, strtolower($file));
    }

    public function upload(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['file' => 'required|file', 'in_media' => 'nullable|boolean']);

        return $this->act($request, $id, fn ($site) => ['file_id' => $this->sites->upload($request->user(), $site, $d['file'], (bool) ($d['in_media'] ?? true))]);
    }

    public function fileMedia(Request $request, string $id, string $file): JsonResponse
    {
        $d = $request->validate(['in_media' => 'required|boolean']);

        return $this->act($request, $id, fn ($site) => $this->sites->setInMedia($request->user(), $site, $file, (bool) $d['in_media']));
    }

    public function removeFile(Request $request, string $id, string $file): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => $this->sites->removeFile($request->user(), $site, $file));
    }

    public function addHost(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['host' => 'required|string|max:253', 'share' => 'required|string|in:'.implode(',', SiteHosts::SHARES)]);

        return $this->act($request, $id, fn ($site) => $this->hosts->add($site, $d['host'], $d['share']));
    }

    /** One lookup the owner starts. The answer says in plain words what was found. */
    public function checkHost(Request $request, string $id, string $host): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => ['checked' => $this->hosts->check($site, $host)]);
    }

    public function hostShare(Request $request, string $id, string $host): JsonResponse
    {
        $d = $request->validate(['share' => 'required|string|in:'.implode(',', SiteHosts::SHARES)]);

        return $this->act($request, $id, fn ($site) => $this->hosts->setShare($site, $host, $d['share']));
    }

    public function removeHost(Request $request, string $id, string $host): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => $this->hosts->remove($site, $host));
    }

    public function analytics(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['integration_id' => 'nullable|uuid']);

        return $this->act($request, $id, function ($site) use ($request, $d) {
            $refused = $this->analytics->set($request->user(), $site, $d['integration_id'] ?? null);
            if ($refused !== null) {
                throw new SiteRefused($refused);
            }

            return null;
        });
    }

    /** Runs one change on a site the person edits and answers with the editor data. */
    /** W-1035: the owner adds or changes a redirect from an old address. It goes live at the next publish. */
    public function addRedirect(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['from' => 'required|string|max:255', 'to' => 'required|string|max:255']);

        return $this->act($request, $id, function ($site) use ($d) {
            $to = trim($d['to']);
            $page = ltrim($to, '/');
            // A name of a page of the site is kept as a page link, so it follows a rename of the address.
            if (preg_match(Sites::PAGE_SLUG, $page) === 1 && \Illuminate\Support\Facades\DB::table('site_pages')->where('site_id', $site->id)->where('slug', $page)->exists()) {
                $to = 'page:'.$page;
            }
            if (! app(\App\Services\Sites\SiteRedirects::class)->put((string) $site->id, $d['from'], $to)) {
                throw new SiteRefused('Write an old path that starts with / and a page of this site or a web address.');
            }
        });
    }

    /** W-1035: the owner removes a redirect. */
    public function removeRedirect(Request $request, string $id, string $redirect): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => app(\App\Services\Sites\SiteRedirects::class)->remove((string) $site->id, $redirect));
    }

    private function act(Request $request, string $id, callable $change): JsonResponse
    {
        return $this->attempt(function () use ($request, $id, $change) {
            $user = $request->user();
            $extra = $change($this->sites->site($user, $id));

            return (is_array($extra) ? $extra : []) + $this->editorView($user, $this->sites->site($user, $id));
        });
    }

    private function attempt(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (SiteRefused $e) {
            return response()->json(['message' => $e->getMessage()], $e->getMessage() === 'That site was not found.' ? 404 : 422);
        }
    }

    private function listView(User $user): array
    {
        return ['ready' => $this->sites->ready(), 'owners' => $this->sites->mine($user)];
    }

    private function editorView(User $user, object $site): array
    {
        return $this->sites->view($user, $site) + [
            'hosts' => $this->hosts->list($site),
            'host_target' => $this->hosts->target(),
            'analytics' => $this->analytics->view($user, $site),
        ];
    }
}
