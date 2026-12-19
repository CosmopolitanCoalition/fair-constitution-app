<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\Find\FlowFind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane GF13: find a guide from free text (Find\FlowFind has the scoring rule).
 *
 *   GET /api/flows/find?q=<words>&places[]=<launch place>
 *
 * q: the words the person typed, in the language of the page. places: the launch places of the
 * page the person is on (the FlowLaunchCards it draws); a guide placed there ranks higher.
 * Reading is open to everyone, guests included. The answer is the flow files' own data: no run,
 * answer or progress row of any person.
 */
class FlowFindController extends Controller
{
    public function __construct(private readonly FlowFind $find) {}

    public function __invoke(Request $request): JsonResponse
    {
        $d = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'places' => ['sometimes', 'array', 'max:20'],
            'places.*' => ['string', 'max:80', 'regex:/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)*$/'],
        ]);

        return response()->json(['guides' => $this->find->find((string) ($d['q'] ?? ''), $request->user(), array_values($d['places'] ?? []))]);
    }
}
