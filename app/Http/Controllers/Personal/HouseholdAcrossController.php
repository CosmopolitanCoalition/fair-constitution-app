<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdAcross;
use App\Services\Household\Households;
use Illuminate\Http\Request;

/**
 * Household rules across two boxes (W-0618), on the household page: the proposals of households on
 * other nodes that wait for this person, the members of this person's households who live on other
 * nodes, and adding such a member from an approved household link. Every answer is the whole state.
 */
class HouseholdAcrossController extends Controller
{
    public function __construct(private readonly HouseholdAcross $across, private readonly Households $households) {}

    public function show(Request $r)
    {
        return response()->json($this->across->view($r->user()));
    }

    public function admit(Request $r, string $id)
    {
        $d = $r->validate(['link_id' => 'required|uuid', 'role' => 'required|string|in:'.implode(',', HouseholdAcross::ROLES)]);
        abort_unless($this->households->membership((string) $r->user()->id, $id) !== null, 403);

        return $this->done($r, $this->across->admit($r->user(), $id, $d['link_id'], $d['role']));
    }

    public function answer(Request $r, string $vote)
    {
        $d = $r->validate(['agree' => 'required|boolean']);

        return $this->done($r, $this->across->answer($r->user(), $vote, (bool) $d['agree']));
    }

    private function done(Request $r, ?string $problem)
    {
        $state = $this->across->view($r->user());

        return $problem === null ? response()->json($state) : response()->json(['message' => $problem, 'state' => $state], 422);
    }
}
