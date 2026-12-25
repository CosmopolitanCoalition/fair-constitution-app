<?php

namespace App\Services\Matrix\Bridges;

use App\Services\Notifications\AppNotificationService;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifier\NoticeBridge;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - the notice on a person's devices for a new message of a bridged chat. It follows the rules of the
 * notice of an outside text (OutsideNotice): the switch of the device, the switch and the quiet hours of the
 * person. The outbox holds ids only, and the words are made when the notice is sent. The name and the text
 * are in it only when the person turned previews on.
 */
class BridgeNotice
{
    public const FRESH_MINUTES = 120;

    public function __construct(private readonly AppNotificationService $outbox, private readonly NotificationSettings $settings) {}

    /** The page that opens the chat inside the one list of messages. */
    public static function path(string $chatId): string
    {
        return '/messages?bridge='.$chatId;
    }

    public static function event(string $messageId): string
    {
        return 'bridge:'.$messageId;
    }

    /** @return array{path: string, bridge_message_id: string} */
    public static function context(string $chatId, string $messageId): array
    {
        return ['path' => self::path($chatId), 'bridge_message_id' => $messageId];
    }

    /** Puts one notice in the outbox of the owner of the chat. It never stops the message itself. */
    public function raise(string $userId, string $chatId, string $messageId, int $atMs): bool
    {
        try {
            if ($atMs < now()->subMinutes(self::FRESH_MINUTES)->getTimestampMs() || ! Schema::hasTable('web_push_subscriptions') || ! Schema::hasTable('web_push_deliveries')) {
                return false;
            }
            if (rescue(fn () => app(NoticeBridge::class)->bridged($userId, $chatId, $messageId), false)) {
                return true;
            }

            return $this->outbox->toPerson($userId, 'messages', self::event($messageId), self::context($chatId, $messageId)) > 0;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The words at the moment of sending, or null when the person read the chat already or the message is gone.
     *
     * @param  array<string, mixed>  $context
     */
    public function payload(object $delivery, object $device, array $context): ?array
    {
        $id = (string) ($context['bridge_message_id'] ?? '');
        $uid = (string) $device->user_id;
        $m = Str::isUuid($id) && Schema::hasTable('bridge_messages')
            ? DB::table('bridge_messages')->where('id', $id)->where('user_id', $uid)->where('direction', 'in')->whereNull('removed_at')->first() : null;
        $chat = $m === null ? null : DB::table('bridge_chats')->where('id', $m->chat_id)->where('user_id', $uid)->first();
        if ($chat === null || $chat->muted_at !== null || (int) $chat->read_ms >= (int) $m->at_ms) {
            return null;
        }
        $words = __('You have a new message in :name.', ['name' => BridgeCatalog::SERVICES[$chat->service]['name'] ?? $chat->service]);
        if ($m->kind === 'call') {
            // A bridge carries no call. The notice says where to answer.
            $words = __('Someone calls you on :name. Answer on your phone.', ['name' => BridgeCatalog::SERVICES[$chat->service]['name'] ?? $chat->service]);
        }
        $notice = ['url' => self::path((string) $chat->id), 'tag' => 'wos-'.$delivery->event_key, 'title' => $m->kind === 'call' ? __('Incoming call') : __('New message'), 'body' => $words];
        if (! ($this->settings->of($uid)['previews'] ?? false)) {
            return $notice;
        }
        $who = (string) (DB::table('bridge_members')->where('chat_id', $chat->id)->where('mxid', $m->sender)->value('name') ?: $chat->title);
        $title = $chat->kind === 'group' && $chat->title !== '' && $chat->title !== $who ? $who.' · '.$chat->title : $who;
        $text = $m->kind === 'call' ? '' : BridgeChats::preview((string) $m->kind, $m->body_sealed === null ? '' : (string) SecretVault::open('bridge:'.$chat->id, (string) $m->body_sealed), $m->media);

        return ['title' => $title !== '' ? Str::limit($title, 60) : __('New message'), 'body' => $text !== '' ? Str::limit($text, 120) : $words] + $notice;
    }
}
