<?php

namespace App\Http\Controllers\Matrix;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Phase K-3 — the inbound AS-API (Synapse → the CGA appservice). Synapse pushes room events here as
 * transactions and queries whether namespaced users/aliases exist. Authenticated by the hs_token
 * (VerifyMatrixAppService). Transactions are idempotent on txnId. In K3-D this acks + dedupes;
 * event REACTIONS (detecting a "file testimony" affordance, etc.) are layered in later slices.
 */
class AppServiceController extends Controller
{
    /** PUT /_matrix/app/v1/transactions/{txnId} — accept + dedupe so Synapse stops retrying. */
    public function transactions(Request $request, string $txnId): JsonResponse
    {
        $key = 'matrix:as:txn:'.$txnId;

        if (! Cache::has($key)) {
            $bridges = app(\App\Services\Matrix\Bridges\BridgeIntake::class);
            foreach ((array) $request->input('events', []) as $event) {
                // W-1118: an event of a bridged chat (WhatsApp, Signal, Telegram, Discord) is stored, once per event id.
                if (is_array($event)) $bridges->event($event);
                if (is_array($event)) app(\App\Services\Notifications\AppNotificationService::class)->matrixEvent($event);
                // Lane translate-button (W-0694): an edited or removed message keeps no translation.
                if (is_array($event)) app(\App\Services\Messages\Translation\MessageTranslations::class)->matrixEvent($event);
                // W-1113: a message that names an assistant of a private room is filed for it. A fault here never stops the homeserver.
                if (is_array($event)) rescue(fn () => app(\App\Services\Assistant\Rooms\RoomTurns::class)->matrixEvent($event));
            }
            // W-1118: who read what. The chat server sends these beside the events, under one of two names.
            // The second name has dots in it, so it is read from the whole body and not with input().
            $body = $request->json()->all();
            foreach ((array) ($body['ephemeral'] ?? $body['de.sorunome.msc2409.ephemeral'] ?? []) as $event) {
                if (is_array($event)) $bridges->receipt($event);
            }
            Cache::put($key, true, now()->addDay());
        }

        return response()->json([]);
    }

    /** GET /_matrix/app/v1/users/{userId} — does this namespaced user exist? (@u-* + the sender are ours.) */
    public function users(string $userId): JsonResponse
    {
        $localpart = Str::before(Str::after($userId, '@'), ':');

        if (Str::startsWith($localpart, 'u-') || $localpart === config('matrix.appservice.sender_localpart')) {
            return response()->json([]);
        }

        return response()->json(['errcode' => 'M_NOT_FOUND'], 404);
    }

    /** GET /_matrix/app/v1/rooms/{alias} — aliases are created explicitly by the reconciler, none on demand. */
    public function rooms(string $alias): JsonResponse
    {
        return response()->json(['errcode' => 'M_NOT_FOUND'], 404);
    }
}
