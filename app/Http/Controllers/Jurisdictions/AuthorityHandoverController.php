<?php

namespace App\Http\Controllers\Jurisdictions;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Controller;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Support\DisplaySession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * authority-handover lane (W-0690): the handover page of one place.
 *
 * GET  /jurisdictions/{slug}/handover  Public. Which node holds the place, whether it is moving,
 *      the recent requests for it in both directions with their votes and reasons, and what the
 *      viewer may do. Reading needs nothing; a role gates each action.
 * POST /jurisdictions/{slug}/handover/ask       The operator asks a linked node for this place.
 * POST /handovers/{id}/vote                     A serving member opens the chamber vote (F-LEG-049).
 * POST /handovers/{id}/board                    An operator of the board decides (F-LEG-050).
 * POST /handovers/{id}/complete                 The operator sends the waiting step again.
 * POST /handovers/{id}/undo                     The operator undoes a handover not yet confirmed.
 */
class AuthorityHandoverController extends Controller
{
    public function show(Request $request, string $slug, AuthorityHandovers $handovers): Response
    {
        $place = $this->placeBySlug($slug);

        return Inertia::render('Jurisdictions/Handover', [
            'view' => $handovers->placeView($place, $request->user(), DisplaySession::operator($request)),
        ]);
    }

    public function ask(Request $request, string $slug, AuthorityHandovers $handovers): RedirectResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request), 403);
        $place = $this->placeBySlug($slug);
        $data = $request->validate(['peer_id' => 'required|uuid', 'reasons' => 'required|string|max:1000']);

        [$refusal] = $handovers->ask($request->user(), (string) $place->id, (string) $data['peer_id'], (string) $data['reasons']);

        return $refusal !== null
            ? back()->withErrors(['handover' => $refusal])
            : back()->with('status', __('The request is sent. The other node decides by vote.'));
    }

    public function vote(Request $request, string $id, AuthorityHandovers $handovers, ConstitutionalEngine $engine): RedirectResponse
    {
        DisplaySession::refuseGuestWrite($request);
        $row = $handovers->holderRow($id);
        abort_if($row === null, 404);
        $legislature = $handovers->seatedLegislature((string) $row->jurisdiction_id);
        if ($legislature === null) {
            return back()->withErrors(['handover' => __('This place has no seated legislature. The operator board decides.')]);
        }

        return $this->file($engine, $request, 'F-LEG-049', ['legislature_id' => (string) $legislature->id, 'handover_id' => (string) $row->id],
            __('The vote is open in the chamber. It passes with a supermajority of all serving members in each chamber.'));
    }

    public function board(Request $request, string $id, AuthorityHandovers $handovers, ConstitutionalEngine $engine): RedirectResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request), 403);
        $row = $handovers->holderRow($id);
        abort_if($row === null, 404);
        $data = $request->validate(['decision' => 'required|in:yes,no']);

        return $this->file($engine, $request, 'F-LEG-050',
            ['jurisdiction_id' => (string) $row->jurisdiction_id, 'handover_id' => (string) $row->id, 'decision' => (string) $data['decision']],
            __('Your decision is recorded.'));
    }

    public function complete(Request $request, string $id, AuthorityHandovers $handovers): RedirectResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request), 403);
        $refusal = $handovers->complete($request->user(), $id);

        return $refusal !== null ? back()->withErrors(['handover' => $refusal]) : back()->with('status', __('The waiting step was sent again.'));
    }

    public function undo(Request $request, string $id, AuthorityHandovers $handovers): RedirectResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless(DisplaySession::operator($request), 403);
        $refusal = $handovers->undo($request->user(), $id);

        return $refusal !== null ? back()->withErrors(['handover' => $refusal]) : back()->with('status', __('The handover is undone. Nothing moved.'));
    }

    private function file(ConstitutionalEngine $engine, Request $request, string $form, array $payload, string $done): RedirectResponse
    {
        try {
            $engine->file($form, $request->user(), $payload);
        } catch (ConstitutionalViolation $violation) {
            return back()->withErrors(['handover' => $violation->getMessage()]);
        }

        return back()->with('status', $done);
    }

    private function placeBySlug(string $slug): object
    {
        $place = DB::table('jurisdictions')->where('slug', $slug)->whereNull('deleted_at')->first(['id', 'name', 'slug', 'parent_id', 'authoritative_server_id']);
        abort_if($place === null, 404);

        return $place;
    }
}
