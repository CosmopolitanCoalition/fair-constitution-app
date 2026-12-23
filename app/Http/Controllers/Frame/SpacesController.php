<?php

namespace App\Http\Controllers\Frame;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\SettingsController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Frame\AccountsAndKeys;
use App\Services\Node\NodeKits;
use App\Services\Notifier\Notifier;
use App\Services\Setup\SetupProgress;
use App\Support\DisplaySession;
use App\Support\SetupContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane F1 (the one frame): the home pages of the spaces, Accounts and keys, and the notices of
 * the frame.
 *
 * The Me space home is the existing home page (/workspace). The other homes are here:
 *   /spaces/household       the person's household: people, rooms and its accounts
 *   /spaces/organizations   the organizations the person belongs to
 *   /spaces/community       the person's places from the neighbourhood to the planet, their offices, open elections
 *   /spaces/box             this box: its name, setup, parts, linked boxes, backups and its settings
 *   /spaces/box/setup       the setup checklist as stage cards
 *   /keys                   Accounts and keys, with an owner filter
 *   /frame/notices          the notice and the list of the frame (JSON)
 *
 * Access (standing rule): every signed-in person reads every page. Being the owner of the box
 * (DisplaySession::operator) changes what a page offers to DO, and which rows of the box
 * itself it lists. Every value is read from existing tables; a missing table reads as empty.
 */
class SpacesController extends Controller
{
    /** Civic offices: the derived roles that are an office in a place (RoleService::derive). */
    public const CIVIC_OFFICES = ['R-06', 'R-07', 'R-08', 'R-09', 'R-10', 'R-11', 'R-12', 'R-13', 'R-14', 'R-15', 'R-16', 'R-17', 'R-18',
        'R-19', 'R-20', 'R-21', 'R-22', 'R-29', 'R-30'];

    /** Roles held in an organization. */
    public const ORG_ROLES = ['R-23', 'R-24', 'R-25', 'R-26', 'R-27', 'R-28', 'R-31'];

    /** Election statuses in which an election is still open (not final, not cancelled). */
    private const OPEN_ELECTIONS = ['scheduled', 'approval_open', 'finalist_cutoff', 'ranked_open', 'voting_closed', 'tabulating', 'certified', 'audit_rerun'];

    public function __construct(private readonly AssetOwners $owners, private readonly AccountsAndKeys $accounts) {}

