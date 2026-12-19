<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\FirstStart\WhoWhere;
use App\Services\FirstStart\FirstStartUses;
use App\Services\FirstStart\OwnerAccount;
use App\Services\FirstStart\PersonPlaces;
use App\Services\FirstStart\PlaceChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * First start (lane S4): the endpoints behind the step components in
 * resources/js/Components/FirstStart/. Every route is POST, rate-limited and returns JSON.
 *
 * Before an owner exists only the first visitor of the box reaches them (WhoWhere::mayRead), and
 * the owner can be made only while the box has none (OwnerAccount::open). After that, the steps
 * that write need a signed-in person; switching parts on needs the box owner.
 */
class WhoWhereController extends Controller
{
    public function __construct(private readonly WhoWhere $flow) {}

    /** POST /first-start/who/state - the facts the Who screen opens with. */
    public function whoState(Request $request): JsonResponse
    {
        abort_unless(WhoWhere::mayRead($request), 403);

        return response()->json($this->flow->whoProps($request));
    }

    /** POST /first-start/who - the first person and owner, how they sign in next time, and the box name. */
    public function who(Request $request): JsonResponse
    {
        if (! OwnerAccount::open()) {
            return response()->json(['error' => __('This box already has an owner.')], 409);
        }
        // Lane GF7: while one device runs the box's first start, only that device makes the owner.
        if (! \App\Services\FirstStart\FirstStart::deviceFree($request)) {
            return response()->json(['error' => __(\App\Services\Flows\BoxClaim::HELD)], 423);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'box_name' => ['required', 'string', 'max:120'],
            'sign_in' => ['required', Rule::in(OwnerAccount::SIGN_IN)],
            'email' => ['nullable', 'required_if:sign_in,password', 'email', 'max:255'],
            'password' => ['nullable', 'required_if:sign_in,password', 'string', 'min:8', 'confirmed'],
            'timezone' => ['nullable', 'timezone'],
        ]);
        if (trim((string) $data['name']) === '' || trim((string) $data['box_name']) === '') {
            return response()->json(['error' => __('Type a name first. A first name is fine.')], 422);
        }

        return response()->json($this->flow->who($request, $data));
    }

    /** POST /first-start/home - the household of one, and whether the person lives here. */
    public function home(Request $request): JsonResponse
    {
        $data = $request->validate([
            'member' => ['required', Rule::in(WhoWhere::MEMBER)],
            'household_name' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json($this->flow->home($request->user(), $data['member'], $data['household_name'] ?? null));
    }

    /** POST /first-start/uses - what the person wants; switches on the parts. Box owner only. */
    public function uses(Request $request, FirstStartUses $uses): JsonResponse
    {
        abort_unless($this->flow->isOwner($request->user()), 403);
        $data = $request->validate([
            'uses' => ['present', 'array', 'max:'.count(FirstStartUses::MAP)],
            'uses.*' => ['string', Rule::in(FirstStartUses::ids())],
        ]);

        return response()->json($uses->apply($data['uses'], (string) $request->user()->id));
    }

    /** POST /first-start/where/search - matches for a typed address or place name. Reads only. */
    public function search(Request $request, PlaceChain $chains): JsonResponse
    {
        abort_unless(WhoWhere::mayRead($request), 403);
        $data = $request->validate(['q' => ['required', 'string', 'min:'.PlaceChain::MIN_TYPED, 'max:200']]);

        return response()->json($chains->search($data['q']));
    }

    /** POST /first-start/where/locate - the chain for a point or a picked place. Reads only. */
    public function locate(Request $request, PlaceChain $chains): JsonResponse
    {
        abort_unless(WhoWhere::mayRead($request), 403);
        $data = $request->validate([
            'jurisdiction_id' => ['nullable', 'uuid', 'required_without_all:lat,lng'],
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
        ]);
        $found = ! empty($data['jurisdiction_id'])
            ? $chains->forJurisdiction((string) $data['jurisdiction_id'])
            : $chains->locate((float) $data['lat'], (float) $data['lng']);
        if ($found === null) {
            return response()->json(['found' => false, 'error' => __('No place on this box holds that point. It may be open water or outside the loaded map.')], 404);
        }

        return response()->json(['found' => true] + $found);
    }

    /** POST /first-start/places - saves the person's places (more than one allowed) and files the home. */
    public function places(Request $request, PersonPlaces $places): JsonResponse
    {
        abort_unless(PersonPlaces::available(), 503, __('This box needs its database update first.'));
        $data = $request->validate([
            'places' => ['present', 'array', 'max:'.PersonPlaces::MAX],
            'places.*.label' => ['required', 'string', 'max:60'],
            'places.*.mode' => ['required', Rule::in(PersonPlaces::MODES)],
            'places.*.jurisdiction_id' => ['nullable', 'uuid', 'required_if:places.*.mode,place'],
            'places.*.lat' => ['nullable', 'numeric', 'between:-90,90', 'required_if:places.*.mode,current,coords,address'],
            'places.*.lng' => ['nullable', 'numeric', 'between:-180,180', 'required_if:places.*.mode,current,coords,address'],
        ]);

        return response()->json($places->save($request->user(), $data['places']));
    }

    /** POST /first-start/summary - "Your box is ready". Reads only. */
    public function summary(Request $request): JsonResponse
    {
        return response()->json($this->flow->summary($request->user()));
    }
}
