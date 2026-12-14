<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Credentials\CredentialAccess;
use App\Services\Credentials\OrgCredentialGrants;
use Illuminate\Http\Request;

/**
 * household-rules lane (W-0720): on the organization page, the agent and the members who hold the
 * credentials task grant and withdraw the use of the organization's credentials. Every answer is
 * the section's state. A person who may not grant reads an empty section.
 */
class OrgCredentialGrantsController extends Controller
{
    public function __construct(private readonly OrgCredentialGrants $grants) {}

    public function index(Request $r, string $organization)
    {
        return response()->json($this->grants->view($r->user(), $organization));
    }

    public function store(Request $r, string $organization)
    {
        $d = $r->validate(['credential_id' => 'required|uuid', 'member_id' => 'required|uuid', 'days' => 'required|integer|min:1|max:'.OrgCredentialGrants::MAX_DAYS,
            'uses' => 'nullable|array|max:'.count(CredentialAccess::USES), 'uses.*' => 'string|in:'.implode(',', CredentialAccess::USES)]);

        return $this->done($r, $organization, $this->grants->grant($r->user(), $organization, $d['credential_id'], $d['member_id'], array_values($d['uses'] ?? []), (int) $d['days']));
    }

    public function destroy(Request $r, string $organization, string $grant)
    {
        return $this->done($r, $organization, $this->grants->withdraw($r->user(), $organization, $grant));
    }

    private function done(Request $r, string $organization, ?string $problem)
    {
        $state = $this->grants->view($r->user(), $organization);

        return $problem === null ? response()->json($state) : response()->json(['message' => $problem, 'state' => $state], 422);
    }
}
