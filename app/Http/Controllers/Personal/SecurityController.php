<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Auth\OidcClient;
use App\Services\Auth\Passkeys;
use App\Services\Auth\SessionRegistry;
use App\Services\Auth\TwoFactor;
use App\Services\Credentials\CredentialAccess;
use App\Support\RegistrationGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * A person's sign-in security: the second factor, the outside accounts linked for sign-in, and (for
 * the node operator) the outside sign-in providers this node offers.
 */
class SecurityController extends Controller
{
    public function show(Request $request, TwoFactor $twoFactor, CredentialAccess $access)
    {
        $uid = (string) $request->user()->id;
        $operator = (bool) $request->user()->is_operator;

        return Inertia::render('Personal/Security', [
            'twoFactor' => ['on' => $twoFactor->enabled($uid), 'recovery_left' => $twoFactor->recoveryCodesLeft($uid)],
            'sessions' => rescue(fn () => app(SessionRegistry::class)->list($uid, SessionRegistry::hash($request)), [], false),
            // Whether the person has a display PIN. The PIN itself is never sent.
            'displayPin' => ['set' => rescue(fn () => app(\App\Services\Household\SharedDisplay::class)->hasPin($uid), false, false)],
            'passkeys' => DB::table('user_passkeys')->where('user_id', $uid)->orderBy('created_at')->get(['id', 'name', 'last_used_at', 'created_at']),
            'identities' => DB::table('user_identities as i')->join('signin_providers as p', 'p.id', '=', 'i.provider_id')
                ->where('i.user_id', $uid)->orderBy('p.name')->get(['i.id', 'p.name as provider', 'i.email', 'i.display', 'i.last_used_at']),
            'available' => DB::table('signin_providers')->where('enabled', true)->orderBy('name')->get(['slug', 'name']),
            'operator' => $operator,
            'providers' => $operator ? DB::table('signin_providers')->orderBy('name')
                ->get(['id', 'slug', 'name', 'issuer', 'client_id', 'credential_id', 'scopes', 'enabled', 'allow_registration']) : [],
            'secrets' => $operator ? $access->usableBy($uid)->where('access', 'owner')->values() : [],
            'callbackBase' => url('/auth'),
            'registration' => RegistrationGate::mode(),
            // Lane sec-signin (W-0655): wrong tries on this account, and for the operator the latest on the whole node.
            'signInTries' => rescue(fn () => app(\App\Services\Auth\SecretTries::class)->recentFor($uid), [], false),
            'nodeSignInTries' => $operator ? rescue(fn () => app(\App\Services\Auth\SecretTries::class)->recent(), [], false) : [],
        ]);
    }

    public function startTwoFactor(Request $request, TwoFactor $twoFactor)
    {
        $this->password($request);

        return response()->json($twoFactor->start((string) $request->user()->id, (string) $request->user()->email));
    }

    public function confirmTwoFactor(Request $request, TwoFactor $twoFactor)
    {
        $d = $request->validate(['code' => 'required|string|max:20']);
        $codes = $twoFactor->confirm((string) $request->user()->id, $d['code']);
        abort_if($codes === null, 422, __('That code is not right. Check the clock on your phone.'));

        // The recovery codes are returned here and nowhere else.
        return response()->json(['recovery_codes' => $codes]);
    }

    public function stopTwoFactor(Request $request, TwoFactor $twoFactor)
    {
        $this->password($request);
        $uid = (string) $request->user()->id;
        $twoFactor->demand($uid, $request->input('code'));
        $twoFactor->disable($uid);

        return response()->noContent();
    }

    /** Sign out one other session, or every other session when no id is given. */
    public function endSession(Request $request, SessionRegistry $sessions, ?string $id = null)
    {
        $sessions->revoke((string) $request->user()->id, $id, SessionRegistry::hash($request));

        return response()->noContent();
    }

    public function passkeyOptions(Request $request, Passkeys $passkeys)
    {
        return response()->json($passkeys->registrationOptions($request, $request->user()));
    }

    public function addPasskey(Request $request, Passkeys $passkeys)
    {
        $d = $request->validate(['name' => 'nullable|string|max:80', 'clientDataJSON' => 'required|string|max:4000', 'attestationObject' => 'required|string|max:12000']);
        abort_unless($passkeys->register($request, (string) $request->user()->id, (string) ($d['name'] ?? ''), $d['clientDataJSON'], $d['attestationObject']), 422, __('That passkey could not be added.'));

        return response()->noContent(201);
    }

