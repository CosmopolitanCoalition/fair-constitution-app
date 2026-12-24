<?php

namespace App\Services\NodeMail;

use App\Models\User;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0683): confirming a person's mail address.
 *
 * A new account, or a person who asks, gets a mail with a one-use link. The address shows as
 * confirmed (users.email_verified_at) only after the link is opened. A changed address waits in
 * account_mail_confirmations and becomes the person's address only when its link is opened, so a
 * mistyped address never takes the place of a working one. Signing in never waits for this: an
 * address that is not confirmed only means no password link goes to it.
 */
class AddressConfirmation
{
    public function __construct(private readonly NodeMailOut $out) {}

    public function ready(): bool
    {
        return Schema::hasTable('account_mail_confirmations');
    }

    /**
     * What the settings page shows.
     *
     * @return array{email: string, confirmed: bool, waiting: ?string, can_send: bool}
     */
    public function state(User $user): array
    {
        $waiting = $this->ready() ? DB::table('account_mail_confirmations')->where('user_id', $user->id)->whereNull('used_at')
            ->where('expires_at', '>', now())->orderByDesc('created_at')->value('email') : null;
        $verified = DB::table('users')->where('id', $user->id)->value('email_verified_at');

        return [
            'email' => (string) $user->email,
            'confirmed' => $verified !== null,
            'waiting' => $waiting !== null && $waiting !== (string) $user->email ? (string) $waiting : null,
            'can_send' => $this->ready() && $this->out->canSend(),
        ];
    }

    /**
     * Sends a confirmation link for the person's address, or for a new address they want. Returns a
     * sentence when refused, else null.
     */
    public function send(User $user, ?string $newEmail = null): ?string
    {
        if (! $this->ready() || ! $this->out->canSend()) {
            return __('This box cannot send mail yet.');
        }
        $email = mb_strtolower(trim((string) ($newEmail ?? $user->email)));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! RealPeople::isReal($email)) {
            return __('Enter a mail address like name@example.org.');
        }
        $current = mb_strtolower((string) $user->email);
        if ($email === $current && DB::table('users')->where('id', $user->id)->value('email_verified_at') !== null) {
            return __('This address is already confirmed.');
        }
        if ($email !== $current && DB::table('users')->where('email', $email)->exists()) {
            return __('Another account uses that address.');
        }
        $recent = DB::table('account_mail_confirmations')->where('user_id', $user->id)->where('created_at', '>', now()->subMinutes(2))->exists();
        if ($recent) {
            return __('A link was sent a moment ago. Wait two minutes before you ask again.');
        }

        $token = Str::random(48);
        $hours = max(1, (int) config('nodemail.confirm_link_hours', 48));
        DB::transaction(function () use ($user, $email, $token, $hours) {
            // Only the newest link works.
            DB::table('account_mail_confirmations')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
            DB::table('account_mail_confirmations')->insert([
                'id' => (string) Str::uuid(), 'user_id' => (string) $user->id, 'email' => $email, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours($hours), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $text = __("Open this link to confirm that this mail address is yours:\n:value\n\nThe link works once, for :hours hours.\nIf you did not ask for this, do nothing.", ['value' => url('/mail-confirm/'.$token), 'hours' => $hours])."\n";

        return $this->out->system($email, __('Confirm your mail address'), $text) ? null : __('The mail could not be sent. Try again later.');
    }

    /**
     * Opens a confirmation link. The address becomes the person's confirmed address. Returns a
     * sentence for the page.
     */
    public function confirm(string $token): string
    {
        if (! $this->ready()) {
            return __('That link is used or out of date.');
        }
        $row = DB::table('account_mail_confirmations')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->first();
        if ($row === null) {
            return __('That link is used or out of date.');
        }
        // The claim and the change happen together, so the link works once.
        return DB::transaction(function () use ($row) {
            $claimed = DB::table('account_mail_confirmations')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
            if ($claimed !== 1) {
                return __('That link is used or out of date.');
            }
            $user = DB::table('users')->where('id', $row->user_id)->first(['id', 'email']);
            if ($user === null) {
                return __('That link is used or out of date.');
            }
            if (mb_strtolower((string) $user->email) !== (string) $row->email) {
                if (DB::table('users')->where('email', $row->email)->where('id', '!=', $row->user_id)->exists()) {
                    return __('Another account uses that address now. Your address did not change.');
                }
                DB::table('users')->where('id', $row->user_id)->update(['email' => $row->email, 'email_verified_at' => now(), 'updated_at' => now()]);

                return __('Your new address is confirmed. Use it to sign in.');
            }
            DB::table('users')->where('id', $row->user_id)->update(['email_verified_at' => now(), 'updated_at' => now()]);

            return __('Your address is confirmed.');
        });
    }
}
