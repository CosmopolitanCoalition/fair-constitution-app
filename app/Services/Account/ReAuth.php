<?php

namespace App\Services\Account;

use App\Models\User;
use App\Services\Auth\TwoFactor;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Lane account-close-export (W-0651): the person confirms who they are again before a download
 * link is made or the account is closed. The password is accepted. When the second factor is on,
 * a current code from the authenticator app is accepted too.
 */
class ReAuth
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    /** True when the password or the code is right for this person. */
    public function passes(User $user, ?string $password, ?string $code): bool
    {
        $password = (string) $password;
        $code = trim((string) $code);
        if ($password !== '' && is_string($user->password) && $user->password !== '' && Hash::check($password, $user->password)) {
            return true;
        }

        return $code !== '' && Schema::hasTable('user_two_factor') && $this->twoFactor->enabled((string) $user->id)
            && $this->twoFactor->verify((string) $user->id, $code);
    }

    /** Stops the request with a plain answer unless the person confirmed who they are. */
    public function demand(User $user, ?string $password, ?string $code): void
    {
        abort_unless($this->passes($user, $password, $code), 422, __('That password or code is not right.'));
    }

    /** True when the person can confirm with a code from an authenticator app. */
    public function hasCode(User $user): bool
    {
        return Schema::hasTable('user_two_factor') && $this->twoFactor->enabled((string) $user->id);
    }
}
