<?php

namespace App\Services\Outside;

use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifier\NoticeBridge;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0547, W-0548: the notice on a person's devices when someone who has no node writes or calls:
 * a new text, a new mail of a conversation, a missed call and a voicemail.
 *
 * It follows the same rules as the notice of a message between two people of the mesh: the switch
 * of the device, the switch and the quiet hours of the person. The outbox holds ids only. The words
 * are made when the notice is sent. The name and the text are in it only when the person turned
 * previews on, and never for a contact in the locked area.
 *
 * Mail that is older than FRESH_MINUTES gives no notice, so a mailbox that is connected today does
 * not ring for the mail of last week.
 */
class OutsideNotice
{
    public const FRESH_MINUTES = 120;

    public function __construct(
        private readonly AppNotificationService $outbox,
        private readonly NotificationSettings $settings,
    ) {}

    /** The page that opens the conversation inside the one list of messages. */
    public static function path(string $threadId): string
    {
        return '/messages?outside='.$threadId;
    }

    /**
     * Puts one notice in the outbox for the owner of a thread. It never stops the message or the call
     * itself. $again names a second event of the same row: the voicemail that arrives after a missed call.
     */
    public function raise(string $userId, string $threadId, string $messageId, mixed $at = null, string $again = ''): bool
    {
        try {
            if (! Schema::hasTable('web_push_subscriptions') || ! Schema::hasTable('web_push_deliveries')
                || ($at !== null && CarbonImmutable::parse($at)->lessThan(now()->subMinutes(self::FRESH_MINUTES)))) {
                return false;
            }
            if (! $this->known($threadId)) {
                return false;
            }
            if (rescue(fn () => app(NoticeBridge::class)->outside($userId, $threadId, $messageId, $again), false)) {
                return true;
            }

            return $this->outbox->toPerson($userId, 'messages', self::event($messageId, $again), self::context($threadId, $messageId)) > 0;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A text and a call always give a notice. A mail gives one only when its sender is in the contacts or
     * the person wrote to that address before, so a newsletter never rings a phone.
     */
    private function known(string $threadId): bool
    {
        $thread = DB::table('outside_threads')->where('id', $threadId)->first(['channel_kind', 'contact_id']);

        return $thread !== null && ($thread->channel_kind !== 'email' || $thread->contact_id !== null
            || DB::table('outside_messages')->where('thread_id', $threadId)->where('direction', 'out')->whereIn('status', ['approved', 'sent'])->exists());
    }

    public static function event(string $messageId, string $again = ''): string
    {
        return 'outside:'.$messageId.($again !== '' ? ':'.$again : '');
    }

    /** @return array{path: string, outside_message_id: string} */
    public static function context(string $threadId, string $messageId): array
    {
        return ['path' => self::path($threadId), 'outside_message_id' => $messageId];
    }

    /**
     * The words of one notice at the moment it is sent, or null when it must not be sent any more: the
     * message is gone, or the person read the conversation already.
     *
     * @param  array<string, mixed>  $context
     */
    public function payload(object $delivery, object $device, array $context): ?array
    {
        $id = (string) ($context['outside_message_id'] ?? '');
        $uid = (string) $device->user_id;
        $m = Str::isUuid($id) && Schema::hasTable('outside_messages')
            ? DB::table('outside_messages')->where('id', $id)->where('user_id', $uid)->where('direction', 'in')->first(['thread_id', 'kind', 'subject', 'body', 'status']) : null;
        $thread = $m === null ? null : DB::table('outside_threads')->where('id', $m->thread_id)->where('user_id', $uid)->first();
        if ($thread === null || (int) $thread->unread === 0) {
            return null;
        }
        $phone = $thread->channel_kind === 'telephone';
        [$title, $words] = match (true) {
            $m->kind === 'call' && $m->status === 'voicemail' => [__('New voicemail'), __('Someone left you a voicemail.')],
            $m->kind === 'call' => [__('Missed call'), __('You missed a call.')],
            $phone => [__('New text message'), __('You have a new text message.')],
            default => [__('New mail'), __('You have a new mail.')],
        };
        $notice = ['url' => self::path((string) $thread->id), 'tag' => 'wos-'.$delivery->event_key, 'title' => $title, 'body' => $words];
        if (! ($this->settings->of($uid)['previews'] ?? false) || $this->locked($uid, $thread->contact_id)) {
            return $notice;
        }
        $who = Str::limit((string) ($thread->name ?: $thread->address), 60);
        if ($m->kind === 'call') {
            return ['body' => $who] + $notice;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($phone ? $m->body : ($m->subject ?: $m->body))));

        return ['title' => $who, 'body' => $text !== '' ? Str::limit($text, 120) : $words] + $notice;
    }

    /** A contact in the locked area is never named. When the locks cannot be read, no name is given. */
    private function locked(string $uid, mixed $contactId): bool
    {
        if ($contactId === null) {
            return false;
        }

        return (bool) rescue(fn () => ! DB::table('crm_contacts')->where('id', $contactId)->where('user_id', $uid)
            ->tap(fn ($q) => app(LockedAnswers::class)->filter($q, $uid, 'contact', 'id', true))->exists(), true);
    }
}
