<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantKeyset;
use App\Services\Assistant\SubkeyRelay;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lane subkeys (W-0530) - shares of a model key with the operator of a linked node, on the
 * Assistant keys page. The issuer shares a key with a node and tells that node again. The
 * operator of this node stops using a key that another node shares. Every answer is the page
 * state. No key and no key hint is ever in it.
 */
class NodeSubkeysController extends Controller
{
    public function __construct(private readonly AssistantKeyset $keyset, private readonly SubkeyRelay $relay) {}

    /** Shares a key of the node, of a household or of an organization with a linked node, with limits. */
    public function issue(Request $r)
    {
        $d = $r->validate([
            'credential_id' => 'required|uuid', 'as' => ['required', Rule::in(AssistantKeyset::ISSUERS)], 'issuer_id' => 'nullable|uuid',
            'link_id' => 'required|uuid', 'label' => 'required|string|max:80',
            'endpoint' => 'required|string|max:255', 'model' => 'required|string|max:120',
            'requests_per_day' => 'nullable|integer|min:1|max:1000000', 'requests_per_month' => 'nullable|integer|min:1|max:30000000',
            'tokens_per_day' => 'nullable|integer|min:1|max:2000000000', 'tokens_per_month' => 'nullable|integer|min:1|max:60000000000',
            'days' => 'nullable|integer|min:1|max:3650',
        ]);
        app(TwoFactor::class)->demand((string) $r->user()->id, $r->input('code'));
        $problem = $this->relay->issueToNode($r->user(), $d);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r), 201);
    }

    /** Tells the receiving node the present state of a share again. */
    public function tell(Request $r, string $id)
    {
        $problem = $this->relay->tellAgain((string) $r->user()->id, $id);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r));
    }

    /** The operator of this node accepts a key that another node offers. */
    public function accept(Request $r, string $id)
    {
        $problem = $this->relay->accept($r->user(), $id);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r));
    }

    /** The operator of this node stops using a key that another node shares. */
    public function release(Request $r, string $id)
    {
        $problem = $this->relay->release($r->user(), $id);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json($this->state($r));
    }

    /** @return array<string, mixed> the same page state as AssistantKeysController */
    private function state(Request $r): array
    {
        return $this->keyset->view($r->user()) + [
            'two_factor_on' => app(TwoFactor::class)->enabled((string) $r->user()->id),
            'node_keys' => $this->relay->view($r->user()),
        ];
    }
}
