<?php

namespace App\Services\Matrix\Bridges;

use App\Jobs\Matrix\ReadBridgeRoomJob;
use App\Models\MatrixIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - takes what happens in a bridged room into the tables of the bridged chats.
 *
 * The chat server sends each room event to the app (AppServiceController). An event of a room that is a
 * chat here is stored at once, one time per event id. A bridge that invites a person into a new room makes
 * a job (ReadBridgeRoomJob): the job reads the room from the chat server, ties it to its owner and takes
 * the messages that came before. The same job repairs a chat whose event could not be stored.
 *
 * Whose chat it is: the person the bridge invited. A room counts only when a bridge of this box made it
 * and when it stays on this box (m.federate is false). The names of the bridges belong to their
 * registrations, so nobody else can make such a room.
 */
class BridgeIntake
{
    /** The mark in a message that was written here. The echo of the chat server finds its row by it. */
    public const MARK = 'org.statecraft.message';

    /** How many pages of a hundred events one reading of a room takes at most. */
    private const PAGES = 10;

    private const KINDS = ['m.text' => 'text', 'm.emote' => 'text', 'm.notice' => 'notice', 'm.image' => 'image', 'm.video' => 'video',
        'm.audio' => 'audio', 'm.file' => 'file', 'm.location' => 'location'];

    private bool $ready = false;

    public function __construct(private readonly BridgeChats $chats, private readonly BridgeRoomClient $client) {}

    public function ready(): bool
    {
        return $this->ready = $this->ready || Schema::hasTable('bridge_chats');
    }

    /** One room event of the chat server. An event that cannot be stored never stops the others: its room is read again. */
    public function event(array $event): void
    {
        $room = $event['room_id'] ?? null;
        if (! is_string($room) || $room === '' || ! $this->ready()) {
            return;
        }
        $rows = DB::table('bridge_chats')->where('room_id', $room)->get();
        // Also for a room that is here already: a second person of the box can come into the same Discord channel.
        if (! $rows->contains('mxid', $event['state_key'] ?? '')) {
            $this->invitation($room, $event);
        }
        foreach ($rows as $chat) {
            try {
                $this->apply($chat, $event);
            } catch (\Throwable $e) {
                report($e);
                ReadBridgeRoomJob::request($room, (string) $chat->mxid);
            }
        }
    }

    /** A bridge asks a person of this box into a room that is no chat of that person yet. */
    private function invitation(string $room, array $event): void
    {
        $who = (string) ($event['state_key'] ?? '');
        if (($event['type'] ?? '') === 'm.room.member' && ($event['content']['membership'] ?? '') === 'invite'
            && self::service((string) ($event['sender'] ?? '')) !== null && self::userOf($who) !== null) {
            ReadBridgeRoomJob::request($room, $who);
        }
    }

    /**
     * Reads every bridged room of a person again: after the box was restored, or was off for long. The rooms the
     * app itself made are left out. Returns how many rooms are read by the queue.
     */
    public function readAll(string $mxid): int
    {
        if (! $this->ready() || self::userOf($mxid) === null) {
            return 0;
        }
        $n = 0;
        foreach (array_chunk($this->client->joinedRooms($mxid), 200) as $rooms) {
            $own = DB::table('matrix_rooms')->whereIn('matrix_room_id', $rooms)->pluck('matrix_room_id')->all();
            foreach (array_diff($rooms, $own) as $room) {
                ReadBridgeRoomJob::request($room, $mxid);
                $n++;
            }
        }

        return $n;
    }

    /** Receipts arrive apart from the room events, and they are not kept by the chat server's log. */
    public function receipt(array $event): void
    {
        $room = $event['room_id'] ?? null;
        if (($event['type'] ?? '') !== 'm.receipt' || ! is_string($room) || ! $this->ready()) {
            return;
        }
        foreach (DB::table('bridge_chats')->where('room_id', $room)->get() as $chat) {
            foreach (array_slice((array) ($event['content'] ?? []), 0, 100, true) as $eventId => $kinds) {
                foreach (['m.read', 'm.read.private'] as $kind) {
                    foreach (array_slice((array) ($kinds[$kind] ?? []), 0, 200, true) as $mxid => $data) {
                        $this->wasRead($chat, (string) $eventId, (string) $mxid, (int) ($data['ts'] ?? 0));
                    }
                }
            }
        }
    }