    public function household(Request $request): Response
    {
        $user = $request->user();
        $uid = (string) $user->id;
        $households = rescue(fn () => DB::table('household_members as m')->join('households as h', 'h.id', '=', 'm.household_id')
            ->whereNull('h.deleted_at')->where('m.user_id', $uid)->whereIn('m.status', ['active', 'invited'])
            ->orderBy('h.name')->limit(50)->get(['h.id', 'h.name', 'm.role', 'm.status']), collect(), false);
        $wanted = (string) $request->query('id', '');
        $current = $households->firstWhere('id', $wanted) ?? $households->firstWhere('status', 'active');

        $people = [];
        $rooms = [];
        if ($current !== null) {
            $people = rescue(fn () => DB::table('household_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.household_id', $current->id)->whereIn('m.status', ['active', 'invited'])->orderBy('u.name')->limit(60)
                ->get(['u.id', 'u.name', 'u.display_name', 'm.role', 'm.status'])
                ->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) ($p->display_name ?: $p->name), 'role' => (string) $p->role, 'status' => (string) $p->status])->all(), [], false);
            $devices = rescue(fn () => DB::table('home_room_devices')->where('household_id', $current->id)->groupBy('room_id')
                ->selectRaw('room_id, count(*) as n')->pluck('n', 'room_id')->all(), [], false);
            $rooms = rescue(fn () => DB::table('home_rooms')->where('household_id', $current->id)->whereNull('deleted_at')->orderBy('name')->limit(60)
                ->get(['id', 'name', 'quiet_from', 'quiet_to'])
                ->map(fn ($r) => ['id' => (string) $r->id, 'name' => (string) $r->name, 'devices' => (int) ($devices[(string) $r->id] ?? 0),
                    'quiet' => $r->quiet_from && $r->quiet_to ? $r->quiet_from.'-'.$r->quiet_to : null])->all(), [], false);
        }

        return Inertia::render('Frame/HouseholdHome', [
            'households' => $households->map(fn ($h) => ['id' => (string) $h->id, 'name' => (string) $h->name, 'role' => (string) $h->role, 'status' => (string) $h->status])->values()->all(),
            'current' => $current ? ['id' => (string) $current->id, 'name' => (string) $current->name, 'role' => (string) $current->role] : null,
            'people' => $people,
            'rooms' => $rooms,
            'accounts' => $this->accountsOf($request, 'household'),
        ]);
    }

    public function organizations(Request $request): Response
    {
        $user = $request->user();
        $uid = (string) $user->id;
        $managed = rescue(fn () => app(\App\Services\Credentials\CredentialAccess::class)->organizationsManagedBy($uid), [], false);
        $ids = rescue(fn () => $this->owners->memberships($user)['organization'] ?? [], [], false);
        $members = $ids === [] ? [] : rescue(fn () => DB::table('org_memberships')->whereIn('organization_id', $ids)->where('status', 'active')->whereNull('deleted_at')
            ->groupBy('organization_id')->selectRaw('organization_id, count(*) as n')->pluck('n', 'organization_id')->all(), [], false);
        $orgs = rescue(fn () => DB::table('organizations')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('name')->limit(60)
            ->get(['id', 'name', 'type'])
            ->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name, 'type' => (string) $o->type,
                'manages' => in_array((string) $o->id, $managed, true),
                'members' => (int) ($members[(string) $o->id] ?? 0)])
            ->values()->all(), [], false);
        $requests = rescue(fn () => DB::table('org_memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.user_id', $uid)->where('m.status', 'applied')->whereNull('m.deleted_at')->orderByDesc('m.applied_at')->limit(20)
            ->get(['o.id', 'o.name'])->map(fn ($o) => ['id' => (string) $o->id, 'name' => (string) $o->name])->all(), [], false);
        $roles = array_values(array_intersect($this->roles($user), self::ORG_ROLES));

        return Inertia::render('Frame/OrganizationsHome', [
            'organizations' => $orgs,
            'requests' => $requests,
            'roles' => $roles,
            'accounts' => $this->accountsOf($request, 'organization'),
        ]);
    }

    public function community(Request $request): Response
    {
        $user = $request->user();
        $places = rescue(fn () => app(HandleInertiaRequests::class)->jurisdictionProps($user), ['current' => null, 'chain' => [], 'cosmicPrefix' => null], false);
        $chainIds = array_values(array_filter(array_map(fn ($j) => (string) ($j['id'] ?? ''), $places['chain'] ?? [])));
        $elections = $chainIds === [] ? [] : rescue(fn () => DB::table('elections as e')->join('jurisdictions as j', 'j.id', '=', 'e.jurisdiction_id')
            ->whereIn('e.jurisdiction_id', $chainIds)->whereIn('e.status', self::OPEN_ELECTIONS)->whereNull('e.deleted_at')
            ->orderByRaw('e.ranked_closes_at ASC NULLS LAST')->limit(12)
            ->get(['e.id', 'e.kind', 'e.status', 'e.ranked_closes_at', 'j.name as place'])
            ->map(fn ($e) => ['id' => (string) $e->id, 'kind' => (string) $e->kind, 'status' => (string) $e->status, 'place' => (string) $e->place,
                'closes_at' => $e->ranked_closes_at ? \Carbon\CarbonImmutable::parse($e->ranked_closes_at)->toIso8601String() : null])->all(), [], false);

        return Inertia::render('Frame/CommunityHome', [
            'places' => ['current' => $places['current'] ?? null, 'chain' => $places['chain'] ?? []],
            'offices' => array_values(array_intersect($this->roles($user), self::CIVIC_OFFICES)),
            'elections' => $elections,
            // Work row W-0866: the open work of each office (an open floor vote), each row opening its guided flow.
            'work' => (object) rescue(fn () => app(\App\Services\Flows\Offers\OfficeWork::class)->for($user), [], false),
        ]);
    }

    public function box(Request $request): Response
    {
        $owner = DisplaySession::operator($request);
        $settings = rescue(fn () => DB::table('instance_settings')->first(), null, false);
        $people = (int) rescue(fn () => DB::table('users')->whereNull('deleted_at')->count(), 0, false);
        $peopleList = $owner ? rescue(fn () => DB::table('users')->whereNull('deleted_at')->orderBy('name')->limit(12)->get(['id', 'name', 'display_name', 'is_operator'])
            ->map(fn ($u) => ['id' => (string) $u->id, 'name' => (string) ($u->display_name ?: $u->name), 'owner' => (bool) $u->is_operator])->all(), [], false) : [];
        $peers = rescue(fn () => DB::table('federation_peers')->whereNull('deleted_at')->orderBy('name')->limit(12)->get(['id', 'name', 'status'])
            ->map(fn ($p) => ['id' => (string) $p->id, 'name' => (string) ($p->name ?? ''), 'status' => (string) $p->status])->all(), [], false);
        $free = @disk_free_space(base_path());
        $total = @disk_total_space(base_path());

        return Inertia::render('Frame/BoxHome', [
            'is_owner' => $owner,
            'box' => ['name' => $settings?->instance_name ?: config('app.name')],
            // Lane F2: the box setup count from the one owner of setup progress (SetupProgress), the
            // same count the Finish setting up card shows. Only the owner sees the box steps.
            'setup' => $owner ? rescue(fn () => app(SetupProgress::class)->progress(SetupContext::real($request), $request->user())['box'] ?? null, null, false) : null,
            'storage' => $free !== false && $total ? ['free' => (int) $free, 'total' => (int) $total] : null,
            'people' => ['count' => $people, 'list' => $peopleList],
            'peers' => $peers,
            'parts' => rescue(fn () => app(NodeKits::class)->shared()['on'] ?? ['individual'], ['individual'], false),
            'backups' => rescue(fn () => SettingsController::backupTimes(), null, false),
        ]);
    }

    public function setup(Request $request): Response
    {
        return Inertia::render('Frame/BoxSetup', ['is_owner' => DisplaySession::operator($request)]);
    }

    public function keys(Request $request): Response
    {
        $owner = DisplaySession::operator($request);
        $filter = (string) $request->query('owner', 'all');
        if (! in_array($filter, [...AccountsAndKeys::OWNERS, 'all'], true) || ($filter === 'box' && ! $owner)) {
            $filter = 'all';
        }

        return Inertia::render('Frame/AccountsKeys', [
            'rows' => $this->accounts->rows($request->user(), $owner),
            'filter' => $filter,
            'is_owner' => $owner,
            'addable' => AccountsAndKeys::addable($owner),
            'groups' => \App\Services\Integrations\ConnectorTemplates::groups(),
        ]);
    }

    /** The one notice of the frame (an account that needs the person) and the person's latest notifications. */
    public function notices(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null || DisplaySession::mode($request) !== null) {
            return response()->json(['notice' => null, 'items' => []]);
        }
        $needs = rescue(fn () => $this->accounts->needsYou($user, DisplaySession::operator($request)), [], false);
        $items = rescue(fn () => app(Notifier::class)->record((string) $user->id, 8), [], false);

        return response()->json([
            'notice' => $needs[0] ?? null,
            'needs' => count($needs),
            'items' => array_map(fn ($r) => ['id' => $r['id'], 'title' => $r['title'], 'source' => $r['source'], 'at' => $r['at'], 'closed' => $r['closed_at'] !== null], $items),
        ]);
    }

    /** The accounts rows of one owner kind, for the card on a space home. */
    private function accountsOf(Request $request, string $owner): array
    {
        $rows = rescue(fn () => $this->accounts->rows($request->user(), DisplaySession::operator($request)), [], false);

        return array_values(array_filter($rows, fn ($r) => $r['owner'] === $owner));
    }

    /** The person's derived roles, read now from RoleService (never stored). */
    private function roles(User $user): array
    {
        return rescue(fn () => app(ResolvesRoles::class)->rolesFor($user), [], false);
    }
}
