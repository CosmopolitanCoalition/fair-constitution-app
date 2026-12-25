<?php

namespace App\Services\Matrix\Bridges;

use App\Services\Household\HouseholdFiles;
use App\Services\Messages\DirectMessages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1118 - what a person does in a bridged chat: write, answer, send a file, change or take back a message,
 * put a sign on one, and read. Each goes to the room as the person, and the bridge takes it to the outside
 * service under the person's own name.
 *
 * What the person types goes out when they press Send. What the assistant writes waits for the approval card
 * first (PersonalActs, pac_message), so both come here only after the person's own yes.
 *
 * Each method returns null or a plain sentence that says why it cannot be done.
 */
class BridgeSender
{
    public function __construct(private readonly BridgeChats $chats, private readonly BridgeRoomClient $client) {}

    /** Where the message of an edit, a sign or a removal is kept, so a refusal of the service finds it. */
    public static function changeKey(string $eventId): string
    {
        return 'bridge:change:'.hash('sha256', $eventId);
    }

    /**
     * Sends a text, a file, or a file with a text. $key is an id the page makes for one press of Send: a second
     * press with it sends nothing again. A message that could not leave stays in the chat as failed.
     */
    public function send(string $uid, string $chatId, string $body, ?string $replyTo = null, ?UploadedFile $file = null, ?string $key = null): ?string
    {
        $chat = $this->chats->mine($uid, $chatId);
        if (($no = $this->closed($chat)) !== null) {
            return $no;
        }
        $body = trim($body);
        if ($body === '' && $file === null) {
            return __('Write the message first.');
        }
        if (mb_strlen($body) > BridgeChats::MAX_TEXT) {
            return __('That message is too long.');
        }
        $answered = null;
        if ($replyTo !== null) {
            $answered = DB::table('bridge_messages')->where('chat_id', $chatId)->where('id', $replyTo)->value('event_id');
            if ($answered === null) {
                return __('The message you answer is not in this chat.');
            }
        }
        $id = $key !== null && Str::isUuid($key) ? strtolower($key) : (string) Str::uuid();
        $known = DB::table('bridge_messages')->where('id', $id)->first(['chat_id']);
        if ($known !== null) {
            return $known->chat_id === $chat->id ? null : __('That message was not found.');
        }
        $media = null;
        $kind = 'text';
        if ($file !== null) {
            if (! $file->isValid() || $file->getSize() > DirectMessages::maxFileBytes()) {
                return __('A file here can have :mb MB at most.', ['mb' => DirectMessages::maxFileMb()]);
            }
            // The type is read from the bytes, never from what the browser says.
            $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
            $kind = match (strtok($mime, '/')) {
                'image' => 'image', 'video' => 'video', 'audio' => 'audio', default => 'file'
            };
            $size = $kind === 'image' ? @getimagesize($file->getRealPath()) : false;
            $name = HouseholdFiles::safeName((string) $file->getClientOriginalName());
            $stream = fopen($file->getRealPath(), 'rb');
            try {
                $url = $this->client->upload((string) $chat->mxid, $stream, $name, $mime);
            } catch (\Throwable $e) {
                report($e);

                return __('The file could not be stored. Try again.');
            } finally {
                is_resource($stream) && fclose($stream);
            }
            $media = ['url' => $url, 'name' => $name, 'mime' => $mime, 'bytes' => (int) $file->getSize(), 'width' => (int) ($size[0] ?? 0), 'height' => (int) ($size[1] ?? 0), 'seconds' => 0];
        }

        return $this->deliver($chat, $this->chats->draft($chat, $id, $kind, $body, $media, $answered));
    }

