<?php

namespace App\Services\Auth;

use App\Support\Totp;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A person's second factor: an authenticator app code, with one-use recovery codes.
 * When it is on, sign-in asks for a code after the password, and so do the sensitive credential
 * acts (reveal, share, transfer). A code is accepted once: the last accepted step is stored.
 */
class TwoFactor
{
    public function enabled(string $userId): bool
    {
        return DB::table('user_two_factor')->where('user_id', $userId)->whereNotNull('confirmed_at')->exists();
    }

    /** Begin setup. Returns the secret and the otpauth address for the app. Nothing is on until confirm(). */
    public function start(string $userId, string $account): array
    {
        abort_if($this->enabled($userId), 409, __('The second factor is already on.'));
        $secret = Totp::newSecret();
        DB::table('user_two_factor')->updateOrInsert(['user_id' => $userId], [
            'secret_encrypted' => Crypt::encryptString($secret), 'confirmed_at' => null, 'recovery_codes' => null, 'last_step' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $account, (string) config('app.name', 'Statecraft'))];
    }

    /** @return list<string>|null the recovery codes, shown once, or null when the code is wrong */
    public function confirm(string $userId, string $code): ?array
    {
        $row = DB::table('user_two_factor')->where('user_id', $userId)->whereNull('confirmed_at')->first();
        if (! $row) {
            return null;
        }
        $step = Totp::match(Crypt::decryptString((string) $row->secret_encrypted), $code);
        if ($step === null) {
            return null;
        }
        $codes = $this->freshCodes();
        DB::table('user_two_factor')->where('user_id', $userId)->update([
            'confirmed_at' => now(), 'last_step' => $step, 'updated_at' => now(),
            'recovery_codes' => json_encode(array_map(fn ($c) => hash('sha256', $c), $codes)),
        ]);

        return $codes;
    }

    /** An authenticator code or an unused recovery code. A recovery code is spent by this call. */
    public function verify(string $userId, string $code): bool
    {
        $row = DB::table('user_two_factor')->where('user_id', $userId)->whereNotNull('confirmed_at')->first();
        if (! $row) {
            return false;
        }
        $step = Totp::match(Crypt::decryptString((string) $row->secret_encrypted), $code, (int) $row->last_step);
        if ($step !== null) {
            DB::table('user_two_factor')->where('user_id', $userId)->update(['last_step' => $step, 'updated_at' => now()]);

            return true;
        }
        $hashes = json_decode((string) $row->recovery_codes, true) ?: [];
        $hash = hash('sha256', strtolower(trim($code)));
        $left = array_values(array_filter($hashes, fn ($h) => ! hash_equals($h, $hash)));
        if (count($left) === count($hashes)) {
            return false;
        }
        DB::table('user_two_factor')->where('user_id', $userId)->update(['recovery_codes' => json_encode($left), 'updated_at' => now()]);

        return true;
    }

    public function disable(string $userId): void
    {
        DB::table('user_two_factor')->where('user_id', $userId)->delete();
    }

    public function recoveryCodesLeft(string $userId): int
    {
        return count(json_decode((string) DB::table('user_two_factor')->where('user_id', $userId)->value('recovery_codes'), true) ?: []);
    }

    /** Refuse the request unless the person's second factor is off or the code they sent is right. */
    public function demand(string $userId, ?string $code): void
    {
        if ($this->enabled($userId)) {
            // Lane sec-signin (W-0655): wrong codes inside a session are counted per person and address too.
            $tries = app(SecretTries::class);
            abort_if($tries->held('second_factor_step', $userId, request(), $userId), 429, __('Too many wrong codes. Wait, then try again.'));
            if ($code === null || $code === '' || ! $this->verify($userId, $code)) {
                $tries->fail('second_factor_step', $userId, request(), $userId);
                abort(422, __('Enter a current code from your authenticator app.'));
            }
            $tries->pass('second_factor_step', $userId, request());
        }
    }

    /** @return list<string> */
    private function freshCodes(): array
    {
        return array_map(fn () => strtolower(Str::random(5).'-'.Str::random(5)), range(1, 8));
    }
}
