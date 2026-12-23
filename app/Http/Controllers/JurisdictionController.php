<?php

namespace App\Http\Controllers;

use App\Models\Jurisdiction;
use App\Services\Setup\MapAcceptanceOptions;
use App\Services\Setup\MapAcceptanceResult;
use App\Services\Setup\MapAcceptanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class JurisdictionController extends Controller
{
    /** Rows-per-page choices for the jurisdictions list (2026-08-08). */
    private const PER_PAGE_OPTIONS = [25, 50, 100, 200];

    /** Public, paged traversal of the complete place tree, one parent at a time. */
    public function index(Request $request): Response
    {
        if ($request->query('view') === 'operations') {
            abort_unless((bool) $request->user()?->is_operator, 403);

            return $this->operationsIndex($request);
        }

        // Lane which-box (W-0550): a box that does not keep the community record shows the
        // communities from a linked node, marked with that node, or a plain message that names
        // what is missing. A box that keeps it reads its own tables below, as before.
        $nodeSource = app(\App\Services\Node\PageSource::class)->communityList($request->user());
        if ($nodeSource !== null) {
            return Inertia::render('Jurisdictions/Browse', [
                'places' => ['data' => [], 'current_page' => 1, 'next_page_url' => null, 'prev_page_url' => null],
                'parent' => null,
                'jurisdictionContext' => null,
                'filters' => ['search' => ''],
                'scope' => 'roots',
                'node_source' => $nodeSource,
            ]);
        }

        $request->validate([
            'parent' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $identity = ['id', 'parent_id', 'name', 'slug', 'adm_level', 'population'];
        $parent = $request->filled('parent')
            ? Jurisdiction::query()->where('slug', $request->string('parent')->toString())->firstOrFail($identity)
            : ($request->query('scope') === 'roots' ? null : Jurisdiction::query()
                ->whereNull('parent_id')->where('adm_level', 0)->orderBy('id')->first($identity));
        $search = trim($request->string('search')->toString());

        // Browse one indexed parent at a time. No whole-world search, count,
        // geometry, descendant traversal or institution join precedes paging.
        // Page size is a presentation choice, not an ETL resource setting.
        $places = DB::table('jurisdictions')
            ->whereNull('deleted_at')
            ->when($parent, fn ($q) => $q->where('parent_id', $parent->id), fn ($q) => $q->whereNull('parent_id'))
            ->when($search !== '', fn ($q) => $q->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('name')->orderBy('id')
            ->simplePaginate(24, $identity)
            ->withQueryString();

        $ids = $places->getCollection()->pluck('id')->all();
        $legislatures = $ids === [] ? collect() : DB::table('legislatures')
            ->whereIn('jurisdiction_id', $ids)->whereNull('deleted_at')
            ->orderBy('id')->get(['id', 'jurisdiction_id'])->keyBy('jurisdiction_id');
        $places->getCollection()->transform(function ($place) use ($legislatures) {
            $place->legislature_id = $legislatures->get($place->id)?->id;
            $place->has_children = DB::table('jurisdictions')
                ->where('parent_id', $place->id)->whereNull('deleted_at')->exists();

            return $place;
        });

        return Inertia::render('Jurisdictions/Browse', [
            'places' => $places,
            'parent' => $parent ? \App\Support\JurisdictionContext::chip($parent) : null,
            'jurisdictionContext' => $parent ? \App\Support\JurisdictionContext::for($parent) : null,
            'filters' => ['search' => $search],
            'scope' => $parent ? null : 'roots',
        ]);
    }

    /** Existing activation and import registry, kept inside host operations. */
    private function operationsIndex(Request $request): Response
    {
        $jurisdictions = DB::table('jurisdictions')
            ->whereNull('deleted_at')
            ->when($request->search, fn ($q, $s) => $q->where('name', 'ilike', "%{$s}%"))
            ->when($request->filled('adm_level'), fn ($q) => $q->where('adm_level', (int) $request->adm_level))
            // Activation filter (operator tour, 2026-08-08): activated =
            // holds a live legislature.
            ->when($request->filled('active'), function ($q) use ($request) {
                $exists = fn ($qq) => $qq->from('legislatures')
                    ->whereColumn('legislatures.jurisdiction_id', 'jurisdictions.id')
                    ->whereNull('legislatures.deleted_at');
                $request->boolean('active') ? $q->whereExists($exists) : $q->whereNotExists($exists);
            })
            ->orderBy('adm_level')
            ->orderBy('name')
            ->select(
                'id', 'name', 'slug', 'adm_level', 'population', 'population_year'
            )
            // Per-row legislature presence drives the Activate / Districts
            // action column (manual-first arc, operator 2026-08-06).
            ->selectSub(function ($q) {
                $q->from('legislatures')
                  ->whereColumn('legislatures.jurisdiction_id', 'jurisdictions.id')
                  ->whereNull('legislatures.deleted_at')
                  ->select('legislatures.id')
                  ->limit(1);
            }, 'legislature_id')
            // HALF-ACTIVATED detector (operator-caught 2026-08-08): a place can
            // hold a legislature (seat math) with NO active election board —
            // the R-08 substrate the mapper's F-ELB-008 filing needs. The row
            // then offers "Finish activation" instead of pretending it is done.
            ->selectRaw("EXISTS (SELECT 1 FROM election_boards eb
                                  WHERE eb.jurisdiction_id = jurisdictions.id
                                    AND eb.status = 'active' AND eb.deleted_at IS NULL) AS has_board")
            // DIRECT children still lacking a legislature (operator, 2026-08-08):
            // "+ children" must survive the parent's own activation — a place
            // can be activated while its whole subtree is not. Direct children
            // only, on the parent_id index: cheap at any page size, and once
            // those activate the button reappears on THEM, so the tree stays
            // walkable level by level (the recursive job still does the whole
            // subtree in one click from any height).
            ->selectRaw("(SELECT count(*) FROM jurisdictions c
                           WHERE c.parent_id = jurisdictions.id AND c.deleted_at IS NULL
                             AND NOT EXISTS (SELECT 1 FROM legislatures l
                                              WHERE l.jurisdiction_id = c.id
                                                AND l.deleted_at IS NULL)) AS inactive_children")
            // The ancestor CHAIN per row (operator tour, 2026-08-08): same-named
            // places are only tellable apart by their lineage — "Earth › USA ›
            // Illinois". Scalar recursive subquery, ≤6 hops, page-bounded.
            ->selectRaw("(
                WITH RECURSIVE up AS (
                    SELECT p.id, p.parent_id, p.name, 1 AS depth
                      FROM jurisdictions p
                     WHERE p.id = jurisdictions.parent_id AND p.deleted_at IS NULL
                    UNION ALL
                    SELECT a.id, a.parent_id, a.name, up.depth + 1
                      FROM jurisdictions a JOIN up ON a.id = up.parent_id
                     WHERE a.deleted_at IS NULL
                )
                SELECT string_agg(up.name, ' › ' ORDER BY up.depth DESC) FROM up
            ) AS chain")
            // Rows per page (operator, 2026-08-08). Allowlisted, not free —
            // each row carries a recursive ancestor-chain subquery, so an
            // arbitrary ?per_page=100000 would be a self-inflicted planet
            // scan. 200 is the ceiling that still paints instantly.
            ->paginate(in_array((int) $request->input('per_page'), self::PER_PAGE_OPTIONS, true)
                ? (int) $request->input('per_page')
                : 50)
            ->withQueryString();

        // Attach any RUNNING subtree activation to its row, so a mid-run page
        // refresh still shows the bar instead of dropping back to a button
        // (2026-08-08). One cache round-trip for the page, not one per row.
        $rows = $jurisdictions->getCollection();
        if ($rows->isNotEmpty()) {
            $keys = $rows->map(fn ($j) => \App\Jobs\ActivateSubtreeJob::progressKey((string) $j->id))->all();
            $progress = \Illuminate\Support\Facades\Cache::many($keys);
            $rows->transform(function ($j) use ($progress) {
                $j->subtree_progress = $progress[\App\Jobs\ActivateSubtreeJob::progressKey((string) $j->id)] ?? null;

                return $j;
            });
        }

        // Activation-mode context for the list's operator controls
        // (2026-08-08 — the harmonized activation surface).
        $instance = \App\Models\InstanceSettings::query()->whereNull('deleted_at')->first();

        return Inertia::render('Jurisdictions/Index', [
            'jurisdictions' => $jurisdictions,
            'filters' => $request->only(['search', 'adm_level', 'active', 'per_page']),
            'per_page_options' => self::PER_PAGE_OPTIONS,
            'scale' => [
                'mode'            => (string) ($instance?->institution_scale_mode ?? 'eager'),
                'map_accepted_at' => $instance?->map_accepted_at?->toIso8601String(),
                // Sandbox worlds get the per-row Simulate control.
                'is_sandbox'      => $instance?->game_mode === 'sandbox',
                // Half-activated backlog (legislature, no board), the bulk
                // boot's badge. Only the operator bar shows it, and the count
                // reads every legislature, so a visitor's page skips it.
                'half_activated'  => (bool) $request->user()?->is_operator ? $this->halfActivatedCount() : 0,
            ],
        ]);
    }

    /**
     * Jurisdiction detail page — Phase P.6 redesign. Becomes the place where
     * the operator reviews imported map data per-jurisdiction and accepts
     * the global dataset (at planet scope).
     *
     * Adopted from Legislature/Show.vue's sidebar layout pattern (header,
     * breadcrumb, quick stats, collapsible meta panel, review-issue badges,
     * children list). The map pane gets WorldPop raster overlay toggle and
     * Protomaps base tiles (via P.7).
     *
     * Per the P.4 constraint, this viewer does NOT echo `type_a_seats`
     * or `type_b_seats` — those stay in the legislature browser
     * (`/legislatures/{id}`) where the district mapper owns the
     * seat-budget concern. (The previous per-jurisdiction
     * `type_a_apportioned` / `type_b_apportioned` columns were dropped
     * by migration 2026_05_22_000002_apportionment_cleanup.php —
     * apportionment lives only at the district level now.)
     */
    /** GET /jurisdictions/{slug} — the PLACE's own page (operator 2026-09-10). */
    public function home(Jurisdiction $jurisdiction): Response
    {
        $props = $this->viewerProps($jurisdiction);
        $props['surface']  = \App\Support\SurfaceMeta::for('jurisdictions/place');
        $props['map_href'] = '/jurisdictions/'.$jurisdiction->slug.'/map';
        // Lane authority-handover (W-0690): which node holds write authority over the place.
        try {
            $props['holder'] = app(\App\Services\Federation\Handover\AuthorityHandovers::class)->holderOf((object) [
                'authoritative_server_id' => $jurisdiction->authoritative_server_id,
            ]);
        } catch (\Throwable) {
            $props['holder'] = null;
        }

        // Ruling box-settings-constitutional (2026-12-19, night): every open seat of the place, with
        // the way to stand for it. A handful of counts by key; null when the place has no body.
        $props['open_seats'] = rescue(function () use ($jurisdiction) {
            $rows = app(\App\Services\Institutions\InstitutionOpenings::class)->openSeats((string) $jurisdiction->id);

            return $rows === [] ? null : ['title' => __('Open seats'), 'intro' => __('These seats wait for a person. Each row says how to stand.'), 'rows' => $rows];
        }, null, false);

        // W-1094 (ruling chamber-size-few-residents): the map population and the people on the mesh,
        // the simulation mark of a place with no active government, and the notices of a forming
        // government. A notice that is due is filed here; the read is one row per table.
        $props['place_people'] = rescue(function () use ($jurisdiction, $props) {
            $notices = app(\App\Services\Activation\FoundingNotices::class);
            $notices->evaluate((string) $jurisdiction->id);

            return $notices->forPlacePage($jurisdiction, request()->user(), (bool) ($props['has_district_map'] ?? false));
        }, null, false);

        return Inertia::render('Jurisdictions/Home', $props);
    }

    /** GET /jurisdictions/{slug}/map — the full-bleed map viewer (the setup-era surface). */
    public function show(Jurisdiction $jurisdiction): Response
    {
        return Inertia::render('Jurisdictions/Show', $this->viewerProps($jurisdiction));
    }

    /** Everything both pages read: identity, chain, institutions, the map gates. */
    private function viewerProps(Jurisdiction $jurisdiction): array
    {
        $childCount = $jurisdiction->children()->count();

        // Legislature for this jurisdiction (if any) — drives the legislature-
        // related button state machine. Every parent jurisdiction gets a
        // legislature post-apportionment, but the legislature isn't
        // meaningfully viewable until at least one district map exists.
        $legislatureId = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->value('id');

        // FE-D0 cross-link: the public entry to the executive surfaces (the
        // Executive nav section is officeholder-gated). Every activated
        // jurisdiction gets a forming executive stub; the CTA renders when
        // one exists (public read — Art. II §2 · Art. III).
        $executiveId = DB::table('executives')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->value('id');

        // FE-E0 cross-link: the public entry to the court surfaces. Renders
        // once the judiciary is past `forming` (a real court — Art. II §2).
        $judiciaryId = \App\Models\Judiciary::onlyGeneral(DB::table('judiciaries'))
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'forming')
            ->value('id');

        // P.6.x.3: has-district-map gate. When true, "View Legislature &
        // Districts" button shows; when false (but legislature exists),
        // "Create first district map" shows instead.
        $hasDistrictMap = $legislatureId
            ? DB::table('legislature_district_maps')
                ->where('legislature_id', $legislatureId)
                ->whereNull('deleted_at')
                ->exists()
            : false;

        // FE-C2 — seated chamber gate: when current members exist the CTA
        // splits into "Chamber" + "District map"
        // (PHASE_C_DESIGN_frontend.md §B nav integration).
        $chamberSeated = $legislatureId
            ? DB::table('legislature_members')
                ->where('legislature_id', $legislatureId)
                ->whereIn('status', ['elected', 'seated'])
                ->whereNull('deleted_at')
                ->exists()
            : false;

        // Current election for this jurisdiction's legislature (if any) —
        // renders an "Election" CTA next to the legislature link. Latest
        // non-cancelled; live phases rank ahead of certified/final.
        $currentElection = $legislatureId
            ? DB::table('elections')
                ->where('legislature_id', $legislatureId)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->orderByRaw("CASE WHEN status IN ('certified', 'final') THEN 1 ELSE 0 END")
                ->orderByDesc('created_at')
                ->first(['id', 'status'])
            : null;

        // P.6: pull supplementary metadata from the geoboundary_metadata table.
        // Joined here rather than via the model's row to keep the show()
        // response shape independent of the import-time meta dict — operator
        // sees continent/region/income-group context from the same source
        // the import script wrote.
        $meta = DB::selectOne(
            '
            SELECT name AS boundary_name, continent, unsdg_region, unsdg_subregion,
                   world_bank_income_group, year_represented, boundary_canonical
            FROM   geoboundary_metadata
            WHERE  iso_code = :iso AND adm_level = 0
            LIMIT 1
            ',
            ['iso' => $jurisdiction->iso_code]
        );

        // P.6: orphan-children counter for the badge ("N orphans under this scope")
        $orphanChildrenCount = (int) DB::table('jurisdictions')
            ->where('parent_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->whereNull('parent_id')   // unreachable, just defensive
            ->count();
        // The above guard is structural — really we want orphans nested somewhere
        // beneath this jurisdiction; the badge counts them only at depth 1.
        $directChildOrphans = (int) DB::table('jurisdictions')
            ->where('parent_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->whereRaw('COALESCE(population, 0) = 0')
            ->count();

        // P.6: review-issue summary for this specific jurisdiction
        $reviewSummary = app(\App\Services\DataReviewService::class)
            ->summaryForJurisdiction($jurisdiction->id);

        // P.6: instance setup state — drives the "Accept Map Data" button
        // gating at planet scope. The button is enabled only when the ETL
        // is done AND map_accepted_at is null.
        $instanceSettings = \App\Models\InstanceSettings::current();

        // WI-9: activation status (WF-JUR-01 bootstrap tracker). No row =
        // dormant boundary — the frontend renders "Dormant — activates at
        // critical population" for that case (with a founded-at-setup
        // special case for the planet root, whose legislature is built by
        // the setup wizard rather than the activation engine).
        $activation = DB::table('jurisdiction_activations')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->first(['state', 'critical_population_at', 'activated_at']);

        // S-grade addition (V3 gap matrix — jurisdiction-browser row): the
        // Reach & participation block. Reads the nightly SUPPRESSED snapshot
        // exactly as ReachController::gauge() does — the LegitimacyService
        // k-anonymity rail (CI-1: a gauge, never a lever). NEVER a live
        // headcount: a live COUNT here would hand an observer sub-minute
        // resolution on a number the snapshot publishes once a day and let
        // them defeat suppression by differencing. `state` is the contract —
        // the frontend switches on it and never infers from the raw numbers;
        // no snapshot is "not measured yet", never "zero reach".
        $reachRow = DB::table('legitimacy_snapshots')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->orderByDesc('as_of_date')
            ->first(['state', 'as_of_date', 'verified_residents', 'population_estimate', 'ratio_micro']);
        $reach = $reachRow !== null
            ? [
                'state'               => $reachRow->state,
                'as_of_date'          => $reachRow->as_of_date,
                'verified_residents'  => $reachRow->verified_residents !== null ? (int) $reachRow->verified_residents : null,
                'population_estimate' => $reachRow->population_estimate !== null ? (int) $reachRow->population_estimate : null,
                'ratio_micro'         => $reachRow->ratio_micro !== null ? (int) $reachRow->ratio_micro : null,
            ]
            : [
                'state'               => \App\Services\LegitimacyService::STATE_UNMEASURABLE,
                'as_of_date'          => null,
                'verified_residents'  => null,
                'population_estimate' => null,
                'ratio_micro'         => null,
            ];

        return [
            // The shell's persistent chain follows the VIEWED place (operator 2026-09-10).
            'jurisdictionContext' => \App\Support\JurisdictionContext::for($jurisdiction),
            // Phase 3e reshape: the viewer joins the v2 shell + PageScaffold,
            // which reads the surface record for eyebrow/citation.
            'surface' => \App\Support\SurfaceMeta::for('jurisdictions/viewer'),
            'jurisdiction' => [
                'id' => $jurisdiction->id,
                'name' => $jurisdiction->name,
                'slug' => $jurisdiction->slug,
                'iso_code' => $jurisdiction->iso_code,
                'adm_level' => $jurisdiction->adm_level,
                'adm_label' => $jurisdiction->adm_label,
                'population' => $jurisdiction->population,
                'population_year' => $jurisdiction->population_year,
                'timezone' => $jurisdiction->timezone,
                'source' => $jurisdiction->source,
                'parent_assigned_via' => $jurisdiction->parent_assigned_via ?? null,
                'population_assigned_via' => $jurisdiction->population_assigned_via ?? null,
                'official_languages' => $jurisdiction->official_languages ?? [],
            ],
            'ancestors' => $jurisdiction->ancestors,
            'childCount' => $childCount,
            'hasChildren' => $childCount > 0,
            'directChildOrphans' => $directChildOrphans,
            'meta' => $meta ? (array) $meta : null,
            'review' => $reviewSummary,
            'legislature_id' => $legislatureId,
            'executive_id' => $executiveId !== null ? (string) $executiveId : null,
            'judiciary_id' => $judiciaryId !== null ? (string) $judiciaryId : null,
            'has_district_map' => $hasDistrictMap,
            'chamber_seated' => $chamberSeated,
            'current_election' => $currentElection ? [
                'id' => (string) $currentElection->id,
                'status' => $currentElection->status,
            ] : null,
            'activation' => $activation ? [
                'state' => $activation->state,
                'critical_population_at' => $activation->critical_population_at
                    ? \Illuminate\Support\Carbon::parse($activation->critical_population_at)->toIso8601String()
                    : null,
                'activated_at' => $activation->activated_at
                    ? \Illuminate\Support\Carbon::parse($activation->activated_at)->toIso8601String()
                    : null,
            ] : null,
            // Map-acceptance gate (only meaningful at planet scope, but
            // always sent so the frontend can hide the button at sub-scopes
            // without an extra round-trip). Named map_acceptance — NOT
            // 'instance' — so it can't shadow the Inertia shared 'instance'
            // prop (HandleInertiaRequests) that the AppShell footer reads.
            'map_acceptance' => [
                'is_planet_scope' => (int) $jurisdiction->adm_level === 0,
                'map_accepted_at' => $instanceSettings?->map_accepted_at?->toIso8601String(),
                'apportionment_completed_at' => $instanceSettings?->apportionment_completed_at?->toIso8601String(),
                'setup_step_completed' => $instanceSettings?->setup_step_completed,
                // Authoritative "are we still inside setup" flag. setup_step_completed
                // alone cannot answer it — it keeps its last value after setup
                // finishes — and the viewer needs the answer to decide whether
                // "Accept Map Data & Continue" has anywhere to continue TO.
                'setup_completed_at' => $instanceSettings?->setup_completed_at?->toIso8601String(),
            ],
            // S-grade addition — the Reach & participation gauge (see the
            // snapshot read above). Feeds the sidebar block that links out to
            // the full /reach panel.
            'reach' => $reach,
            // Lane atlas-boot (W-0721): opening a place that waits in a subtree boot
            // moves its boot to the front (bounded per person), and the page shows the state.
            'boot' => app(\App\Services\Activation\BootFront::class)->onOpen(
                (string) $jurisdiction->id,
                \App\Http\Controllers\System\BootFrontController::actorKey(request()),
            ),
            // The place page's bands (operator 2026-09-10): the chamber's seats,
            // a BOUNDED preview of the largest places inside (never enumerate
            // the 951k), and the rail's tool list from the gates above.
            'seats' => $legislatureId !== null
                ? (int) (DB::table('legislatures')->where('id', $legislatureId)->value('total_seats') ?? 0)
                : null,
            'children_preview' => $childCount > 0
                ? DB::table('jurisdictions')
                    ->where('parent_id', $jurisdiction->id)->whereNull('deleted_at')
                    ->orderByDesc('population')->orderBy('name')->limit(12)
                    ->get(['id', 'name', 'slug', 'adm_level', 'population'])
                    ->map(fn ($c) => ['id' => (string) $c->id, 'name' => $c->name, 'slug' => $c->slug, 'adm_level' => (int) $c->adm_level, 'population' => (int) ($c->population ?? 0)])
                    ->all()
                : [],
            'tools' => \App\Support\JurisdictionContext::tools([
                'id'               => (string) $jurisdiction->id,
                'slug'             => $jurisdiction->slug,
                'legislature_id'   => $legislatureId !== null ? (string) $legislatureId : null,
                'executive_id'     => $executiveId !== null ? (string) $executiveId : null,
                'judiciary_id'     => $judiciaryId !== null ? (string) $judiciaryId : null,
                'has_district_map' => $hasDistrictMap,
                'chamber_seated'   => $chamberSeated,
                'current_election' => $currentElection ? ['id' => (string) $currentElection->id, 'status' => $currentElection->status] : null,
                'childCount'       => $childCount,
                'parent_name'      => $jurisdiction->parent?->name,
            ]),
            // W-0828: made-up data for a place with no seated chamber, while the display demo is
            // active. A seated chamber always wins. A forming legislature with no members does not hide it. Built in memory, nothing is written.
            'demo' => \App\Services\Demo\Display\DemoDisplayPages::forPlacePage([
                'id'                 => (string) $jurisdiction->id,
                'name'               => (string) $jurisdiction->name,
                'population'         => $jurisdiction->population !== null ? (int) $jurisdiction->population : null,
                'official_languages' => (array) ($jurisdiction->official_languages ?? []),
            ], $chamberSeated),
        ];
    }

    /**
     * Phase P.9 — Export full map-data state as a portable tarball. Streams
     * the tar.gz directly to the operator's browser as a download.
     *
     * Two modes:
     *   - Synchronous (default): pg_dump runs inline; browser holds the
     *     connection until the file streams out. Fine for small instances
     *     (single-country fresh runs) or skip_rasters=1 exports.
     *   - Async (?async=1): dispatches ExportMapDataJob, returns the
     *     export_id; operator polls /api/export/jurisdictions/list and
     *     downloads via /api/export/jurisdictions/download/{filename} when
     *     the status flips to "done".
     *
     * `?skip_rasters=1` drops worldpop_rasters from the dump (~7 GB saved;
     * useful when the receiving instance will run WorldPop separately).
     */
    public function exportMaps(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse|JsonResponse
    {
        // Lane sec-rails (W-0656): an export copies whole tables off the node, so only the operator starts one.
        abort_unless((bool) $request->user()?->is_operator, 403);
        $skipRasters = $request->boolean('skip_rasters');
        $async = $request->boolean('async');

        // Selective tables[]: optional explicit subset of
        // MapDataExportService::TABLES. Accepts the array natively or as a
        // JSON-encoded string (the new Vue export panel sends JSON-string
        // inside multipart/form-data because FormData can't carry an array
        // value directly).
        $tables = $request->input('tables');
        if (is_string($tables)) {
            $decoded = json_decode($tables, true);
            $tables = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $tables)));
        }
        if ($tables !== null && ! is_array($tables)) {
            return response()->json(['ok' => false, 'error' => __('tables must be an array')], 422);
        }

        if ($async) {
            $exportId = 'map-data-'.now()->format('Ymd-His').'-'.substr(bin2hex(random_bytes(4)), 0, 8);
            \App\Jobs\ExportMapDataJob::dispatch($exportId, $skipRasters, $tables);

            return response()->json([
                'ok' => true,
                'mode' => 'async',
                'export_id' => $exportId,
                'skip_rasters' => $skipRasters,
                'tables' => $tables,
                'status_url' => '/api/export/jurisdictions/list',
            ]);
        }

        try {
            $path = app(\App\Services\MapDataExportService::class)
                ->export(skipRasters: $skipRasters, tables: $tables);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('export failed: '.$e->getMessage());

            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }

        // deleteFileAfterSend: cleans up the tmp tarball after the browser
        // finishes downloading. Operators can re-export anytime.
        return response()->download($path)->deleteFileAfterSend(true);
    }

    /**
     * Phase P.9 / Workstream C — return the FULL portable-table suite so the
     * UI can render an accurate, self-maintaining chooser. The list is
     * schema-derived (every public BASE table minus the framework / infra /
     * privacy / key-material denylist) and topologically ordered parent →
     * child, so it stays correct as tables are added instead of drifting
     * from a hand-maintained constant.
     *
     * Response shape (backward compatible — `tables` is still a flat ordered
     * array and `raster_tables` still lists the heavy raster store):
     *   - tables         : full derived export order (flat, parent → child)
     *   - default_tables : the curated default-export subset (what a plain
     *                       export ships when no selection is made)
     *   - raster_tables  : heavy raster tables (skip_rasters target)
     *   - groups         : { domainPrefix: [tables…] } for categorized UI,
     *                       preserving the derived order within each group
     */
    public function exportMapsTables(Request $request): JsonResponse
    {
        $svc     = app(\App\Services\MapDataExportService::class);
        $derived = $svc->deriveExportableTables();

        // Cheap categorization for the UI: group by a leading domain token.
        // Purely cosmetic — the flat `tables` list is authoritative for order.
        $groups = [];
        foreach ($derived as $t) {
            $groups[$this->tableDomain($t)][] = $t;
        }

        return response()->json([
            'tables'         => $derived,
            'default_tables' => \App\Services\MapDataExportService::TABLES,
            'raster_tables'  => \App\Services\MapDataExportService::RASTER_TABLES,
            'groups'         => $groups,
        ]);
    }

    /**
     * Map a table name to a coarse UI domain bucket for the export chooser.
     * Best-effort prefix matching — grouping only affects presentation.
     */
    private function tableDomain(string $table): string
    {
        static $prefixMap = [
            'cosmic'      => 'cosmos',
            'instance'    => 'cosmos',
            'jurisdiction'=> 'geography',
            'geoboundary' => 'geography',
            'worldpop'    => 'geography',
            'data_review' => 'geography',
            'legislature' => 'legislature',
            'chamber'     => 'legislature',
            'committee'   => 'legislature',
            'bill'        => 'legislature',
            'motion'      => 'legislature',
            'law'         => 'legislature',
            'executive'   => 'executive',
            'department'  => 'executive',
            'board'       => 'executive',
            'appropriation'=> 'executive',
            'grant'       => 'executive',
            'judicial'    => 'judiciary',
            'judiciar'    => 'judiciary',
            'case'        => 'judiciary',
            'panel'       => 'judiciary',
            'jury'        => 'judiciary',
            'juries'      => 'judiciary',
            'opinion'     => 'judiciary',
            'verdict'     => 'judiciary',
            'warrant'     => 'judiciary',
            'sentencing'  => 'judiciary',
            'constitutional'=> 'judiciary',
            'election'    => 'elections',
            'ballot'      => 'elections',
            'candidac'    => 'elections',
            'endorsement' => 'elections',
            'tabulation'  => 'elections',
            'vacanc'      => 'elections',
            'referendum'  => 'elections',
            'petition'    => 'elections',
            'vote'        => 'elections',
            'approval'    => 'elections',
            'org'         => 'organizations',
            'residency'   => 'civic',
            'social'      => 'social',
            'matrix'      => 'social',
            'cluster'     => 'federation',
            'federation'  => 'federation',
            'peer'        => 'federation',
            'sync'        => 'federation',
            'partition'   => 'federation',
            'mesh'        => 'federation',
            'audit'       => 'audit',
            'public_records'=> 'audit',
        ];

        foreach ($prefixMap as $prefix => $domain) {
            if (str_starts_with($table, $prefix)) {
                return $domain;
            }
        }
        return 'other';
    }

    /**
     * Phase P.9 — list all on-disk export status files + archives. Drives
     * the wizard's "past exports" panel. One row per status file; presence
     * of an archive_filename means the tarball is ready to download.
     */
    public function exportMapsList(Request $request): JsonResponse
    {
        // Lane sec-rails (W-0656): the list names the archives the download serves, so it is the operator's too.
        abort_unless((bool) $request->user()?->is_operator, 403);
        $dir = storage_path('app/exports');
        if (! is_dir($dir)) {
            return response()->json(['exports' => []]);
        }

        $exports = [];
        foreach (glob("{$dir}/*.status.json") ?: [] as $statusFile) {
            $raw = @file_get_contents($statusFile);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                continue;
            }

            // Confirm the archive is actually present (could've been deleted
            // out from under us). If status is "done" but the file is gone,
            // surface as "expired".
            $archiveName = $decoded['archive_filename'] ?? null;
            $archiveOk = $archiveName !== null && is_file("{$dir}/{$archiveName}");
            $surface = $decoded['status'] ?? 'unknown';
            if ($surface === 'done' && ! $archiveOk) {
                $surface = 'expired';
            }

            $exports[] = [
                'export_id' => $decoded['export_id'] ?? basename($statusFile, '.status.json'),
                'status' => $surface,
                'skip_rasters' => (bool) ($decoded['skip_rasters'] ?? false),
                'started_at' => $decoded['started_at'] ?? null,
                'completed_at' => $decoded['completed_at'] ?? null,
                'error' => $decoded['error'] ?? null,
                'archive_filename' => $archiveOk ? $archiveName : null,
                'size_bytes' => $decoded['size_bytes'] ?? null,
                // Live progress snapshot from ExportMapDataJob's onProgress
                // callback (null until pg_dump has emitted its first tick).
                'progress' => $decoded['progress'] ?? null,
            ];
        }
        // Newest first
        usort($exports, fn ($a, $b) => strcmp((string) $b['started_at'], (string) $a['started_at']));

        return response()->json(['exports' => $exports]);
    }

    /**
     * Phase P.9 — download a previously-built export tarball. Filename is
     * validated against the same `storage/app/exports/` directory to
     * prevent path traversal.
     */
    public function exportMapsDownload(Request $request, string $filename): \Symfony\Component\HttpFoundation\BinaryFileResponse|JsonResponse
    {
        // Lane sec-rails (W-0656): an archive holds copies of whole tables. Only the operator downloads one.
        abort_unless((bool) $request->user()?->is_operator, 403);
        $dir = storage_path('app/exports');
        // Disallow `..`, slashes, or any non-tarball pattern.
        if (! preg_match('/^[A-Za-z0-9._-]+\.tar\.gz$/', $filename)) {
            return response()->json(['error' => __('invalid filename')], 400);
        }
        $path = "{$dir}/{$filename}";
        if (! is_file($path)) {
            return response()->json(['error' => __('not found')], 404);
        }

        return response()->download($path);
    }

    /**
     * Phase P.9 — request that a running export job halt.
     *
     * Sets a cache flag the ExportMapDataJob's polling loop checks every
     * ~0.5s inside MapDataExportService::runPgDump(). On detection, pg_dump
     * is SIGTERM'd, the partial dump file is unlinked, and the job records
     * `status: halted` (vs `failed`). Idempotent — calling on an already-
     * halted or finished export is a no-op success.
     */
    public function exportMapsHalt(Request $request, string $exportId): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $exportId)) {
            return response()->json(['error' => __('invalid export_id')], 400);
        }
        \Illuminate\Support\Facades\Cache::put(
            "export.{$exportId}.halt",
            true,
            3600,
        );

        return response()->json(['ok' => true]);
    }

    /**
     * Phase P.9 — delete a previously-built export tarball + status file.
     * Operator-facing cleanup so the listing doesn't accumulate forever.
     */
    public function exportMapsDelete(Request $request, string $exportId): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $exportId)) {
            return response()->json(['error' => __('invalid export_id')], 400);
        }
        $dir = storage_path('app/exports');
        @unlink("{$dir}/{$exportId}.status.json");
        @unlink("{$dir}/{$exportId}.tar.gz");

        return response()->json(['ok' => true]);
    }

    /**
     * Phase P.9 — Import a tarball produced by exportMaps into a fresh
     * instance. Truncates target tables and runs pg_restore.
     *
     * Refuses to import while an ETL run is active (control file present)
     * to avoid clobbering in-flight data.
     */
    public function importMaps(Request $request): JsonResponse
    {
        // Operator only. The restore runs pg_restore over an uploaded bundle
        // and replaces map data, so it belongs to the operator alone. Refuse
        // before any read. A guest is stopped at the 'auth' middleware (401).
        abort_unless((bool) $request->user()?->is_operator, 403);
        $request->validate([
            'archive' => ['required', 'file', 'mimetypes:application/gzip,application/x-gzip,application/octet-stream'],
        ]);

        $controlDir = base_path('scripts/etl/control');
        if (is_file($controlDir.'/running.json')) {
            return response()->json([
                'ok' => false,
                'error' => __('An ETL run is in progress; import would clobber its in-flight data.'),
            ], 409);
        }

        // Selective tables[]: optional. The form's checkboxes encode either a
        // JSON array under "tables" or comma-separated names under "tables".
        // Both are normalised to an array here; null = restore everything in
        // the bundle (matching the legacy behaviour).
        $tables = $request->input('tables');
        if (is_string($tables)) {
            $decoded = json_decode($tables, true);
            $tables = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $tables)));
        }
        if ($tables !== null && ! is_array($tables)) {
            return response()->json(['ok' => false, 'error' => __('tables must be an array')], 422);
        }

        try {
            $result = app(\App\Services\MapDataImportService::class)
                ->importFromUpload($request->file('archive'), $tables);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('import failed: '.$e->getMessage());

            return response()->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }

        return response()->json(['ok' => true] + $result);
    }

    /**
     * Phase P.6 — operator clicks "Accept Map Data & Continue" on the
     * planet-scope viewer. Stamps `instance_settings.map_accepted_at`,
     * advances `setup_step_completed` to 2, and starts the full-scale
     * AUTOSCALE run (pull engine: pump + claim workers): every jurisdiction
     * gets a sized legislature and a founding district map.
     *
     * Idempotent: re-clicking after acceptance no-ops on a live run and
     * RESUMES a stalled or halted one.
     */
    public function acceptMaps(Request $request): JsonResponse
    {
        // Same operator posture as the geodata repair POSTs: acceptance flips
        // the repair-window gate, so an unauthenticated LAN visitor must not
        // be able to slam it shut (or, via reopen, swing it open).
        abort_unless((bool) $request->user()?->is_operator, 403);

        // ONE ACCEPTANCE PATH (MapAcceptanceService): the wizard endpoint,
        // maps:accept, and the backup restore all leave identical state. The
        // controller resolves the request into options, then renders the
        // service result as JSON and kicks the pump the web way — QUEUED,
        // never inline, because the pump's pg-recovery probe can sleep ten
        // minutes and must never do it inside a web request.
        $mode = MapAcceptanceOptions::resolveMode(
            $request->input('scale_mode'),
            $request->boolean('defer_autoscale'),
        );
        $opts = new MapAcceptanceOptions(
            mode: $mode,
            simulateAtScale: $request->boolean('simulate_at_scale'),
            acknowledgeOpenFlags: $request->boolean('acknowledge_open_flags'),
            startAutoscale: $request->boolean('start_autoscale'),
            gateOnVerifier: $mode === 'eager' || $request->boolean('start_autoscale'),
            forceIncompleteBuild: $request->boolean('force'),
            initiatorUserId: $request->user()?->getKey(),
        );

        $result = app(MapAcceptanceService::class)->accept($opts);

        if ($result->kickPump) {
            try {
                \Illuminate\Support\Facades\Artisan::queue('autoscale:pump')->onQueue('autoscale');
            } catch (\Throwable) {
                // The scheduler's next pump minute resumes it anyway.
            }
        }

        return $this->acceptMapsResponse($result);
    }

    /** Render a MapAcceptanceResult as the acceptMaps JSON response. */
    private function acceptMapsResponse(MapAcceptanceResult $result): JsonResponse
    {
        $p = $result->payload;

        switch ($result->outcome) {
            case MapAcceptanceResult::MISSING_INSTANCE:
                return response()->json([
                    'ok' => false,
                    'error' => __('Instance settings row is missing — bootstrap not complete.'),
                ], 422);

            case MapAcceptanceResult::WORLD_BUILD_INCOMPLETE:
                return response()->json([
                    'ok' => false,
                    'world_build_incomplete' => true,
                    'progress' => $p['progress'],
                ], 422);

            case MapAcceptanceResult::REQUIRES_ACKNOWLEDGMENT:
                return response()->json([
                    'requires_acknowledgment' => true,
                    'open_flags' => $p['open_flags'],
                ], 422);

            case MapAcceptanceResult::ALREADY_LIVE:
                return response()->json([
                    'ok' => true,
                    'already_accepted' => true,
                    'autoscale_run_id' => (string) $result->run?->id,
                    'autoscale_status' => $p['run_status'] ?? null,
                ]);

            case MapAcceptanceResult::RESUMED:
                return response()->json([
                    'ok' => true,
                    'already_accepted' => true,
                    'autoscale_resumed' => true,
                    'autoscale_run_id' => (string) $result->run?->id,
                ]);

            case MapAcceptanceResult::ALREADY_ACCEPTED:
                return response()->json([
                    'ok' => true,
                    'already_accepted' => true,
                    'map_accepted_at' => $p['map_accepted_at'] ?? null,
                    'apportionment_completed_at' => $p['apportionment_completed_at'] ?? null,
                ]);
        }

        // ACCEPTED — a fresh stamp. Deferred (manual / population) records the
        // mode and starts nothing; eager / re-hook carries the run id.
        $openFlags = $p['open_flags'] ?? ['critical' => 0, 'warning' => 0, 'info' => 0];

        if ($p['deferred'] ?? false) {
            \Illuminate\Support\Facades\Log::info(sprintf(
                'Map data accepted — mode %s: planet-wide autoscale DEFERRED. '.
                'Open flags at acceptance: %d critical, %d warning, %d info.',
                $p['mode'] ?? 'manual', $openFlags['critical'], $openFlags['warning'], $openFlags['info'],
            ));

            return response()->json([
                'ok' => true,
                'map_accepted_at' => $p['map_accepted_at'] ?? null,
                'open_flags_at_acceptance' => $openFlags,
                'institution_scale_mode' => $p['mode'] ?? null,
                'autoscale_deferred' => true,
            ]);
        }

        \Illuminate\Support\Facades\Log::info(sprintf(
            'Map data accepted — open geodata flags at acceptance: %d critical, %d warning, %d info.',
            $openFlags['critical'], $openFlags['warning'], $openFlags['info'],
        ));

        return response()->json([
            'ok' => true,
            'map_accepted_at' => $p['map_accepted_at'] ?? null,
            'open_flags_at_acceptance' => $openFlags,
            'autoscale_run_id' => $result->run?->id,
        ]);
    }

    /**
     * POST /api/jurisdictions/{jurisdiction}/activate-legislature — the
     * MANUAL-FIRST arc (operator, 2026-08-06): size THIS one jurisdiction's
     * legislature via the cube-root law so the mapper buttons light up —
     * the UI face of `apportionment:seed --jurisdiction=<slug>`, one
     * jurisdiction at a time while the planet-wide build stays un-hooked.
     *
     * Operator-only. Idempotent: an existing legislature short-circuits.
     */
    public function activateLegislature(Request $request, Jurisdiction $jurisdiction): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        // RECURSIVE (operator, 2026-08-08): this jurisdiction AND its whole
        // subtree, as a queued job — one boot per node, resumable.
        // NO SIZE CAP (his ruling, 2026-08-08: "Remove this restriction").
        // The job no longer holds a roster in memory — it materialises the
        // subtree once and keyset-walks it in batches — so a 14,409-node
        // tree and a 940k-node planet cost the same working set.
        if ($request->boolean('recursive')) {
            $count = (int) DB::selectOne(<<<'SQL'
                WITH RECURSIVE t AS (
                    SELECT id FROM jurisdictions WHERE id = ? AND deleted_at IS NULL
                    UNION ALL
                    SELECT c.id FROM jurisdictions c JOIN t ON c.parent_id = t.id
                     WHERE c.deleted_at IS NULL
                )
                SELECT count(*) AS n FROM t
            SQL, [$jurisdiction->id])->n;

            \App\Jobs\ActivateSubtreeJob::dispatch((string) $jurisdiction->id);

            return response()->json([
                'ok' => true, 'queued' => true, 'subtree_count' => $count,
            ]);
        }

        $existing = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->select('id', 'total_seats')
            ->first();
        if ($existing !== null) {
            // HEAL (operator-caught 2026-08-08: seats without the BOOT left
            // the mapper refusing F-ELB-008 — no bootstrap board, no R-08).
            // Re-clicking Activate runs the full WF-JUR-01 activation, which
            // adopts the existing legislature (never resizes) and constitutes
            // the bootstrap board. Idempotent on an already-booted place.
            // A throw comes back as its MESSAGE, not a bare 500: "HTTP 500"
            // on a row told the operator nothing while the real cause
            // ("Unknown clock [CLK-18] — registry seeded?") sat in the log.
            try {
                \Illuminate\Support\Facades\Artisan::call('jurisdiction:activate', array_filter([
                    'slug' => $jurisdiction->slug, '--force' => true,
                    '--no-election' => $this->skipFoundingElections(),
                ]));
            } catch (\Throwable $e) {
                return response()->json([
                    'ok' => false,
                    'error' => __('Activation failed: :error', ['error' => $e->getMessage()]),
                ], 422);
            }

            return response()->json([
                'ok' => true, 'already_active' => true,
                'legislature_id' => $existing->id,
                'total_seats'    => (int) $existing->total_seats,
                'has_board'      => DB::table('election_boards')
                    ->where('jurisdiction_id', $jurisdiction->id)
                    ->where('status', 'active')->whereNull('deleted_at')->exists(),
            ]);
        }

        $exit = \Illuminate\Support\Facades\Artisan::call('apportionment:seed', [
            '--jurisdiction' => $jurisdiction->slug,
        ]);
        $leg = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->select('id', 'total_seats')
            ->first();
        if ($exit !== 0 || $leg === null) {
            $tail = substr(trim(\Illuminate\Support\Facades\Artisan::output()), -400);
            return response()->json([
                'ok' => false,
                'error' => __('apportionment:seed did not produce a legislature: :tail', ['tail' => $tail]),
            ], 422);
        }

        // THE FULL BOOT (operator-caught 2026-08-08): sizing alone is not
        // activation. WF-JUR-01 adopts the seeded legislature (never
        // resizes) and constitutes the bootstrap election board — the R-08
        // substrate the mapper's F-ELB-008 filing requires (RoleService:
        // the operator holds R-08 while an active bootstrap board exists).
        // Leaves get the clamp posture (no map minted — the manual canvas
        // stays blank); over-ceiling parents ensure an initial map when
        // none exists, the offer-to-generate alternative.
        try {
            $bootExit = \Illuminate\Support\Facades\Artisan::call('jurisdiction:activate', array_filter([
                'slug' => $jurisdiction->slug, '--force' => true,
                '--no-election' => $this->skipFoundingElections(),
            ]));
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => __('Seats created, but activation failed: :error', ['error' => $e->getMessage()]),
            ], 422);
        }
        if ($bootExit !== 0) {
            \Illuminate\Support\Facades\Log::warning(sprintf(
                'Activate %s: seed OK but activation exited %d — %s',
                $jurisdiction->slug, $bootExit,
                substr(trim(\Illuminate\Support\Facades\Artisan::output()), -300),
            ));
        }

        $hasBoard = DB::table('election_boards')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->where('status', 'active')->whereNull('deleted_at')->exists();

        \Illuminate\Support\Facades\Log::info(sprintf(
            'Manual legislature activation — %s (%s): legislature %s, %d seats, board %s.',
            $jurisdiction->name, $jurisdiction->slug, $leg->id, (int) $leg->total_seats,
            $hasBoard ? 'constituted' : 'MISSING',
        ));

        return response()->json([
            'ok' => true,
            'legislature_id' => $leg->id,
            'total_seats'    => (int) $leg->total_seats,
            'has_board'      => $hasBoard,
        ]);
    }

    /**
     * POST /api/jurisdictions/finish-activations — boot every half-activated
     * jurisdiction (legislature, no election board) in one queued pass.
     * Operator-only; idempotent; safe to re-run.
     */
    public function finishActivations(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        $n = $this->halfActivatedCount();
        if ($n === 0) {
            return response()->json(['ok' => true, 'queued' => false, 'count' => 0]);
        }

        \App\Jobs\FinishActivationsJob::dispatch();

        return response()->json(['ok' => true, 'queued' => true, 'count' => $n]);
    }

    /**
     * GET /api/jurisdictions/{jurisdiction}/subtree-progress — the live
     * counters ActivateSubtreeJob publishes for this row's mini progress bar
     * (operator, 2026-08-08). Null payload = nothing running (or finished
     * and expired), which the UI reads as "restore the button".
     */
    public function subtreeProgress(Request $request, Jurisdiction $jurisdiction): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        $p = \Illuminate\Support\Facades\Cache::get(
            \App\Jobs\ActivateSubtreeJob::progressKey((string) $jurisdiction->id)
        );

        return response()->json(['progress' => $p ?: null]);
    }

    /**
     * GET /api/jurisdictions/activation-status — the live half-activated
     * count, so the bulk boot shows real progress instead of a frozen badge
     * (operator, 2026-08-08: "a progress indicator that runs would be nice").
     */
    public function activationStatus(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        return response()->json(['half_activated' => $this->halfActivatedCount()]);
    }

    /**
     * POST /api/jurisdictions/{jurisdiction}/reset-subtree-boot, the boot
     * escape hatch (W-0253). It SEIZES: it clears the pile and the progress
     * cache regardless of any stuck or running lane, so a wedged boot never
     * blocks a fresh one. Operator-only.
     */
    public function resetSubtreeBoot(Request $request, Jurisdiction $jurisdiction, \App\Services\SubtreeBootService $pile): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        $removed = $pile->reset((string) $jurisdiction->id);

        return response()->json(['ok' => true, 'cleared' => $removed]);
    }

    /**
     * PREBUILD ACTIVATES TO READY, NOT TO ELECTING (operator ruling
     * 2026-08-08: "The Game clock starts at the end of setup when the first
     * player (simulated or real) arrives"). Scheduling an election ARMS
     * CLK-18/CLK-01 timers that the every-minute clock evaluator then ticks
     * — so a prebuilt world would run cycles on an empty planet.
     *
     * Only POPULATION mode schedules: there, activation fires from CLK-06
     * when verified residents cross the threshold, which IS the player
     * arriving. manual and eager both stop at ready — the bootstrap board
     * unlocks the mapper, and the simulation brings its own elections.
     * (This also makes Activate All and "+ children" agree: neither
     * prebuild path arms a clock.)
     */
    private function skipFoundingElections(): bool
    {
        return \App\Models\InstanceSettings::query()
            ->whereNull('deleted_at')->value('institution_scale_mode') !== 'population';
    }

    /** Jurisdictions holding a legislature but no active election board. */
    private function halfActivatedCount(): int
    {
        return DB::table('jurisdictions as j')
            ->join('legislatures as l', function ($join) {
                $join->on('l.jurisdiction_id', '=', 'j.id')->whereNull('l.deleted_at');
            })
            ->whereNull('j.deleted_at')
            ->whereNotExists(fn ($q) => $q->from('election_boards as eb')
                ->whereColumn('eb.jurisdiction_id', 'j.id')
                ->where('eb.status', 'active')->whereNull('eb.deleted_at'))
            ->count();
    }

    /**
     * POST /api/jurisdictions/{jurisdiction}/simulate — the narrow co-test
     * (operator, 2026-08-08): simulate THIS jurisdiction's subtree — people,
     * elections, seated chambers, committees, courts, census civics — after
     * its map is drawn. Operator-only, sandbox worlds only, and the place
     * must be activated first (the sim elects into chambers that exist).
     * Queued: enumeration is bulk work.
     */
    public function simulateJurisdiction(Request $request, Jurisdiction $jurisdiction): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        $instance = \App\Models\InstanceSettings::query()->whereNull('deleted_at')->first();
        if ($instance === null || $instance->game_mode !== 'sandbox') {
            return response()->json([
                'ok' => false,
                'error' => __('Simulation runs only on a sandbox world (game_mode).'),
            ], 422);
        }

        $hasLegislature = DB::table('legislatures')
            ->where('jurisdiction_id', $jurisdiction->id)
            ->whereNull('deleted_at')
            ->exists();
        if (! $hasLegislature) {
            return response()->json([
                'ok' => false,
                'error' => __('Activate this jurisdiction first — the sim elects into chambers that exist.'),
            ], 422);
        }

        // THE MAP GATE (operator, 2026-08-08): elections need districts to
        // elect FROM — simulating a chamber with no active district map would
        // have no races to run. Draw one (Districts →) or autoseed it in the
        // mapper first.
        $hasActiveMap = DB::table('legislature_district_maps')
            ->join('legislatures', 'legislatures.id', '=', 'legislature_district_maps.legislature_id')
            ->where('legislatures.jurisdiction_id', $jurisdiction->id)
            ->whereNull('legislatures.deleted_at')
            ->where('legislature_district_maps.status', 'active')
            ->exists();
        if (! $hasActiveMap) {
            return response()->json([
                'ok' => false,
                'error' => __('No active district map — open Districts → and draw or autoseed one first. Elections need districts to elect from.'),
            ], 422);
        }

        \App\Jobs\SimulateJurisdictionJob::dispatch((string) $jurisdiction->slug);

        return response()->json(['ok' => true, 'queued' => true]);
    }

    /**
     * POST /api/jurisdictions/reopen-maps — clear map_accepted_at so the
     * geodata repair window reopens. Only legal while instance setup is
     * still incomplete: once setup_completed_at is stamped the accepted
     * dataset is the constitutional substrate and the gate locks for good.
     *
     * Idempotent: reopening an already-open gate is a no-op success.
     */
    public function reopenMaps(Request $request): JsonResponse
    {
        // Operator-only, like acceptMaps and the repair POSTs — this swings
        // the repair-window gate open.
        abort_unless((bool) $request->user()?->is_operator, 403);

        $instance = \App\Models\InstanceSettings::current();

        if ($instance->isSetupComplete()) {
            return response()->json([
                'ok' => false,
                'error' => __('Setup is complete — the accepted map data is locked and cannot be reopened.'),
            ], 403);
        }

        if ($instance->map_accepted_at === null) {
            return response()->json(['ok' => true, 'already_open' => true]);
        }

        $instance->forceFill(['map_accepted_at' => null])->save();

        // Reopening the repair window PAUSES a live autoscale run: repairs
        // merge/soft-delete jurisdictions, and sizing/sweeps racing that
        // would build on rows the operator is retiring. The next acceptance
        // clears the flag and resumes the run.
        $halted = false;
        $unfinished = \App\Models\AutoscaleRun::unfinished();
        if ($unfinished !== null) {
            $unfinished->forceFill(['halt_requested_at' => now()])->save();
            try {
                \Illuminate\Support\Facades\Artisan::call('autoscale:pump'); // park it now
            } catch (\Throwable) {
                // The scheduler's next pump minute parks it anyway.
            }
            $halted = true;
        }

        \Illuminate\Support\Facades\Log::info('Map acceptance reopened — the geodata repair window is open again.'
            . ($halted ? ' (live autoscale run signalled to halt)' : ''));

        return response()->json(['ok' => true, 'autoscale_halted' => $halted]);
    }

    /**
     * GeoJSON FeatureCollection of a jurisdiction's direct children.
     * Uses ST_Simplify with level-appropriate tolerance for performance.
     * Geometries are returned in WGS84 (SRID 4326).
     */
    public function childrenGeoJson(Request $request, Jurisdiction $jurisdiction): \Illuminate\Http\Response
    {
        $zoom = (int) $request->query('zoom', 6);

        return $this->featureCollection($this->childrenLines((string) $jurisdiction->id, $zoom));
    }

    /**
     * One parent's direct children as TEXT: a line per child, "<id>\t<feature JSON>". The
     * geometry is Postgres's own ST_AsGeoJSON text, never decoded, so building and serving a
     * 7 MB layer costs memory about equal to its size (decoding it into PHP objects needed
     * hundreds of MB and the app container was OOM-killed on the demo). Kept in both cache
     * tiers: boundary geometry changes only on a map import or restore, which flush it.
     */
    private function childrenLines(string $parentId, int $zoom): string
    {
        // Every zoom up to 7 simplifies at the same 0.01 degree cap (toleranceForZoom), so the
        // result is identical. One entry serves them all instead of one per zoom level.
        $keyZoom = $zoom <= 7 ? 7 : $zoom;
        $cacheKey = "geojson.childlines2.{$parentId}.z{$keyZoom}";

        return \App\Services\GeojsonDurableCache::rememberText($cacheKey, function () use ($parentId, $zoom): string {
            // Simplify to a fraction of a pixel at the view the parent fills, not to a fixed
            // 1 km: a world layer needs far less detail than a county layer, and every byte
            // crosses the host's uplink. A close zoom keeps the zoom-based tolerance.
            $tolerance = $zoom > 7 ? $this->toleranceForZoom($zoom) : $this->overviewTolerance($parentId);
            $digits = $tolerance >= 0.01 ? 3 : ($tolerance >= 0.001 ? 4 : 5);

            $rows = DB::select(sprintf('
                SELECT
                    j.id,
                    j.name,
                    j.slug,
                    j.adm_level,
                    j.population,
                    j.iso_code,
                    (SELECT COUNT(*) FROM jurisdictions c WHERE c.parent_id = j.id AND c.deleted_at IS NULL) AS child_count,
                    ST_AsGeoJSON(ST_Simplify(j.geom, :tolerance), %d) AS geojson,
                    ST_Y(COALESCE(j.centroid, ST_PointOnSurface(j.geom))) AS centroid_lat,
                    ST_X(COALESCE(j.centroid, ST_PointOnSurface(j.geom))) AS centroid_lng
                FROM jurisdictions j
                WHERE j.parent_id = :parent_id
                  AND j.deleted_at IS NULL
                  AND j.geom IS NOT NULL
                ORDER BY j.name
            ', $digits), [
                'tolerance' => $tolerance,
                'parent_id' => $parentId,
            ]);

            $lines = [];
            foreach ($rows as $row) {
                if (! $row->geojson) {
                    continue;
                }
                $properties = json_encode([
                    'id'           => $row->id,
                    'name'         => $row->name,
                    'slug'         => $row->slug,
                    'adm_level'    => $row->adm_level,
                    'population'   => (int) $row->population,
                    'iso_code'     => $row->iso_code,
                    'child_count'  => (int) $row->child_count,
                    'centroid_lat' => (float) $row->centroid_lat,
                    'centroid_lng' => (float) $row->centroid_lng,
                ]);
                $lines[] = __(":row_id\t{\"type\":\"Feature\",\"id\"::row_id_2,\"geometry\"::geojson,\"properties\"::properties", ['row_id' => $row->id, 'row_id_2' => json_encode($row->id), 'geojson' => $row->geojson, 'properties' => $properties]).'}';
            }

            return implode("\n", $lines);
        });
    }

    /**
     * Simplification tolerance (degrees) for a parent's children layer: a quarter of a pixel
     * at the view the parent fills (its children's centroid spread over 4000 pixels), kept
     * between 0.001 degrees (110 m) and 0.05 degrees (5.5 km). The centroid index makes the
     * extent one cheap read.
     */
    private function overviewTolerance(string $parentId): float
    {
        $box = DB::selectOne(
            'SELECT ST_XMin(b) AS x0, ST_YMin(b) AS y0, ST_XMax(b) AS x1, ST_YMax(b) AS y1
               FROM (SELECT ST_Extent(centroid) AS b FROM jurisdictions
                      WHERE parent_id = ? AND deleted_at IS NULL) t',
            [$parentId]
        );

        if ($box === null || $box->x0 === null) {
            return 0.01;
        }

        $diagonal = hypot((float) $box->x1 - (float) $box->x0, (float) $box->y1 - (float) $box->y0);

        return max(0.001, min(0.05, $diagonal / 4000));
    }

    /**
     * A FeatureCollection response built from cached lines. Strings only: no decode, no
     * re-encode. $skipId drops one feature (a place's own outline among its siblings).
     */
    private function featureCollection(string $lines, ?string $skipId = null): \Illuminate\Http\Response
    {
        $features = [];
        if ($lines !== '') {
            foreach (explode("\n", $lines) as $line) {
                $tab = strpos($line, "\t");
                if ($skipId !== null && substr($line, 0, $tab) === $skipId) {
                    continue;
                }
                $features[] = substr($line, $tab + 1);
            }
        }

        return response(
            '{"type":"FeatureCollection","features":['.implode(',', $features).']}',
            200,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=3600']
        );
    }

    /**
     * GeoJSON FeatureCollection of a jurisdiction's siblings (parent's other children).
     * Used to render geographic context behind the current jurisdiction's children.
     */
    public function siblingsGeoJson(Request $request, Jurisdiction $jurisdiction): \Illuminate\Http\Response|JsonResponse
    {
        if (! $jurisdiction->parent_id) {
            return response()->json(['type' => 'FeatureCollection', 'features' => []]);
        }

        $zoom = (int) $request->query('zoom', 6);

        // The siblings of a place are its parent's children, less the place itself. Every
        // sibling of one country is the same set of countries, so one cached layer per PARENT
        // serves every step into any of them; the place's own line is skipped here.
        return $this->featureCollection(
            $this->childrenLines((string) $jurisdiction->parent_id, $zoom),
            (string) $jurisdiction->id
        );
    }

    /**
     * GeoJSON for a single jurisdiction's own geometry (used as reference outline).
     *
     * Query params:
     *   - precise=1   Return the unsimplified geom. Used by the wizard MiniMap so
     *                 the outline matches the population raster PNG (which is
     *                 always clipped at the full-resolution polygon) pixel-for-
     *                 pixel during visual verification of the ETL output.
     *                 Larger payload but cached, so cold-start is the only cost.
     *   - zoom=N      (Default mode) Apply ST_Simplify with a per-zoom tolerance
     *                 from toleranceForZoom(). Used by the public jurisdictions
     *                 page where the page-level map is much wider than the
     *                 minimap and a coarser outline keeps payloads small.
     */
    public function selfGeoJson(Request $request, Jurisdiction $jurisdiction): JsonResponse
    {
        $precise = $request->boolean('precise');
        $zoom = (int) $request->query('zoom', 6);
        $tolerance = $this->toleranceForZoom($zoom);
        $cacheKey = $precise
            ? "geojson.self.{$jurisdiction->id}.precise"
            : "geojson.self.{$jurisdiction->id}.z" . ($zoom <= 7 ? 7 : $zoom); // zoom <= 7 share one tolerance

        // Persist-until-invalidated (see childrenGeoJson note).
        $data = \App\Services\GeojsonDurableCache::remember($cacheKey, function () use ($jurisdiction, $tolerance, $precise) {
            $sql = $precise
                ? 'SELECT
                       ST_AsGeoJSON(geom) AS geojson,
                       ST_Y(COALESCE(centroid, ST_PointOnSurface(geom))) AS centroid_lat,
                       ST_X(COALESCE(centroid, ST_PointOnSurface(geom))) AS centroid_lng
                   FROM jurisdictions
                   WHERE id = :id AND geom IS NOT NULL'
                : 'SELECT
                       ST_AsGeoJSON(ST_Simplify(geom, :tolerance)) AS geojson,
                       ST_Y(COALESCE(centroid, ST_PointOnSurface(geom))) AS centroid_lat,
                       ST_X(COALESCE(centroid, ST_PointOnSurface(geom))) AS centroid_lng
                   FROM jurisdictions
                   WHERE id = :id AND geom IS NOT NULL';

            $bindings = $precise
                ? ['id' => $jurisdiction->id]
                : ['id' => $jurisdiction->id, 'tolerance' => $tolerance];

            $row = DB::selectOne($sql, $bindings);

            if (! $row || ! $row->geojson) {
                return ['type' => 'FeatureCollection', 'features' => []];
            }

            return [
                'type' => 'FeatureCollection',
                'features' => [[
                    'type' => 'Feature',
                    'geometry' => json_decode($row->geojson),
                    'properties' => [
                        'id' => $jurisdiction->id,
                        'name' => $jurisdiction->name,
                        'centroid_lat' => (float) $row->centroid_lat,
                        'centroid_lng' => (float) $row->centroid_lng,
                    ],
                ]],
            ];
        });

        return response()->json($data)->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * Ancestry chain from this jurisdiction up to the planet root (adm_level = 0).
     *
     * Returned root-first so the UI can render a breadcrumb:
     *   [{ id, name, adm_level }, ...]  → Earth › USA › Alabama › Madison County.
     *
     * Used by the Setup wizard's CurrentJurisdictionCard to give the user
     * context during the ETL — seeing "Madison County" alone is meaningless;
     * seeing the chain tells them which state + country it belongs to.
     */
    public function ancestors(Jurisdiction $jurisdiction): JsonResponse
    {
        $cacheKey = "ancestors.{$jurisdiction->id}";

        $chain = Cache::remember($cacheKey, 86400, function () use ($jurisdiction) {
            $rows = DB::select('
                WITH RECURSIVE chain AS (
                    SELECT id, name, adm_level, parent_id, 0 AS depth
                    FROM jurisdictions
                    WHERE id = :id AND deleted_at IS NULL
                    UNION ALL
                    SELECT j.id, j.name, j.adm_level, j.parent_id, c.depth + 1
                    FROM jurisdictions j
                    INNER JOIN chain c ON j.id = c.parent_id
                    WHERE j.deleted_at IS NULL
                )
                SELECT id, name, adm_level
                FROM chain
                ORDER BY depth DESC
            ', ['id' => $jurisdiction->id]);

            return array_map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'adm_level' => (int) $r->adm_level,
            ], $rows);
        });

        return response()->json(['chain' => $chain])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    private function toleranceForZoom(int $zoom): float
    {
        // One pixel in degrees at the given Leaflet zoom (tile size 256px, WGS84).
        // zoom 8 → ~0.0055°   zoom 10 → ~0.0014°   zoom 14 → ~0.000085°
        // Capped at 0.01° (the original fixed tolerance) so that zoom-adaptive never
        // degrades quality below the baseline — it can only improve it at zoom ≥ 8.
        // At zoom ≤ 7 the formula gives ≥ 0.011°, so the cap always applies there.
        return max(min(360.0 / (256.0 * (2 ** $zoom)), 0.01), 0.00005);
    }

    // rasterPng() removed: the WorldPop overlay is now served as a Leaflet
    // TileLayer from RasterTileController::tile at GET /api/rasters/{z}/{x}/{y}.png.
    // See that controller's docblock for the rationale (alignment, Earth-zoom
    // coverage, country-zoom resolution all resolved by the tile architecture).
}
