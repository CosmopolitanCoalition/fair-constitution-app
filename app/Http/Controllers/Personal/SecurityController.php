<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Auth\OidcClient;
use App\Services\Auth\TwoFactor;
use App\Services\Credentials\CredentialAccess;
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
            'identities' => DB::table('user_identities as i')->join('signin_providers as p', 'p.id', '=', 'i.provider_id')
                ->where('i.user_id', $uid)->orderBy('p.name')->get(['i.id', 'p.name as provider', 'i.email', 'i.display', 'i.last_used_at']),
            'available' => DB::table('signin_providers')->where('enabled', true)->orderBy('name')->get(['slug', 'name']),
            'operator' => $operator,
            'providers' => $operator ? DB::table('signin_providers')->orderBy('name')
                ->get(['id', 'slug', 'name', 'issuer', 'client_id', 'credential_id', 'scopes', 'enabled', 'allow_registration']) : [],
            'secrets' => $operator ? $access->usableBy($uid)->where('access', 'owner')->values() : [],
            'callbackBase' => url('/auth'),
            'registration' => (string) config('cga.registration', 'open'),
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
        abort_if($codes === null, 422, 'That code is not right. Check the clock on your phone.');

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
            abort_unless($c && $access->manages($uid, $c), 422, 'Pick a stored secret you own for the client secret.');
        }
        $row = [
            'name' => $d['name'], 'issuer' => rtrim($d['issuer'], '/'), 'client_id' => $d['client_id'], 'credential_id' => $d['credential_id'] ?? null,
            'scopes' => trim((string) ($d['scopes'] ?? '')) ?: 'openid email profile',
            'enabled' => $d['enabled'] ?? true, 'allow_registration' => $d['allow_registration'] ?? false, 'updated_at' => now(),
        ];
        abort_if($oidc->discovery((object) $row) === null, 422, 'That address did not return an OpenID Connect discovery document.');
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
        abort_unless(Hash::check($request->input('password'), $request->user()->password), 422, 'Password is not correct.');
    }
}
