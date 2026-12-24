<?php

namespace App\Http\Controllers\Followers;

use App\Http\Controllers\Controller;
use App\Services\Followers\FollowerCounts;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lane follower-counts: "Our reach" of an organization and "My reach" of a person.
 *
 * Without an organization in the address the owner is the signed-in person. The members of an organization
 * read its numbers. An officer reads a number now, says what an account counts, lets a site show a number,
 * and follows a public name.
 */
class FollowerCountsController extends Controller
{
    public function __construct(private readonly FollowerCounts $counts, private readonly OrgAccounts $accounts) {}

    public function index(Request $r): JsonResponse
    {
        $organization = self::organization($r);
        abort_if($organization !== null && ! $this->accounts->maySee($r->user(), $organization), 403, __('Members of the organization see its accounts.'));

        return $this->answer($r, $organization);
    }

    /** Read one number now. A number that was read today is not read again. */
    public function read(Request $r): JsonResponse
    {
        $source = $this->source($r);
        abort_if($source->status === 'ok' && substr((string) $source->read_on, 0, 10) === now()->utc()->toDateString(), 422, __('This number was read today. The next read is tomorrow.'));

        return $this->answer($r, self::organization($r), ['read' => $this->counts->read($source, $r->user())]);
    }

    public function update(Request $r): JsonResponse
    {
        $d = $r->validate(['target' => 'sometimes|nullable|string|max:200', 'on_site' => 'sometimes|boolean']);
        $wrong = $this->counts->change($this->source($r), array_key_exists('target', $d) ? (string) $d['target'] : null, $d['on_site'] ?? null);
        abort_if($wrong !== null, 422, (string) $wrong);
        // A new answer to "what does it count" is read at once, so the person sees the number or the reason.
        $source = $this->source($r);
        $new = ! empty($d['target']) && $source->tried_on === null;

        return $this->answer($r, self::organization($r), $new ? ['read' => $this->counts->read($source, $r->user())] : []);
    }

    /** An organization follows a public name of a service. */
    public function store(Request $r, string $organization): JsonResponse
    {
        $this->officer($r, $organization);
        $d = $r->validate(['service' => 'required|string|max:24', 'name' => 'required|string|max:300']);
        $out = $this->counts->follow($organization, $d['service'], $d['name']);
        abort_unless($out['ok'], 422, $out['message'] ?? '');

        return $this->answer($r, $organization);
    }

    public function destroy(Request $r): JsonResponse
    {
        abort_unless($this->counts->stopFollowing($this->source($r)), 422, __('This is a connected account. Remove it in the list of accounts.'));

        return $this->answer($r, self::organization($r));
    }

    private function officer(Request $r, string $organization): void
    {
        abort_unless($this->accounts->mayManage($r->user(), $organization), 403, __('Only an officer of the organization does this.'));
    }

    /** The organization in the address, or null for the person's own page. */
    private static function organization(Request $r): ?string
    {
        $id = $r->route('organization');

        return is_string($id) ? $id : null;
    }

    private function source(Request $r): object
    {
        $organization = self::organization($r);
        if ($organization !== null) {
            $this->officer($r, $organization);
        }
        $source = $this->counts->find($organization === null ? 'user' : 'organization', $organization ?? (string) $r->user()->id, (string) $r->route('id'));
        abort_if($source === null, 404, __('That account is not here.'));

        return $source;
    }

    private function answer(Request $r, ?string $organization, array $more = []): JsonResponse
    {
        $manage = $organization === null || $this->accounts->mayManage($r->user(), $organization);

        return response()->json($more + ['can_manage' => $manage, 'public_services' => $organization !== null && $manage ? FollowerCounts::publicServices() : []]
            + $this->counts->of($organization === null ? 'user' : 'organization', $organization ?? (string) $r->user()->id, $manage));
    }
}
