<?php

namespace App\Services\Matrix\Bridges;

use App\Support\ReaderLanguage;
use App\Support\SecretVault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-1118 - the one store of the chats a bridge brings in: bridge_chats, bridge_members, bridge_messages and
 * bridge_reactions. BridgeIntake writes what arrives, BridgeSender what the person writes, and the pages,
 * the list of conversations and the assistant read here.
 *
 * A chat belongs to one person. Every reading asks for that person's id, so nobody else on the box, and no
 * owner of the box, opens it on a page. The text is sealed with the vault of the box. It is not end-to-end
 * encrypted here: the box can read it, and the page of a chat says so.
 *
 * No method answers with a name of the chat server or an event id. A page names a message by its row id.
 */
class BridgeChats
{
    public const PAGE = 50;

    /** The longest message a person can write here. */
    public const MAX_TEXT = 8000;

    /** A message that is older than this when its chat first arrives counts as read. */
    private const FIRST_MINUTES = 10;

    public function __construct(private readonly BridgeNotice $notice) {}

    public function ready(): bool
    {
        return Schema::hasTable('bridge_chats');
    }

    // ── Reading, for the owner of the chat ───────────────────────────────────────────────────

    /**
     * The chats of this person, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $uid, int $limit = self::PAGE, ?string $service = null): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table('bridge_chats as c')->leftJoin('bridge_messages as m', 'm.id', '=', 'c.last_message_id')
            ->where('c.user_id', $uid)->when($service !== null, fn ($q) => $q->where('c.service', $service))
            ->orderByDesc('c.last_ms')->orderBy('c.id')->limit(max(1, min($limit, 200)))
            ->get(['c.*', 'm.kind as m_kind', 'm.body_sealed as m_body', 'm.media as m_media', 'm.removed_at as m_removed'])
            ->map(fn ($c) => $this->shape($c) + ['preview' => $c->m_kind === null || $c->m_removed !== null ? null
                : self::preview((string) $c->m_kind, $this->open((string) $c->id, $c->m_body), $c->m_media)])->all();
    }

    /** The row of one chat of this person, or null. Another person's chat is never returned. */
    public function mine(string $uid, string $id): ?object
    {
        return Str::isUuid($id) && $this->ready() ? DB::table('bridge_chats')->where('id', $id)->where('user_id', $uid)->first() : null;
    }

