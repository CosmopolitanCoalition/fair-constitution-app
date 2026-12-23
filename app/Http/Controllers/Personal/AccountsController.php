<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Integrations\ProviderAccounts;
use Illuminate\Http\Request;

/**
 * Lane many-accounts (W-0606): the signed-in person's accounts of outside services.
 * The lists of mail, events and contacts read the names here. The service page adds an account here.
 */
class AccountsController extends Controller
{
    /** The person's accounts by key, with the name each list shows. */
    public function names(Request $request, ProviderAccounts $accounts)
    {
        return response()->json(['data' => $accounts->names((string) $request->user()->id)
            // W-0568: the connected mailboxes carry the name the person gave them too.
            + collect(app(\App\Services\Mailboxes\Mailboxes::class)->list((string) $request->user()->id))->mapWithKeys(fn ($b) => [$b['account'] => [
                'key' => $b['account'], 'service' => 'mailbox', 'service_name' => $b['address'], 'name' => $b['name'], 'shown' => $b['name'], 'copies' => true,
            ]])->all()]);
    }

    /** Add one more account of a service. The person gives its name. The answer holds the new account's key. */
    public function store(Request $request, ProviderAccounts $accounts)
    {
        $d = $request->validate([
            'service' => 'required|string|max:24|regex:/^[a-z][a-z0-9_]*$/',
            'name' => 'required|string|max:60',
            'copy_from' => 'nullable|string|max:24',
        ]);
        $out = $accounts->add((string) $request->user()->id, $d['service'], $d['name'], $d['copy_from'] ?? null);
        abort_unless($out['ok'], 422, (string) ($out['message'] ?? __('The account was not added.')));

        return response()->json(['key' => $out['key']], 201);
    }
}
