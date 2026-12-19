<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenLexicon;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane F29-W1: the guided flows by voice. The room voice loop posts the words a person said and
 * the closed token of the turn before; the answer holds the words to say and the next token.
 *
 *   POST /api/v1/assistant/flows   { message, carry? }   (key scope assistant:voice)
 *   GET  /api/v1/assistant/flows   the guides a person may start by voice and the names each one
 *                                  answers to. The loop reads it to route the loose words ("how
 *                                  do I pair a screen") here only when they name a guide. Lane
 *                                  F29-W4: "words" holds the spoken words of the person's language
 *                                  (SpokenLexicon), the one source the loop routes by.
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
    public function index(Request $request, SpokenFlows $flows, SpokenWords $words): JsonResponse
    {
        $before = (string) app()->getLocale();
        app()->setLocale(SpokenLexicon::localeOf($request->user()));
        try {
            $out = [];
            foreach ($flows->spokenFlows() as $id => $def) {
                $out[] = ['id' => (string) $id, 'title' => $words->t($def, $def['title'] ?? null), 'modes' => array_values((array) ($def['modes'] ?? ['real'])),
                    'names' => SpokenIntents::names((string) $id, $def, $words)];
            }
            $lexicon = SpokenLexicon::current()->served();
        } finally {
            app()->setLocale($before);
        }

        return response()->json(['flows' => $out, 'words' => $lexicon])->header('Cache-Control', 'no-store');
    }

    public function turn(Request $request, SpokenFlows $flows): JsonResponse
    {
        $data = $request->validate([
            'message' => 'required|string|max:1000',
            'carry' => 'nullable|string|max:24000',
        ]);

        return response()->json($flows->turn($request->user(), $data['message'], $data['carry'] ?? null, (string) $request->attributes->get('api_key_id', '')))
            ->header('Cache-Control', 'no-store');
    }
}
