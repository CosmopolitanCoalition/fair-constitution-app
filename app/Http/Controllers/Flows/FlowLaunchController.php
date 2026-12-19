<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\FlowLaunch;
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
 * Reading is open to everyone, guests included: a guest sees each card with practice only.
 */
class FlowLaunchController extends Controller
{
    public function __construct(private readonly FlowLaunch $launch) {}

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
        ]);
    }
}