    /** The owner read on another device: the chat is read here too. The other person of a direct chat read: the messages of the owner say so. */
    private function wasRead(object $chat, string $eventId, string $mxid, int $ts): void
    {
        $at = DB::table('bridge_messages')->where('chat_id', $chat->id)->where('event_id', $eventId)->value('at_ms');
        if ($at === null) {
            return;
        }
        if ($mxid === $chat->mxid) {
            $this->chats->readUpTo((string) $chat->id, (int) $at);
        } elseif ($chat->kind === 'direct' && self::service($mxid) === $chat->service) {
            DB::table('bridge_messages')->where('chat_id', $chat->id)->where('direction', 'out')->whereNotNull('event_id')->whereNull('read_ms')->where('at_ms', '<=', (int) $at)
                ->update(['read_ms' => $ts > 0 ? $ts : (int) $at, 'updated_at' => now()]);
        }
    }

    /**
     * Reads one room from the chat server as its person: ties it to its owner and takes what is missing.
     * Returns the chat id, or null when the room is no chat of a bridge.
     */
    public function readRoom(string $room, string $mxid): ?string
    {
        $uid = self::userOf($mxid);
        if ($uid === null || ! $this->ready()) {
            return null;
        }
        $state = $this->client->state($room, $mxid);
        if ($state === null) {
            // Asked in and not in yet. The bridge joins for the person. The app does it when the bridge has not.
            $this->client->join($room, $mxid);
            $state = $this->client->state($room, $mxid);
        }
        $facts = $state === null ? null : $this->facts($room, $mxid, $state);
        if ($facts === null) {
            return null;
        }
        $chat = $this->chats->keep($uid, $room, $mxid, $facts);
        $pages = [];
        $from = null;
        for ($i = 0; $i < self::PAGES; $i++) {
            $page = $this->client->messages($room, $mxid, $from);
            $pages[] = array_reverse($page['events']);
            $ids = array_values(array_filter(array_column($page['events'], 'event_id'), 'is_string'));
            // Everything older than a message that is here is here too. The first page is always taken, for an edit or a gap.
            if ($page['next'] === null || $page['next'] === $from || $ids === [] || DB::table('bridge_messages')->where('chat_id', $chat->id)->whereIn('event_id', $ids)->exists()) {
                break;
            }
            $from = $page['next'];
        }
        $failed = null;
        foreach (array_merge(...array_reverse($pages)) as $event) {
            try {
                $this->apply($chat, $event, true);
            } catch (\Throwable $e) {
                $failed = $e; // the others are still taken; the job then tries again
            }
        }
        if ($failed !== null) {
            throw $failed;
        }

        return (string) $chat->id;
    }

    /**
     * What the state of a room says about its chat, or null when it is not a chat of a bridge of this box.
     *
     * @param  list<array<string, mixed>>  $state
     * @return array{service: string, account: string, remote_id: string, kind: string, title: string, members: array<string, string>}|null
     */
    private function facts(string $room, string $mxid, array $state): ?array
    {
        $one = [];
        $members = [];
        $in = false;
        foreach ($state as $e) {
            $type = (string) ($e['type'] ?? '');
            $content = is_array($e['content'] ?? null) ? $e['content'] : [];
            if ($type === 'm.room.member') {
                $who = (string) ($e['state_key'] ?? '');
                if (in_array($content['membership'] ?? '', ['join', 'invite'], true) && ! self::isBot($who)) {
                    $members[$who] = self::line($content['displayname'] ?? '');
                }
                $in = $in || ($who === $mxid && ($content['membership'] ?? '') === 'join');
            } elseif (in_array($type, ['m.room.create', 'm.room.name', 'm.bridge', 'uk.half-shot.bridge'], true)) {
                $one[$type] = ['sender' => (string) ($e['sender'] ?? ''), 'content' => $content];
            }
        }
        $create = $one['m.room.create'] ?? null;
        $service = $create === null ? null : self::service($create['sender']);
        $about = $one['m.bridge'] ?? $one['uk.half-shot.bridge'] ?? null;
        if (! $in || $service === null || $about === null || self::service($about['sender']) !== $service || ($create['content']['type'] ?? null) === 'm.space') {
            return null;
        }
        if (($create['content']['m.federate'] ?? true) !== false) {
            Log::warning('A bridged room may leave this box, so it is not shown. Set up the bridge again.', ['service' => $service]);

            return null;
        }
        $channel = is_array($about['content']['channel'] ?? null) ? $about['content']['channel'] : [];
        $remote = self::line($channel['id'] ?? '');
        if ($remote === '') {
            return null;
        }
        $type = (string) ($about['content']['com.beeper.room_type.v2'] ?? $about['content']['com.beeper.room_type'] ?? '');
        $title = self::line($one['m.room.name']['content']['name'] ?? $channel['displayname'] ?? '');
        $server = self::line($about['content']['network']['displayname'] ?? '');

        return [
            'service' => $service, 'account' => mb_substr(self::line($channel['fi.mau.receiver'] ?? ''), 0, 160), 'remote_id' => $remote,
            'kind' => $type === 'dm' ? 'direct' : 'group',
            // A Discord channel has the name of its server before it. Every server has a channel "general".
            'title' => mb_substr($service === 'discord' && $server !== '' && $type !== 'dm' && $title !== '' ? $server.' / '.$title : $title, 0, 255),
            'members' => $members,
        ];
    }

