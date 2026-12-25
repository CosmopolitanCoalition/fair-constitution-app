<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\PrivateNetwork\EntryNode;
use App\Services\PrivateNetwork\PrivateNetwork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-1112 - the page "Private network": which box is the meeting point, which boxes are on the network, and the
 * switches of the owner. Any signed-in person reads whether this box is on the network. The rest is for the
 * node operator.
 */
class PrivateNetworkController extends Controller
{
    public function __construct(private readonly PrivateNetwork $network) {}

    public function page(Request $r): Response
    {
        return Inertia::render('Node/PrivateNetwork', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    public function act(Request $r, EntryNode $entry): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        $d = $r->validate(['act' => 'required|string|in:serve,stop,join,leave,move,by_itself,enter,enter_stop,carry,carry_box', 'host' => 'nullable|string|max:253', 'node' => 'nullable|uuid', 'on' => 'nullable|boolean']);
        $me = (string) $r->user()->id;
        $said = match ($d['act']) {
            'serve' => $this->network->serve($me, $d['host'] ?? null),
            'stop' => $this->network->stopServing($me),
            'join' => $this->network->join($me, $d['node'] ?? null),
            'leave' => $this->network->leave($me),
            'move' => $this->network->move($me, $d['node'] ?? null),
            'by_itself' => $this->network->byItself($me, (bool) ($d['on'] ?? false)),
            'enter' => $entry->enter($me, (string) ($d['node'] ?? '')),
            'enter_stop' => $entry->stopEntering($me),
            'carry' => $entry->carry($me, (bool) ($d['on'] ?? false)),
            'carry_box' => $entry->allow($me, (string) ($d['node'] ?? ''), (bool) ($d['on'] ?? false)),
        };
        abort_if($said !== null, 422, (string) $said);

        return response()->json($this->state($r));
    }

    private function state(Request $r): array
    {
        $s = $this->network->state();
        if ((bool) $r->user()->is_operator) {
            return $s + ['can_manage' => true];
        }

        // The names of the other boxes and the settings are for the owner of the box.
        return ['can_manage' => false, 'ready' => $s['ready'], 'role' => $s['role'], 'client' => $s['client'] ?? 'none', 'offers' => [], 'members' => [], 'line' => [], 'paths' => [], 'entry' => null];
    }
}