    /**
     * One chat with its people and one page of its messages, oldest first. $before is the id of a message:
     * the page then ends before it.
     *
     * @return array{chat: array<string, mixed>, members: list<array{name: string, me: bool}>, messages: list<array<string, mixed>>, more: bool}|null
     */
    public function view(string $uid, string $id, ?string $before = null, int $limit = self::PAGE): ?array
    {
        $chat = $this->mine($uid, $id);
        if ($chat === null) {
            return null;
        }
        $limit = max(1, min($limit, 100));
        $end = $before !== null ? DB::table('bridge_messages')->where('chat_id', $id)->where('id', $before)->first(['at_ms', 'id']) : null;
        $rows = DB::table('bridge_messages')->where('chat_id', $id)
            ->when($end !== null, fn ($q) => $q->where(fn ($w) => $w->where('at_ms', '<', $end->at_ms)->orWhere(fn ($o) => $o->where('at_ms', $end->at_ms)->where('id', '<', $end->id))))
            ->orderByDesc('at_ms')->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->reverse()->values();

        $events = $rows->pluck('event_id')->filter()->all();
        $answered = DB::table('bridge_messages')->where('chat_id', $id)->whereIn('event_id', $rows->pluck('reply_to')->filter()->unique()->all())->get()->keyBy('event_id');
        $marks = DB::table('bridge_reactions')->where('chat_id', $id)->whereIn('target', $events)->orderBy('created_at')->orderBy('id')->get()->groupBy('target');
        $people = $rows->pluck('sender')->merge($answered->pluck('sender'))->merge($marks->flatten(1)->pluck('sender'))->unique()->all();
        $names = DB::table('bridge_members')->where('chat_id', $id)->whereIn('mxid', $people)->pluck('name', 'mxid')->all();
        $name = fn (string $mxid) => $this->nameOf($chat, $mxid, $names[$mxid] ?? '');

        return [
            'chat' => $this->shape($chat),
            'members' => DB::table('bridge_members')->where('chat_id', $id)->whereNull('left_at')->orderBy('name')->limit(500)->get(['mxid', 'name'])
                ->map(fn ($m) => ['name' => $this->nameOf($chat, (string) $m->mxid, (string) $m->name), 'me' => $m->mxid === $chat->mxid])->all(),
            'messages' => $rows->map(function ($m) use ($chat, $answered, $marks, $name) {
                $reply = $m->reply_to !== null ? ($answered[$m->reply_to] ?? null) : null;
                $signs = [];
                foreach ($marks[$m->event_id ?? ''] ?? [] as $r) {
                    $signs[$r->mark] ??= ['mark' => (string) $r->mark, 'people' => [], 'mine' => false];
                    $signs[$r->mark]['people'][] = $name((string) $r->sender);
                    $signs[$r->mark]['mine'] = $signs[$r->mark]['mine'] || $r->sender === $chat->mxid;
                }

                return [
                    'id' => (string) $m->id, 'mine' => $m->direction === 'out', 'from' => $name((string) $m->sender), 'kind' => (string) $m->kind,
                    'body' => $this->open((string) $chat->id, $m->body_sealed), 'file' => $this->file($m),
                    'reply' => $reply === null ? null : ['id' => (string) $reply->id, 'from' => $name((string) $reply->sender),
                        'text' => $reply->removed_at !== null ? null : self::preview((string) $reply->kind, $this->open((string) $chat->id, $reply->body_sealed), $reply->media)],
                    'marks' => array_values($signs), 'status' => (string) $m->status, 'error' => self::why($m->error),
                    'at_ms' => (int) $m->at_ms, 'edited' => $m->edited_ms !== null, 'removed' => $m->removed_at !== null, 'read' => $m->read_ms !== null,
                ];
            })->all(),
            'more' => $more,
        ];
    }

    /** The message of a file, for the owner of its chat. @return array{mxid: string, url: string, name: string, mime: string}|null */
    public function fileOf(string $uid, string $messageId): ?array
    {
        $m = $this->ready() ? DB::table('bridge_messages as m')->join('bridge_chats as c', 'c.id', '=', 'm.chat_id')->where('m.id', $messageId)->where('c.user_id', $uid)
            ->whereNull('m.removed_at')->first(['m.media', 'c.mxid']) : null;
        $media = json_decode((string) ($m->media ?? ''), true);

        return is_array($media) ? ['mxid' => (string) $m->mxid, 'url' => (string) $media['url'], 'name' => (string) $media['name'], 'mime' => (string) $media['mime']] : null;
    }

    /** The name a page shows for a chat. */
    public function title(object $c): string
    {
        $title = trim((string) $c->title);
        if ($title === '') {
            // A chat with no name of its own is named by its people.
            $title = ReaderLanguage::list(DB::table('bridge_members')->where('chat_id', $c->id)->where('mxid', '!=', $c->mxid)->whereNull('left_at')->where('name', '!=', '')->orderBy('name')->limit(4)->pluck('name')->all());
        }

        return $title !== '' ? $title : (BridgeCatalog::SERVICES[$c->service]['name'] ?? (string) $c->service);
    }

    /** @return array<string, mixed> */
    private function shape(object $c): array
    {
        $service = BridgeCatalog::SERVICES[$c->service]['name'] ?? (string) $c->service;

        return [
            'id' => (string) $c->id, 'service' => (string) $c->service, 'service_name' => $service, 'kind' => (string) $c->kind,
            'title' => $this->title($c), 'unread' => (int) $c->unread, 'last_ms' => (int) $c->last_ms,
            'muted' => $c->muted_at !== null, 'left' => $c->left_at !== null,
            // The page says how a chat is protected with this fact: the box can read these messages.
            'readable_here' => true, 'end_to_end' => false,
        ];
    }

