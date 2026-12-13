<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Personal\ChangeFeed;
use Illuminate\Http\Request;

/** The read side of a person's change feed (W-0590). A signed-in screen asks what changed since a number. */
class ChangeFeedController extends Controller
{
    /** The rows of the signed-in person after "since", at most ChangeFeed::PAGE. With no "since" the answer gives the newest number only. */
    public function since(Request $r, ChangeFeed $feed)
    {
        $d = $r->validate(['since' => 'nullable|integer|min:0', 'kinds' => 'nullable|string|max:60']);
        $kinds = array_values(array_filter(array_map('trim', explode(',', (string) ($d['kinds'] ?? '')))));
        $since = isset($d['since']) ? (int) $d['since'] : null;

        return response()->json($feed->since((string) $r->user()->id, $since, $kinds))->header('Cache-Control', 'no-store');
    }
}
