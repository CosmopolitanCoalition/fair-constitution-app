<?php

namespace App\Http\Controllers\Civic;

use App\Domain\Ballots\BallotBox;
use App\Http\Controllers\Controller;
use App\Models\ResidencyClaim;
use App\Services\ResidencyService;
use App\Services\RoleService;
use App\Services\TodayFeedService;
use App\Support\HomePage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Illuminate\Http\RedirectResponse;

/**
 * Work row W-0579: this is the community part of the one start page (/workspace?part=community).
 * GET /civic leads there. props() gives the values of the part.
 *
 * WI-8 — the civic dashboard (civic-home contract,
 * EXPLORE_civic_electoral.md §2).
 *
 * Pure dashboard/navigation — no mutations. Since mockups-v3-wiring
 * Phase 3b Home is the live "today" feed (civic/today.html contract):
 * TodayFeedService rows/calendar/record lead the page. Also renders:
 * rights badges (from shared auth.roles), residency status card
 * (open-claim state or a declare CTA), the association chip chain,
 * my-record stat counts, and a dormant emergency-banner slot. The
 * elections/petitions props stay (tests + other consumers) even though
 * the feed now presents them.
 */
class HomeController extends Controller
{
    public function __construct(
        private readonly ResidencyService $residency,
        private readonly RoleService $roles,
        private readonly TodayFeedService $feed,
        private readonly BallotBox $ballots,
    ) {
    }

    public function show(Request $request): RedirectResponse
    {
        return HomePage::toPart($request, 'community');
    }

    /** @return array<string, mixed> the values of the community part of the start page */
    public function props(Request $request): array
    {
        $user  = $request->user();
        $claim = $this->residency->openClaimFor($user);

        $claimProps = null;
        if ($claim !== null) {
            $days = $claim->isMonitoring()
                ? $this->residency->qualifyingDays($claim)
                : (int) $claim->qualifying_days;

            $claimProps = [
                'status'          => $claim->status,
                'qualifying_days' => $days,
                'threshold'       => $this->residency->thresholdDays($claim),
                'jurisdiction'    => $claim->jurisdiction === null ? null : [
                    'name'      => $claim->jurisdiction->name,
                    'slug'      => $claim->jurisdiction->slug,
                    'adm_level' => $claim->jurisdiction->adm_level,
                ],
            ];
        }

        $associations = $this->roles->associationsFor($user);

        // Elections in the viewer's FOOTPRINT: one row per non-cancelled
        // election whose jurisdiction the viewer is actively associated
        // with (the Art. I association sweep covers every enclosing level,
        // so a San Marino resident sees the San Marino chamber's election).
        // Live phases rank ahead of certified/final.
        $associationIds = array_column($associations, 'id');

        $elections = $associationIds === [] ? [] : DB::table('elections as e')
            ->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
            ->whereNull('e.deleted_at')
            ->where('e.status', '!=', 'cancelled')
            ->whereIn('e.jurisdiction_id', $associationIds)
            ->orderByRaw("CASE WHEN e.status IN ('certified', 'final') THEN 1 ELSE 0 END")
            ->orderByDesc('e.created_at')
            ->limit(10)
            ->get(['e.id', 'e.status', 'e.kind', 'j.name as jurisdiction_name', 'j.adm_level'])
            ->map(fn ($row) => [
                'id'           => (string) $row->id,
                'status'       => $row->status,
                'kind'         => $row->kind,
                'jurisdiction' => $row->jurisdiction_name,
                'adm_level'    => (int) $row->adm_level,
            ])
            ->all();

        // Open petitions in the viewer's association chain (FE-C10 — the
        // Phase A honest empty state retired with the Phase C flip).
        $petitions = $associationIds === [] ? [] : \App\Models\Petition::query()
            ->whereIn('jurisdiction_id', $associationIds)
            ->whereNotIn('status', [
                \App\Models\Petition::STATUS_ADOPTED,
                \App\Models\Petition::STATUS_REJECTED,
                \App\Models\Petition::STATUS_INVALIDATED,
            ])
            ->with('jurisdiction:id,name')
            // One grouped count for the five rows (was one count per row).
            ->withCount(['signatures as live_signatures_count' => fn ($q) => $q->whereNull('revoked_at')])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn ($petition) => [
                'id'              => (string) $petition->id,
                'title'           => $petition->title,
                'jurisdiction'    => $petition->jurisdiction?->name,
                'state'           => $petition->status,
                'signatures'      => (int) $petition->live_signatures_count,
                'threshold_count' => (int) $petition->threshold_count,
                'href'            => "/civic/petitions/{$petition->id}",
            ])
            ->all();

        return [
            // Phase 3b — the live "today" feed (civic/today.html contract):
            // {rows, total, calendar, record}, scoped by the SAME association
            // sweep as the lists below.
            // READ COST (2027-01-09, the 11-second /civic): the feed reads seven
            // tables across every place above the person (the planet included).
            // It is a deferred prop: the page paints first, then Inertia asks for
            // the feed in a second request.
            'feed'         => Inertia::defer(fn () => $this->feed->forUser($user, $associationIds)),
            'claim'        => $claimProps,
            'machine'      => self::claimMachine(),
            'associations' => $associations,
            'stats'        => [
                'record_entries' => DB::table('audit_log')->where('actor_user_id', (string) $user->id)->count(),
                'associations'   => count($associations),
                // Art. II ballot secrecy · PI-2: counted from ballot_envelopes
                // (carries user_id), NEVER from ballots (carries none). Through
                // BallotBox, which owns the secrecy tables; kept in lockstep with
                // MyRecordController so the two surfaces cannot disagree.
                'ballots_cast'   => $this->ballots->participationCountFor($user),
                'petitions'      => count($petitions),
            ],
            'elections' => $elections,
            'petitions' => $petitions,
            // Page-level emergency slot stays null — the Art. II §7 banner
            // ships SHELL-WIDE via the app.activeEmergencies shared prop
            // (HandleInertiaRequests, FE-C9); rendering it here too would
            // double the alert.
            'emergency' => null,
            // W-0828: the display demo block for the node's own place. Null when the demo is off.
            'demo' => \App\Services\Demo\Display\DemoDisplayPages::forNodeHome(),
        ];
    }

    /**
     * Residency-Claim machine, PHP-owned (DESIGN_frontend_port.md §D4) —
     * the UI never hardcodes state lists.
     *
     * @return list<string>
     */
    public static function claimMachine(): array
    {
        return [
            ResidencyClaim::STATUS_DECLARED,
            ResidencyClaim::STATUS_PING_MONITORING,
            ResidencyClaim::STATUS_THRESHOLD_MET,
            ResidencyClaim::STATUS_VERIFIED,
            ResidencyClaim::STATUS_ACTIVE,
        ];
    }
}
