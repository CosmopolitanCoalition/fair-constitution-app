<?php

namespace App\Http\Controllers\Node;

use App\Http\Controllers\Controller;
use App\Services\Node\ResourceOffers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * W-0506, W-0507, W-0529 - the offers section of the Sharing page: what this node offers, what
 * a person uses from others, the community shares and the relationship chart. Any signed-in
 * person reads it. Each action is checked in the service: only the node owner offers, shares
 * out and answers, and only a person with an approved link asks.
 */
class ResourceOffersController extends Controller
{
    public function __construct(private readonly ResourceOffers $offers) {}

    public function index(Request $r): JsonResponse
    {
        return response()->json($this->offers->view($r->user()));
    }

    /** The node owner makes a new offer. */
    public function store(Request $r): JsonResponse
    {
        $data = $r->validate([
            'resource' => ['required', Rule::in(array_keys(ResourceOffers::RESOURCES))],
            'amount' => ['required', 'integer', 'min:1'],
            'audience_kind' => ['required', Rule::in(ResourceOffers::AUDIENCES)],
            'audience_id' => ['nullable', 'uuid'],
            'link_ids' => ['nullable', 'array', 'max:100'],
            'link_ids.*' => ['uuid'],
            'on' => ['required', 'boolean'],
            // W-0506: the hours of the offer on the clock of the box, and the speed limit of a relay offer.
            'hours_from' => ['nullable', 'integer', 'min:0', 'max:23'],
            'hours_to' => ['nullable', 'integer', 'min:0', 'max:23'],
            'rate_kbps' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->answer($r, $this->offers->offer($r->user(), $data['resource'], (int) $data['amount'], $data['audience_kind'],
            $data['audience_id'] ?? null, $data['link_ids'] ?? [], (bool) $data['on'], $this->terms($data)));
    }

    /** The node owner changes the amount of an offer, or switches it on or off. */
    public function change(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'on' => ['nullable', 'boolean'],
            'terms' => ['nullable', 'boolean'],
            'hours_from' => ['nullable', 'integer', 'min:0', 'max:23'],
            'hours_to' => ['nullable', 'integer', 'min:0', 'max:23'],
            'rate_kbps' => ['nullable', 'integer', 'min:1'],
        ]);

        $error = $this->offers->change($r->user(), $id,
            isset($data['amount']) ? (int) $data['amount'] : null, isset($data['on']) ? (bool) $data['on'] : null,
            ! empty($data['terms']) ? $this->terms($data) : null);
        // resource-offers lane (W-0506): an offer switched off is withdrawn from the linked nodes it was sent to.
        if ($error === null) {
            app(\App\Services\Node\ResourceOfferWire::class)->afterChange($id);
        }

        return $this->answer($r, $error);
    }

    /** The node owner sets the share of the community pool for one member. */
    public function allot(Request $r): JsonResponse
    {
        $data = $r->validate([
            'resource' => ['required', Rule::in(array_keys(ResourceOffers::RESOURCES))],
            'link_id' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:0'],
        ]);

        return $this->answer($r, $this->offers->allot($r->user(), $data['resource'], $data['link_id'], (int) $data['amount']));
    }

    /** A person asks for part of an offer through one of their links. */
    public function ask(Request $r, string $id): JsonResponse
    {
        $data = $r->validate([
            'link_id' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
        ]);

        return $this->answer($r, $this->offers->ask($r->user(), $id, $data['link_id'], (int) $data['amount']));
    }

    /** The node owner accepts or refuses a request. */
    public function decide(Request $r, string $id): JsonResponse
    {
        $data = $r->validate(['accept' => ['required', 'boolean']]);

        return $this->answer($r, $this->offers->decide($r->user(), $id, (bool) $data['accept']));
    }

    public function end(Request $r, string $id): JsonResponse
    {
        $error = $this->offers->end($r->user(), $id);
        // resource-offers lane (W-0506): a use made by a linked node ends on that node too.
        if ($error === null) {
            app(\App\Services\Node\ResourceOfferWire::class)->afterUseEnded($id);
        }

        return $this->answer($r, $error);
    }

    /** @return array{hours_from: ?int, hours_to: ?int, rate_kbps: ?int} */
    private function terms(array $data): array
    {
        $int = fn (string $k) => isset($data[$k]) ? (int) $data[$k] : null;

        return ['hours_from' => $int('hours_from'), 'hours_to' => $int('hours_to'), 'rate_kbps' => $int('rate_kbps')];
    }

    /** The fresh lists after a change, or the sentence that says why nothing changed. */
    private function answer(Request $r, ?string $error): JsonResponse
    {
        return $error !== null
            ? response()->json(['message' => $error], 422)
            : response()->json($this->offers->view($r->user()));
    }
}
