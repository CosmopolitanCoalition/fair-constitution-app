<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Credentials\CredentialAccess;
use App\Support\ApiKeys;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * The signed-in owner's connections page: API keys to give to outside automation, the vault of
 * external credentials, and the queue of mail drafts waiting for the owner's yes.
 * Everything is scoped to the signed-in user. Keys are shown once. A secret is revealed only
 * after the owner types their password again. Sending approval exists only here (session auth).
 */
class ConnectionsController extends Controller
{
    public function show(Request $request, CredentialAccess $access)
    {
        $id = $request->user()->id;

        return Inertia::render('Personal/Connections', [
            'scopes' => ApiKeys::SCOPES,
            'keys' => DB::table('api_keys')->where('user_id', $id)->orderByDesc('created_at')
                ->get(['id', 'name', 'key_prefix', 'scopes', 'last_used_at', 'expires_at', 'revoked_at', 'created_at'])
                ->map(fn ($k) => ['scopes' => json_decode((string) $k->scopes, true) ?: []] + (array) $k), // the left side of + wins: the list, not its JSON text
            'secrets' => $this->managed($access, (string) $id),
            'types' => \App\Support\CredentialTypes::all(),
            'shared' => $access->usableBy((string) $id)->where('access', 'granted')->values(),
            'incoming' => $this->incoming($access, (string) $id),
            'organizations' => $this->organizations($access->organizationsManagedBy((string) $id)),
            'twoFactorOn' => app(\App\Services\Auth\TwoFactor::class)->enabled((string) $id),
            'pending' => DB::table('mail_drafts')->where('user_id', $id)->where('status', 'pending')->orderBy('created_at')
                ->get(['id', 'account', 'to_addresses', 'subject', 'body', 'created_at']),
        ]);
    }

    public function issueKey(Request $request)
    {
        $d = $request->validate([
            'name' => 'required|string|max:80', 'scopes' => 'required|array|min:1', 'scopes.*' => 'in:'.implode(',', ApiKeys::SCOPES),
            'days' => 'nullable|integer|min:1|max:730',
        ]);
        abort_if(DB::table('api_keys')->where('user_id', $request->user()->id)->whereNull('revoked_at')->count() >= 25, 422, __('Revoke an old key first.'));
        $issued = ApiKeys::issue($request->user()->id, $d['name'], $d['scopes'], isset($d['days']) ? now()->addDays($d['days']) : null);

        // The key is returned here and nowhere else.
        return response()->json($issued, 201);
    }

    public function revokeKey(Request $request, string $id)
    {
        abort_unless(DB::table('api_keys')->where('id', $id)->where('user_id', $request->user()->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]), 404);

