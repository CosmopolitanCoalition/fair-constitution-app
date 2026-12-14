<?php

namespace App\Services\Organizations;

use App\Services\Publishing\AccountKey;
use Closure;

/**
 * Lane post-org-join (W-0641, W-0642). One organization account, opened by OrgAccounts::key for one
 * send by one person for named uses.
 *
 * The token is not kept here. $token is a closure made inside OrgAccounts: each call opens the sealed
 * part of the account at that moment (and renews a sign-in when it runs out), so the token leaves
 * OrgAccounts only as the return value of one call. The settings are the plain settings of the account.
 */
final class OrgAccountKey implements AccountKey
{
    /**
     * @param  Closure(?string): ?string  $token
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public readonly string $accountId,
        private readonly Closure $token,
        private readonly array $settings,
    ) {}

    public function token(?string $refused = null): ?string
    {
        return ($this->token)($refused);
    }

    public function settings(): array
    {
        return $this->settings;
    }

    /** Shows no part of the account when this object is dumped. */
    public function __debugInfo(): array
    {
        return ['accountId' => $this->accountId];
    }
}
