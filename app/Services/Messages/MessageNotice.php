<?php

namespace App\Services\Messages;

use App\Services\Household\Households;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane messages-across (W-0548): the notice on a person's devices for a new message.
 *
 * A new message in a sealed conversation puts one notice in the outbox for each other member of
 * this node (AppNotificationService). The outbox applies the device switch, the person's own
 * switch and the person's quiet hours. A member who muted the conversation, who left it, or who
 * blocked the writer gets no notice.
 *
 * The outbox row holds ids only. The words of the notice are made at the moment it is sent
 * (payload()), after the membership, the mute and the message are checked again. The text of the
 * message is in the notice only when the person turned previews on. Otherwise the notice says
 * only that a new message came.
 */
class MessageNotice
{
    private ?bool $ready = null;

    public function __construct(
        private readonly AppNotificationService $outbox,
        private readonly NotificationSettings $settings,
        private readonly MessagePrivacy $privacy,
        private readonly Households $households,
    ) {}

    /** True when this node has the device and outbox tables. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('web_push_subscriptions') && Schema::hasTable('web_push_deliveries');
    }

    /**
     * Puts the notice of a new message in the outbox for every member who should get it.
     * $senderId is null when the writer is on another node. Returns the number of devices.
     */
    public function newMessage(string $conversationId, string $messageId, ?string $senderId): int
    {
        // Lane notifier-join: each notice is a P2 signal of the one notifier. A box without its tables keeps the outbox path.
        return $this->tell($conversationId, $messageId, $senderId,
            fn ($bridge, string $uid) => $bridge->message($uid, $conversationId, $messageId),
            fn (string $uid) => $this->outbox->toPerson($uid, 'messages', 'dm:'.$messageId, $this->context($conversationId, $messageId)));
    }

    /**
     * W-0548: a person started a call in a conversation. The other members of this node get a call
     * notice that rings and opens the conversation with the call. One conversation rings a person
     * once a minute at most. Returns the number of devices.
     */
    public function newCall(string $conversationId, string $messageId, string $callerId): int
    {
        $event = 'dmcall:'.$conversationId.':'.intdiv(now()->getTimestamp(), 60);

        return $this->tell($conversationId, $messageId, $callerId,
            fn ($bridge, string $uid) => $bridge->conversationCall($uid, $conversationId, $messageId),
            fn (string $uid) => $this->outbox->toPerson($uid, 'calls', $event, $this->context($conversationId, $messageId), now()->addMinutes(2)));
    }

    /** @return array{path: string, dm_conversation_id: string, dm_message_id: string} */
    private function context(string $conversationId, string $messageId): array
    {
        return ['path' => '/messages?open='.$conversationId, 'dm_conversation_id' => $conversationId, 'dm_message_id' => $messageId];
    }

    /** Tells every member of this node who should know of a message or a call: by the notifier, else by the outbox. */
    private function tell(string $conversationId, string $messageId, ?string $senderId, \Closure $signal, \Closure $queue): int
    {
        if (! $this->ready() || ! Str::isUuid($conversationId) || ! Str::isUuid($messageId)) {
            return 0;
        }
        $kind = DB::table('dm_conversations')->where('id', $conversationId)->value('kind');
        $members = DB::table('dm_members')->where('conversation_id', $conversationId)->whereNotNull('user_id')
            ->whereNull('left_at')->whereNull('muted_at')
            ->when($senderId !== null, fn ($q) => $q->where('user_id', '!=', $senderId))
            ->limit(max(2, (int) config('messages.group_max', 50)) + 1)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        if ($members === []) {
            return 0;
        }
        // In a group a person who blocked the writer is not told of the writer's messages.
        $refusing = $senderId !== null && $kind === 'group'
            ? DB::table('dm_blocks')->whereIn('user_id', $members)->where('blocked_user_id', $senderId)->pluck('user_id')->map(fn ($v) => (string) $v)->all()
            : [];
        $devices = 0;
        $bridge = app(\App\Services\Notifier\NoticeBridge::class);
        foreach (array_diff($members, $refusing) as $uid) {
            try {
                if ($signal($bridge, $uid)) {
                    $devices++;

                    continue;
                }
            } catch (\Throwable $e) {
                report($e);
            }
            try {
                $devices += $queue($uid);
            } catch (\Throwable $e) {
                // A notice that cannot be queued never stops the message itself.
                report($e);
            }
        }

        return $devices;
    }

    /**
     * The words of one notice at the moment it is sent, or null when it must not be sent any more:
     * the person left the conversation, muted it, or the message was taken back.
     *
     * @param  array<string, mixed>  $context
     */
    public function payload(object $delivery, object $device, array $context): ?array
    {
        $cid = (string) ($context['dm_conversation_id'] ?? '');
        $mid = (string) ($context['dm_message_id'] ?? '');
        $uid = (string) $device->user_id;
        if (! Str::isUuid($cid) || ! Str::isUuid($mid) || ! Schema::hasTable('dm_messages')) {
            return null;
        }
        $member = DB::table('dm_members')->where('conversation_id', $cid)->where('user_id', $uid)->whereNull('left_at')->first(['muted_at']);
        $conversation = $member !== null && $member->muted_at === null ? DB::table('dm_conversations')->where('id', $cid)->first(['id', 'kind', 'title', 'household_id']) : null;
        if ($conversation === null) {
            return null;
        }
        // A group of a household is open only while the person is in that household.
        if ($conversation->household_id !== null && (! Schema::hasTable('household_members') || ! $this->households->membership($uid, (string) $conversation->household_id))) {
            return null;
        }
        $message = DB::table('dm_messages')->where('id', $mid)->where('conversation_id', $cid)->whereNull('deleted_at')->first(['kind', 'sender_label', 'sender_user_id', 'body_sealed']);
        if ($message === null) {
            return null;
        }
        if ($message->sender_user_id !== null && DB::table('dm_blocks')->where('user_id', $uid)->where('blocked_user_id', $message->sender_user_id)->exists()) {
            return null;
        }
        $notice = ['url' => '/messages?open='.$cid, 'tag' => 'wos-'.$delivery->event_key];
        $previews = (bool) ($this->settings->of($uid)['previews'] ?? false);
        if ($delivery->category === 'calls') {
            // W-0548: a call rings with two buttons. The name of the caller follows the person's preview choice.
            return ['url' => '/messages?open='.$cid.'&call=1', 'tag' => 'wos-call-'.$cid, 'title' => __('Incoming call'),
                'body' => $previews ? __(':name is calling you.', ['name' => Str::limit((string) $message->sender_label, 60)]) : __('Someone is calling you.'),
                'kind' => 'call', 'urgent' => true, 'answer' => __('Open the call'), 'dismiss' => __('Not now')];
        }
        if (! $previews) {
            return $notice + ['title' => __('New message'), 'body' => __('You have a new message.')];
        }
        $who = Str::limit((string) $message->sender_label, 60);
        $title = $conversation->kind === 'group' && (string) $conversation->title !== '' ? Str::limit((string) $conversation->title, 60).': '.$who : $who;
        $body = match ((string) $message->kind) {
            'file' => __('Sent a file.'),
            'call' => __('Started a call.'),
            default => Str::limit($this->privacy->open($cid, $message->body_sealed), 120),
        };

        return $notice + ['title' => $title, 'body' => $body !== '' ? $body : __('You have a new message.')];
    }
}
