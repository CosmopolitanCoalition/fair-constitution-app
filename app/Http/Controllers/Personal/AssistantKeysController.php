<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantKeyset;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The Assistant keys page (W-0518, W-0530): the order in which a person's assistant tries its
 * models, the keys shared with the person, and the keys the person shares with others.
 * Every answer is the page state. No key and no key hint is ever in it.
 */
class AssistantKeysController extends Controller
{
    public function __construct(private readonly AssistantKeyset $keyset) {}

    public function show(Request $r)
    {
        return Inertia::render('Personal/AssistantKeys', $this->state($r));
    }

    public function list(Request $r)
    {
        return response()->json($this->state($r));
    }

    /** Saves the order. A kind left out of the list is not used. */
    public function order(Request $r)
    {
        $d = $r->validate(['order' => 'present|array|max:3', 'order.*' => ['string', 'distinct', Rule::in(AssistantKeyset::KINDS)]]);
        $this->keyset->saveOrder((string) $r->user()->id, $d['order']);

        return response()->json($this->state($r));
    }

    /** Shares a key of the node, of a household or of an organization with one person, with limits. */
    public function issue(Request $r)
    {
        $d = $r->validate([
            'credential_id' => 'required|uuid', 'as' => ['required', Rule::in(AssistantKeyset::ISSUERS)], 'issuer_id' => 'nullable|uuid',
            'email' => 'required|string|email|max:255', 'label' => 'required|string|max:80',
            'endpoint' => 'required|string|max:255', 'model' => 'required|string|max:120',
            'requests_per_day' => 'nullable|integer|min:1|max:1000000', 'requests_per_month' => 'nullable|integer|min:1|max:30000000',
            'tokens_per_day' => 'nullable|integer|min:1|max:2000000000', 'tokens_per_month' => 'nullable|integer|min:1|max:60000000000',
            'days' => 'nullable|integer|min:1|max:3650',
        ]);
        app(TwoFactor::class)->demand((string) $r->user()->id, $r->input('code'));
        $problem = $this->keyset->issue($r->user(), $d);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r), 201);
    }

    public function revoke(Request $r, string $id)
    {
        abort_unless($this->keyset->revoke((string) $r->user()->id, $id), 404);

        return response()->json($this->state($r));
    }

    /** The use log of a subkey: counts a day and the last calls. Only the issuer and the manager of the key read it. */
    public function uses(Request $r, string $id)
    {
        $log = $this->keyset->uses((string) $r->user()->id, $id);
        abort_if($log === null, 404);

        return response()->json($log);
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        return $this->keyset->view($r->user()) + [
            'two_factor_on' => app(TwoFactor::class)->enabled((string) $r->user()->id),
            // Lane subkeys (W-0530): shares with linked nodes and shares from them.
            'node_keys' => app(\App\Services\Assistant\SubkeyRelay::class)->view($r->user()),
        ];
    }
}