    private function nameOf(object $chat, string $mxid, string $name): string
    {
        return $mxid === $chat->mxid ? __('You') : ($name !== '' ? $name : (BridgeCatalog::SERVICES[$chat->service]['name'] ?? (string) $chat->service));
    }

    /** @return array<string, mixed>|null what a page needs to show a file. The address on the chat server stays here. */
    private function file(object $m): ?array
    {
        $media = json_decode((string) $m->media, true);

        return ! is_array($media) ? null : ['href' => '/bridge-chats/files/'.$m->id] + array_intersect_key($media, array_flip(['name', 'mime', 'bytes', 'width', 'height', 'seconds']));
    }

    private static function why(?string $error): ?string
    {
        return match ($error) {
            null, '' => null,
            'service' => __('The outside service did not take this message.'),
            'change' => __('The change did not reach the outside service.'),
            default => __('The message did not leave this box. Try again.'),
        };
    }

    /** One line that says what a message is, in the language of the reader. */
    public static function preview(string $kind, string $body, ?string $media = null): string
    {
        $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $body)), 0, 200);
        if ($text !== '') {
            return $text;
        }

        return match ($kind) {
            'call' => __('Incoming call'), 'image' => __('Picture'), 'sticker' => __('Sticker'), 'video' => __('Video'), 'audio' => __('Sound'), 'voice' => __('Voice message'), 'location' => __('Place'),
            'file' => (string) ((json_decode((string) $media, true)['name'] ?? '') ?: __('File')),
            default => '',
        };
    }

    public function open(string $chatId, ?string $sealed): string
    {
        return $sealed === null || $sealed === '' ? '' : (string) SecretVault::open('bridge:'.$chatId, $sealed);
    }

    private function seal(string $chatId, string $body): ?string
    {
        return $body === '' ? null : SecretVault::seal('bridge:'.$chatId, $body);
    }

    // ── Writing ──────────────────────────────────────────────────────────────────────────────

    /**
     * Makes or changes the row of a chat and its people. A chat that a bridge puts in a new room keeps its row.
     *
     * @param  array{service: string, account: string, remote_id: string, kind: string, title: string, members: array<string, string>}  $f
     */
    public function keep(string $uid, string $room, string $mxid, array $f): object
    {
        $key = ['user_id' => $uid, 'service' => $f['service'], 'account' => $f['account'], 'remote_id' => $f['remote_id']];
        $now = ['room_id' => $room, 'mxid' => $mxid, 'kind' => $f['kind'], 'title' => $f['title'], 'left_at' => null, 'updated_at' => now()];
        DB::table('bridge_chats')->insertOrIgnore($key + $now + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        DB::table('bridge_chats')->where($key)->update($now);
        $chat = DB::table('bridge_chats')->where($key)->first();
        foreach (array_chunk($f['members'], 200, true) as $some) {
            DB::table('bridge_members')->upsert(array_map(fn ($who, $name) => ['id' => (string) Str::uuid(), 'chat_id' => $chat->id, 'mxid' => mb_substr((string) $who, 0, 255),
                'name' => $name, 'left_at' => null, 'created_at' => now(), 'updated_at' => now()], array_keys($some), $some), ['chat_id', 'mxid'], ['name', 'left_at', 'updated_at']);
        }

        return $chat;
    }

    public function member(string $chatId, string $mxid, string $name, bool $in): void
    {
        // A person who goes keeps the name of before: the old messages still show it.
        DB::table('bridge_members')->upsert([['id' => (string) Str::uuid(), 'chat_id' => $chatId, 'mxid' => $mxid, 'name' => $name, 'left_at' => $in ? null : now(), 'created_at' => now(), 'updated_at' => now()]],
            ['chat_id', 'mxid'], $in && $name !== '' ? ['name', 'left_at', 'updated_at'] : ['left_at', 'updated_at']);
    }

    /**
     * Stores one message of the chat server, once per event id. True when it is new.
     *
     * @param  array<string, mixed>  $m  event_id, mark, sender, direction, kind, body, media, reply_to, at_ms, quiet
     */
    public function store(object $chat, array $m): bool
    {
        $chatId = (string) $chat->id;
        if ($m['mark'] !== null) {
            // The echo of a message that was written here.
            $known = DB::table('bridge_messages')->where('chat_id', $chatId)->where('id', $m['mark'])->where('direction', 'out')->first(['id', 'event_id', 'removed_at']);
            if ($known !== null) {
                if ($known->event_id === null) {
                    DB::table('bridge_messages')->where('id', $known->id)->update(['event_id' => $m['event_id'], 'status' => 'sending', 'error' => null, 'updated_at' => now()]);
                    if ($known->removed_at !== null) {
                        // It was taken back here while nobody knew that it had left the box. Now the room hears it too.
                        [$room, $mxid, $event, $txn] = [(string) $chat->room_id, (string) $chat->mxid, (string) $m['event_id'], 'd-'.$known->id];
                        dispatch(fn () => app(BridgeRoomClient::class)->redact($room, $mxid, $event, $txn));
                    }
                }

                return false;
            }
        }
        $id = (string) Str::uuid();
        $new = DB::table('bridge_messages')->insertOrIgnore([
            'id' => $id, 'chat_id' => $chatId, 'user_id' => $chat->user_id, 'event_id' => $m['event_id'], 'sender' => $m['sender'], 'direction' => $m['direction'], 'kind' => $m['kind'],
            'body_sealed' => $this->seal($chatId, $m['body']), 'media' => $m['media'] === null ? null : json_encode($m['media']), 'reply_to' => $m['reply_to'],
            // A message the person wrote on the phone was sent there.
            'status' => $m['direction'] === 'out' ? 'sent' : 'received', 'at_ms' => $m['at_ms'], 'created_at' => now(), 'updated_at' => now(),
        ]) === 1;
        if (! $new) {
            return false;
        }
        $this->newest($chatId, $id, $m['at_ms']);
        if ($m['direction'] === 'out') {
            $this->readUpTo($chatId, $m['at_ms']);
        } elseif (! $m['quiet'] && $m['at_ms'] > \Illuminate\Support\Carbon::parse($chat->created_at)->subMinutes(self::FIRST_MINUTES)->getTimestampMs()) {
            // The old messages of a chat that arrives today count as read, so a new link does not ring for last week.
            $counted = DB::table('bridge_chats')->where('id', $chatId)->where('read_ms', '<', $m['at_ms'])->update(['unread' => DB::raw('unread + 1')]);
            if ($counted === 1 && DB::table('bridge_chats')->where('id', $chatId)->whereNull('muted_at')->exists()) {
                $this->notice->raise((string) $chat->user_id, $chatId, $id, $m['at_ms']);
            }
        }

        return true;
    }

    /** The row of a message the person writes here. The second press of Send with the same id gives the first row. */
    public function draft(object $chat, string $id, string $kind, string $body, ?array $media, ?string $replyTo): object
    {
        $at = (int) now()->getTimestampMs();
        $new = DB::table('bridge_messages')->insertOrIgnore([
            'id' => $id, 'chat_id' => $chat->id, 'user_id' => $chat->user_id, 'sender' => $chat->mxid, 'direction' => 'out', 'kind' => $kind,
            'body_sealed' => $this->seal((string) $chat->id, $body), 'media' => $media === null ? null : json_encode($media), 'reply_to' => $replyTo,
            'status' => 'sending', 'at_ms' => $at, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($new === 1) {
            $this->newest((string) $chat->id, $id, $at);
        }

        return DB::table('bridge_messages')->where('id', $id)->first();
    }

    private function newest(string $chatId, string $messageId, int $at): void
    {
        DB::table('bridge_chats')->where('id', $chatId)->where('last_ms', '<=', $at)->update(['last_ms' => $at, 'last_message_id' => $messageId, 'updated_at' => now()]);
    }

    /** The owner read up to this moment. A chat is never made unread again by an older answer. */
    public function readUpTo(string $chatId, int $at): void
    {
        if (DB::table('bridge_chats')->where('id', $chatId)->where('read_ms', '<', $at)->update(['read_ms' => $at, 'updated_at' => now()]) === 1) {
            DB::table('bridge_chats')->where('id', $chatId)->update(['unread' => DB::table('bridge_messages')->where('chat_id', $chatId)->where('direction', 'in')->where('at_ms', '>', $at)->count()]);
        }
    }

    /** The writer of a message changed its text. Only the writer can, and an older change does not win. */
    public function edit(string $chatId, string $eventId, string $sender, string $body, int $at): void
    {
        DB::table('bridge_messages')->where('chat_id', $chatId)->where('event_id', $eventId)->where('sender', $sender)->whereNull('removed_at')
            ->where(fn ($q) => $q->whereNull('edited_ms')->orWhere('edited_ms', '<=', $at))
            ->update(['body_sealed' => $this->seal($chatId, $body), 'edited_ms' => $at, 'updated_at' => now()]);
    }

    /** A message or a reaction was taken back. Of a message its place stays, and its text and its file go. */
    public function remove(string $chatId, string $eventId): void
    {
        DB::table('bridge_reactions')->where('chat_id', $chatId)->where('event_id', $eventId)->delete();
        $m = DB::table('bridge_messages')->where('chat_id', $chatId)->where('event_id', $eventId)->whereNull('removed_at')->value('id');
        if ($m === null) {
            return;
        }
        DB::table('bridge_messages')->where('id', $m)->update(['body_sealed' => null, 'media' => null, 'removed_at' => now(), 'updated_at' => now()]);
        DB::table('bridge_reactions')->where('chat_id', $chatId)->where('target', $eventId)->delete();
    }

    public function react(string $chatId, string $eventId, string $target, string $sender, string $mark): void
    {
        DB::table('bridge_reactions')->insertOrIgnore(['id' => (string) Str::uuid(), 'chat_id' => $chatId, 'event_id' => $eventId, 'target' => mb_substr($target, 0, 255),
            'sender' => $sender, 'mark' => $mark, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function mute(string $uid, string $id, bool $on): bool
    {
        return $this->mine($uid, $id) !== null
            && DB::table('bridge_chats')->where('id', $id)->update(['muted_at' => $on ? now() : null, 'updated_at' => now()]) === 1;
    }

    /**
     * Deletes the stored chats of one service, or of one linked account of it, with their messages. The chats
     * on the phone stay. Small steps, so a long history holds no lock for long. $after gets the room and the
     * person of each chat that went (BridgeForget). Returns the count of chats.
     */
    public function forget(string $uid, string $service, ?string $account = null, ?\Closure $after = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $chats = $this->stored($uid, $service, $account)->get(['id', 'room_id', 'mxid']);
        foreach ($chats as $chat) {
            $id = $chat->id;
            foreach (['bridge_messages', 'bridge_reactions', 'bridge_members'] as $table) {
                while (($some = DB::table($table)->where('chat_id', $id)->limit(1000)->pluck('id'))->isNotEmpty()) {
                    DB::table($table)->whereIn('id', $some->all())->delete();
                }
            }
            DB::table('bridge_chats')->where('id', $id)->delete();
            $after && $after($chat);
        }

        return $chats->count();
    }

    /** How many chats of this service are on this box for the person. */
    public function count(string $uid, string $service): int
    {
        return $this->ready() ? $this->stored($uid, $service)->count() : 0;
    }

    private function stored(string $uid, string $service, ?string $account = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('bridge_chats')->where('user_id', $uid)->where('service', $service)->when($account !== null, fn ($q) => $q->where('account', $account));
    }
}
