<?php

namespace App\Http\Controllers\Node;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Services\Relationships\RelationshipBook;
use App\Services\Residency\ResidentVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * The accounts registered on this node, for the node operator. One page of 50 at a time, found by
 * name or email. The sign-in facts beside each account are counted for that page only.
 *
 * Simulation people (email under the reserved `.invalid` domain) are left out: a demo box holds
 * millions of them. The predicate below is the one the partial index `users_real_accounts_idx` is
 * built on, so the list and its count never scan the whole table.
 *
 * Lane P1: the owner adds a person here. The page calls RelationshipBook::invite, the same call as the
 * add-person guide (Flows\Box\PeopleGuide) and the Relationships page. A person with no account gets
 * a one-time link that the owner copies and sends. The owner's open links show here with Cancel
 * (RelationshipBook::cancelLink). The box sends no mail, so the link is never sent again by the box.
 */
class PeopleController extends Controller
{
    private const PAGE = 50;

    public const NOT_OWNER = 'Only the owner of this box adds a person here. You can invite a person on your Relationships page.';

    public function __construct(private readonly RelationshipBook $book) {}

    public function show(Request $request)
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $d = $request->validate(['q' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1|max:100000']);
        $q = mb_strtolower(trim((string) ($d['q'] ?? '')));
        $page = (int) ($d['page'] ?? 1);
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
        // Work row W-1069: the owner verifies a person of this box here (ResidentVerification).
        $proofs = ResidentVerification::ready();
        $ownerPath = $proofs && ResidentVerification::ownerPath();
        $firstOwner = $ownerPath && ResidentVerification::isFirstOwner($request->user());
        $me = (string) $request->user()->id;
        $firstId = (string) rescue(fn () => DB::table('instance_settings')->whereNull('deleted_at')->value('first_run_owner_id'), '', false);
        $base = \App\Support\RealPeople::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw("lower(email) like ? escape '!'", [$like])->orWhereRaw("lower(name) like ? escape '!'", [$like])));
        $rows = (clone $base)->orderBy('created_at')->orderBy('id')->offset(($page - 1) * self::PAGE)->limit(self::PAGE + 1)
            ->get(['id', 'name', 'email', 'status', 'is_operator', 'created_at', ...($proofs ? ['identity_verified_at', 'identity_verified_via', 'home_server_id'] : [])]);
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $ids = $rows->pluck('id')->all();
        $count = fn (string $table, string $column = 'user_id') => Schema::hasTable($table)
            ? DB::table($table)->whereIn($column, $ids)->groupBy($column)->selectRaw("$column as k, count(*) as n")->pluck('n', 'k') : collect();
        $twoFactor = Schema::hasTable('user_two_factor') ? DB::table('user_two_factor')->whereIn('user_id', $ids)->whereNotNull('confirmed_at')->pluck('user_id')->flip() : collect();
        $seen = Schema::hasTable('user_sessions') ? DB::table('user_sessions')->whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('user_id as k, max(last_seen_at) as t')->pluck('t', 'k') : collect();
        $passkeys = $count('user_passkeys');
        $identities = $count('user_identities');
        $secrets = $count('user_secrets');
        $services = $count('user_integrations');

