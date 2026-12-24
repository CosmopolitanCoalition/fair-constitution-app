<?php

namespace App\Services\Mailboxes;

use App\Services\NodeMail\NodeMailOut;
use App\Services\Notifier\Notifier;
use App\Services\Outside\OutsideThreads;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0547: sends the approved mail of the connected mailboxes through their own sending servers.
 *
 * The rule of the approval list holds here too: only a draft with the state "approved" is sent, and
 * only its owner makes it so, in a signed-in session. A server that is away is tried again after a
 * growing wait, MAX_TRIES times. A draft that cannot leave goes back to the approval list with the
 * reason. When the server gave no answer after it had the whole mail, the mail may have left, so it is
 * not tried again by itself.
 */
class MailboxOut
{
    public const MAX_TRIES = 5;

    private const BATCH = 50;

    public function __construct(private readonly Mailboxes $boxes, private readonly SmtpSender $smtp) {}

    /** Sends one bounded batch. Returns how many were sent. */
    public function sweep(): int
    {
        if (! Mailboxes::ready() || ! Schema::hasTable('node_mail_log')) {
            return 0;
        }
        $sent = 0;
        $drafts = DB::table('mail_drafts')->where('status', 'approved')->where('account', 'like', Mailboxes::PREFIX.'%')
            ->orderBy('approved_at')->limit(self::BATCH)->get();
        foreach ($drafts as $draft) {
            $sent += $this->sendDraft($draft) === 'sent' ? 1 : 0;
        }

        return $sent;
    }

    /** Sends one approved draft. The answer is sent, waiting (tried again later) or failed. */
    public function sendDraft(object $draft): string
    {
        // Two runs never hold one draft. The state is read again under the lock.
        $lock = Cache::lock('mailbox-send:'.$draft->id, 600);
        if (! $lock->get()) {
            return 'waiting';
        }
        try {
            $draft = DB::table('mail_drafts')->where('id', $draft->id)->where('status', 'approved')->first();

            // Lane reader-language: the clock sends the mail. The reason of a failure is in the language of its owner.
            return $draft === null ? 'failed' : \App\Support\ReaderLanguage::as((string) $draft->user_id, fn () => $this->deliver($draft));
        } finally {
            $lock->release();
        }
    }

    private function deliver(object $draft): string
    {
        $uid = (string) $draft->user_id;
        $box = $this->boxes->byAccount($uid, (string) $draft->account);
        if ($box === null || ! (bool) $box->enabled || $box->smtp_secret_id === null) {
            return $this->fail($draft, $box === null ? __('The mailbox of this mail is not connected any more.')
                : ((bool) $box->enabled ? __('This mailbox only reads mail. Add a sending server to it.') : __('This mailbox is stopped. Start it first.')));
        }
        $failed = DB::table('node_mail_log')->where('draft_id', $draft->id)->where('outcome', 'failed')
            ->when(! empty($draft->approved_at), fn ($q) => $q->where('created_at', '>=', $draft->approved_at))->orderByDesc('created_at')->limit(self::MAX_TRIES)->pluck('created_at');
        $tries = $failed->count();
        if ($tries > 0 && now()->subMinutes(2 ** $tries)->lt($failed->first())) {
            return 'waiting';
        }
        $open = $this->boxes->open($uid, (string) $box->smtp_secret_id, 'smtp');
        if ($open === null) {
            return $this->fail($draft, __('The password of this mailbox could not be opened. Connect the mailbox again.'));
        }
        $to = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) json_decode((string) $draft->to_addresses, true)))));
        if ($to === []) {
            return $this->fail($draft, __('This mail names no address.'));
        }
        try {
            $raw = NodeMailOut::build($draft, (string) $box->address, $to)->toString();
        } catch (\Throwable) {
            return $this->fail($draft, __('An address of this mail is not written right.'));
        }
        $r = $this->smtp->send($open['host'], $open['port'], $open['user'], $open['password'], (string) $box->address, $to, $raw);
        if ($r['state'] === 'sent') {
            foreach ($to as $address) {
                $this->log($draft, 'sent', ['peer' => mb_substr($address, 0, 255), 'local' => mb_substr((string) $box->address, 0, 255), 'way' => 'mailbox']);
            }
            DB::table('mail_drafts')->where('id', $draft->id)->where('status', 'approved')->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);

            return 'sent';
        }

        return $this->fail($draft, $r['message'], $r['state'] !== 'later' || $tries + 1 >= self::MAX_TRIES);
    }

    private function fail(object $draft, string $note, bool $final = true): string
    {
        $this->log($draft, 'failed', ['note' => mb_substr($note, 0, 200)]);
        if (! $final) {
            return 'waiting';
        }
        // The owner sees the reason and decides again.
        DB::table('mail_drafts')->where('id', $draft->id)->where('status', 'approved')->update(['status' => 'pending', 'updated_at' => now()]);
        OutsideThreads::mailFailed((string) $draft->id, $note);
        rescue(fn () => app(Notifier::class)->toPerson((string) $draft->user_id, 'mail', 3, fn () => __('A mail you approved did not go out'), $note, 'mail-failed:'.$draft->id), null, false);

        return 'failed';
    }

    /** @param array<string, mixed> $more */
    private function log(object $draft, string $outcome, array $more): void
    {
        DB::table('node_mail_log')->insert($more + [
            'id' => (string) Str::uuid(), 'direction' => 'out', 'user_id' => (string) $draft->user_id, 'outcome' => $outcome,
            'draft_id' => (string) $draft->id, 'bytes' => 0, 'created_at' => now(),
        ]);
    }
}
