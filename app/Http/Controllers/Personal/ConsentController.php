<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Consent\ConsentLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0503 - the page "What I share and what is shared with me". Any signed-in person reads their
 * own lists. Each action is checked in the ledger: only the owner of the data shares it, only
 * the giver changes or withdraws it, and only the receiver gives it back.
 */
class ConsentController extends Controller
{
    public function __construct(private readonly ConsentLedger $ledger) {}

    public function page(Request $r): Response
    {
        // Work row W-0579: the links of this box to other boxes are the second part of the one sharing page (was /node/sharing).
        if ($r->query('part') === 'links') {
            return Inertia::render('Personal/Consent', ['part' => 'links'] + app(\App\Http\Controllers\Node\NodeController::class)->linksProps());
        }

        return Inertia::render('Personal/Consent', ['part' => 'data', 'consent' => $this->ledger->view($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->ledger->view($r->user()));
    }

    /** Shares one thing with the other side of a link. */
    public function store(Request $r): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'what_type' => ['required', Rule::in(['store', 'kind'])],
            'what_id' => ['required', 'string', 'max:40'],
            'verbs' => ['required', 'array', 'min:1', 'max:'.count(ConsentLedger::VERBS)],
            'verbs.*' => ['string', Rule::in(ConsentLedger::VERBS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            // W-0503: how much the grant allows. None means no limit.
            'amount' => ['nullable', 'integer', 'min:0'],
        ]);

        return $this->answer($r, $this->ledger->grant($r->user(), $data['link_id'], $data['what_type'], $data['what_id'], $data['verbs'],
            isset($data['days']) ? (int) $data['days'] : null, isset($data['amount']) ? (int) $data['amount'] : null));
    }

    /** Changes what the other side may do, and until when. */
    public function update(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'verbs' => ['required', 'array', 'min:1', 'max:'.count(ConsentLedger::VERBS)],
            'verbs.*' => ['string', Rule::in(ConsentLedger::VERBS)],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'amount' => ['nullable', 'integer', 'min:0'],
        ]);
        // An amount that is not sent keeps the amount of the grant.
        $amount = $r->has('amount') ? (isset($data['amount']) ? (int) $data['amount'] : null) : false;

        return $this->answer($r, $this->ledger->change($r->user(), $id, $data['verbs'], isset($data['days']) ? (int) $data['days'] : null, $amount));
    }

    public function withdraw(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->ledger->withdraw($r->user(), $id));
    }

    public function release(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->ledger->release($r->user(), $id));
    }

    /** Every signed step of one grant. Only the two sides of the grant read it. */
    public function history(Request $r, string $id): JsonResponse
    {
        $steps = $this->ledger->history($r->user(), $id);

        return $steps === null ? response()->json(['message' => __('This is not yours to see.')], 404) : response()->json(['steps' => $steps]);
    }

    /** The fresh lists after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->ledger->view($r->user()));
    }
}
