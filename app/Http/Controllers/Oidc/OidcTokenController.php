<?php

namespace App\Http\Controllers\Oidc;

use App\Http\Controllers\Controller;
use App\Services\Oidc\OidcProviderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 5 / K-3 (K3-C.3) — the OIDC token + userinfo endpoints. Machine-to-machine (MAS), mounted OUTSIDE
 * the web group (no session, no CSRF; authenticated by the client secret + PKCE in the service). All the
 * security lives in OidcProviderService; this controller maps {status, body} and sets the no-store cache
 * headers OAuth requires for token responses.
 */
class OidcTokenController extends Controller
{
    public function token(Request $request, OidcProviderService $oidc): JsonResponse
    {
        // Lane sec-signin (W-0655): a wrong client secret or code is counted per address and recorded.
        $tries = app(\App\Services\Auth\SecretTries::class);
        if ($tries->held('oidc_client', null, $request)) {
            return response()->json(['error' => 'invalid_client'], 401)->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }
        $result = $oidc->exchange($request->post(), $request->header('Authorization'));
        if (in_array($result['body']['error'] ?? null, ['invalid_client', 'invalid_grant'], true)) {
            $tries->fail('oidc_client', null, $request);
        }

        return response()->json($result['body'], $result['status'])
            ->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    public function userinfo(Request $request, OidcProviderService $oidc): JsonResponse
    {
        $result = $oidc->userinfo($request->bearerToken());

        return response()->json($result['body'], $result['status'])
            ->header('Cache-Control', 'no-store');
    }
}
