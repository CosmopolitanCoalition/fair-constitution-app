<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\DB;

/**
 * The connection check of one outside service of a person (lane GF11): one call to the service
 * (Integrations::ping), and the answer kept on the person's row as the last check. The Test button
 * of the connected services (ServicesController::test) and the connect-account guide call it.
 * The answer holds the service's words only, never a key or a token.
 */
final class ConnectionCheck
{
    public function __construct(private readonly Integrations $integrations) {}

    /** @return array{ok: bool, message: string} */
    public function run(string $userId, string $provider): array
    {
        $r = $this->integrations->ping($userId, $provider);
        DB::table('user_integrations')->where(['user_id' => $userId, 'provider' => $provider])->update([
            'last_status' => $r['ok'] ? 'ok' : 'failed', 'last_message' => mb_substr($r['message'], 0, 200), 'last_checked_at' => now(),
        ]);

        return $r;
    }
}
