<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\ResourceOfferWire;
use App\Services\Node\ResourceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-0506 - offers between linked nodes and the resource settings, on the Sharing page. Any
 * signed-in person reads. Each action is checked in the service: only the node owner sends an
 * offer, changes the settings and gives roles; only the person who asked for the link answers
 * an offer from another node.
 */
class ResourceOfferWireController extends Controller
{
    public function __construct(private readonly ResourceOfferWire $wire, private readonly ResourceSettings $settings) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->data($r));
    }

    /** The owner sends one offer to a member node. */
    public function send(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['link_id' => ['required', 'uuid']]);

        return $this->answer($r, $this->wire->send($r->user(), $id, $data['link_id']));
    }

    /** A person takes part of an offer from another node. Zero declines it. */
    public function reply(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['take' => ['required', 'integer', 'min:0']]);

        return $this->answer($r, $this->wire->answer($r->user(), $id, (int) $data['take']));
    }

    /** Either side ends an offer that crossed between nodes. */
    public function end(Request $r, string $id): JsonResponse
    {
        return $this->answer($r, $this->wire->end($r->user(), $id));
    }

    /** The owner saves the community targets and the own limits. An empty value clears one. */
    public function settings(Request $r): JsonResponse
    {
        $data = $r->validate([
            'replication_target' => ['nullable', 'integer', 'min:1', 'max:50'],
            'member_quota' => ['nullable', 'integer', 'min:1'],
            'member_minimum' => ['nullable', 'integer', 'min:1'],
            'own_disk_limit' => ['nullable', 'integer', 'min:0'],
            'own_memory_limit' => ['nullable', 'integer', 'min:0'],
        ]);
        $values = [];
        foreach (['replication_target', 'member_quota', 'member_minimum', 'own_disk_limit', 'own_memory_limit'] as $key) {
            if ($r->exists($key)) {
                $values[$key] = isset($data[$key]) ? (int) $data[$key] : null;
            }
        }

        return $this->answer($r, $this->settings->save($r->user(), $values));
    }

    /** The owner sets the roles of one member node. */
    public function roles(Request $r): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'roles' => ['present', 'array', 'max:3'],
            'roles.*' => ['string'],
        ]);

        return $this->answer($r, $this->settings->setRoles($r->user(), $data['link_id'], $data['roles']));
    }

    private function data(Request $r): array
    {
        return ['wire' => $this->wire->view($r->user()), 'settings' => $this->settings->view($r->user())];
    }

    /** The fresh lists after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->data($r));
    }
}
