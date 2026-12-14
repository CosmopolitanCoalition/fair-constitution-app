<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdKit;
use App\Services\Household\Households;
use App\Services\Household\HouseholdSuccession;
use Illuminate\Http\Request;

/**
 * The household kit (W-0493): answers to proposals, the organization toolkit switch, and
 * succession triggers. A person who is not an active member of the household is refused. Every
 * answer is the whole household page state, the same as HouseholdController returns.
 */
class HouseholdKitController extends Controller
{
    public function __construct(private readonly Households $households, private readonly HouseholdKit $kit, private readonly HouseholdSuccession $succession) {}

    public function agree(Request $r, string $id, string $proposal)
    {
        return $this->done($r, $id, fn (string $me) => $this->kit->agree($me, $id, $proposal));
    }

    public function refuse(Request $r, string $id, string $proposal)
    {
        return $this->done($r, $id, fn (string $me) => $this->kit->refuse($me, $id, $proposal));
    }

    public function toolkit(Request $r, string $id)
    {
        $d = $r->validate(['on' => 'required|boolean']);

        return $this->done($r, $id, fn (string $me) => $this->kit->setToolkit($me, $id, (bool) $d['on']));
    }

    public function name(Request $r, string $id)
    {
        $d = $r->validate(['event' => 'required|string|in:'.implode(',', HouseholdSuccession::EVENTS), 'user_id' => 'required|uuid']);

        return $this->done($r, $id, fn (string $me) => $this->succession->name($me, $id, $d['event'], $d['user_id']));
    }

    public function drop(Request $r, string $id, string $trigger)
    {
        return $this->done($r, $id, fn (string $me) => $this->succession->drop($me, $id, $trigger));
    }

    public function record(Request $r, string $id, string $trigger)
    {
        $d = $r->validate(['note' => 'nullable|string|max:200']);

        return $this->done($r, $id, fn (string $me) => $this->succession->record($me, $id, $trigger, $d['note'] ?? null));
    }

    public function cancel(Request $r, string $id, string $trigger)
    {
        return $this->done($r, $id, fn (string $me) => $this->succession->cancel($me, $id, $trigger));
    }

    public function handOver(Request $r, string $id, string $trigger)
    {
        return $this->done($r, $id, fn (string $me) => $this->succession->handOver($me, $id, $trigger));
    }

    /** Refuses a person who is not an active member, runs the act, and answers with the page state or the sentence. */
    private function done(Request $r, string $id, \Closure $act)
    {
        $me = (string) $r->user()->id;
        abort_unless($this->households->membership($me, $id) !== null, 403);
        $problem = $act($me);

        // household-rules lane (W-0719): when the act asked the household to choose a rule first, the page gets the setting to ask about.
        $choose = \App\Services\Household\HouseholdRules::takeAsked($id);

        return $problem === null ? response()->json($this->households->view($me)) : response()->json(['message' => $problem, 'state' => $this->households->view($me)] + ($choose ? ['choose' => $choose] : []), 422);
    }
}
