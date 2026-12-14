<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Http\Controllers\JurisdictionController;
use App\Services\Setup\GeographyLock;
use App\Services\Setup\SetupFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0611 - setup as one flow: review the geography, lock it, generate the district maps, see the maps.
 *
 * Anyone may read the page and its state. Only the node operator acts: lock, lift, and start
 * generation. Generation starts through the existing start control (JurisdictionController::acceptMaps),
 * so the acceptance rules, the world build check and the open-flag check stay where they are.
 */
class SetupFlowController extends Controller
{
    public function __construct(
        private readonly SetupFlow $flow,
        private readonly GeographyLock $lock,
    ) {}

    /** GET /setup/flow - the flow page. */
    public function page(Request $request): Response
    {
        return Inertia::render('Setup/SetupFlow', [
            'flow' => $this->flow->describe($request->user()),
        ]);
    }

    /** GET /api/setup/flow - the flow state, polled by the page. */
    public function state(Request $request): JsonResponse
    {
        return response()->json($this->flow->describe($request->user()));
    }

    /** POST /api/setup/flow/lock - the operator agrees the geography and locks it. */
    public function lock(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        if (! $this->lock->available()) {
            return response()->json(['ok' => false, 'error' => __('The lock record is not set up on this box yet. Run the database update first.')], 409);
        }
        if (! $this->flow->hasGeography()) {
            return response()->json(['ok' => false, 'error' => __('There is no geography to lock yet. Load the map data first.')], 409);
        }

        $changed = $this->lock->lock($request->user(), $data['note'] ?? null, $this->flow->snapshot());

        return response()->json(['ok' => true, 'already_locked' => ! $changed, 'flow' => $this->flow->describe($request->user())]);
    }

    /**
     * POST /api/setup/flow/lift - an operator opens the geography again. This is the escape hatch:
     * it is never refused because of the lock state or a running generation.
     */
    public function lift(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        if (! $this->lock->available()) {
            return response()->json(['ok' => true, 'already_open' => true, 'flow' => $this->flow->describe($request->user())]);
        }

        $changed = $this->lock->lift($request->user(), $data['note'] ?? null);

        return response()->json(['ok' => true, 'already_open' => ! $changed, 'flow' => $this->flow->describe($request->user())]);
    }

    /**
     * POST /api/setup/flow/generate - start district generation. The flow asks for the lock first,
     * then hands the same request to the existing start control, which answers in its own shape.
     */
    public function generate(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_operator, 403);

        if (! $this->lock->isLocked()) {
            return response()->json(['ok' => false, 'error' => __('Lock the geography first. District generation starts from a locked geography.')], 409);
        }

        return app(JurisdictionController::class)->acceptMaps($request);
    }
}
