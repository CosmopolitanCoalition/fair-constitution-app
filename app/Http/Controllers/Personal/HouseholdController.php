<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdRegistrar;
use App\Services\Household\Households;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The household page: who is in it, who is invited, what the household shares, how it decides, and its registration with a community. */
class HouseholdController extends Controller
{
    public function __construct(private readonly Households $households) {}

    public function show(Request $r)
    {
        return Inertia::render('Personal/Household', $this->households->view((string) $r->user()->id));
    }

    /** The person's households, for pages that offer "share with". */
    public function list(Request $r)
    {
        $uid = (string) $r->user()->id;
        $this->households->home($uid);
        $ids = $this->households->ids($uid, true);
        $counts = DB::table('household_members')->whereIn('household_id', $ids)->where('status', 'active')->selectRaw('household_id, count(*) as n')->groupBy('household_id')->pluck('n', 'household_id');

        return ['data' => DB::table('households')->whereIn('id', $ids)->orderBy('created_at')->get(['id', 'name'])
            ->map(fn ($h) => ['id' => $h->id, 'name' => $h->name, 'shared_with_others' => ($counts[$h->id] ?? 1) > 1])->values()];
    }

    public function create(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120']);
        $this->households->create((string) $r->user()->id, trim($d['name']));

        return $this->state($r);
    }

    public function rename(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'required|string|max:120']);
        // household-kit lane: renaming is a household act under the delegation preset.
        abort_unless($this->households->membership((string) $r->user()->id, $id) !== null, 403);

        return $this->done($r, app(\App\Services\Household\HouseholdKit::class)->rename((string) $r->user()->id, $id, $d['name']));
    }

    public function invite(Request $r, string $id)
    {
        $d = $r->validate(['email' => 'required|email|max:255', 'role' => 'required|in:adult,child,guest', 'relationship' => 'nullable|string|max:60', 'minor' => 'nullable|boolean']);

        return $this->done($r, $this->households->invite((string) $r->user()->id, $id, $d['email'], $d['role'], $d['relationship'] ?? null, (bool) ($d['minor'] ?? false)));
    }

    public function respond(Request $r, string $id)
    {
        $d = $r->validate(['accept' => 'required|boolean']);
        abort_unless($this->households->respond((string) $r->user()->id, $id, (bool) $d['accept']), 404);

        return $this->state($r);
    }

    public function member(Request $r, string $id, string $user)
    {
        $d = $r->validate(['role' => 'required|in:head,adult,child,guest', 'relationship' => 'nullable|string|max:60', 'minor' => 'nullable|boolean']);

        return $this->done($r, $this->households->setRole((string) $r->user()->id, $id, $user, $d['role'], $d['relationship'] ?? null, isset($d['minor']) ? (bool) $d['minor'] : null));
    }

    /** The head makes a one-time invite link for a person who has no account yet. The page then shows the link. */
    public function link(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:255', 'role' => 'required|in:adult,child,guest',
            'relationship' => 'nullable|string|max:60', 'minor' => 'nullable|boolean', 'days' => 'nullable|integer|min:1|max:30']);

        return $this->done($r, $this->households->linkInvite((string) $r->user()->id, $id, $d['name'], $d['email'], $d['role'], $d['relationship'] ?? null,
            (bool) ($d['minor'] ?? false), (int) ($d['days'] ?? Households::LINK_DAYS)));
    }

    /** The head cancels an invite link that nobody has used. */
    public function cancelLink(Request $r, string $id, string $link)
    {
        return $this->done($r, $this->households->cancelLink((string) $r->user()->id, $id, $link));
    }

    public function remove(Request $r, string $id, string $user)
    {
        return $this->done($r, $this->households->remove((string) $r->user()->id, $id, $user));
    }

    public function space(Request $r, string $id)
    {
        $d = $r->validate(['kind' => 'required|in:calendar,tasks', 'name' => 'required|string|max:80']);

        return $this->done($r, $this->households->addSpace((string) $r->user()->id, $id, $d['kind'], $d['name']));
    }

    /** The communities the person belongs to. The head registers the household with one of them. */
    public function places(Request $r)
    {
        return ['data' => app(HouseholdRegistrar::class)->places((string) $r->user()->id)];
    }

    public function register(Request $r, string $id)
    {
        $d = $r->validate(['jurisdiction_id' => 'required|uuid']);

        return $this->done($r, $this->households->register((string) $r->user()->id, $id, $d['jurisdiction_id']));
    }

    public function withdraw(Request $r, string $id)
    {
        return $this->done($r, $this->households->withdraw((string) $r->user()->id, $id));
    }

    public function rule(Request $r, string $id)
    {
        $d = $r->validate(['rule' => 'required|string|max:24']);

        return $this->done($r, $this->households->setRule((string) $r->user()->id, $id, $d['rule']));
    }

    public function successor(Request $r, string $id)
    {
        $d = $r->validate(['user_id' => 'nullable|uuid']);

        return $this->done($r, $this->households->setSuccessor((string) $r->user()->id, $id, $d['user_id'] ?? null));
    }

    private function done(Request $r, ?string $problem)
    {
        // The page state goes with a refusal, so an act that was saved as a proposal shows on the page at once.
        // household-rules lane (W-0719): when the act asked the household to choose a rule first, the page gets the setting to ask about.
        $choose = \App\Services\Household\HouseholdRules::takeAsked((string) $r->route('id'));

        return $problem === null ? $this->state($r) : response()->json(['message' => $problem, 'state' => $this->households->view((string) $r->user()->id)] + ($choose ? ['choose' => $choose] : []), 422);
    }

    private function state(Request $r)
    {
        return response()->json($this->households->view((string) $r->user()->id));
    }
}
