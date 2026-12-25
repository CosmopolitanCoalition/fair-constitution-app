<?php

namespace App\Http\Controllers\Organizations;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\EndorsementRequest;
use App\Models\Organization;
use App\Models\OrgContract;
use App\Models\OrgConversion;
use App\Models\OrgDocumentPackage;
use App\Models\OrgMembership;
use App\Models\OrgOwnershipStake;
use App\Models\OrgWorker;
use App\Services\Organizations\CoDeterminationService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use App\Support\SurfaceMeta;
use App\Support\OrganizationDirectory;
use App\Support\OrgAgentDirectory;
use App\Support\OrgMembershipReviewDirectory;
use App\Support\JurisdictionContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FE-D6 — Organizations Registry + OrgDetail (PHASE_D_DESIGN_frontend.md
 * §B.6 + §B.7; surfaces organizations/org-registry + organizations/org-detail).
 *
 *   GET  /organizations              — the registry (stat tiles, FilterBar,
 *        the co-determination cell) + the F-IND-012 registration FormCard.
 *   POST /organizations              — F-IND-012 registration (R-03).
 *   GET  /organizations/{organization} — the profile; 302 to the CGC
 *        component when is_cgc (one route, two page components).
 *   PATCH /organizations/{o}              — F-ORG-001 'update_profile' (R-23).
 *   POST  /organizations/{o}/memberships  — F-IND-013 (any R-01).
 *   POST  /organizations/{o}/workers       — F-IND-014 — the headcount feed (R-01).
 *   POST  /organizations/{o}/documents     — F-ORG-001 'manage_document_package'.
 *   POST  /organizations/{o}/contracts     — F-ORG-001 draft (commercial/other).
 *   POST  /contracts/{contract}/cosign     — F-ORG-001 'countersign_contract'.
 *   POST  /organizations/{o}/endorsements/{request}/grant — F-ORG-002 (R-23).
 *
 * Public read (the registry is visibility 'all', a profile is a public
 * record — Art. II §2 · Art. III); actions gate by derived role through
 * `can.*` + engine 422 (the bootstrap ConstitutionalViolation handler
 * renders the citation back to the page — never a 403).
 *
 * Every threshold / seat count is an ENGINE SNAPSHOT read from a row
 * (boards.worker_seats / .composition_valid, CoDeterminationService::
 * nextStep projection) — nothing is computed in this controller.
 */
class OrganizationController extends Controller
{
    /** ESM-18 ownership-structure rule glosses (the registration select hints). */
    private static function structureGloss(): array
    {
        return [
            Organization::STRUCTURE_STOCK => __('Shares decide the owner side; members are shareholders.'),
            Organization::STRUCTURE_PARTNERSHIP => __('Partners are the owners; changes follow the partnership agreement.'),
            Organization::STRUCTURE_EQUAL_PARTNERSHIP => __('Equal partners; partnership changes require unanimity.'),
            Organization::STRUCTURE_MEMBER_OWNED => __('Member-owned; the membership governs per its adopted rules.'),
            Organization::STRUCTURE_WORKER_OWNED => __('Worker-owned; the worker-members are the owner side.'),
            Organization::STRUCTURE_NONPROFIT => __('Nonprofit; no ownership stakes. The board governs per its charter.'),
            Organization::STRUCTURE_EMPLOYEE_OWNED => __('Employee-owned; the staff hold the shares.'),
        ];
    }

    private const TYPES = [
        Organization::TYPE_POLITICAL_PARTY,
        Organization::TYPE_BUSINESS,
        Organization::TYPE_NONPROFIT,
        Organization::TYPE_INFORMAL,
    ];

    /**
     * Lane join (W-0780, design S2.7): the tiles of 'What will this organization do with money?'.
     * Each tile opens later from a Finish card for the organization. 'none' means none yet.
     * The one id set is OrgMoneyTiles::TILES, which owns the choice and the Finish card.
     */
    public const MONEY_TILES = \App\Services\Economy\OrgMoneyTiles::TILES;

    /** The types a person picks on the setup card. The same list as the registration form. */
    public const START_TYPES = self::TYPES;

    public function __construct(
        private readonly ConstitutionalEngine $engine,
        private readonly RoleService $roles,
        private readonly SettingsResolver $settings,
    ) {}

    // =========================================================================
    // GET /organizations — the registry (§B.6)
    // =========================================================================

