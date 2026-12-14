<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Household\HomeHousehold;
use App\Services\Household\Households;
use Illuminate\Http\Request;

/**
 * household-of-one lane (W-0491): after a person joins another household, they keep their
 * household of one or leave it. Each answer returns the household page state.
 */
class HouseholdHomeController extends Controller
{
    public function __construct(private readonly HomeHousehold $home, private readonly Households $households) {}

    public function keep(Request $r)
    {
        return $this->answer($r, $this->home->keep((string) $r->user()->id));
    }

    public function leave(Request $r)
    {
        return $this->answer($r, $this->home->leave((string) $r->user()->id));
    }

    private function answer(Request $r, ?string $problem)
    {
        $state = $this->households->view((string) $r->user()->id);

        return $problem === null ? response()->json($state) : response()->json(['message' => $problem, 'state' => $state], 422);
    }
}