    /** Tries a failed message again. One that the outside service refused goes out as a new event; one that never left keeps its number. */
    public function again(string $uid, string $messageId): ?string
    {
        [$chat, $m] = $this->own($uid, $messageId);
        if ($m === null || $m->status !== 'failed' || $m->removed_at !== null) {
            return __('That message was not found.');
        }
        if (($no = $this->closed($chat)) !== null) {
            return $no;
        }
        // Claimed first, so two presses send once.
        if (DB::table('bridge_messages')->where('id', $m->id)->where('status', 'failed')->update(['status' => 'sending', 'error' => null, 'event_id' => null, 'updated_at' => now()]) !== 1) {
            return null;
        }

        return $this->deliver($chat, $m, $m->event_id !== null ? substr(hash('sha256', (string) $m->event_id), 0, 12) : '');
    }

    private function deliver(object $chat, object $m, string $again = ''): ?string
    {
        $body = $this->chats->open((string) $chat->id, $m->body_sealed);
        $content = ['msgtype' => 'm.text', 'body' => $body];
        $media = json_decode((string) $m->media, true);
        if (is_array($media)) {
            $content = ['msgtype' => 'm.'.$m->kind, 'body' => $body !== '' ? $body : $media['name'], 'filename' => $media['name'], 'url' => $media['url'],
                'info' => array_filter(['mimetype' => $media['mime'], 'size' => $media['bytes'], 'w' => $media['width'], 'h' => $media['height']])];
        }
        if ($m->reply_to !== null) {
            $content['m.relates_to'] = ['m.in_reply_to' => ['event_id' => $m->reply_to]];
        }
        $content[BridgeIntake::MARK] = $m->id;
        try {
            $event = $this->client->send((string) $chat->room_id, (string) $chat->mxid, 'm.room.message', $content, 'm-'.$m->id.$again);
        } catch (\Throwable $e) {
            report($e);
            DB::table('bridge_messages')->where('id', $m->id)->whereNull('event_id')->update(['status' => 'failed', 'error' => 'box', 'updated_at' => now()]);

            return null; // the message stands in the chat with the reason and the button to try again
        }
        // The echo of the chat server can be faster, and the bridge can have answered already.
        DB::table('bridge_messages')->where('id', $m->id)->whereNull('event_id')->update(['event_id' => $event, 'updated_at' => now()]);

        return null;
    }

    /** Changes the text of a message of the person. */
    public function edit(string $uid, string $messageId, string $body): ?string
    {
        [$chat, $m] = $this->own($uid, $messageId);
        $body = trim($body);
        if ($m === null || $m->event_id === null || $m->removed_at !== null || $m->kind !== 'text') {
            return __('That message cannot be changed.');
        }
        if ($body === '' || mb_strlen($body) > BridgeChats::MAX_TEXT) {
            return $body === '' ? __('Write the message first.') : __('That message is too long.');
        }

        return $this->closed($chat) ?? $this->change((string) $m->id, function () use ($chat, $m, $body) {
            $event = $this->client->send((string) $chat->room_id, (string) $chat->mxid, 'm.room.message', ['msgtype' => 'm.text', 'body' => '* '.$body,
                'm.new_content' => ['msgtype' => 'm.text', 'body' => $body], 'm.relates_to' => ['rel_type' => 'm.replace', 'event_id' => $m->event_id]], 'e-'.Str::uuid());
            $this->chats->edit((string) $chat->id, (string) $m->event_id, (string) $chat->mxid, $body, (int) now()->getTimestampMs());

            return $event;
        });
    }

    /** Takes a message of the person back, here and for the other people of the chat. */
    public function remove(string $uid, string $messageId): ?string
    {
        [$chat, $m] = $this->own($uid, $messageId);
        if ($m === null) {
            return __('That message was not found.');
        }
        if ($m->event_id === null) {
            // It never left this box.
            DB::table('bridge_messages')->where('id', $m->id)->update(['body_sealed' => null, 'media' => null, 'error' => null, 'removed_at' => now(), 'updated_at' => now()]);

            return null;
        }

        return $this->closed($chat) ?? $this->change((string) $m->id, function () use ($chat, $m) {
            $this->client->redact((string) $chat->room_id, (string) $chat->mxid, (string) $m->event_id, 'd-'.$m->id);
            $this->chats->remove((string) $chat->id, (string) $m->event_id);
        });
    }

