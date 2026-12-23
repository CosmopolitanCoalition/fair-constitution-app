<?php

namespace App\Http\Controllers\Personal\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * TV kiosk mode. A node's own display holds a key with the scope kiosk:login. It trades the key
 * for a one-time sign-in link that lasts two minutes. The key never appears in the browser, in a
 * URL or in a log. A person who signs in from another device still uses the normal login page.
 */
class KioskTicketApiController extends Controller
{
    public function ticket(Request $request): JsonResponse
    {
        $data = $request->validate(['to' => ['nullable', 'string', 'max:200', 'regex:#^/[A-Za-z0-9/_\-.?=&%]*$#']]);
        $keyId = (string) $request->attributes->get('api_key_id');
        abort_if($keyId === '', 403, __('A key is required.'));

        return response()->json([
            'url' => URL::temporarySignedRoute('kiosk.enter', now()->addMinutes(2), ['key' => $keyId, 'to' => $data['to'] ?? \App\Support\HomePage::PATH, 'n' => Str::random(12)]),
            'expires_in' => 120,
            // W-0741: the id of this display's key (not the key). The box writes it into the settings of its device
            // service, so its USB drives and Bluetooth answer this display only. A manager reads the same id on the display page.
            'display' => $keyId,
        ]);
    }
}
