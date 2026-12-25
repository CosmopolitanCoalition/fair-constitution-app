<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\BoxFirewall;
use App\Services\Node\ExposedServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1112 - the page "What is open": the services of this box that listen, who may reach each one and why,
 * what the firewall helper really sees, and the switch that closes the box. Any signed-in person reads the
 * list. What the helper saw on this box, and every act, are for the node operator.
 */
class ExposedController extends Controller
{
    public function __construct(private readonly BoxFirewall $firewall) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Node/Exposed', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** close, keep or open (back to watching). */
    public function firewall(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['action' => 'required|string|in:close,keep,open']);
        $said = $this->firewall->{$d['action']}((string) $r->user()->id);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    public function reach(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['service' => 'required|string|max:40', 'reach' => 'required|string|in:'.implode(',', ExposedServices::REACHES)]);
        $said = $this->firewall->reach((string) $r->user()->id, $d['service'], $d['reach']);
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    private function state(Request $r): array
    {
        if ((bool) $r->user()->is_operator) {
            return $this->firewall->state() + ['can_manage' => true];
        }

        // The list of a new box is public knowledge. What this box really does is for its owner.
        return ExposedServices::compare([], null) + ['can_manage' => false, 'ready' => true, 'helper' => null, 'phase' => null, 'asked' => false, 'left' => null, 'kept' => false, 'said' => '', 'seen_at' => null];
    }
}