    /** Puts a sign (an emoji) of the person on a message, or takes it back when it stands there already. */
    public function react(string $uid, string $messageId, string $mark): ?string
    {
        [$chat, $m] = $this->own($uid, $messageId, any: true);
        $mark = trim($mark);
        if ($m === null || $m->event_id === null || $m->removed_at !== null || $mark === '' || mb_strlen($mark) > 16 || preg_match('/[\s\p{L}\p{Cc}]/u', $mark) === 1) {
            return __('That sign cannot be put on this message.');
        }
        $there = DB::table('bridge_reactions')->where('chat_id', $chat->id)->where('target', $m->event_id)->where('sender', $chat->mxid)->where('mark', $mark)->value('event_id');

        return $this->closed($chat) ?? $this->change((string) $m->id, function () use ($chat, $m, $mark, $there) {
            if ($there !== null) {
                $this->client->redact((string) $chat->room_id, (string) $chat->mxid, (string) $there, 'x-'.Str::uuid());
                $this->chats->remove((string) $chat->id, (string) $there);

                return null;
            }
            $event = $this->client->send((string) $chat->room_id, (string) $chat->mxid, 'm.reaction',
                ['m.relates_to' => ['rel_type' => 'm.annotation', 'event_id' => $m->event_id, 'key' => $mark]], 'r-'.Str::uuid());
            $this->chats->react((string) $chat->id, $event, (string) $m->event_id, (string) $chat->mxid, $mark);

            return $event;
        });
    }

    /** The person read the chat on a page. The service hears it too, as when they read on the phone. */
    public function read(string $uid, string $chatId): bool
    {
        $chat = $this->chats->mine($uid, $chatId);
        if ($chat === null) {
            return false;
        }
        $last = DB::table('bridge_messages')->where('chat_id', $chatId)->where('direction', 'in')->whereNotNull('event_id')->orderByDesc('at_ms')->orderByDesc('id')->first(['event_id', 'at_ms']);
        if ($last !== null && (int) $last->at_ms > (int) $chat->read_ms) {
            $this->chats->readUpTo($chatId, (int) $last->at_ms);
            if ($chat->left_at === null) {
                // After the answer to the page: a slow chat server never holds the page.
                dispatch(fn () => rescue(fn () => app(BridgeRoomClient::class)->read((string) $chat->room_id, (string) $chat->mxid, (string) $last->event_id)))->afterResponse();
            }
        }

        return true;
    }

    /** Runs a change of a message that exists. The event of the change is remembered for a day. */
    private function change(string $messageId, \Closure $do): ?string
    {
        try {
            $event = $do();
        } catch (\Throwable $e) {
            report($e);

            return __('The change did not leave this box. Try again.');
        }
        DB::table('bridge_messages')->where('id', $messageId)->where('error', 'change')->update(['error' => null]);
        if (is_string($event) && $event !== '') {
            Cache::put(self::changeKey($event), $messageId, now()->addDay());
        }

        return null;
    }

    private function closed(?object $chat): ?string
    {
        return $chat === null ? __('That chat was not found.') : ($chat->left_at !== null ? __('You are no longer in this chat, so nothing can be sent.') : null);
    }

    /** @return array{0: ?object, 1: ?object} the chat and the message, both of this person. With $any also a message of another writer in the chat. */
    private function own(string $uid, string $messageId, bool $any = false): array
    {
        $m = Str::isUuid($messageId) && $this->chats->ready() ? DB::table('bridge_messages')->where('id', $messageId)->where('user_id', $uid)->first() : null;
        if ($m === null || (! $any && $m->direction !== 'out')) {
            return [null, null];
        }

        return [$this->chats->mine($uid, (string) $m->chat_id), $m];
    }
}