        return response()->noContent();
    }

    public function storeSecret(Request $request, CredentialAccess $access)
    {
        $d = $request->validate([
            'name' => 'required|string|max:80', 'provider' => 'required_without:type|nullable|string|max:40', 'value' => 'required|string|max:20000',
            'organization_id' => 'nullable|uuid', 'type' => 'nullable|string|max:32', 'details' => 'nullable|array|max:12',
        ]);
        // A typed credential names its kind and carries the details that are not secret.
        $typed = [];
        if (! empty($d['type'])) {
            $type = \App\Support\CredentialTypes::find($d['type']);
            abort_unless($type, 422, __('Unknown credential type.'));
            $details = \App\Support\CredentialTypes::details($type, $d['details'] ?? []);
            abort_if(is_string($details), 422, is_string($details) ? $details : '');
            $typed = ['credential_type' => $type['id'], 'details' => json_encode($details)];
            $d['provider'] = ($d['provider'] ?? '') ?: $type['id'];
            if (! empty($type['multiline'])) {
                // A key file ends with a line break. The request trims it and a browser may send CRLF, so both are put right here.
                $d['value'] = rtrim(str_replace(["\r\n", "\r"], "\n", $d['value']), "\n")."\n";
            }
        }
        $uid = (string) $request->user()->id;
        $ownerType = 'user';
        $ownerId = $uid;
        if (! empty($d['organization_id'])) {
            abort_unless(in_array($d['organization_id'], $access->organizationsManagedBy($uid), true), 403, __('Only the agent of an organization can store a credential for it.'));
            $ownerType = 'organization';
            $ownerId = $d['organization_id'];
        }
        $existing = DB::table('user_secrets')->where('user_id', $uid)->where('name', $d['name'])->first();
        if ($existing) {
            // A domain or a certificate is kept on its own page. Its sealed part is never replaced from this form.
            abort_if(($existing->kind ?? null) === CredentialAccess::ASSET_KIND, 422, __('That name is in use by a domain or a certificate.'));
            abort_if(($existing->kind ?? null) === CredentialAccess::ORG_ACCOUNT_KIND, 422, __('That name is in use by an account of an organization.'));
            // The same name replaces the value. A credential the person no longer controls is never overwritten.
            abort_unless($access->manages($uid, $existing), 422, __('That name is in use by a credential you no longer control.'));
            DB::table('user_secrets')->where('id', $existing->id)->update(
                CredentialVault::seal((string) $existing->owner_type, (string) $existing->owner_id, (string) $existing->id, $d['value'])
                + ['provider' => $d['provider'], 'hint' => SecretVault::hint($d['value']), 'updated_at' => now()] + $typed
            );
            $access->log($existing, $uid, 'replace', 'ok');

            return response()->noContent(201);
        }
        abort_if(DB::table('user_secrets')->where('user_id', $uid)->count() >= 100, 422, __('Too many stored secrets.'));
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal($ownerType, $ownerId, $id, $d['value']) + [
            'id' => $id, 'user_id' => $uid, 'name' => $d['name'], 'provider' => $d['provider'], 'hint' => SecretVault::hint($d['value']),
            'owner_type' => $ownerType, 'owner_id' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ] + $typed);

        return response()->noContent(201);
    }

    public function revealSecret(Request $request, string $id, CredentialAccess $access)
    {
        $request->validate(['password' => 'required|string']);
        // Lane sec-signin (W-0655): wrong passwords before a secret is shown are counted per person and address.
        app(\App\Services\Auth\SecretTries::class)->checkPassword($request, (string) $request->input('password'));
        $row = $this->owned($request, $id, $access);
        app(\App\Services\Auth\TwoFactor::class)->demand((string) $request->user()->id, $request->input('code'));
        $plain = CredentialVault::open($row);
        abort_if($plain === null, 500, __('This secret cannot be opened.'));
        DB::table('user_secrets')->where('id', $row->id)->update(['last_revealed_at' => now()]);
        $access->log($row, (string) $request->user()->id, 'reveal', 'ok');

        return response()->json(['value' => $plain]);
    }

    public function deleteSecret(Request $request, string $id, CredentialAccess $access)
    {
        $row = $this->owned($request, $id, $access);
        DB::table('user_secrets')->where('id', $row->id)->delete();
        $access->log($row, (string) $request->user()->id, 'delete', 'ok');

        return response()->noContent();
    }

    /** Who may use this credential, the last uses, and a waiting transfer. The owner reads this. */
    public function access(Request $request, string $id, CredentialAccess $access)
    {
        $row = $this->owned($request, $id, $access);
        $grants = DB::table('credential_grants')->where('credential_id', $row->id)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderBy('created_at')->get();
        $uses = DB::table('credential_uses')->where('credential_id', $row->id)->orderByDesc('created_at')->limit(30)->get();
        $names = DB::table('users')->whereIn('id', $uses->pluck('actor_id')->filter()->unique()->all())->get()->keyBy('id');

        return response()->json([
            'grants' => $grants->map(fn ($g) => [
                'id' => $g->id, 'grantee_type' => $g->grantee_type, 'grantee' => $access->ownerLabel($g->grantee_type, (string) $g->grantee_id),
                'uses' => json_decode((string) $g->uses, true) ?: [], 'expires_at' => $g->expires_at,
            ])->values(),
            'uses' => $uses->map(fn ($u) => [
                'at' => $u->created_at, 'use' => $u->use, 'outcome' => $u->outcome, 'detail' => $u->detail,
                'actor' => ($n = $names->get($u->actor_id)) ? ($n->display_name ?? $n->name) : null,
            ])->values(),
            'pending' => $row->pending_owner_id ? $access->ownerLabel((string) $row->pending_owner_type, (string) $row->pending_owner_id) : null,
        ]);
    }

    /** Let a person or an organization use the credential. They never see the secret. */
    public function grant(Request $request, string $id, CredentialAccess $access)
    {
        $row = $this->owned($request, $id, $access);
        // Lane connections-scopes (W-0509): the owner names the uses the grant gives. Connect is always given, so the
        // grantee can attach the credential. With no list the grant gives every named use.
        $d = $request->validate(['email' => 'nullable|string|email|max:255', 'organization_id' => 'nullable|uuid', 'days' => 'nullable|integer|min:1|max:3650',
            'uses' => 'nullable|array|max:5', 'uses.*' => 'string|in:'.implode(',', CredentialAccess::USES)]);
        $uses = array_values(array_unique(array_merge(['connect'], $d['uses'] ?? CredentialAccess::USES)));
        app(\App\Services\Auth\TwoFactor::class)->demand((string) $request->user()->id, $request->input('code'));
        [$type, $granteeId] = $this->party($d, __('Name a person or an organization to share with.'));
        abort_if($type === $row->owner_type && $granteeId === (string) $row->owner_id, 422, __('The owner already has full use.'));
        $where = ['credential_id' => $row->id, 'grantee_type' => $type, 'grantee_id' => $granteeId];
        abort_if(DB::table('credential_grants')->where('credential_id', $row->id)->whereNull('revoked_at')->count() >= 50
            && ! DB::table('credential_grants')->where($where)->whereNull('revoked_at')->exists(), 422, __('Too many grants on this credential.'));
        // A new grant replaces the earlier grant to the same party. A share made on the Assistant keys page
        // (the one use "assistant") has its own limits and its own end, so it stays in force.
        $earlier = DB::table('credential_grants')->where($where)->whereNull('revoked_at')->get(['id', 'uses'])
            ->reject(fn ($g) => in_array(CredentialAccess::ASSISTANT, json_decode((string) $g->uses, true) ?: [], true))->pluck('id')->all();
        if ($earlier !== []) {
            DB::table('credential_grants')->whereIn('id', $earlier)->update(['revoked_at' => now(), 'updated_at' => now()]);
        }
        $grantId = (string) Str::uuid();
        DB::table('credential_grants')->insert($where + [
            'id' => $grantId, 'uses' => json_encode($uses), 'expires_at' => isset($d['days']) ? now()->addDays((int) $d['days']) : null,
            'granted_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $access->log($row, (string) $request->user()->id, 'grant', 'ok', $grantId, $type);

        return response()->noContent(201);
    }

    public function revokeGrant(Request $request, string $id, string $grantId, CredentialAccess $access)
    {
        $row = $this->owned($request, $id, $access);
        abort_unless(DB::table('credential_grants')->where('id', $grantId)->where('credential_id', $row->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]), 404);
        $access->log($row, (string) $request->user()->id, 'revoke', 'ok', $grantId);

        return response()->noContent();
    }

    /** Offer the credential to a new owner. Nothing changes until they accept. */
    public function transfer(Request $request, string $id, CredentialAccess $access)
    {
        $row = $this->owned($request, $id, $access);
        $d = $request->validate(['email' => 'nullable|string|email|max:255', 'organization_id' => 'nullable|uuid']);
        app(\App\Services\Auth\TwoFactor::class)->demand((string) $request->user()->id, $request->input('code'));
        [$type, $newId] = $this->party($d, __('Name a person or an organization to transfer to.'));
        abort_if($type === $row->owner_type && $newId === (string) $row->owner_id, 422, __('That is the present owner.'));
        DB::table('user_secrets')->where('id', $row->id)->update(['pending_owner_type' => $type, 'pending_owner_id' => $newId, 'updated_at' => now()]);
        $access->log($row, (string) $request->user()->id, 'transfer_offer', 'ok', null, $type);

        return response()->noContent();
    }

    /** The offered owner accepts or declines. The present owner can withdraw the offer with decline. */
    public function settleTransfer(Request $request, string $id, string $verb, CredentialAccess $access)
    {
        abort_unless(in_array($verb, ['accept', 'decline'], true), 404);
        $uid = (string) $request->user()->id;
        $row = DB::table('user_secrets')->where('id', $id)->whereNotNull('pending_owner_id')->first();
        abort_unless($row, 404);
        $offered = (object) ['owner_type' => $row->pending_owner_type, 'owner_id' => $row->pending_owner_id];
        $isOffered = $access->manages($uid, $offered);
        abort_unless($isOffered || ($verb === 'decline' && $access->manages($uid, $row)), 404);
        $clear = ['pending_owner_type' => null, 'pending_owner_id' => null, 'updated_at' => now()];
        if ($verb === 'decline') {
            DB::table('user_secrets')->where('id', $row->id)->update($clear);
            $access->log($row, $uid, 'transfer_declined', 'ok');

            return response()->noContent();
        }
        $sealed = CredentialVault::rewrap($row, (string) $row->pending_owner_type, (string) $row->pending_owner_id);
        abort_if($sealed === null, 500, __('This secret cannot be opened.'));
        // The row moves to the accepting account, so closing the first account does not remove it.
        $name = DB::table('user_secrets')->where('user_id', $uid)->where('name', $row->name)->where('id', '!=', $row->id)->exists()
            ? mb_substr((string) $row->name, 0, 73).' ('.substr((string) $row->id, 0, 4).')' : $row->name;
        DB::transaction(function () use ($row, $sealed, $clear, $uid, $name) {
            DB::table('user_secrets')->where('id', $row->id)->update($sealed + $clear + [
                'owner_type' => $row->pending_owner_type, 'owner_id' => $row->pending_owner_id, 'user_id' => $uid, 'name' => $name,
            ]);
            // Grants were the former owner's decisions. They end with the transfer.
            DB::table('credential_grants')->where('credential_id', $row->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        });
        $access->log($row, $uid, 'transfer_accepted', 'ok');

        return response()->noContent();
    }

    private function owned(Request $request, string $id, CredentialAccess $access): object
    {
        $row = DB::table('user_secrets')->where('id', $id)->first();
        abort_unless($row && $access->manages((string) $request->user()->id, $row), 404);
        // A domain or a certificate is managed on its own page. Its secret part is never shown here.
        abort_if(($row->kind ?? null) === CredentialAccess::ASSET_KIND, 404);
        // Lane org-accounts (W-0641): an organization's outside account is kept on the organization's page. It is never revealed or shared here.
        abort_if(($row->kind ?? null) === CredentialAccess::ORG_ACCOUNT_KIND, 404);

        return $row;
    }

    /** @return array{0: string, 1: string} the person (by the email of an account here) or the organization named in the request */
    private function party(array $d, string $askWho): array
    {
        if (! empty($d['organization_id'])) {
            abort_unless(DB::table('organizations')->where('id', $d['organization_id'])->whereNull('deleted_at')->exists(), 422, __('That organization is not on this box.'));

            return ['organization', (string) $d['organization_id']];
        }
        abort_if(empty($d['email']), 422, $askWho);
        $userId = DB::table('users')->where('email', mb_strtolower(trim((string) $d['email'])))->whereNull('deleted_at')->value('id');
        abort_unless($userId, 422, __('No account on this box has that email.'));

        return ['user', (string) $userId];
    }

    private function managed(CredentialAccess $access, string $uid): \Illuminate\Support\Collection
    {
        $orgs = $access->organizationsManagedBy($uid);
        $rows = DB::table('user_secrets')->whereNotIn('kind', [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND])->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('owner_type', 'user')->where('owner_id', $uid))
            ->orWhere(fn ($w) => $w->where('owner_type', 'organization')->whereIn('owner_id', $orgs ?: ['00000000-0000-0000-0000-000000000000'])))
            ->orderBy('name')->get();
        $counts = DB::table('credential_grants')->whereIn('credential_id', $rows->pluck('id')->all())->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->selectRaw('credential_id, count(*) as n')->groupBy('credential_id')->pluck('n', 'credential_id');

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'provider' => $r->provider, 'hint' => $r->hint, 'updated_at' => $r->updated_at,
            // Absent on a box that has not run the credential types migration yet.
            'type' => $r->credential_type ?? null, 'details' => json_decode((string) ($r->details ?? ''), true) ?: [],
            'owner_type' => $r->owner_type, 'owner_label' => $access->ownerLabel((string) $r->owner_type, (string) $r->owner_id),
            'grants' => (int) ($counts[$r->id] ?? 0),
            'pending' => $r->pending_owner_id ? $access->ownerLabel((string) $r->pending_owner_type, (string) $r->pending_owner_id) : null,
        ]);
    }

    private function incoming(CredentialAccess $access, string $uid): \Illuminate\Support\Collection
    {
        $orgs = $access->organizationsManagedBy($uid);

        return DB::table('user_secrets')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('pending_owner_type', 'user')->where('pending_owner_id', $uid))
            ->orWhere(fn ($w) => $w->where('pending_owner_type', 'organization')->whereIn('pending_owner_id', $orgs ?: ['00000000-0000-0000-0000-000000000000'])))
            ->orderBy('name')->get(['id', 'name', 'provider', 'owner_type', 'owner_id', 'pending_owner_type', 'pending_owner_id'])
            ->map(fn ($r) => [
                'id' => $r->id, 'name' => $r->name, 'provider' => $r->provider,
                'from' => $access->ownerLabel((string) $r->owner_type, (string) $r->owner_id),
                'to' => $access->ownerLabel((string) $r->pending_owner_type, (string) $r->pending_owner_id),
            ]);
    }

    /** @param list<string> $ids */
    private function organizations(array $ids): \Illuminate\Support\Collection
    {
        return $ids === [] ? collect() : DB::table('organizations')->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
    }

    public function approveDraft(Request $request, string $id)
    {
        // W-0568: a mail of an account that only reads would stay approved for ever. Another account of the
        // person that sends takes it, and the person says yes to that sender first. With none, the person is told why.
        $account = (string) DB::table('mail_drafts')->where('id', $id)->where('user_id', $request->user()->id)->where('status', 'pending')->value('account');
        if ($account !== '') {
            $from = app(\App\Services\Mailboxes\Mailboxes::class)->senderFor((string) $request->user()->id, $account);
            abort_if($from === null, 422, \App\Services\Outside\EmailChannel::readsOnly());
            if ($from !== $account) {
                DB::table('mail_drafts')->where('id', $id)->where('user_id', $request->user()->id)->where('status', 'pending')->update(['account' => $from, 'updated_at' => now()]);
                abort(422, \App\Services\Outside\EmailChannel::movedTo((string) $request->user()->id, $from));
            }
        }
        abort_unless(DB::table('mail_drafts')->where('id', $id)->where('user_id', $request->user()->id)->where('status', 'pending')
            ->update(['status' => 'approved', 'approved_at' => now(), 'updated_at' => now()]), 409, __('That draft is not waiting for approval.'));

        return response()->noContent();
    }

    public function rejectDraft(Request $request, string $id)
    {
        abort_unless(DB::table('mail_drafts')->where('id', $id)->where('user_id', $request->user()->id)->where('status', 'pending')
            ->update(['status' => 'rejected', 'updated_at' => now()]), 409, __('That draft is not waiting for approval.'));

        return response()->noContent();
    }
}
