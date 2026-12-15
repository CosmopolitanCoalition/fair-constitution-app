<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Satellite\CatchUp;
use App\Services\Satellite\NodeKind;
use App\Services\Satellite\OwnBox;
use App\Services\Satellite\VoiceRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Lane satellite-node (W-0722, W-0723, W-0726): the page of the kind of this node.
 *
 * Anyone signed in reads it: the kind of this node, what a satellite runs and what it gets from
 * the main node, the person's own nodes with their kinds, the join step, the catch-up and the
 * voice setting. The node owner changes the kind and the voice setting. A person asks their own
 * main node to take this box as their own box.
 */
class SatelliteController extends Controller
{
    public function __construct(
        private readonly NodeKind $kind,
        private readonly OwnBox $ownBox,
        private readonly CatchUp $catchUp,
    ) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Node/Kind', ['state' => $this->view($r)]);
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->view($r));
    }

    /** The node owner sets the kind of this node. */
    public function setKind(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403, 'Only the owner of this node can change its kind.');
        $d = $r->validate(['kind' => ['required', 'string', 'in:full,satellite']]);
        try {
            $this->kind->set($d['kind'], (string) $r->user()->id);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['state' => $this->view($r)]);
    }

    /** The person asks their main node to take this box as their own box. */
    public function join(Request $r): JsonResponse
    {
        $d = $r->validate(['peer' => ['required', 'uuid']]);
        $problem = $this->ownBox->ask($r->user(), $d['peer']);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json(['state' => $this->view($r)]);
    }

    /** The node owner sets where this box turns speech into text. */
    public function voice(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403, 'Only the owner of this node can change this.');
        $d = $r->validate(['choice' => ['required', 'string', 'in:auto,here,main']]);
        try {
            VoiceRelay::save($d['choice']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['state' => $this->view($r)]);
    }

    /** @return array<string, mixed> */
    private function view(Request $r): array
    {
        $user = $r->user();
        $pending = $this->ownBox->pendingRequest($user);
        $main = $this->ownBox->mainLink($user);

        return [
            'node' => $this->kind->summary(),
            'can_change' => (bool) $user->is_operator,
            'ready' => OwnBox::ready(),
            'nodes' => $this->ownBox->nodes($user),
            'main' => $main === null ? null : ['link_id' => (string) $main->id, 'name' => (string) ($main->peer_name ?: $main->peer_server_id),
                'household' => $main->household_label !== null ? (string) $main->household_label : null],
            'pending' => $pending === null ? null : ['id' => (string) $pending->id, 'node' => (string) ($pending->peer_name ?? ''), 'at' => (string) $pending->created_at],
            'choices' => $main === null ? $this->ownBox->mainChoices() : [],
            'email' => (string) $user->email,
            'catch_up' => $this->catchUp->status($user),
            'voice' => VoiceRelay::view(),
        ];
    }
}
