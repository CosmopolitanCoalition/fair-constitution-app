<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdRegistrar;
use App\Services\Household\Households;
use App\Support\DisplaySession;
use App\Support\RegistrationGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The household page: who is in it, who is invited, what the household shares, how it decides, and its registration with a community. */
class HouseholdController extends Controller
{
    public function __construct(private readonly Households $households) {}

    public function show(Request $r)
    {
        // Lane people (W-0789): the box owner offers a person record to an account; the page shows that control to the box owner only.
        $owner = DisplaySession::operator($r);

        return Inertia::render('Personal/Household', $this->households->view((string) $r->user()->id) + [
            'box_owner' => $owner,
            // Lane connect (W-0778, S2.2): the owner chooses who may make an account here (POST /api/setup/connect/registration).
            'registration' => $owner ? ['mode' => RegistrationGate::mode(), 'source' => RegistrationGate::source(), 'modes' => RegistrationGate::MODES] : null,
        ]);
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

    // ── Lane people (W-0778, W-0789). The routes are in routes/setup_v2/people.php. ──

    /** W-0789: the head adds a person with a name only: no email, no sign-in. */
    public function addPerson(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'role' => 'required|in:adult,child,guest', 'relationship' => 'nullable|string|max:60']);

        return $this->done($r, $this->households->addPerson((string) $r->user()->id, $id, $d['name'], $d['role'], $d['relationship'] ?? null));
    }

    /** W-0789: the head removes a person record nobody has claimed. */
    public function removePerson(Request $r, string $id, string $record)
    {
        return $this->done($r, $this->households->removePerson((string) $r->user()->id, $id, $record));
    }

    /** W-0789: the head makes a one-time link for the person of a record. The answer carries the link once. */
    public function claimLink(Request $r, string $id, string $record)
    {
        [$problem, $url] = $this->households->claimLink((string) $r->user()->id, $id, $record, $r);
        if ($problem !== null) {
            return $this->done($r, $problem);
        }

        return response()->json($this->households->view((string) $r->user()->id) + ['claim' => ['record_id' => $record, 'url' => $url,
            'note' => \App\Services\Node\BoxAddress::note($r), 'days' => Households::CLAIM_DAYS]]);
    }

    /** W-0789: the box owner, as head of the household, offers a person record to an account on this box. The person accepts on /household. */
    public function claimForAccount(Request $r, string $id, string $record)
    {
        abort_unless(DisplaySession::operator($r), 403);
        $d = $r->validate(['email' => 'required|email|max:255']);

        return $this->done($r, $this->households->claimForAccount((string) $r->user()->id, $id, $record, $d['email']));
    }

    /**
     * GET /household/claim/{code}: the person opens the claim link. Signed in, the account is
     * invited: a GET changes no membership, and the person accepts or refuses on /household
     * (design S9.4). Not signed in, the link waits in the session like an invite link. A new
     * account made through it takes the record; an account that signs in is invited the same way
     * (RedeemsPendingInvite).
     */
    public function claimLanding(Request $r, string $code)
    {
        $invite = app(\App\Services\Invites\InviteService::class)->resolve($code);
        $record = $invite !== null ? $this->households->recordForInvite((string) $invite->getKey()) : null;
        if ($record === null) {
            return redirect('/')->with('status', __('This link is used or has ended. Ask the head of the household for a new one.'));
        }
        $user = $r->user();
        if ($user !== null) {
            $this->households->offerByInvite((string) $invite->getKey(), (string) $user->id);

            return redirect('/household')->with('status', __('The invitation is on this page. Accept it to join the household, or refuse it.'));
        }
        $r->session()->put('url.intended', '/household');
        $r->session()->put('pending_invite', (string) $invite->getKey());

        return redirect('/register');
    }

    /** S9.5: the head switches a step on, or back off, for the children of the household. */
    public function setupShown(Request $r, string $id)
    {
        $d = $r->validate(['step' => 'required|string|max:16', 'shown' => 'required|boolean']);

        return $this->done($r, $this->households->setShown((string) $r->user()->id, $id, $d['step'], (bool) $d['shown']));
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
