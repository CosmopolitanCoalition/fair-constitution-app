<?php

namespace App\Http\Controllers\Economy;

use App\Http\Controllers\Controller;
use App\Services\Consent\ConsentLedger;
use App\Services\Economy\Mesh\SharedAccounts;
use App\Services\Economy\Mesh\SharedLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane shared-economy (W-0704): the page where a person pays an account on a linked node and
 * sees their own payments between nodes. Every signed-in person reads their own page. Each act is
 * checked in the services: a person pays from their own wallet only, and only the owner of this
 * node gives a place treasury an address or switches the economy on with a linked node.
 */
class LinkedEconomyController extends Controller
{
    public function __construct(
        private readonly SharedLedger $ledger,
        private readonly SharedAccounts $addresses,
        private readonly ConsentLedger $consent,
    ) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Economy/Linked', ['state' => $this->ledger->view($r->user())]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->ledger->view($r->user()));
    }

    /** The address of my wallet, or with a place the address of that place's treasury. */
    public function openAddress(Request $r): JsonResponse
    {
        $data = $r->validate(['place' => ['nullable', 'string', 'max:190']]);
        [$problem] = ($data['place'] ?? null) !== null && $data['place'] !== ''
            ? $this->addresses->openForPlace($r->user(), (string) $data['place'])
            : $this->addresses->openForPerson($r->user());

        return $this->answer($r, $problem);
    }

    public function closeAddress(Request $r, string $handle): JsonResponse
    {
        return $this->answer($r, $this->addresses->close($r->user(), strtolower($handle)));
    }

    public function pay(Request $r): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'to' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'string', 'max:24'],
        ]);
        [$problem] = $this->ledger->pay($r->user(), $data['link_id'], $data['to'], $data['amount']);

        return $this->answer($r, $problem);
    }

    /** The balance now of both accounts of one of my entries: mine here, and the other one as its node reports it. */
    public function bothSides(Request $r, string $entry): JsonResponse
    {
        [$problem, $sides] = $this->ledger->bothSides($r->user(), $entry);

        return $problem !== null ? response()->json(['message' => $problem], 422) : response()->json($sides);
    }

    /** The owner of this node switches the economy on with the node at the other end of a link. */
    public function share(Request $r): JsonResponse
    {
        $data = $r->validate(['link_id' => ['required', 'uuid']]);
        if (! ($r->user()->is_operator ?? false)) {
            return $this->answer($r, __('Only the owner of this box can switch the economy on with another box.'));
        }

        return $this->answer($r, $this->consent->grant($r->user(), $data['link_id'], 'kind', SharedLedger::SCOPE, ['sync'], null));
    }

    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->ledger->view($r->user()));
    }
}
