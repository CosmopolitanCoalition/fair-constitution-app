<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Sites\SiteAnalytics;
use App\Services\Sites\SiteHosts;
use App\Services\Sites\SiteOwners;
use App\Services\Sites\SitePublic;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\Move\SiteMoves;
use App\Services\Sites\Sites;
use App\Services\Sites\Toolkit\ToolkitPrint;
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

    /** W-1037: one page with its blocks, for the editor of a large site. */
    public function page(Request $request, string $id, string $page): JsonResponse
    {
        return $this->attempt(fn () => $this->sites->onePage($this->sites->site($request->user(), $id), $page));
    }

    /** W-1037: more pictures or old addresses of a site, by a search or the next part of the list. */
    public function find(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['what' => 'required|string|in:files,redirects', 'q' => 'nullable|string|max:120', 'from' => 'nullable|integer|min:0|max:10000000']);

        return $this->attempt(fn () => $this->sites->findRows($this->sites->site($request->user(), $id), $d['what'], (string) ($d['q'] ?? ''), (int) ($d['from'] ?? 0)));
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
        $d = $request->validate(['menu' => 'present|array|max:500', 'menu.*' => 'string|max:40', 'front_page_id' => 'required|uuid']);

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
        $copy = $this->sites->previewCopy($site, $page);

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
        $d = $request->validate(['host' => 'required|string|max:253', 'share' => 'required|string|in:'.implode(',', SiteHosts::SHARES), 'with_subdomains' => 'nullable|boolean']);

        return $this->act($request, $id, fn ($site) => $this->hosts->add($site, $d['host'], $d['share'], (bool) ($d['with_subdomains'] ?? false)));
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

    /** W-1037: one verified host name becomes the main one. Every other host name of the site then redirects to it. No host clears the choice. */
    public function mainHost(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['host' => 'nullable|uuid']);

        return $this->act($request, $id, fn ($site) => $this->hosts->setMain($site, $d['host'] ?? null));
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
                throw new SiteRefused(__('Write an old path that starts with / and a page of this site or a web address.'));
            }
        });
    }

    /** W-1035: the owner removes a redirect. */
    public function removeRedirect(Request $request, string $id, string $redirect): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => app(\App\Services\Sites\SiteRedirects::class)->remove((string) $site->id, $redirect));
    }

    /** W-1048: the owner says who one event of the calendar is for. */
    public function eventRule(Request $request, string $id, string $event): JsonResponse
    {
        $d = $request->validate(['members' => 'nullable|string|max:40']);

        return $this->act($request, $id, fn ($site) => app(\App\Services\Sites\SiteEvents::class)->setRule($site, $event, (string) ($d['members'] ?? '')));
    }

    /** W-1049: the entries of the forms of the site, for its editors. Reading them marks them read. */
    public function formEntries(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['before' => 'nullable|uuid']);

        return $this->attempt(function () use ($request, $id, $d) {
            $site = $this->sites->site($request->user(), $id);
            $forms = app(\App\Services\Sites\SiteForms::class);
            $list = $forms->list($site, $d['before'] ?? null);
            $forms->markRead($site, array_column($list['entries'], 'id'));

            return $list;
        });
    }

    /** W-1049: the owner removes one entry. */
    public function removeFormEntry(Request $request, string $id, string $entry): JsonResponse
    {
        return $this->attempt(function () use ($request, $id, $entry) {
            $site = $this->sites->site($request->user(), $id);
            $forms = app(\App\Services\Sites\SiteForms::class);
            $forms->remove($site, $entry);

            return $forms->list($site);
        });
    }

    /** W-1053: an editor picks one of their own Cloudflare connections for the edge cache of the site, or none. */
    public function edge(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['integration_id' => 'nullable|uuid']);

        return $this->act($request, $id, function ($site) use ($request, $d) {
            $refused = app(\App\Services\Sites\SiteEdgeCache::class)->set($request->user(), $site, $d['integration_id'] ?? null);
            if ($refused !== null) {
                throw new SiteRefused($refused);
            }

            return null;
        });
    }

    /** W-1107: the owner enters or removes the verification mark of a search service. It goes live at the next publish. */
    public function searchMarks(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['google' => 'sometimes|nullable|string|max:600', 'bing' => 'sometimes|nullable|string|max:600']);

        return $this->act($request, $id, fn ($site) => app(\App\Services\Sites\SiteSearchServices::class)->saveMarks($site, $d));
    }

    /** W-1107: an editor picks one of their own search data connections for the figures of the site, or none. */
    public function searchConnection(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['integration_id' => 'nullable|uuid']);

        return $this->act($request, $id, function ($site) use ($request, $d) {
            $refused = app(\App\Services\Sites\SiteSearchServices::class)->setConnection($request->user(), $site, $d['integration_id'] ?? null);
            if ($refused !== null) {
                throw new SiteRefused($refused);
            }

            return null;
        });
    }

    /** W-1107: the editor asks for the search figures now. The answer says what the search service answered. */
    public function searchFigures(Request $request, string $id): JsonResponse
    {
        return $this->act($request, $id, fn ($site) => ['search_refresh' => app(\App\Services\Sites\SiteSearchServices::class)->refresh($site)]);
    }

    private function act(Request $request, string $id, callable $change): JsonResponse
    {
        return $this->attempt(function () use ($request, $id, $change) {
            $user = $request->user();
            $extra = $change($this->sites->site($user, $id));

            return (is_array($extra) ? $extra : []) + $this->editorView($user, $this->sites->site($user, $id));
        });
    }

    /** W-1050: the toolkit page: the requests of one site the person edits, the printing and the old list. */
    public function toolkits(Request $request): Response
    {
        $sites = [];
        foreach ($this->sites->mine($request->user()) as $row) {
            if ($row['site'] !== null) {
                $sites[] = ['id' => $row['site']['id'], 'title' => $row['site']['title'], 'owner' => (string) ($row['owner']['label'] ?? '')];
            }
        }
        $want = strtolower((string) $request->query('site', ''));
        $ids = array_column($sites, 'id');
        $id = in_array($want, $ids, true) ? $want : ($ids[0] ?? null);
        $site = $id !== null ? $this->sites->site($request->user(), $id) : null;

        return Inertia::render('Personal/Toolkits', [
            'sites' => $sites, 'site' => $id,
            'view' => $site !== null ? app(\App\Services\Sites\SiteToolkits::class)->view($site) : ['ready' => \App\Services\Sites\SiteToolkits::ready()],
            'print' => $site !== null ? app(ToolkitPrint::class)->view($request->user(), $site) : ['ready' => false],
        ]);
    }

    /** W-1050: one page of the toolkit requests of the site, for its officers. */
    public function toolkitRequests(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['state' => 'nullable|string|max:10', 'before' => 'nullable|uuid']);

        return $this->attempt(function () use ($request, $id, $d) {
            $site = $this->sites->site($request->user(), $id);
            $kits = app(\App\Services\Sites\SiteToolkits::class);

            return $kits->list($site, $d['state'] ?? null, $d['before'] ?? null) + ['view' => $kits->view($site)];
        });
    }

    /** W-1050: an officer changes the state of one request, with the tracking code of the parcel. */
    public function toolkitState(Request $request, string $id, string $toolkit): JsonResponse
    {
        $d = $request->validate(['state' => 'required|string|max:10', 'tracking' => 'nullable|string|max:240']);

        return $this->attempt(function () use ($request, $id, $toolkit, $d) {
            $site = $this->sites->site($request->user(), $id);
            $kits = app(\App\Services\Sites\SiteToolkits::class);
            $kits->setState($site, (string) $request->user()->id, $toolkit, $d['state'], array_key_exists('tracking', $d) ? (string) $d['tracking'] : null);

            return ['view' => $kits->view($site)];
        });
    }

    /** W-1050: an officer orders the toolkit of one approved request from the connected print service. */
    public function toolkitSend(Request $request, string $id, string $toolkit): JsonResponse
    {
        $d = $request->validate(['mode' => 'nullable|string|in:test,prod']);

        return $this->attempt(function () use ($request, $id, $toolkit, $d) {
            $site = $this->sites->site($request->user(), $id);
            $kits = app(\App\Services\Sites\SiteToolkits::class);

            return ['said' => $kits->send($site, (string) $request->user()->id, $toolkit, $d['mode'] ?? 'test'), 'view' => $kits->view($site),
                'print' => app(ToolkitPrint::class)->view($request->user(), $site)];
        });
    }

    /** W-1050: an officer corrects the parcel address of one request. */
    public function toolkitParcel(Request $request, string $id, string $toolkit): JsonResponse
    {
        $d = $request->validate(['parcel' => 'required|array|max:10', 'parcel.*' => 'nullable|string|max:400']);

        return $this->attempt(function () use ($request, $id, $toolkit, $d) {
            $site = $this->sites->site($request->user(), $id);
            $kits = app(\App\Services\Sites\SiteToolkits::class);
            $kits->saveParcel($site, $toolkit, $d['parcel']);

            return ['request' => $kits->one($site, $toolkit), 'view' => $kits->view($site)];
        });
    }

    /** W-1050: the open order of one request was cancelled at the print service or the print shop. */
    public function toolkitRelease(Request $request, string $id, string $toolkit): JsonResponse
    {
        return $this->toolkitWork($request, $id, fn ($print, $site) => $print->release($site, $toolkit));
    }

    /** W-1050: how the site has its toolkits made and sent. */
    public function toolkitPrint(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['way' => 'required|string|max:10', 'integration_id' => 'nullable|uuid', 'products' => 'nullable|array|max:'.ToolkitPrint::MAX_PRODUCTS,
            'products.*.id' => 'nullable|string|max:20', 'products.*.quantity' => 'nullable|integer|min:1|max:250', 'mail' => 'nullable|string|max:20',
            'mode' => 'nullable|string|in:test,prod', 'notify' => 'nullable|boolean', 'email' => 'nullable|string|max:200']);

        return $this->toolkitWork($request, $id, fn ($print, $site) => $print->save($request->user(), $site, $d));
    }

    /** W-1050: asks the print service for the state of the open orders of the site now. */
    public function toolkitCheck(Request $request, string $id): JsonResponse
    {
        return $this->toolkitWork($request, $id, fn ($print, $site) => ['checked' => $print->follow($site, 200)]);
    }

    /** W-1050: the list for a print shop, as a file or by email. */
    public function toolkitList(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['by_mail' => 'required|boolean']);

        return $this->toolkitWork($request, $id, fn ($print, $site) => ['list' => $print->orderList($site, (string) $request->user()->id, (bool) $d['by_mail'])]);
    }

    /** One write about the printing. The answer holds the whole state of the page again. */
    private function toolkitWork(Request $request, string $id, callable $fn): JsonResponse
    {
        return $this->attempt(function () use ($request, $id, $fn) {
            $site = $this->sites->site($request->user(), $id);
            $print = app(ToolkitPrint::class);
            $out = $fn($print, $site);

            return (is_array($out) ? $out : []) + ['view' => app(\App\Services\Sites\SiteToolkits::class)->view($site), 'print' => $print->view($request->user(), $site)];
        })->header('Cache-Control', 'no-store, private');
    }

    /** W-1050: one chunk of a list of old requests. */
    public function toolkitImport(Request $request, string $id): JsonResponse
    {
        $d = $request->validate(['columns' => 'required|array|max:'.count(\App\Services\Sites\SiteToolkits::COLUMNS), 'columns.*' => 'nullable|string|max:120',
            'rows' => 'required|array|min:1|max:'.\App\Services\Sites\SiteToolkits::IMPORT_CHUNK, 'rows.*' => 'array|max:60']);

        return $this->attempt(function () use ($request, $id, $d) {
            $site = $this->sites->site($request->user(), $id);
            $kits = app(\App\Services\Sites\SiteToolkits::class);

            return ['result' => $kits->import($site, $d['columns'], $d['rows']), 'view' => $kits->view($site)];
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
        return ['ready' => $this->sites->ready(), 'owners' => $this->sites->mine($user), 'move_ready' => SiteMoves::ready(), 'moves' => app(SiteMoves::class)->mine($user),
            'imports' => app(\App\Services\Sites\Import\WordPressImport::class)->recent($user)];
    }

    private function editorView(User $user, object $site): array
    {
        return $this->sites->view($user, $site) + [
            'move_ready' => SiteMoves::ready(),
            'hosts' => $this->hosts->list($site),
            'host_target' => $this->hosts->target(),
            'analytics' => $this->analytics->view($user, $site),
            // Wave V, lane 10: the calendars and events of the owner (W-1048), the count of new form entries (W-1049),
            // the subjects of the owner's video library (W-1051) and the edge cache (W-1053).
            'calendars' => app(\App\Services\Sites\SiteEvents::class)->calendars((string) $site->owner_type, (string) $site->owner_id),
            'events' => app(\App\Services\Sites\SiteEvents::class)->editorList($site),
            'event_levels' => (string) $site->owner_type === 'organization' ? app(\App\Services\Organizations\OrgMemberLevels::class)->levels((string) $site->owner_id) : [],
            'event_members' => (string) $site->owner_type === 'organization' && \App\Services\Sites\SiteEvents::rulesReady(),
            'form_entries_new' => \App\Services\Sites\SiteForms::ready() ? \Illuminate\Support\Facades\DB::table('site_form_entries')->where('site_id', $site->id)->whereNull('read_at')->limit(\App\Services\Sites\SiteForms::MAX_KEPT)->count() : 0,
            'video_subjects' => app(\App\Services\Sites\SiteVideos::class)->subjects((string) $site->owner_type, (string) $site->owner_id),
            // W-1046: the donation buttons of the owner, for the donation block.
            'gift_buttons' => array_values(array_map(fn (array $b) => ['id' => $b['id'], 'name' => $b['name'], 'currency' => $b['currency']], array_filter(
                app(\App\Services\Payments\PaymentButtons::class)->forOwner((string) $site->owner_type, (string) $site->owner_id), fn (array $b) => $b['kind'] === 'gift'))),
            'follower_accounts' => \App\Services\Sites\Blocks\FollowersBlock::shown((string) $site->owner_type, (string) $site->owner_id), // lane follower-counts
            'edge' => app(\App\Services\Sites\SiteEdgeCache::class)->view($user, $site),
            'toolkit' => app(\App\Services\Sites\SiteToolkits::class)->view($site), // W-1050
            'search_services' => app(\App\Services\Sites\SiteSearchServices::class)->view($user, $site), // W-1107
        ];
    }
}