    public function index(Request $request): Response
    {
        $selected = OrganizationDirectory::filters($request);
        $place = JurisdictionContext::requested($request);
        $selected['jurisdiction'] = $place ? (string) $place->id : '';
        $viewer = $request->user();
        $associations = $viewer !== null ? $this->roles->associationsFor($viewer) : [];
        $places = array_map(fn (array $a) => ['id' => $a['id'], 'name' => $a['name'], 'adm_level' => $a['adm_level']], $associations);
        if ($place !== null && ! in_array($place->id, array_column($places, 'id'), true)) {
            $places[] = ['id' => (string) $place->id, 'name' => $place->name, 'adm_level' => $place->adm_level];
        }

        return Inertia::render('Organizations/Registry', [
            'surface' => SurfaceMeta::for('organizations/org-registry'),
            'jurisdictionContext' => $place ? JurisdictionContext::for($place) : null,
            'directory' => fn () => app(OrganizationDirectory::class)->page($request, $selected, $place?->id),
            'filters' => [
                'types' => OrganizationDirectory::TYPES,
                'structures' => Organization::STRUCTURES,
                'jurisdictions' => $places,
                'selected' => $selected,
            ],
            'createForm' => [
                'types' => self::TYPES,
                'structures' => array_map(fn (string $s) => [
                    'value' => $s, 'label' => \App\Support\CodeWords::of($s),
                    'rule_gloss' => self::structureGloss()[$s] ?? null,
                ], Organization::STRUCTURES),
                // Observation of another place must never create action standing.
                'jurisdictionOptions' => array_map(fn (array $a) => [
                    'id' => $a['id'], 'name' => $a['name'], 'adm_level' => $a['adm_level'],
                ], $associations),
            ],
            'isAssociated' => in_array('R-03', $this->roles->rolesFor($viewer), true),
            // Lane people (W-0780, design S2.7): the start-or-join card, for a signed-in person.
            'startCard' => $viewer !== null ? self::startCard($viewer) : null,
        ]);
    }

    // =========================================================================
    // Lane join (W-0780, design S2.7): the start-or-join card of the setup flow
    // =========================================================================

