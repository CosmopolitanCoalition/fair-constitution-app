<?php

namespace App\Services\NodeMail;

use App\Support\ReaderLanguage;
use App\Jobs\SendPasswordLink;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane node-mail (W-0683): "Forgot password" on the sign-in page.
 *
 * A person enters an address. The answer on the page is always the same sentence, so the page says
 * nothing about whether the address has an account. When the node can send mail and the address
 * belongs to a person whose address is confirmed, a one-use link goes to it. The link is a row of
 * the existing account_reset_links and is opened by the existing reset page (ResetLinkController):
 * it works once, ends at its time, sets the new password and ends every session of the person.
 *
 * The request itself is only counted. The lookup and the mail run apart from it (SendPasswordLink), so
 * the page answers in the same time for every address.
 *
 * Each request is counted by the address and by the sender's network address (both kept as hashes
 * only). Over either limit nothing is sent, and the answer stays the same.
 */
class PasswordResetByMail
{
    /** The one sentence the page shows after any request. */
    public const ANSWER = 'If that address belongs to an account with a confirmed address, a link to set a new password is on its way. Look in your mail.';

    public function __construct(
        private readonly NodeMailOut $out,
        private readonly NodeMailSettings $settings,
    ) {}

    public function ready(): bool
    {
        return Schema::hasTable('account_reset_requests') && Schema::hasTable('account_reset_links');
    }

    /** Can this node send the link by mail? When it cannot, the page says the operator can issue one. */
    public function available(): bool
    {
        return $this->ready() && $this->out->canSend();
    }

    /** Takes one request. It returns nothing: the caller shows ANSWER whatever happened here. */
    public function ask(string $email, string $sender): void
    {
        if (! $this->ready()) {
            return;
        }
        $email = mb_strtolower(trim($email));
        $addressHash = hash('sha256', 'reset-address|'.$email);
        $senderHash = hash('sha256', 'reset-sender|'.$sender);
        $since = now()->subHour();
        $byAddress = DB::table('account_reset_requests')->where('address_hash', $addressHash)->where('created_at', '>', $since)->count();
        $bySender = DB::table('account_reset_requests')->where('sender_hash', $senderHash)->where('created_at', '>', $since)->count();
        $requestId = (string) Str::uuid();
        DB::table('account_reset_requests')->insert([
            'id' => $requestId, 'address_hash' => $addressHash, 'sender_hash' => $senderHash, 'sent' => false, 'created_at' => now(),
        ]);
        if ($byAddress >= $this->settings->limit('reset_per_address_hour') || $bySender >= $this->settings->limit('reset_per_sender_hour')) {
            return;
        }
        SendPasswordLink::dispatch($email, $requestId);
    }

    /** The part that runs apart from the page: finds the person and mails the link. */
    public function deliver(string $email, string $requestId): void
    {
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! $this->out->canSend()) {
            return;
        }
        $person = RealPeople::byEmail($email);
        if ($person === null || empty($person->email_verified_at) || (string) ($person->status ?? 'registered') === 'closed') {
            return;
        }

        $token = Str::random(48);
        $minutes = $this->settings->limit('reset_link_minutes');
        $uid = (string) $person->id;
        DB::transaction(function () use ($uid, $token, $minutes) {
            // An earlier link the person asked for by mail ends when a new one is made.
            DB::table('account_reset_links')->where('user_id', $uid)->where('issued_by', $uid)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
            DB::table('account_reset_links')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $uid, 'token_hash' => hash('sha256', $token), 'issued_by' => $uid,
                'clears_second_factor' => false, 'expires_at' => now()->addMinutes($minutes), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        // Lane reader-language: a queue worker sends this mail. It is written in the language of the person, not of the worker.
        [$subject, $text] = ReaderLanguage::as($person, fn () => [__('Set a new password'),
            __("Someone asked to set a new password for your account on this box.\n\nOpen this link to set a new password. It works once, for :minutes minutes:\n:value\n\nSetting a new password signs you out everywhere.\nIf you did not ask for this, do nothing. Your password stays the same.", ['minutes' => $minutes, 'value' => url('/reset/'.$token)])."\n"]);
        if ($this->out->system((string) $person->email, $subject, $text)) {
            DB::table('account_reset_requests')->where('id', $requestId)->update(['sent' => true]);
        }
    }
}