        return Inertia::render('Node/People', [
            'people' => $rows->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status, 'operator' => (bool) $u->is_operator, 'joined' => $u->created_at,
                // W-0666: the owner gives or takes the node-operator permission of another open account of this box.
                'first_owner' => (string) $u->id === $firstId,
                'can_set_operator' => (string) $u->id !== $me && (string) $u->id !== $firstId && ! in_array((string) $u->status, ['closed', 'deceased'], true)
                    && ($proofs ? ($u->home_server_id ?? null) === null : true),
                'two_factor' => $twoFactor->has($u->id), 'passkeys' => (int) ($passkeys[$u->id] ?? 0), 'linked' => (int) ($identities[$u->id] ?? 0),
                'secrets' => (int) ($secrets[$u->id] ?? 0), 'services' => (int) ($services[$u->id] ?? 0), 'last_seen' => $seen[$u->id] ?? null,
                'verified' => $proofs && ResidentVerification::verified($u),
                'verified_via' => $proofs && ResidentVerification::verified($u) ? (string) $u->identity_verified_via : null,
                // The owner verifies an open account of this box that is not verified. The first owner also verifies their own account.
                'can_verify' => $ownerPath && ! ResidentVerification::verified($u) && ! in_array((string) $u->status, ['closed', 'deceased'], true)
                    && ($u->home_server_id ?? null) === null && ((string) $u->id !== $me || $firstOwner),
            ])->values(),
            'total' => (clone $base)->count(),
            'q' => $q, 'page' => $page, 'more' => $more,
            'registration' => \App\Support\RegistrationGate::mode(),
            'invites' => $this->invites($request),
            'verification' => ['mode' => ResidentVerification::mode(), 'at_once' => ResidentVerification::onDeclaration(), 'owner_path' => $ownerPath,
                'days' => (int) app(\App\Services\ResidencyService::class)->rule()['days']],
        ]);
    }

    /**
     * Work row W-1069: the owner verifies a person of this box (F-IND-030). The engine records the
     * act in the audit chain and refuses with the reason when the rule says no.
     */
    public function verify(Request $request, string $id, ConstitutionalEngine $engine): JsonResponse
    {
        if (! (bool) $request->user()->is_operator) {
            return response()->json(['message' => __('Only the owner of this box verifies a person of this box.')], 403);
        }
        try {
            $engine->file(ResidentVerification::FORM_VERIFY, $request->user(), ['person_id' => $id]);
        } catch (ConstitutionalViolation $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['verified' => true]);
    }

    /**
     * W-0666 (one sign-in): an owner gives the node-operator permission to another account of this
     * node, or takes it. One recorded act each (audit chain: permission.given, permission.taken).
     * A display that a short PIN opened or a guest uses is never an owner session.
     */
    public function givePermission(Request $request, string $id, \App\Services\Identity\NodeOperators $operators): JsonResponse
    {
        return $this->permission($request, fn () => $operators->give($request->user(), $id), true);
    }

    public function takePermission(Request $request, string $id, \App\Services\Identity\NodeOperators $operators): JsonResponse
    {
        return $this->permission($request, fn () => $operators->take($request->user(), $id), false);
    }

    private function permission(Request $request, \Closure $act, bool $operator): JsonResponse
    {
        if (! \App\Support\DisplaySession::operator($request)) {
            return response()->json(['message' => __(\App\Services\Identity\NodeOperators::NOT_OWNER)], 403);
        }
        $problem = $act();
        if ($problem !== null) {
            return response()->json(['message' => __($problem)], 422);
        }

        return response()->json(['operator' => $operator]);
    }

    /** The owner invites a person by name and email. The same call as the add-person guide. */
    public function invite(Request $request): JsonResponse
    {
        if (! (bool) $request->user()->is_operator) {
            return response()->json(['message' => __(self::NOT_OWNER)], 403);
        }
        $d = $request->validate(['name' => 'nullable|string|max:120', 'email' => 'nullable|string|max:255']);
        $problem = $this->book->invite($request->user(), (string) ($d['email'] ?? ''), null, $d['name'] ?? null);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['invites' => $this->invites($request)]);
    }

    /** The owner cancels an invite link nobody has used. */
    public function cancel(Request $request, string $id): JsonResponse
    {
        if (! (bool) $request->user()->is_operator) {
            return response()->json(['message' => __(self::NOT_OWNER)], 403);
        }
        $problem = $this->book->cancelLink($request->user(), $id);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['invites' => $this->invites($request)]);
    }

    /** The open invite links of the signed-in person: name, email, until when, and the link to copy. */
    private function invites(Request $request): array
    {
        return array_values((array) ($this->book->view($request->user())['links'] ?? []));
    }
}
