<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Auth\SecretTries;
use App\Services\Auth\TwoFactor;
use App\Services\Credentials\Homes\CredentialHomes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane credential-homes (W-0681). The owner's page "Homes for my credentials".
 *
 * The owner chooses linked nodes where the same account lives. Adding a home is a confirmed act:
 * the password again, and the second factor when it is on. The page names the node in plain
 * words before the owner confirms. Removing a home needs no password: it only takes copies away,
 * and it is never blocked.
 */
class CredentialHomesController extends Controller
{
    public function __construct(private readonly CredentialHomes $homes) {}

    public function show(Request $request): Response
    {
        $uid = (string) $request->user()->id;

        return Inertia::render('Personal/CredentialHomes', [
            'state' => $this->homes->view($request->user()),
            'twoFactorOn' => app(TwoFactor::class)->enabled($uid),
        ]);
    }

    public function read(Request $request): JsonResponse
    {
        return response()->json(['state' => $this->homes->view($request->user())]);
    }

    public function add(Request $request): JsonResponse
    {
        $d = $request->validate([
            'link_id' => 'required|uuid', 'selection' => 'required|string|in:all,connections',
            'connections' => 'nullable|array|max:100', 'connections.*' => 'string|max:24',
            'password' => 'required|string|max:500', 'code' => 'nullable|string|max:20',
        ]);
        $uid = (string) $request->user()->id;
        // The confirmed act: the password again, then the second factor when it is on. Wrong tries are counted.
        app(SecretTries::class)->checkPassword($request, (string) $d['password']);
        app(TwoFactor::class)->demand($uid, isset($d['code']) ? preg_replace('/\s+/', '', (string) $d['code']) : null);

        $problem = $this->homes->add($request->user(), $d['link_id'], $d['selection'], $d['connections'] ?? []);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['state' => $this->homes->view($request->user())]);
    }

    public function remove(Request $request, string $home): JsonResponse
    {
        [$problem, $result] = $this->homes->remove($request->user(), $home);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['result' => $result, 'state' => $this->homes->view($request->user())]);
    }

    public function renewer(Request $request, string $credential): JsonResponse
    {
        $d = $request->validate(['server_id' => 'nullable|uuid']);
        $problem = $this->homes->setRenewer($request->user(), $credential, $d['server_id'] ?? null);
        abort_if($problem !== null, 422, (string) $problem);

        return response()->json(['state' => $this->homes->view($request->user())]);
    }
}
