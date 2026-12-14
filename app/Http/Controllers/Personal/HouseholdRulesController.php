<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HouseholdRules;
use App\Services\Household\Households;
use Illuminate\Http\Request;

/**
 * household-rules lane (W-0719): the household chooses one person or two people for each setting,
 * sets how long a request for a second person stays open, and asks a second adult to let them act
 * on a setting that another page checks (credentials, the site, spending handles). A second adult
 * confirms a request with the household kit's agree route. Every answer is the whole household
 * page state, the same as HouseholdController returns.
 */
class HouseholdRulesController extends Controller
{
    public function __construct(private readonly Households $households, private readonly HouseholdRules $rules) {}

    /** The simple path sends every setting with one rule. The detailed path sends one setting. */
    public function save(Request $r, string $id)
    {
        $d = $r->validate(['rules' => 'required|array|min:1|max:'.count(HouseholdRules::SETTINGS),
            'rules.*' => 'required|string|in:'.implode(',', HouseholdRules::CHOICES)]);

        return $this->done($r, $id, fn (string $me) => $this->rules->setRules($me, $id, array_map('strval', $d['rules'])));
    }

    public function days(Request $r, string $id)
    {
        $d = $r->validate(['days' => 'required|integer|min:1|max:'.HouseholdRules::MAX_REQUEST_DAYS]);

        return $this->done($r, $id, fn (string $me) => $this->rules->setRequestDays($me, $id, (int) $d['days']));
    }

    public function ask(Request $r, string $id)
    {
        $d = $r->validate(['setting' => 'required|string|in:'.implode(',', HouseholdRules::GO_AHEAD_SETTINGS)]);

        return $this->done($r, $id, fn (string $me) => $this->rules->askGoAhead($me, $id, $d['setting']));
    }

    /** Refuses a person who is not an active member, runs the act, and answers with the page state or the sentence. */
    private function done(Request $r, string $id, \Closure $act)
    {
        $me = (string) $r->user()->id;
        abort_unless($this->households->membership($me, $id) !== null, 403);
        $problem = $act($me);
        $choose = HouseholdRules::takeAsked($id);

        return $problem === null ? response()->json($this->households->view($me))
            : response()->json(['message' => $problem, 'state' => $this->households->view($me)] + ($choose ? ['choose' => $choose] : []), 422);
    }
}