    /** One event of a known chat. $catchUp: read from the chat server later, in order. */
    private function apply(object $chat, array $event, bool $catchUp = false): void
    {
        $id = (string) ($event['event_id'] ?? '');
        $sender = (string) ($event['sender'] ?? '');
        $content = is_array($event['content'] ?? null) ? $event['content'] : [];
        if ($id === '' || strlen($id) > 255 || $sender === '' || strlen($sender) > 255) {
            return;
        }
        switch ((string) ($event['type'] ?? '')) {
            case 'm.room.message':
            case 'm.sticker':
                if (isset($event['unsigned']['redacted_because'])) {
                    $this->chats->remove((string) $chat->id, $id);
                } elseif (($content['m.relates_to']['rel_type'] ?? '') === 'm.replace') {
                    $this->edit($chat, $sender, $content, (int) ($event['origin_server_ts'] ?? 0));
                } else {
                    $this->message($chat, $event, $sender, $content);
                }
                break;
            case 'm.reaction':
                $about = $content['m.relates_to'] ?? [];
                if (($about['rel_type'] ?? '') === 'm.annotation' && is_string($about['event_id'] ?? null) && is_string($about['key'] ?? null) && $about['key'] !== '') {
                    // A sign of the service's own is a picture. Its short name is shown.
                    $mark = str_starts_with($about['key'], 'mxc://') ? self::line($content['com.beeper.reaction.shortcode'] ?? $content['shortcode'] ?? '') : $about['key'];
                    $this->chats->react((string) $chat->id, $id, $about['event_id'], $sender, mb_substr($mark !== '' ? $mark : '?', 0, 191));
                }
                break;
            case 'm.room.redaction':
                $target = $event['redacts'] ?? $content['redacts'] ?? null;
                if (is_string($target)) {
                    $this->chats->remove((string) $chat->id, $target);
                }
                break;
            case 'm.room.member':
                $catchUp ?: $this->member($chat, (string) ($event['state_key'] ?? ''), $content);
                break;
            case 'm.room.name':
                if (! $catchUp && self::service($sender) === $chat->service && ($title = self::line($content['name'] ?? '')) !== '' && $chat->service !== 'discord') {
                    DB::table('bridge_chats')->where('id', $chat->id)->update(['title' => mb_substr($title, 0, 255), 'updated_at' => now()]);
                }
                break;
            case 'com.beeper.message_send_status':
                if (self::service($sender) === $chat->service) {
                    $this->status($chat, $content);
                }
                break;
        }
    }

    private function message(object $chat, array $event, string $sender, array $content): void
    {
        $sticker = $event['type'] === 'm.sticker';
        $kind = $sticker ? 'sticker' : (self::KINDS[$content['msgtype'] ?? ''] ?? null);
        if ($kind === null) {
            return; // an empty message is one that was taken back
        }
        $kind = $kind === 'audio' && isset($content['org.matrix.msc3245.voice']) ? 'voice' : $kind;
        $body = is_string($content['body'] ?? null) ? $content['body'] : '';
        $reply = $content['m.relates_to']['m.in_reply_to']['event_id'] ?? null;
        $media = null;
        if (is_string($content['url'] ?? null) && str_starts_with($content['url'], 'mxc://')) {
            $info = is_array($content['info'] ?? null) ? $content['info'] : [];
            $name = self::line($content['filename'] ?? $body);
            // With a file name, the text beside it is what the person wrote. Without one it is the name.
            $body = ! $sticker && isset($content['filename']) && $content['filename'] !== $body ? $body : ($sticker ? $body : '');
            $media = ['url' => mb_substr($content['url'], 0, 255), 'name' => mb_substr($name, 0, 200), 'mime' => mb_substr(self::line($info['mimetype'] ?? ''), 0, 100),
                'bytes' => (int) ($info['size'] ?? 0), 'width' => (int) ($info['w'] ?? 0), 'height' => (int) ($info['h'] ?? 0), 'seconds' => intdiv((int) ($info['duration'] ?? 0), 1000)];
        } elseif (is_string($reply)) {
            $body = self::withoutQuote($body);
        }
        $mine = $sender === $chat->mxid;
        // Somebody calls the person on the outside service. A bridge carries no call, so the chat says where to answer. The English words of the bridge go.
        if (! $mine && ($content['com.beeper.action_message']['type'] ?? null) === 'call') {
            [$kind, $body] = ['call', ''];
        }
        $this->chats->store($chat, [
            'event_id' => (string) $event['event_id'], 'mark' => $mine && Str::isUuid($content[self::MARK] ?? null) ? $content[self::MARK] : null,
            'sender' => $sender, 'direction' => $mine ? 'out' : 'in', 'kind' => $kind, 'body' => $body, 'media' => $media,
            'reply_to' => is_string($reply) ? mb_substr($reply, 0, 255) : null, 'at_ms' => (int) ($event['origin_server_ts'] ?? 0),
            // A line of the bridge itself (a changed setting of the chat) rings no phone. A call does, also when the bridge writes the line.
            'quiet' => self::isBot($sender) && $kind !== 'call',
        ]);
    }

