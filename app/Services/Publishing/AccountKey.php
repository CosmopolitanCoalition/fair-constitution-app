<?php

namespace App\Services\Publishing;

/**
 * Lane post-org-join (W-0641, W-0642). The one small door a platform adapter uses to reach an
 * account that is not a person's own connection, for example an organization account.
 *
 * The service that owns the account makes the object at the moment of one send, after its own
 * check of who may use the account for which use. The token stays sealed inside that service: the
 * adapter asks for it only at the moment of a call, and the object never keeps a copy.
 */
interface AccountKey
{
    /**
     * The token or key for one call. With $refused (the token the platform just refused) the account
     * renews its sign-in once and returns the new token, or null when it cannot.
     */
    public function token(?string $refused = null): ?string;

    /**
     * The plain settings of the account, for example a server address or a channel id. Never a secret.
     *
     * @return array<string, mixed>
     */
    public function settings(): array;
}