    public function removePasskey(Request $request, string $id)
    {
        abort_unless(DB::table('user_passkeys')->where('id', $id)->where('user_id', $request->user()->id)->delete(), 404);

        return response()->noContent();
    }

    /** The operator makes a one-use link for a person who cannot sign in. The link is returned here and nowhere else. */
    public function issueResetLink(Request $request)
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $d = $request->validate(['email' => 'required|string|email|max:255', 'clear_second_factor' => 'nullable|boolean']);
        $userId = DB::table('users')->where('email', mb_strtolower(trim($d['email'])))->whereNull('deleted_at')->value('id');
        abort_unless($userId, 422, __('No account on this box has that email.'));
        $token = Str::random(48);
        DB::table('account_reset_links')->where('user_id', $userId)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        DB::table('account_reset_links')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'token_hash' => hash('sha256', $token), 'issued_by' => $request->user()->id,
            'clears_second_factor' => (bool) ($d['clear_second_factor'] ?? false), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            app(\App\Services\AuditService::class)->append('operator', 'account.reset_link_issued', ['user_id' => (string) $userId, 'clears_second_factor' => (bool) ($d['clear_second_factor'] ?? false)], 'users', (string) $request->user()->id);
        } catch (\Throwable) {
            // The link is issued. A missing audit sink is not fatal on a fixture connection.
        }

        return response()->json(['url' => url('/reset/'.$token), 'expires_at' => now()->addDay()->toIso8601String()], 201);
    }

    public function unlink(Request $request, string $id)
    {
        abort_unless(DB::table('user_identities')->where('id', $id)->where('user_id', $request->user()->id)->delete(), 404);

        return response()->noContent();
    }

    /** The operator adds or changes an outside sign-in provider. The discovery document is read to check the address. */
    public function saveProvider(Request $request, CredentialAccess $access, OidcClient $oidc)
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        $d = $request->validate([
            'slug' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9-]*$/'], 'name' => 'required|string|max:80',
            'issuer' => 'required|string|max:300|starts_with:https://', 'client_id' => 'required|string|max:300',
            'credential_id' => 'nullable|uuid', 'scopes' => 'nullable|string|max:200',
            'enabled' => 'nullable|boolean', 'allow_registration' => 'nullable|boolean',
        ]);
        $uid = (string) $request->user()->id;
        if (! empty($d['credential_id'])) {
            $c = DB::table('user_secrets')->where('id', $d['credential_id'])->first();
            abort_unless($c && $access->manages($uid, $c) && ! in_array($c->kind ?? null, [CredentialAccess::ASSET_KIND, CredentialAccess::ORG_ACCOUNT_KIND], true), 422, __('Pick a stored secret you own for the client secret.'));
        }
        $row = [
            'name' => $d['name'], 'issuer' => rtrim($d['issuer'], '/'), 'client_id' => $d['client_id'], 'credential_id' => $d['credential_id'] ?? null,
            'scopes' => trim((string) ($d['scopes'] ?? '')) ?: 'openid email profile',
            'enabled' => $d['enabled'] ?? true, 'allow_registration' => $d['allow_registration'] ?? false, 'updated_at' => now(),
        ];
        abort_if($oidc->discovery((object) $row) === null, 422, __('That address did not return an OpenID Connect discovery document.'));
        DB::table('signin_providers')->where('slug', $d['slug'])->exists()
            ? DB::table('signin_providers')->where('slug', $d['slug'])->update($row)
            : DB::table('signin_providers')->insert($row + ['id' => (string) Str::uuid(), 'slug' => $d['slug'], 'created_by' => $uid, 'created_at' => now()]);

        return response()->noContent();
    }

    public function deleteProvider(Request $request, string $id)
    {
        abort_unless((bool) $request->user()->is_operator, 403);
        abort_unless(DB::table('signin_providers')->where('id', $id)->delete(), 404);

        return response()->noContent();
    }

    private function password(Request $request): void
    {
        $request->validate(['password' => 'required|string']);
        // Lane sec-signin (W-0655): wrong passwords asked again inside a session are counted too.
        app(\App\Services\Auth\SecretTries::class)->checkPassword($request, (string) $request->input('password'));
    }
}
