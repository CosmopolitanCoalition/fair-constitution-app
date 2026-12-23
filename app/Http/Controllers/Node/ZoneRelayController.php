<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\RelayPlan;
use App\Services\Node\ZoneData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * W-0497 and W-0499 - the "Names of this box" page. Any signed-in person reads the zone of this
 * node and the relays it serves or uses. Only the node operator saves addresses and service
 * switches, offers a relay, asks for one, and ends one. No private key is part of any answer.
 */
class ZoneRelayController extends Controller
{
    public function __construct(private readonly ZoneData $zone, private readonly RelayPlan $relays) {}

    public function page(Request $r)
    {
        return Inertia::render('Node/Zone', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** Saves the addresses of this box, the service switches, the child addresses and the relay settings. */
    public function save(Request $r): JsonResponse
    {
        abort_unless((bool) $r->user()->is_operator, 403);
        abort_unless($this->zone->ready(), 422, __('This box cannot store its names yet. Run the database update first.'));
        $d = $r->validate([
            'ipv4' => 'sometimes|nullable|string|max:45',
            'ipv6' => 'sometimes|nullable|string|max:45',
            'lan_ipv4' => 'sometimes|nullable|string|max:45',
            'ttl' => 'sometimes|nullable|integer|min:60|max:86400',
            'services' => 'sometimes|array|max:'.count(ZoneData::SERVICES),
            'services.*' => 'string|in:'.implode(',', ZoneData::SERVICES),
            'child_addresses' => 'sometimes|array|max:2000',
            'child_addresses.*' => 'nullable|string|max:45',
            'relay_host' => 'sometimes|nullable|string|max:300',
            'relay_port' => 'sometimes|nullable|integer|min:1|max:65535',
            'relay_network' => 'sometimes|nullable|string|max:18',
        ]);
        $userId = (string) $r->user()->id;
        $this->zone->save($userId, $d);
        if ($this->relays->ready() && array_intersect(array_keys($d), ['relay_host', 'relay_port', 'relay_network']) !== []) {
            $this->relays->saveSettings($userId, $d);
        }

        return response()->json($this->state($r));
    }

    /** The operator of this box offers to relay for a box it is linked with. */
    public function offer(Request $r): JsonResponse
    {
        $d = $r->validate(['link_id' => 'required|uuid']);

        return $this->answer($r, $this->relays->offer($r->user(), $d['link_id']));
    }

    /** The operator of this box asks a node it is linked with for a relay. */
    public function ask(Request $r): JsonResponse
    {
        $d = $r->validate(['link_id' => 'required|uuid']);

        return $this->answer($r, $this->relays->ask($r->user(), $d['link_id']));
    }

    public function end(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->relays->end($r->user(), $id));
    }

    /** The fresh page state after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->state($r));
    }

    private function state(Request $r): array
    {
        $canManage = (bool) $r->user()->is_operator;

        return $this->zone->state($canManage) + ['relay' => $this->relays->state($canManage)];
    }
}
