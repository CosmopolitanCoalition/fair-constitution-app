<?php

namespace App\Http\Controllers\Federation;

use App\Http\Controllers\Controller;
use App\Services\Flows\FlowSpeech;
use App\Services\Satellite\HomeSpeech;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Another box of the same person asks this one to speak a line (HomeSpeech). Reached only under federation.signed. */
class HomeSpeechController extends Controller
{
    public function __invoke(Request $request, HomeSpeech $speech): JsonResponse
    {
        $d = $request->validate(['text' => ['required', 'string', 'max:2000'], 'lang' => ['nullable', 'string', 'max:16']]);
        $peer = $request->attributes->get('peer');
        $wav = $peer === null ? null : $speech->serve((string) $peer->server_id, $d['text'], $d['lang'] ?? null);

        return $wav === null ? response()->json(['state' => 'not_served'], 404) : response()->json(['wav' => base64_encode($wav)]);
    }
}
