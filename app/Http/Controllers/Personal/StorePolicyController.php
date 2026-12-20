<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\StorePolicy;
use App\Services\Node\NodeKits;
use App\Support\DisplaySession;
use Illuminate\Http\Request;

/**
 * W-0522 - the policy of a shared datastore, set on the assistant tools page.
 * The head of a household sets it for the household's stores. An officer of an organization
 * sets it for the organization's stores. A serving representative sets it for the community's record (W-0522). Everyone else reads the page and changes nothing here.
 */
class StorePolicyController extends Controller
{
    public function __construct(private readonly StorePolicy $policy, private readonly NodeKits $kits) {}

    public function save(Request $r)
    {
        // A guest on a shared display changes nothing.
        DisplaySession::refuseGuestWrite($r);
        $d = $r->validate([
            'owner_kind' => 'required|string|in:household,organization,community',
            'owner_id' => 'required|uuid',
            'store' => 'required|string|max:64',
            'audience' => 'required|string|in:members,officers,nobody',
            'after' => 'required|string|in:drop,read_only,sealed',
            'released' => 'sometimes|boolean',
        ]);
        abort_unless($this->kits->on($d['owner_kind']), 404);
        $uid = (string) $r->user()->id;
        // The policy class checks that this person is the head or an officer of that owner.
        $problem = $this->policy->set($uid, $d['owner_kind'], (string) $d['owner_id'], $d['store'], $d['audience'], $d['after'], (bool) ($d['released'] ?? false));
        abort_if($problem !== null, 422, (string) $problem);

        return [
            'store_policies' => $this->policy->view($uid, array_values(array_filter(StorePolicy::OWNER_KINDS, fn ($kind) => $this->kits->on($kind)))),
            'refusals' => app(AssistantAccess::class)->refusals($uid),
        ];
    }
}
