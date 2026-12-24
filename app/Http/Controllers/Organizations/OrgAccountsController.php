<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Organizations\OrgAccounts;
use Illuminate\Http\Request;

/**
 * W-0641 - outside accounts connected in the name of an organization.
 *
 * A person who belongs to the organization reads the list. An officer adds an account, starts its
 * sign-in, changes its name and uses, removes it and reads its use log. An officer or a staff member
 * runs the test call. Every answer is decided at the moment of the request. No answer carries a
 * secret, a token or the app id.
 */
class OrgAccountsController extends Controller
{
    public function __construct(private readonly OrgAccounts $accounts) {}

    /** The organization's accounts, or 403 for a person who does not belong to it. */
    public function index(Request $r, string $organization)
    {
        $view = $this->accounts->view($r->user(), $organization);
        abort_if($view === null, 403, __('Members of the organization see its accounts.'));

        return response()->json($view);
    }

    /** An officer adds an account. The answer names the address that starts the sign-in. */
    public function store(Request $r, string $organization)
    {
        $d = $r->validate([
            'service' => ['required', 'string', 'max:24'],
            'name' => ['required', 'string', 'max:60'],
            'config' => ['nullable', 'array', 'max:12'],
            'config.*' => ['nullable', 'string', 'max:300'],
            'client_secret' => ['nullable', 'string', 'max:2000'],
            'uses' => ['nullable', 'array', 'max:8'],
            'uses.*' => ['string', 'in:'.implode(',', OrgAccounts::USES)],
        ]);
        $out = $this->accounts->add($r->user(), $organization, $d['service'], $d['name'], $d['config'] ?? [], $d['client_secret'] ?? null, $d['uses'] ?? null);
        abort_unless($out['ok'], $out['code'] ?? 422, $out['message'] ?? '');

        return response()->json([
            'id' => $out['id'],
            // Lane post-org-join: an account added with a key is ready at once and has no sign-in to start.
            'start' => ! empty($out['key']) ? null : '/organizations/'.$organization.'/accounts/'.$out['id'].'/connect',
        ] + ($this->accounts->view($r->user(), $organization) ?? []), 201);
    }

    /** An officer goes to the provider to sign in to the account. */
    public function connect(Request $r, string $organization, string $account)
    {
        $out = $this->accounts->begin($r, $r->user(), $organization, $account);
        if (! $out['ok']) {
            $row = $r->query('from') === 'guide' ? $this->accounts->forGuide($r->user(), $organization, $account) : null;

            return redirect($row['guide'] ?? '/organizations/'.$organization.'?section=accounts')->with(['status' => $out['message'] ?? __('The sign-in did not start.'), 'sign_in_failed' => true]);
        }

        return redirect()->away($out['url']);
    }

    /** An officer changes the name, the uses, the plain settings or the key of an account. */
    public function update(Request $r, string $organization, string $account)
    {
        $d = $r->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'uses' => ['nullable', 'array', 'max:8'],
            'uses.*' => ['string', 'in:'.implode(',', OrgAccounts::USES)],
            'config' => ['nullable', 'array', 'max:12'],
            'config.*' => ['nullable', 'string', 'max:300'],
            'client_secret' => ['nullable', 'string', 'max:2000'],
            'names' => ['nullable', 'array', 'max:12'],
            'names.*' => ['nullable', 'string', 'max:300'],
        ]);
        $out = $this->accounts->update($r->user(), $organization, $account, $d['name'] ?? null, $r->has('uses') ? ($d['uses'] ?? []) : null, $d['config'] ?? null, $d['client_secret'] ?? null, $d['names'] ?? []);
        abort_unless($out['ok'], $out['code'] ?? 422, $out['message'] ?? '');

        return response()->json(['sign_in' => ! empty($out['sign_in'])] + ($this->accounts->view($r->user(), $organization) ?? []));
    }

    /** An officer removes an account. Its use ends at once. */
    public function destroy(Request $r, string $organization, string $account)
    {
        $out = $this->accounts->remove($r->user(), $organization, $account);
        abort_unless($out['ok'], $out['code'] ?? 422, $out['message'] ?? '');

        return response()->json($this->accounts->view($r->user(), $organization) ?? []);
    }

    /** An officer or a staff member reads the account at the provider once. */
    public function check(Request $r, string $organization, string $account)
    {
        $out = $this->accounts->check($r->user(), $organization, $account);
        abort_if($out['code'] !== 200, $out['code'], $out['message']);

        return response()->json(['ok' => $out['ok'], 'message' => $out['message'], 'said' => $out['said'] ?? null, 'fix' => $out['fix'] ?? null]);
    }

    /** The things an officer may choose from in the guided setup: the Pages, the channels. Names and ids only. */
    public function choices(Request $r, string $organization, string $account, ConnectGuideDesk $desk)
    {
        $d = $r->validate(['choice' => ['required', 'integer', 'min:0', 'max:20'], 'picks' => ['nullable', 'array', 'max:12'], 'picks.*' => ['nullable', 'string', 'max:300']]);

        return response()->json($desk->organizationChoices($r->user(), $organization, $account, (int) $d['choice'], $d['picks'] ?? []));
    }

    /** The use log of one account. Officers read it. */
    public function log(Request $r, string $organization, string $account)
    {
        $log = $this->accounts->log($r->user(), $organization, $account);
        abort_if($log === null, 403, __('Officers of the organization read the use log.'));

        return response()->json($log);
    }
}