    private function edit(object $chat, string $sender, array $content, int $at): void
    {
        $new = is_array($content['m.new_content'] ?? null) ? $content['m.new_content'] : [];
        $target = $content['m.relates_to']['event_id'] ?? null;
        if (! is_string($target) || ! is_string($new['body'] ?? null)) {
            return;
        }
        // Text beside a file: the file stays, its text changes.
        $body = isset($new['url']) && (! isset($new['filename']) || $new['filename'] === $new['body']) ? '' : self::withoutQuote($new['body']);
        $this->chats->edit((string) $chat->id, $target, $sender, $body, $at);
    }

    private function member(object $chat, string $who, array $content): void
    {
        if ($who === '' || strlen($who) > 255 || self::isBot($who)) {
            return;
        }
        $in = in_array($content['membership'] ?? '', ['join', 'invite'], true);
        $this->chats->member((string) $chat->id, $who, self::line($content['displayname'] ?? ''), $in);
        if ($who === $chat->mxid) {
            DB::table('bridge_chats')->where('id', $chat->id)->update(['left_at' => $in ? null : now(), 'updated_at' => now()]);
        }
    }

    /** The bridge says whether the outside service took a message of the owner. */
    private function status(object $chat, array $content): void
    {
        $target = $content['m.relates_to']['event_id'] ?? null;
        $word = (string) ($content['status'] ?? '');
        $state = match (true) {
            $word === 'SUCCESS' => 'sent', str_starts_with($word, 'FAIL') => 'failed', default => null,
        };
        if (! is_string($target) || $state === null) {
            return;
        }
        $row = DB::table('bridge_messages')->where('chat_id', $chat->id)->where('direction', 'out')->where('event_id', $target)->first(['id', 'status']);
        if ($row !== null) {
            DB::table('bridge_messages')->where('id', $row->id)->update(['status' => $state, 'error' => $state === 'failed' ? 'service' : null, 'updated_at' => now()]);

            return;
        }
        // An edit, a reaction or a removal has an event of its own. Its message says that the change did not get through.
        $of = $state === 'failed' ? Cache::get(BridgeSender::changeKey($target)) : null;
        if (is_string($of)) {
            DB::table('bridge_messages')->where('chat_id', $chat->id)->where('id', $of)->update(['error' => 'change', 'updated_at' => now()]);
        }
    }

    /** The service of a name of this box's chat server, or null. */
    private static function service(string $mxid): ?string
    {
        return strcasecmp(Str::after($mxid, ':'), (string) config('matrix.server_name')) === 0 ? BridgeCatalog::ofChatName($mxid) : null;
    }

    private static function isBot(string $mxid): bool
    {
        $service = self::service($mxid);

        return $service !== null && strtolower(Str::before(ltrim($mxid, '@'), ':')) === BridgeCatalog::SERVICES[$service]['bot'];
    }

    /** The person of this box behind a name of the chat server, or null. */
    private static function userOf(string $mxid): ?string
    {
        if (preg_match('/^@(u-[^:]+):.+$/D', $mxid, $m) !== 1) {
            return null;
        }

        return MatrixIdentity::query()->whereRaw('lower(matrix_localpart) = ?', [strtolower($m[1])])->where('matrix_user_id', $mxid)->value('user_id');
    }

    /** One plain line: a name or a title. */
    private static function line(mixed $v): string
    {
        return is_string($v) ? mb_substr(trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $v)), 0, 255) : '';
    }

    /** An older bridge repeats the answered message as lines that begin with ">". The page shows that message itself. */
    private static function withoutQuote(string $body): string
    {
        return (string) preg_replace('/\A> <@[^\n]*\n(?:>[^\n]*\n)*\n/', '', $body);
    }
}
