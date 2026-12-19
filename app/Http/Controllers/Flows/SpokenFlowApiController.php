<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\Spoken\SpokenFlows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane F29-W1: the guided flows by voice. The room voice loop posts the words a person said and
 * the closed token of the turn before; the answer holds the words to say and the next token.
 *
 *   POST /api/v1/assistant/flows   { message, carry? }   (key scope assistant:voice)
 *
 * The person is the owner of the key, as on /assistant/voice. The run is the same run the flow
 * page shows (flow_runs), so a person may go on there.
 *
 * NOTHING SAID HERE IS KEPT. This controller writes no conversation record, no presence and no
 * log line of the words: a spoken answer may be a ballot's order. What a flow keeps, it keeps
 * through its own owners (FlowRuns, FlowActs), by the same rules as the page.
 *
 * mode 'pass' answers words that are not for a flow: the loop sends them to the assistant.
 */
class SpokenFlowApiController extends Controller
{
    public function turn(Request $request, SpokenFlows $flows): JsonResponse
    {
        $data = $request->validate([
            'message' => 'required|string|max:1000',
            'carry' => 'nullable|string|max:24000',
        ]);

        return response()->json($flows->turn($request->user(), $data['message'], $data['carry'] ?? null))
            ->header('Cache-Control', 'no-store');
    }
}
