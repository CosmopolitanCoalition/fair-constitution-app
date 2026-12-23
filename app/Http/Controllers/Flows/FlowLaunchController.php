<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\Find\FlowLessons;
use App\Services\Flows\FlowLaunch;
use App\Services\Flows\Offers\OfferFacts;
use App\Services\Flows\Offers\FlowOffers;
use App\Services\Flows\Offers\FlowProgress;
use App\Support\SurfaceMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane GF4: the launch points of the guided flows (FlowLaunch has the contract).
 *
 *   GET /api/flows                       every flow a person may see, one card each
 *   GET /api/flows?surface=<id>          the cards of one place on a page (the flow files' `launch`)
 *        &subject=<kind>:<uuid>          the page's subject (an open vote, a case)
 *   GET /learn/flows                     the Learn by doing page (Pages/Learn/Flows.vue)
 *
 * Lane GF8: the guides offered to a person now (Offers\FlowOffers) and the person's progress.
 *   GET  /api/flows/offers               the person's offers, most relevant first, and how many are new
 *   POST /api/flows/offers/seen          { flows: [id] } the Today strip showed them
 *   POST /api/flows/offers/{flow}/dismiss { forever: bool } "Not now" or "Do not show again"
 * Every answer is the signed-in person's own. No route takes another person: a household head, an
 * operator or a peer reads only their own offers and progress here.
 *
 * Reading is open to everyone, guests included: a guest sees each card with practice only.
 *
 * Lane GF13: the Learn by doing page also takes the lessons that name a guide as their practice
 * (Find\FlowLessons) and the person's roles. Finding a guide by words: FlowFindController.
 */
class FlowLaunchController extends Controller
{
    public function __construct(
        private readonly FlowLaunch $launch,
        private readonly FlowOffers $offers,
        private readonly FlowProgress $progress,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'surface' => ['nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)*$/'],
            'subject' => ['nullable', 'string', 'max:90'],
        ]);
        $user = $request->user();
        $flows = isset($d['surface'])
            ? $this->launch->forSurface($user, $d['surface'], (string) ($d['subject'] ?? ''))
            : $this->launch->all($user);

        return response()->json(['flows' => $flows]);
    }

    public function learn(Request $request): Response
    {
        return Inertia::render('Learn/Flows', [
            'surface' => SurfaceMeta::for('learn/home'),
            'flows' => $this->launch->all($request->user()),
            'signed_in' => $request->user() !== null,
            'offers' => fn () => $this->offers->for($request->user()),
            'progress' => fn () => $this->progress->of($request->user()),
            // Lane GF13: the lessons that name a guide as their practice part, by flow id, and the
            // person's own roles (the "for my roles" filter). Each value is the person's own.
            'lessons' => fn () => app(FlowLessons::class)->byFlow(),
            'roles' => fn () => $this->roles($request),
        ]);
    }

    /** @return list<string> the signed-in person's roles, none for a guest */
    private function roles(Request $request): array
    {
        $user = $request->user();
        if ($user === null) {
            return [];
        }
        try {
            return app(OfferFacts::class)->roles($user);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** The person's offers. A role gained since the last check sends its one notice first. */
    public function offers(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['offers' => [], 'new' => 0]);
        }
        try {
            $this->offers->noticeRoleGains($user);
        } catch (\Throwable $e) {
            report($e); // A notice that fails never hides the offers.
        }
        $list = $this->offers->for($user);

        return response()->json(['offers' => $list, 'new' => count(array_filter($list, fn ($o) => $o['new']))]);
    }

    public function seen(Request $request): JsonResponse
    {
        $d = $request->validate(['flows' => ['required', 'array', 'max:20'], 'flows.*' => ['string', 'max:40']]);

        return response()->json(['marked' => $this->offers->seen($request->user(), $d['flows'])]);
    }

    public function dismiss(Request $request, string $flow): JsonResponse
    {
        $d = $request->validate(['forever' => ['sometimes', 'boolean']]);
        if (! $this->offers->dismiss($request->user(), $flow, (bool) ($d['forever'] ?? false))) {
            return response()->json(['message' => __('Unknown guide.')], 404);
        }

        return response()->json(['ok' => true]);
    }
}