    /**
     * What the start-or-join card shows to this person: the types, the money tiles, the plans the
     * person saved, and the organizations the person acts for on this box. Reads only, bounded.
     *
     * @return array{types: list<string>, money_tiles: list<string>, plans: list<array>, mine: list<array{id: string, name: string}>}
     */
    public static function startCard(?\App\Models\User $user): array
    {
        $out = ['types' => self::START_TYPES, 'money_tiles' => self::MONEY_TILES, 'plans' => [], 'mine' => []];
        if ($user === null) {
            return $out;
        }
        $me = (string) $user->id;
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('organization_money_plans')) {
                $out['plans'] = DB::table('organization_money_plans')->where('user_id', $me)->orderByDesc('created_at')->limit(20)->get()
                    ->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) $p->name, 'type' => (string) $p->type,
                        'tiles' => array_values(array_filter((array) json_decode((string) $p->tiles, true), 'is_string')),
                        'organization_id' => $p->organization_id !== null ? (string) $p->organization_id : null, 'status' => (string) $p->status])
                    ->values()->all();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('organizations')) {
                $out['mine'] = DB::table('organizations')->where('agent_user_id', $me)->where('status', '!=', 'dissolved')
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('organizations', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
                    ->orderBy('name')->limit(20)->get(['id', 'name'])
                    ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->values()->all();
            }
        } catch (\Throwable) {
            // The card still shows the types and the tiles.
        }

        return $out;
    }

    /**
     * The person starts an organization from the setup card. The registration is F-IND-012, as on
     * the registry page, in the person's home place (the declared place, not a place above it). A person with no home place yet keeps
     * the plan (name, type, money tiles) and starts it later from the Finish card. A started
     * organization keeps its money tiles through OrgMoneyTiles::choose, which the Finish card reads.
     * The first start (Steps\OrgStartStep) passes the ownership structure the person picked.
     *
     * @param  list<string>  $tiles
     * @return array{organization_id: ?string, parked: bool, message: ?string, refused?: bool}
     */
    public function startFromCard(\App\Models\User $user, string $name, string $type, array $tiles, ?string $structure = null): array
    {
        $tiles = array_values(array_intersect(self::MONEY_TILES, $tiles));
        if (in_array('none', $tiles, true)) {
            $tiles = ['none'];
        }
        $hasPlans = \Illuminate\Support\Facades\Schema::hasTable('organization_money_plans');
        // A repeated start with the same name returns the organization it already started.
        if ($hasPlans) {
            $started = DB::table('organization_money_plans')->where('user_id', (string) $user->id)->where('name', $name)
                ->whereNotNull('organization_id')->orderBy('created_at')->first();
            if ($started !== null) {
                // Only a person who still manages the organization changes its money tiles.
                if (! app(\App\Services\Credentials\AssetOwners::class)->manages($user, 'organization', (string) $started->organization_id, 'spending')) {
                    return ['organization_id' => (string) $started->organization_id, 'parked' => false, 'refused' => true,
                        'message' => __('You do not manage this organization now. Its money tiles did not change.')];
                }
                DB::table('organization_money_plans')->where('id', $started->id)->update(['tiles' => json_encode($tiles), 'updated_at' => now()]);
                app(\App\Services\Economy\OrgMoneyTiles::class)->choose((string) $started->organization_id, $tiles, (string) $user->id);

                return ['organization_id' => (string) $started->organization_id, 'parked' => false, 'message' => null];
            }
        }
        $place = $this->homePlace($this->roles->associationsFor($user));
        $orgId = null;
        $message = null;
        if ($place === null) {
            $message = __('An organization needs a home place first. Your plan is saved. Start it from the Finish card after you pick your home place.');
        } else {
            $result = $this->engine->file('F-IND-012', $user, [
                'type' => $type, 'structure' => in_array($structure, Organization::STRUCTURES, true) ? $structure : null, 'name' => $name, 'jurisdiction_id' => $place, 'purpose' => null,
            ]);
            $orgId = isset($result->recorded['organization_id']) ? (string) $result->recorded['organization_id'] : null;
        }
        if ($hasPlans) {
            $existing = DB::table('organization_money_plans')->where('user_id', (string) $user->id)->where('name', $name)->whereNull('organization_id')->value('id');
            $row = ['organization_id' => $orgId, 'type' => $type, 'tiles' => json_encode($tiles), 'status' => $orgId !== null ? 'started' : 'planned', 'updated_at' => now()];
            $existing !== null
                ? DB::table('organization_money_plans')->where('id', $existing)->update($row)
                : DB::table('organization_money_plans')->insert($row + ['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => (string) $user->id, 'name' => $name, 'created_at' => now()]);
        }
        // The Finish card of the organization reads the tiles from their one owner.
        if ($orgId !== null) {
            app(\App\Services\Economy\OrgMoneyTiles::class)->choose($orgId, $tiles, (string) $user->id);
        }

        return ['organization_id' => $orgId, 'parked' => $orgId === null, 'message' => $message];
    }

    /**
     * The person's home place from the association chips. The ancestor sweep confirms every level
     * above the declared place too; depth 0 is the declared place. With no depth, the lowest level wins.
     *
     * @param  list<array{id: string, adm_level?: int, depth?: int|null}>  $places
     */
    private function homePlace(array $places): ?string
    {
        $best = null;
        foreach ($places as $p) {
            if (! isset($p['id']) || $p['id'] === '') {
                continue;
            }
            $key = [isset($p['depth']) && $p['depth'] !== null ? 0 : 1, (int) ($p['depth'] ?? 0), -(int) ($p['adm_level'] ?? 0)];
            if ($best === null || $key < $best[0]) {
                $best = [$key, (string) $p['id']];
            }
        }

        return $best[1] ?? null;
    }

    /** POST /organizations — F-IND-012 (R-03). */
    public function store(Request $request): RedirectResponse
    {
        $this->engine->file('F-IND-012', $request->user(), [
            'type' => (string) $request->input('type', ''),
            'structure' => $request->input('structure') ?: null,
            'name' => (string) $request->input('name', ''),
            'jurisdiction_id' => (string) $request->input('jurisdiction_id', ''),
            'purpose' => $request->input('purpose') ?: null,
        ]);

        return back()->with('status', __('Organization registered (Art. I). Association is the only requirement; the public record carries the entry.'));
    }

    // =========================================================================
    // GET /organizations/{organization} — the profile (§B.7)
    // =========================================================================

    public function show(Request $request, Organization $organization): Response|RedirectResponse
    {
        // One route, two components — a CGC routes to the CGC profile
        // (FE-D9 / CgcDetail). The 302 keeps the URL canonical.
        if ($organization->is_cgc) {
            return redirect('/organizations/'.$organization->id.'/cgc');
        }

        $organization->loadMissing('jurisdiction:id,name,adm_level', 'agent:id,name,display_name');

        $viewer = $request->user();
        $viewerId = $viewer !== null ? (string) $viewer->getKey() : null;
        $isAgent = $viewerId !== null && (string) $organization->agent_user_id === $viewerId;

        $memberCounts = $this->memberCounts($organization);
        $workerCount = (int) $organization->worker_count;

        $board = $organization->board_id !== null
            ? Board::query()->with('seats.holder:id,name,display_name', 'seats.term:id,starts_on,ends_on')->find($organization->board_id)
            : null;

        [$min, $parity] = $this->resolveThresholds(
            $organization->jurisdiction_id !== null
                ? [['id' => (string) $organization->jurisdiction_id, 'name' => '', 'adm_level' => 0]]
                : [],
        );

        // IO-5 — the single mayPerform rail decides each per-task capability
        // flag. A guest (no viewer) holds none; the agent holds all; a delegate
        // holds only the buckets granted to them.
        $delegation = app(\App\Services\Organizations\OrgDelegationService::class);
        $mayTask = fn (string $task): bool => $viewer !== null && $delegation->mayPerform($organization, $viewer, $task);

        $props = [
            'surface' => SurfaceMeta::for('organizations/org-detail'),
            'organization' => [
                'id' => (string) $organization->id,
                'name' => $organization->name,
                'type' => $organization->type,
                'structure' => $organization->structure,
                'takes_members' => $organization->membershipKind() !== null, // without a structure every application is refused
                'status' => $organization->status,
                'jurisdiction' => $organization->jurisdiction !== null ? [
                    'id' => (string) $organization->jurisdiction->id,
                    'name' => $organization->jurisdiction->name,
                    'adm_level' => (int) $organization->jurisdiction->adm_level,
                ] : null,
                'purpose' => $organization->purpose,
                'registered_at' => $organization->registered_at?->toIso8601String(),
                'agent' => [
                    'name' => $organization->agent?->display_name ?? $organization->agent?->name,
                    'is_viewer' => $isAgent,
                ],
                'worker_count' => $workerCount,
                'member_counts' => $memberCounts,
                // Org-level dials (v3.2 item 0d) — the org's own rules about
                // itself, never constitutional values.
                'settings' => [
                    'board_nomination_window_days' => app(\App\Services\Organizations\OrgSettingsService::class)
                        ->get($organization, 'board_nomination_window_days'),
                ],
            ],
            'machine' => config('cga.state_machines.organization', []),
            'ownership' => $this->ownershipProps($organization, $memberCounts, $workerCount),
            'board' => $this->boardProps($organization, $board, $workerCount, $min, $parity),
            'endorsements' => $this->endorsementProps($organization),
            'documents' => $this->documentRows($organization),
            'contracts' => $this->contractRows($organization),
            'signing' => $viewer !== null && app(\App\Services\Signing\SignatureRequests::class)->offered($viewer, (string) $organization->id), // W-1115
            'myMembership' => $viewerId !== null ? $this->myMembership($organization, $viewerId) : null,
            'myWorker' => $viewerId !== null ? $this->myWorker($organization, $viewerId) : null,
            // The org's own open work postings — a real card with a route into
            // applying (F-IND-019, POST /economy/requests/{posting}/apply).
            'jobs' => $this->jobRows($organization),
            'can' => [
                // manage stays agent-only: it gates the agency transfer and the
                // delegation grant/revoke block, neither of which is delegable.
                'manage' => $isAgent,
                'join' => in_array('R-01', $this->roles->rolesFor($viewer), true) && $organization->status === Organization::STATUS_ACTIVE,
                'registerWorker' => in_array('R-01', $this->roles->rolesFor($viewer), true) && $organization->status === Organization::STATUS_ACTIVE,
                'cosign' => $isAgent,
                // IO-5 per-task flags (agent OR the matching-bucket delegate).
                // A guest ($viewer null) gets none of them.
                'profile' => $mayTask(\App\Domain\Organizations\StaffTask::PROFILE),
                'membership' => $mayTask(\App\Domain\Organizations\StaffTask::MEMBERSHIP),
                'contracts' => $mayTask(\App\Domain\Organizations\StaffTask::CONTRACTS),
                'documents' => $mayTask(\App\Domain\Organizations\StaffTask::DOCUMENTS),
                'hiring' => $mayTask(\App\Domain\Organizations\StaffTask::HIRING),
                'shares' => $mayTask(\App\Domain\Organizations\StaffTask::SHARES),
                // Whether to SHOW the economy console link — the same two clauses
                // OrgEconomyController::maySteer gates entry on (agent, or a seated
                // board seat), so the door isn't hidden from someone allowed in.
                'steerEconomy' => $isAgent || (
                    $organization->board_id !== null && $viewerId !== null && DB::table('board_seats')
                        ->where('board_id', (string) $organization->board_id)
                        ->where('holder_user_id', $viewerId)
                        ->where('status', 'seated')
                        ->whereNull('deleted_at')
                        ->exists()
                ),
            ],
        ];

        // The membership review queue — emitted for the agent OR a
        // membership-bucket delegate (F-ORG-011). Both hold the same
        // accept/decline authority through the engine, so both are lawfully
        // entitled to see the applicant queue; without the prop the delegate's
        // granted card would render empty. A lazy closure so HistoryPager
        // partial-reloads exactly its own prop.
        if ($isAgent || $mayTask(\App\Domain\Organizations\StaffTask::MEMBERSHIP)) {
            $props['pendingMembers'] = fn () => app(OrgMembershipReviewDirectory::class)->page($request, $organization);
        }

        // Agent-only surfaces. The agent search feeds the agency transfer and
        // the delegations register carries private grantee identities — neither
        // is delegable, so both are emitted ONLY for this org's own agent.
        // Lazy closures so the person search partial-reloads its own prop.
        if ($isAgent) {
            $props['agentSearch'] = fn () => app(OrgAgentDirectory::class)->page($request, $organization, '/organizations/'.$organization->id);
            // IO-5 — the agent's active staff delegations (grantee identities are
            // private, so this is emitted only for the agent).
            $props['delegations'] = fn () => app(\App\Support\OrgStaffGrantDirectory::class)->page($request, $organization, '/organizations/'.$organization->id);
        }

        return Inertia::render('Organizations/OrgDetail', $props);
    }

    /**
     * The organization's own open work postings, newest first, each with a live
     * count of applications filed against it. A public read over work_postings
     * (the org's own board); applying is F-IND-019 through the engine, so this
     * only surfaces the door — it grants nothing.
     *
     * @return list<array<string, mixed>>
     */
    private function jobRows(Organization $organization): array
    {
        return DB::table('work_postings as wp')
            ->leftJoin('currencies as cur', 'cur.id', '=', 'wp.currency_id')
            ->where('wp.organization_id', (string) $organization->id)
            ->whereNull('wp.deleted_at')
            ->where('wp.status', 'open')
            ->orderByDesc('wp.created_at')
            ->limit(25)
            ->get(['wp.id', 'wp.title', 'wp.terms', 'wp.rate', 'wp.status', 'cur.symbol as currency_symbol', 'cur.code as currency_code'])
            ->map(fn ($r) => [
                'id'           => (string) $r->id,
                'title'        => $r->title,
                'terms'        => $r->terms,
                // Money is a STRING (ECONOMY_PROP_CONTRACT — never a float), shown
                // with its currency; null rate renders as "unpaid / by agreement".
                'rate'         => $r->rate === null ? null : (string) $r->rate,
                'currency'     => $r->currency_symbol ?? $r->currency_code,
                'applications' => DB::table('work_applications')->where('posting_id', (string) $r->id)->count(),
            ])
            ->all();
    }

    // =========================================================================
    // POST endpoints — all through the engine (§B.7)
    // =========================================================================

    /** PATCH /organizations/{o} — F-ORG-001 'update_profile' (R-23). */
    public function update(Request $request, Organization $organization): RedirectResponse
    {
        $this->engine->file('F-ORG-001', $request->user(), [
            'action' => 'update_profile',
            'organization_id' => (string) $organization->id,
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'website_url' => $request->input('website_url'),
            'purpose' => $request->input('purpose'),
        ]);

        return back()->with('status', __('Profile updated.'));
    }

    /**
     * POST /organizations/{o}/settings — F-ORG-001 'update_settings'.
     * Org-level self-governance dials (operator v3.2 item 0d) — the first
     * is the board-election open-nomination window. NEVER a constitutional
     * value; bounds and the role gate live in OrgSettingsService.
     */
    public function updateSettings(Request $request, Organization $organization): RedirectResponse
    {
        $validated = $request->validate([
            'key'   => ['required', 'string', 'max:64'],
            'value' => ['required'],
        ]);

        $this->engine->file('F-ORG-001', $request->user(), [
            'action'          => 'update_settings',
            'organization_id' => (string) $organization->id,
            'key'             => $validated['key'],
            'value'           => $validated['value'],
        ]);

        return back()->with('status', __('Setting recorded: an organization\'s own rule about itself, on the audit chain, never a constitutional value.'));
    }

    /** POST /organizations/{o}/memberships — F-IND-013 (R-01). */
    public function storeMembership(Request $request, Organization $organization): RedirectResponse
    {
        // W-1104: the level the person wants to join at, when the organization has levels.
        $validated = $request->validate(['level_id' => ['nullable', 'uuid']]);

        $this->engine->file('F-IND-013', $request->user(), [
            'organization_id' => (string) $organization->id,
            'kind' => $request->input('kind') ?: null,
        ] + (($validated['level_id'] ?? null) !== null ? ['level_id' => $validated['level_id']] : []));

        return back()->with('status', __('Membership application filed. The membership starts when the organization accepts.'));
    }

    /**
     * POST /organizations/{o}/memberships/{membership}/decision — F-ORG-001
     * 'accept_member' / 'decline_member' (R-23). The org's agent reviews a
     * pending application. A declined row is terminal; the applicant may file
     * a fresh F-IND-013 (operator ruling 2026-09-13 · org-membership-agent-
     * rules = A). The engine + handler identity gate enforce that only THIS
     * org's agent acts; the membership is bound to this org here so a cross-org
     * id is refused before the engine.
     */
    public function decideMembership(Request $request, Organization $organization, OrgMembership $membership): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:accept,decline'],
        ]);

        abort_unless((string) $membership->organization_id === (string) $organization->id, 404);

        $this->engine->file('F-ORG-001', $request->user(), [
            'action'          => $validated['decision'] === 'decline' ? 'decline_member' : 'accept_member',
            'organization_id' => (string) $organization->id,
            'membership_id'   => (string) $membership->id,
        ]);

        return back()->with('status', $validated['decision'] === 'decline'
            ? __('Application declined. The applicant may apply again.')
            : __('Application accepted. The membership is now active.'));
    }

    /**
     * POST /organizations/{o}/agent — F-ORG-001 'reassign_agent' (R-23). The
     * transfer is immediate and unilateral: any registered user may be named
     * (operator ruling 2026-09-13 · org-membership-agent-rules = A). The
     * outgoing agent loses R-23; the incoming user gains it (both role caches
     * flush in the handler).
     */
    public function reassignAgent(Request $request, Organization $organization): RedirectResponse
    {
        $validated = $request->validate([
            'agent_user_id' => ['required', 'uuid'],
        ]);

        $this->engine->file('F-ORG-001', $request->user(), [
            'action'          => 'reassign_agent',
            'organization_id' => (string) $organization->id,
            'agent_user_id'   => $validated['agent_user_id'],
        ]);

        return back()->with('status', __('Agency transferred, effective immediately; the new representative now manages this organization.'));
    }

    /** POST /organizations/{o}/workers — F-IND-014, the headcount feed (R-01). */
    public function storeWorker(Request $request, Organization $organization): RedirectResponse
    {
        $this->engine->file('F-IND-014', $request->user(), [
            'employer_type' => OrgWorker::EMPLOYER_ORGANIZATIONS,
            'employer_id' => (string) $organization->id,
            'contract_terms' => $request->input('contract_terms') ?: null,
        ]);

        return back()->with('status', __('Worker registration filed (Art. III §6). Activates on the organization\'s countersign; headcount feeds the co-determination scale.'));
    }

    /** POST /organizations/{o}/documents — F-ORG-001 'manage_document_package' (R-23). */
    public function storeDocument(Request $request, Organization $organization): RedirectResponse
    {
        $this->engine->file('F-ORG-001', $request->user(), [
            'action' => 'manage_document_package',
            'organization_id' => (string) $organization->id,
            'key' => (string) $request->input('key', ''),
            'name' => $request->input('name'),
            'kind' => $request->input('kind') ?: 'other',
            'content' => (string) $request->input('content', ''),
        ]);

        return back()->with('status', __('Document package version recorded. Internal packages never override the constitutional forms.'));
    }

    /** POST /contracts/{contract}/cosign — F-ORG-001 'countersign_contract' (R-23). */
    public function cosignContract(Request $request, OrgContract $contract): RedirectResponse
    {
        $this->engine->file('F-ORG-001', $request->user(), [
            'action' => 'countersign_contract',
            'organization_id' => (string) $contract->organization_id,
            'contract_id' => (string) $contract->id,
        ]);

        return back()->with('status', __('Contract countersigned: both signatures on record; the contract takes effect only with both.'));
    }

    /** POST /organizations/{o}/endorsements/{request}/grant — F-ORG-002 (R-23). */
    public function grantEndorsement(Request $request, Organization $organization, EndorsementRequest $endorsementRequest): RedirectResponse
    {
        $this->engine->file('F-ORG-002', $request->user(), [
            'request_id' => (string) $endorsementRequest->id,
            'decision' => (string) $request->input('decision', 'grant'),
            'statement' => $request->input('statement') ?: null,
        ]);

        return back()->with('status', __('Endorsement decided. A grant is always public and marks the candidate as endorsed.'));
    }

    /**
     * POST /organizations/{o}/endorsements/{request}/withdraw — F-ORG-002
     * 'withdraw' (R-23). The org retracts a granted endorsement; the row is
     * kept so it can be re-endorsed. No election-phase window (operator
     * ruling 2026-09-13).
     */
    public function withdrawEndorsement(Request $request, Organization $organization, EndorsementRequest $endorsementRequest): RedirectResponse
    {
        $this->engine->file('F-ORG-002', $request->user(), [
            'action' => 'withdraw',
            'request_id' => (string) $endorsementRequest->id,
        ]);

        return back()->with('status', __('Endorsement withdrawn. The candidate is no longer endorsed by it; the organization may re-endorse at any time.'));
    }

    /**
     * POST /organizations/{o}/endorsements/{request}/re-endorse — F-ORG-002
     * 're-endorse' (R-23). The org re-activates a previously withdrawn
     * endorsement on the same logical row, forced public again.
     */
    public function reEndorse(Request $request, Organization $organization, EndorsementRequest $endorsementRequest): RedirectResponse
    {
        $this->engine->file('F-ORG-002', $request->user(), [
            'action' => 're-endorse',
            'request_id' => (string) $endorsementRequest->id,
        ]);

        return back()->with('status', __('Endorsement re-made. It is public and marks the candidate as endorsed again.'));
    }

    // -------------------------------------------------------------------------
    // OrgDetail helpers (§B.7)
    // -------------------------------------------------------------------------

    /** @return array{member?: int, shareholder?: int, partner?: int} */
    private function memberCounts(Organization $org): array
    {
        $byKind = OrgMembership::query()
            ->where('organization_id', $org->id)
            ->where('status', OrgMembership::STATUS_ACTIVE)
            ->groupBy('kind')
            ->select('kind', DB::raw('count(*) as n'))
            ->pluck('n', 'kind');

        $counts = [];
        foreach ([OrgMembership::KIND_MEMBER, OrgMembership::KIND_SHAREHOLDER, OrgMembership::KIND_PARTNER] as $kind) {
            if ($byKind->has($kind)) {
                $counts[$kind] = (int) $byKind->get($kind);
            }
        }

        return $counts;
    }

    /**
     * OwnershipPanel props (§A.4): structure rule, the OPEN cap table, the
     * member/worker counts. CGC never reaches here (the show() 302).
     *
     * @param  array<string, int>  $memberCounts
     * @return array<string, mixed>
     */
    private function ownershipProps(Organization $org, array $memberCounts, int $workerCount): array
    {
        $stakes = OrgOwnershipStake::query()
            ->where('organization_id', $org->id)
            ->open()
            ->orderByDesc('units')
            ->get()
            ->map(fn (OrgOwnershipStake $stake) => [
                'holder' => ['type' => $stake->holder_type, 'name' => $this->stakeHolderName($stake), 'href' => null],
                'units' => (float) $stake->units,
                'pct' => $stake->pct !== null ? (float) $stake->pct : null,
            ])
            ->all();

        // OwnershipPanel reads { members, shareholders, partners, workers };
        // map the singular membership kinds to its plural keys.
        $panelCounts = [];
        if (isset($memberCounts[OrgMembership::KIND_MEMBER])) {
            $panelCounts['members'] = $memberCounts[OrgMembership::KIND_MEMBER];
        }
        if (isset($memberCounts[OrgMembership::KIND_SHAREHOLDER])) {
            $panelCounts['shareholders'] = $memberCounts[OrgMembership::KIND_SHAREHOLDER];
        }
        if (isset($memberCounts[OrgMembership::KIND_PARTNER])) {
            $panelCounts['partners'] = $memberCounts[OrgMembership::KIND_PARTNER];
        }
        $panelCounts['workers'] = $workerCount;

        return [
            'structure' => $org->structure,
            'isCgc' => false,
            'stakes' => $stakes,
            'memberCounts' => $panelCounts,
            'structureHistory' => [],
        ];
    }

    private function stakeHolderName(OrgOwnershipStake $stake): string
    {
        if ($stake->holder_type === OrgOwnershipStake::HOLDER_USERS) {
            $name = DB::table('users')->where('id', $stake->holder_id)->value('display_name')
                ?? DB::table('users')->where('id', $stake->holder_id)->value('name');

            return $name !== null ? (string) $name : __('Holder');
        }

        if ($stake->holder_type === OrgOwnershipStake::HOLDER_ORGANIZATIONS) {
            return (string) (DB::table('organizations')->where('id', $stake->holder_id)->value('name') ?? __('Organization'));
        }

        return (string) (DB::table('jurisdictions')->where('id', $stake->holder_id)->value('name') ?? __('Jurisdiction'));
    }

    /**
     * Board summary props: the compact BoardStrip rows + the CoDetScale
     * snapshot. worker_seats / composition_valid are engine outputs from
     * the boards row; nextStepAt is the service projection.
     *
     * @return array<string, mixed>|null
     */
    private function boardProps(Organization $org, ?Board $board, int $workerCount, int $min, int $parity): ?array
    {
        if ($board === null) {
            return ['exists' => false, 'strip' => null, 'codet' => null, 'elections_href' => null, 'codet_href' => null];
        }

        $ownerSeats = (int) $board->owner_seats;
        $workerSeats = (int) $board->worker_seats;

        return [
            'exists' => true,
            'strip' => [
                'seats' => $this->boardSeatRows($board),
                'compositionValid' => (bool) $board->composition_valid,
                'requiredWorkerSeats' => $workerSeats,
            ],
            'codet' => [
                'workers' => $workerCount,
                'ownerSeats' => $ownerSeats,
                'workerSeats' => $workerSeats,
                'thresholds' => ['min' => $min, 'parity' => $parity],
                'nextStepAt' => CoDeterminationService::nextStep($workerSeats, $ownerSeats, $min, $parity),
                'compositionValid' => (bool) $board->composition_valid,
            ],
            'elections_href' => '/organizations/'.$org->id.'/board-elections',
            'codet_href' => '/organizations/co-determination?org='.$org->id,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function boardSeatRows(Board $board): array
    {
        return $board->seats
            ->sortBy('seat_no')
            ->map(fn (BoardSeat $seat) => [
                'id' => (string) $seat->id,
                'seat_class' => $seat->seat_class,
                'holder' => $seat->holder !== null
                    ? ['name' => $seat->holder->display_name ?? $seat->holder->name]
                    : null,
                'is_chair' => (bool) $seat->is_chair,
                'status' => $seat->status,
                'term' => $seat->term !== null ? [
                    'starts_on' => $seat->term->starts_on,
                    'ends_on' => $seat->term->ends_on,
                    'clock' => $seat->seat_class === BoardSeat::CLASS_WORKER_ELECTED ? 'CLK-10' : 'CLK-09',
                ] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * The endorsement handshake (§B.7): incoming pending requests (R-23
     * decides) + the granted list.
     *
     * @return array<string, mixed>
     */
    private function endorsementProps(Organization $org): array
    {
        $requests = EndorsementRequest::query()
            ->where('organization_id', $org->id)
            ->with(['candidacy.user:id,name,display_name', 'candidacy.race:id,election_id', 'endorsement:id,is_active,withdrawn_at'])
            ->orderByDesc('requested_at')
            ->get();

        $incoming = $requests
            ->where('status', EndorsementRequest::STATUS_PENDING)
            ->map(fn (EndorsementRequest $r) => [
                'id' => (string) $r->id,
                'candidate' => [
                    'name' => $r->candidacy?->user?->display_name ?? $r->candidacy?->user?->name ?? __('Candidate'),
                    'href' => $r->candidacy_id !== null ? '/candidacies/'.$r->candidacy_id : null,
                ],
                'requested_at' => $r->requested_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $granted = $requests
            ->where('status', EndorsementRequest::STATUS_GRANTED)
            ->map(fn (EndorsementRequest $r) => [
                'id' => (string) $r->id,
                'candidacy_id' => $r->candidacy_id !== null ? (string) $r->candidacy_id : null,
                'candidate' => [
                    'name' => $r->candidacy?->user?->display_name ?? $r->candidacy?->user?->name ?? __('Candidate'),
                    'href' => $r->candidacy_id !== null ? '/candidacies/'.$r->candidacy_id : null,
                ],
                'granted_at' => $r->decided_at?->toIso8601String(),
                // The live row may have been withdrawn (operator ruling
                // 2026-09-13): the request stays granted, but the endorsement
                // is inactive until re-endorsed.
                'active' => $r->endorsement !== null
                    && (bool) $r->endorsement->is_active
                    && $r->endorsement->withdrawn_at === null,
            ])
            ->values()
            ->all();

        $activeGranted = array_values(array_filter($granted, fn (array $g) => $g['active']));

        return [
            'incoming' => $incoming,
            'granted' => $granted,
            'total' => count($activeGranted),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function documentRows(Organization $org): array
    {
        return OrgDocumentPackage::query()
            ->where('organization_id', $org->id)
            ->withCount('versions')
            ->orderBy('name')
            ->get()
            ->map(function (OrgDocumentPackage $pkg) {
                $newest = $pkg->versions()->orderByDesc('version_no')->first(['id', 'version_no']);

                return [
                    'package' => $pkg->name,
                    'key' => $pkg->key,
                    'kind' => $pkg->kind,
                    'version' => (int) ($newest?->version_no ?? 0),
                    'version_id' => $newest === null ? null : (string) $newest->id, // W-1115: what goes out for signature
                    'status' => $pkg->status,
                ];
            })
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    private function contractRows(Organization $org): array
    {
        return OrgContract::query()
            ->where('organization_id', $org->id)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (OrgContract $c) => [
                'id' => (string) $c->id,
                'title' => $this->contractTitle($c),
                'kind' => $c->kind,
                'counterparty' => $this->counterpartyName($c),
                'signed_a' => $c->signed_by_org_at !== null,
                'signed_b' => $c->signed_by_counterparty_at !== null,
                'status' => $c->status,
                'feeds_headcount' => $c->kind === OrgContract::KIND_LABOR_RECURRING,
            ])
            ->values()
            ->all();
    }

    private function contractTitle(OrgContract $c): string
    {
        return match ($c->kind) {
            OrgContract::KIND_LABOR_RECURRING => __('Recurring labor contract'),
            OrgContract::KIND_LABOR_SINGLE => __('Single labor contract'),
            OrgContract::KIND_COMMERCIAL => __('Commercial contract'),
            default => __('Contract'),
        };
    }

    private function counterpartyName(OrgContract $c): string
    {
        if ($c->counterparty_type === OrgContract::COUNTERPARTY_USERS) {
            $name = DB::table('users')->where('id', $c->counterparty_id)->value('display_name')
                ?? DB::table('users')->where('id', $c->counterparty_id)->value('name');

            return $name !== null ? (string) $name : __('Counterparty');
        }

        return (string) (DB::table('organizations')->where('id', $c->counterparty_id)->value('name') ?? __('Organization'));
    }

    /** @return array{kind: string}|null */
    private function myMembership(Organization $org, string $userId): ?array
    {
        $row = OrgMembership::query()
            ->where('organization_id', $org->id)
            ->where('user_id', $userId)
            ->whereIn('status', [OrgMembership::STATUS_APPLIED, OrgMembership::STATUS_ACTIVE])
            ->orderByDesc('applied_at')
            ->first();

        return $row !== null ? ['kind' => $row->kind, 'status' => $row->status] : null;
    }

    /** @return array{since: string|null}|null */
    private function myWorker(Organization $org, string $userId): ?array
    {
        $row = OrgWorker::query()
            ->forEmployer(OrgWorker::EMPLOYER_ORGANIZATIONS, (string) $org->id)
            ->where('user_id', $userId)
            ->whereIn('status', [OrgWorker::STATUS_APPLIED, OrgWorker::STATUS_ACTIVE])
            ->orderByDesc('created_at')
            ->first();

        return $row !== null
            ? ['since' => $row->started_at?->toIso8601String(), 'status' => $row->status]
            : null;
    }

    // -------------------------------------------------------------------------

    /**
     * Resolve worker_rep_min/parity_employees through the nearest viewer
     * association (CLK-13/14 are amendable; defaults match the hardened
     * constants). Falls back to the constitutional defaults when no
     * association is available.
     *
     * @param  list<array{id: string}>  $associations
     * @return array{0: int, 1: int}
     */
    private function resolveThresholds(array $associations): array
    {
        $jurisdictionId = $associations[0]['id'] ?? null;

        if ($jurisdictionId === null) {
            return [100, 2000];
        }

        return [
            $this->settings->resolveInt($jurisdictionId, 'worker_rep_min_employees', 100),
            $this->settings->resolveInt($jurisdictionId, 'worker_rep_parity_employees', 2000),
        ];
    }
}
