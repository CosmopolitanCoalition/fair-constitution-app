<?php

namespace App\Services\Outside;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Email through the mail account a person already connected. This node runs no mail server.
 *
 * Inbound: the account copy (AccountSync) and the mail API fill mail_messages. This adapter reads
 * new rows from there, a bounded batch at a time, and keeps its place on the channel row. Only mail
 * from a contact card, or from an address the person already talks with, becomes a thread message.
 *
 * Outbound: a reply is filed in mail_drafts as "pending", which is the mail approval list. The yes
 * moves it to "approved". The person's own mail sender (a key with mail:send) delivers approved
 * drafts and marks them sent, as it does for every other draft.
 */
class EmailChannel implements ChannelAdapter
{
    /** How many mail rows one read takes. */
    private const BATCH = 200;

    public function kind(): string
    {
        return 'email';
    }

    public function describe(?object $channel = null): array
    {
        $ready = $channel !== null && (string) ($channel->account ?? '') !== '';

        return ['kind' => 'email', 'webhook' => false, 'calls' => 'none', 'ready' => $ready, 'state' => $ready ? 'ready' : 'needs_account'];
    }

    /** Mail does not arrive by webhook, so no request is ever accepted. */
    public function verify(Request $request, object $channel): bool
    {
        return false;
    }

    public function receive(object $channel, ?Request $request = null): array
    {
        $uid = (string) $channel->user_id;
        $rows = DB::table('mail_messages')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('from_email')
            ->when((string) ($channel->account ?? '') !== '', fn ($q) => $q->where('account', $channel->account))
            ->when($channel->collected_at ?? null, fn ($q, $at) => $q->where('received_at', '>=', $at))
            ->orderBy('received_at')->limit(self::BATCH)
            ->get(['id', 'from_name', 'from_email', 'subject', 'preview', 'body', 'received_at']);
        if ($rows->isEmpty()) {
            return [];
        }
        // The place is kept on the channel row. The last row is read again next time and stored once.
        DB::table('outside_channels')->where('id', $channel->id)->update(['collected_at' => $rows->last()->received_at, 'updated_at' => now()]);

        $lower = fn ($v) => mb_strtolower(trim((string) $v));
        $cards = DB::table('crm_contacts')->where('user_id', $uid)->whereNull('deleted_at')->whereNotNull('email')
            ->where('contact_class', '!=', 'blocked')->limit(5000)->pluck('email')->map($lower)->flip();
        $talking = DB::table('outside_threads')->where('user_id', $uid)->where('channel_kind', 'email')
            ->orderByDesc('last_at')->limit(5000)->pluck('address')->flip();

        $out = [];
        foreach ($rows as $m) {
            $from = $lower($m->from_email);
            if (! $cards->has($from) && ! $talking->has($from)) {
                continue;
            }
            $out[] = [
                'address' => $from, 'name' => $m->from_name, 'subject' => $m->subject,
                'body' => (string) ($m->body ?? $m->preview ?? ''), 'external_id' => (string) $m->id, 'at' => $m->received_at,
            ];
        }

        return $out;
    }

    /** Files the reply in the mail approval list. */
    public function hold(object $channel, object $thread, object $message): array
    {
        // The newest message from the other side gives the subject and the id the reply answers.
        $last = DB::table('outside_messages')->where('thread_id', $thread->id)->where('direction', 'in')->whereNotNull('external_id')
            ->orderByDesc('created_at')->first(['external_id', 'subject']);
        $mail = $last ? DB::table('mail_messages')->where('id', $last->external_id)->where('user_id', $thread->user_id)->first(['account', 'external_id', 'subject']) : null;
        $subject = trim((string) ($message->subject ?? ''));
        if ($subject === '') {
            $about = trim((string) ($mail->subject ?? $last->subject ?? ''));
            $subject = $about === '' ? 'Message' : (preg_match('/^re:/i', $about) ? $about : 'Re: '.$about);
        }
        $id = (string) Str::uuid();
        DB::table('mail_drafts')->insert([
            'id' => $id, 'user_id' => $thread->user_id, 'account' => $mail->account ?? $channel->account,
            'to_addresses' => json_encode([(string) $thread->address]), 'subject' => mb_substr($subject, 0, 400), 'body' => (string) $message->body,
            'in_reply_to' => $mail->external_id ?? null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['mail_draft_id' => $id, 'subject' => mb_substr($subject, 0, 400)];
    }

    /** The owner's yes: the draft moves to "approved". The mail sender delivers it from there. */
    public function send(object $channel, object $thread, object $message): array
    {
        if (empty($message->mail_draft_id)) {
            return ['state' => 'failed', 'error' => __('The draft of this message is gone.')];
        }
        $draft = DB::table('mail_drafts')->where('id', $message->mail_draft_id)->where('user_id', $message->user_id);
        (clone $draft)->where('status', 'pending')->update(['status' => 'approved', 'approved_at' => now(), 'updated_at' => now()]);
        $state = (clone $draft)->value('status');

        return match ($state) {
            'approved' => ['state' => 'approved'],
            'sent' => ['state' => 'sent'],
            'rejected' => ['state' => 'rejected'],
            default => ['state' => 'failed', 'error' => __('The draft of this message is gone.')],
        };
    }

    public function withdraw(object $message): void
    {
        if (! empty($message->mail_draft_id)) {
            DB::table('mail_drafts')->where('id', $message->mail_draft_id)->where('user_id', $message->user_id)->where('status', 'pending')
                ->update(['status' => 'rejected', 'updated_at' => now()]);
        }
    }

    /** The draft may be approved, rejected or marked sent elsewhere. Its state is the message's state. */
    public function status(object $message): ?string
    {
        if (empty($message->mail_draft_id)) {
            return null;
        }
        $state = DB::table('mail_drafts')->where('id', $message->mail_draft_id)->where('user_id', $message->user_id)->value('status');

        return in_array($state, ['pending', 'approved', 'sent', 'rejected'], true) ? $state : null;
    }

    public function call(object $channel, object $thread): array
    {
        return ['state' => 'not_a_telephone'];
    }
}
