<?php

namespace App\Http\Controllers\Civic;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\ResidencyClaim;
use App\Services\Residency\ResidentVerification;
use App\Services\ResidencyService;
use App\Services\RoleService;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WI-5/WI-8 — Civic/Residency: the resident-facing claim lifecycle.
 *
 *   GET  /civic/residency             — claim state, ping meter, panel state
 *   POST /civic/residency/locate      — point-first preview: smallest containing
 *                                       jurisdiction + ancestor chain (read-only)
 *   GET  /civic/jurisdictions/search  — declare-form jurisdiction picker (tertiary)
 *   POST /civic/residency/declare     — F-IND-003 via the engine
 *   POST /civic/residency/confirm     — "this is my residence" → F-IND-006
 *   POST /civic/residency/redeclare   — correct the boundary → new F-IND-003
 */
class ResidencyController extends Controller
{
    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly ResidencyService $residency,
        private readonly RoleService $roles,
    ) {
    }

    public function show(Request $request): Response
    {
        $verification = app(ResidentVerification::class);
        $user  = $request->user();
        $claim = $this->residency->openClaimFor($user);

        $claimProps = null;
        $threshold  = null;
        $panel      = 'undeclared';

        if ($claim !== null) {
            $threshold = $this->residency->thresholdDays($claim);

            // Live recount while monitoring (pings purge at verification, so
            // an active claim reports its stored count).
            $days = $claim->isMonitoring()
                ? $this->residency->qualifyingDays($claim)
                : (int) $claim->qualifying_days;

            $panel = match (true) {
                $claim->status === ResidencyClaim::STATUS_ACTIVE => 'verified',
                $days >= $threshold                              => 'pending_confirmation',
                default                                          => 'locked',
            };

            $jurisdiction = $claim->jurisdiction;

            $claimProps = [
                'id'               => $claim->id,
                'status'           => $claim->status,
                'declared_at'      => $claim->declared_at?->toIso8601String(),
                'qualifying_days'  => $days,
                'threshold_met_at' => $claim->threshold_met_at?->toIso8601String(),
                'verified_at'      => $claim->verified_at?->toIso8601String(),
                'jurisdiction'     => $jurisdiction === null ? null : [
                    'id'        => $jurisdiction->id,
                    'name'      => $jurisdiction->name,
                    'slug'      => $jurisdiction->slug,
                    'adm_level' => $jurisdiction->adm_level,
                ],
            ];
        }

        return Inertia::render('Civic/Residency', [
            'surface'      => SurfaceMeta::for('civic/residency'),
            'claim'        => $claimProps,
            // PHP-owned machine definition (DESIGN_frontend_port.md §D4).
            'machine'      => HomeController::claimMachine(),
            'threshold'    => $threshold,
            // Code fallback shown before any claim exists (per-jurisdiction
            // constitutional_settings resolve once a boundary is declared).
            'defaultThreshold' => ResidencyService::confirmedAtOnce($user) ? 0 : ResidencyService::DEFAULT_THRESHOLD_DAYS,
            'panel'        => $panel,
            'associations' => $this->roles->associationsFor($user),
            // The address field appears only when the node operator connected a lookup service.
            'addressLookup' => app(\App\Services\Integrations\AddressLookup::class)->available(),
            // Work row W-1069: the person's own status line (verified and by what, or the wait and
            // how to be verified), and the people this person may vouch for.
            'verification' => $verification->status($user),
            'neighbours' => $verification->neighbours($user),
        ]);
    }

    /** F-IND-031: a verified resident vouches for a person who claims a home in the same place. */
    public function vouch(Request $request): RedirectResponse
    {
        $validated = $request->validate(['person_id' => ['required', 'uuid']]);
        $result = $this->engine->file(ResidentVerification::FORM_VOUCH, $request->user(), ['person_id' => (string) $validated['person_id']]);

        return back()->with('status', ($result->recorded['verified'] ?? false)
            ? __('Your vouch is in the record. The vouchers reached the number and the person is verified.')
            : __('Your vouch is in the record.'));
    }

    /** F-IND-032: the voucher takes the vouch back, until the vouchers reach the number. */
    public function withdrawVouch(Request $request): RedirectResponse
    {
        $validated = $request->validate(['person_id' => ['required', 'uuid']]);
        $this->engine->file(ResidentVerification::FORM_WITHDRAW, $request->user(), ['person_id' => (string) $validated['person_id']]);

        return back()->with('status', __('Your vouch is taken back.'));
    }

    /**
     * POST /civic/residency/locate {lat, lng} — point-first declare preview.
     *
     * Resolves the SMALLEST containing jurisdiction (PostGIS ST_Contains,
     * GIST-driven) plus its full ancestor chain, root-first. Strictly
     * read-only — nothing is filed; the resolved jurisdiction_id feeds the
     * normal F-IND-003 declare submit. 404-shaped payload when the point
     * is in open water / outside every loaded boundary.
     */
    /**
     * POST /civic/residency/address {address} — matches for a typed address, each with a point.
     * Read-only. The address goes to the operator's lookup service and is not stored.
     */
    public function address(Request $request, \App\Services\Integrations\AddressLookup $lookup): JsonResponse
    {
        $d = $request->validate(['address' => ['required', 'string', 'min:4', 'max:200']]);
        abort_unless($lookup->available(), 404);
        $matches = $lookup->search($d['address']);
        abort_if($matches === null, 502, __('The address service did not answer.'));

        return response()->json(['matches' => $matches]);
    }

    public function locate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $found = $this->residency->locateJurisdiction(
            (float) $validated['lat'],
            (float) $validated['lng'],
        );

        if ($found === null) {
            return response()->json([
                'found'   => false,
                'message' => __('No jurisdiction contains this point. It appears to be in open water or outside every loaded boundary.'),
            ], 404);
        }

        $chain = $this->residency->ancestorChain((string) $found->id);

        return response()->json([
            'found'        => true,
            // The check-in window of this place (setup step S8.4 shows it before the declare).
            'rule'         => $this->residency->rule((string) $found->id, $request->user()),
            'jurisdiction' => [
                'id'        => (string) $found->id,
                'name'      => $found->name,
                'slug'      => $found->slug,
                'adm_level' => (int) $found->adm_level,
            ],
            // Root-first (Earth → … → smallest boundary).
            'chain' => array_map(fn ($row) => [
                'id'        => (string) $row->id,
                'name'      => $row->name,
                'slug'      => $row->slug,
                'adm_level' => (int) $row->adm_level,
            ], $chain),
        ]);
    }

    /**
     * GET /civic/jurisdictions/search?q= — declare-form picker: a name, or
     * a name typed without accents; boundary required (pings must be containable), prefix matches
     * first, then deepest (smallest) boundaries — the contract says declare
     * the SMALLEST boundary you live inside.
     */
    public function searchJurisdictions(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $rows = $this->placesNamed(mb_strtolower(mb_substr($q, 0, 80)));

        return response()->json([
            'results' => $rows->map(fn ($row) => [
                'id'          => (string) $row->id,
                'name'        => $row->name,
                'slug'        => $row->slug,
                'adm_level'   => (int) $row->adm_level,
                'parent_name' => $row->parent_name,
            ]),
        ]);
    }

    /**
     * The places for a typed name, at most 20: the exact name first, then names that start with the text, then
     * names that hold it, and the smaller place first. Each step reads one index of names and is asked only when
     * the steps before it found too few. One question over name and slug together walked all 951,000 rows of
     * the demo box and stopped at the time limit, so nobody found a place there.
     */
    private function placesNamed(string $q): \Illuminate\Support\Collection
    {
        $literal = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
        $ids = fn (string $column, string $like) => DB::table('jurisdictions')->whereNull('deleted_at')
            ->whereRaw("{$column} like ? escape '!'", [$like])->limit(60)->pluck('id')->all();

        $found = [...DB::table('jurisdictions')->whereNull('deleted_at')->whereRaw('lower(name) = ?', [$q])->limit(60)->pluck('id')->all(),
            ...$ids('lower(name)', $literal.'%')];
        if (count(array_unique($found)) < 20) {
            array_push($found, ...$ids('lower(name)', '%'.$literal.'%'));
        }
        if ($found === [] && preg_match('/^[a-z0-9 \-]+$/', $q) === 1) {
            // A name typed without its accents ("sao paulo") stands in the slug. No index answers this, so it has a few seconds.
            $found = rescue(fn () => DB::transaction(function () use ($ids, $q) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("SET LOCAL statement_timeout = '8s'");
                }

                return $ids('slug', '%'.str_replace(' ', '-', $q).'%');
            }), [], false);
        }

        return DB::table('jurisdictions as j')->leftJoin('jurisdictions as p', 'p.id', '=', 'j.parent_id')
            ->whereIn('j.id', array_values(array_unique($found)))->whereNotNull('j.geom')
            ->get(['j.id', 'j.name', 'j.slug', 'j.adm_level', 'p.name as parent_name'])
            ->sortBy(function ($j) use ($q) {
                $name = mb_strtolower((string) $j->name);

                return [$name === $q ? 0 : (str_starts_with($name, $q) ? 1 : 2), -(int) $j->adm_level, $name];
            })->take(20)->values();
    }

    /** F-IND-003 — declare residency at the smallest containing boundary. */
    public function declare(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'jurisdiction_id' => ['required', 'uuid'],
            'ping_consent'    => ['required', 'accepted'],
        ]);

        // One path with the setup step S8.4: F-IND-003, then with the instant rule F-IND-006
        // at once (ResidencyService::declareHome). The user declares once and is a resident.
        if ($this->residency->declareHome($request->user(), (string) $validated['jurisdiction_id'])) {
            return back()->with('status', __('Residency confirmed. You now belong to every place that contains your home.'));
        }

        return back()->with('status', __('Residency declared. Check in from home to confirm it.'));
    }

    /**
     * "This is my residence" — the resident's confirmation once the
     * qualifying-day threshold is met. System-files F-IND-006 (the sweep
     * recomputes and re-guards the threshold inside the transaction).
     */
    public function confirm(Request $request): RedirectResponse
    {
        $claim = $this->residency->openClaimFor($request->user());

        if ($claim === null || ! $claim->isMonitoring()) {
            throw ValidationException::withMessages([
                'claim' => __('No residency claim is awaiting confirmation.'),
            ]);
        }

        $this->residency->verify($claim);

        return back()->with('status', __('Residency verified. Your jurisdictional associations are active.'));
    }

    /** Correct the boundary: a new F-IND-003 superseding the open claim. */
    public function redeclare(Request $request): RedirectResponse
    {
        return $this->declare($request);
    }
}
