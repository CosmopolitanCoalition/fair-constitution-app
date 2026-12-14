<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\Brain\BrainRoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane brain-voices (W-0732, W-0744) - the page Assistant voices. A person sets, for each brain of
 * their assistant, the voice it speaks with, a name to call it by, whether it is a paid connection,
 * and for the local model how often it is kept loaded. Every row is the person's own.
 */
class BrainVoicesController extends Controller
{
    public function page(Request $r, BrainRoster $roster): Response
    {
        return Inertia::render('Personal/BrainVoices', $roster->view((string) $r->user()->id));
    }

    public function data(Request $r, BrainRoster $roster): JsonResponse
    {
        return response()->json($roster->view((string) $r->user()->id));
    }

    public function save(Request $r, BrainRoster $roster): JsonResponse
    {
        $d = $r->validate([
            'brain' => 'required|string|max:80',
            'voice' => 'nullable|string|max:120',
            'spoken_name' => 'nullable|string|max:60',
            'paid' => 'sometimes|boolean',
            'keep_seconds' => 'nullable|integer|min:1|max:86400',
        ]);
        $uid = (string) $r->user()->id;
        $problem = $roster->save($uid, $d['brain'], [
            'voice' => $d['voice'] ?? null, 'spoken_name' => $d['spoken_name'] ?? null,
            'paid' => (bool) ($d['paid'] ?? false), 'keep_seconds' => isset($d['keep_seconds']) ? (int) $d['keep_seconds'] : null,
        ]);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json($roster->view($uid));
    }
}
