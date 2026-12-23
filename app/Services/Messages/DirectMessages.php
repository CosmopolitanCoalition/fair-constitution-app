<?php

namespace App\Services\Messages;

use App\Models\User;
use App\Services\Address\AddressBook;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\Households;
use App\Services\Rooms\RoomRules;
use App\Support\RealPeople;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * W-0546 - person-to-person messages: the one list of conversations of a person, and what
 * happens inside one.
 *
 * A conversation is two people, or a group made from a household, a circle or a list of
 * addresses. A person starts one by address (AddressBook). The other person is on this node, or
 * on another node that a peer link reaches (MessageTransport). With no link the answer is a plain
 * "not reachable yet", and nothing is stored.
 *
 * How a conversation is protected is decided once, by MessagePrivacy, and kept on its row. An
 * encrypted Matrix room is read and written in the person's Matrix app: text, files and calls,
 * all end-to-end encrypted. A sealed conversation is read and written here: text, replies, read
 * state and one file for each message.
 *
 * Across two nodes: when both nodes run Matrix, the node that starts the conversation asks the
 * other node, over the signed link, for the Matrix name of the person. It makes an encrypted
 * room and invites that name. The homeserver of the other node takes the invitation over Matrix
 * federation. The other node is told the room, so the conversation is in both lists. When either
 * node does not run Matrix, the conversation travels on the signed node link, and the page says
 * that it is not end-to-end encrypted.
 *
 * Only a member reads a conversation. Every read asks mine() first, so an id that a person
 * guessed answers "not found". A block stops messages in both directions between two people.
 *
 * Methods that change something return ['problem' => sentence, 'status' => code] when refused,
 * or ['missing' => true] when the person has no such conversation.
 */
class DirectMessages
{
    /** How many conversations or messages one page holds. */
    public const PAGE = 30;

    /** The longest text of one message. */
    public const MAX_BODY = 8000;

    /** The most blocks of one person that a read takes into account. */
    private const MAX_BLOCKS = 500;

    private ?bool $ready = null;

    public function __construct(
        private readonly AddressBook $book,
        private readonly MessagePrivacy $privacy,
        private readonly MessageTransport $transport,
        private readonly Households $households,
        // Lane messages-across: sending to another node with retries, and the notice of a new message.
        private readonly MessageCourier $courier,
        private readonly MessageNotice $notice,
    ) {}

    /** True when this node holds the tables. A box before its database update has none. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('dm_conversations') && Schema::hasTable('dm_members') && Schema::hasTable('dm_messages');
    }

    // ── The list ─────────────────────────────────────────────────────────────────────────────

    /**
     * One page of the person's conversations, newest activity first. `after` is the `next` value
     * of the page before it.
     *
     * @return array{data: list<array<string, mixed>>, next: ?string, other: list<array<string, mixed>>}
     */
    public function list(User $me, ?string $after = null, int $limit = self::PAGE): array
    {
        if (! $this->ready()) {
            return ['data' => [], 'next' => null, 'other' => []];
        }
        $uid = (string) $me->id;
        $limit = max(1, min(100, $limit));
        $homes = $this->homes($uid);
        $cursor = $this->cursor($after);
        if ($cursor === null) {
            $this->joinHouseholdGroups($me, $homes);
        }

        $rows = DB::table('dm_members as m')->join('dm_conversations as c', 'c.id', '=', 'm.conversation_id')
            ->leftJoin('dm_messages as lm', function ($j) {
                $j->on('lm.conversation_id', '=', 'c.id')->on('lm.seq', '=', 'c.last_seq');
            })
            ->where('m.user_id', $uid)->whereNull('m.left_at')
            // A group of a household is read only while the person is in that household.
            ->where(fn ($q) => $homes === [] ? $q->whereNull('c.household_id') : $q->whereNull('c.household_id')->orWhereIn('c.household_id', $homes))
            ->when($cursor !== null, fn ($q) => $q->where(fn ($w) => $w->where('c.last_activity_ms', '<', $cursor[0])
                ->orWhere(fn ($x) => $x->where('c.last_activity_ms', $cursor[0])->where('c.id', '<', $cursor[1]))))
            ->orderByDesc('c.last_activity_ms')->orderByDesc('c.id')->limit($limit + 1)
            ->get([
                'c.id', 'c.kind', 'c.title', 'c.mode', 'c.last_seq', 'c.last_activity_ms', 'm.last_read_seq', 'm.muted_at', 'm.id as member_row',
                'lm.body_sealed as last_body', 'lm.kind as last_kind', 'lm.sender_user_id as last_sender', 'lm.sender_label as last_label', 'lm.deleted_at as last_deleted',
            ]);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        $others = $this->otherLabels($rows->where('kind', 'direct')->pluck('id')->all(), $uid);
        // In a group the last message of a person I blocked is not shown to me, here as in the conversation.
        $blocked = $rows->contains('kind', 'group') ? $this->blockedIds($uid) : [];
        // W-0504: in a group with the rule "from joining", a member sees nothing of the time before that member joined.
        $floors = $this->floors($rows->where('kind', 'group')->where('mode', '!=', MessagePrivacy::MATRIX)->pluck('member_row', 'id')->all());
        $data = $rows->map(function ($r) use ($uid, $others, $blocked, $floors) {
            $preview = null;
            $floor = $floors[(string) $r->id] ?? 0;
            $hidden = ($r->kind === 'group' && $r->last_sender !== null && in_array((string) $r->last_sender, $blocked, true)) || (int) $r->last_seq <= $floor;
            if ($r->mode !== MessagePrivacy::MATRIX && $r->last_kind !== null && $r->last_deleted === null && ! $hidden) {
                $text = $r->last_kind === 'text' ? $this->privacy->open((string) $r->id, $r->last_body) : '';
                $preview = ['kind' => (string) $r->last_kind, 'mine' => (string) $r->last_sender === $uid, 'sender' => (string) $r->last_label, 'text' => mb_strimwidth($text, 0, 120, '...')];
            }

            return [
                'id' => (string) $r->id,
                'kind' => (string) $r->kind,
                'title' => $r->kind === 'direct' ? ($others[(string) $r->id] ?? '') : (string) $r->title,
                'encryption' => $this->privacy->label((string) $r->mode),
                'muted' => $r->muted_at !== null,
                'unread' => $r->mode === MessagePrivacy::MATRIX ? 0 : max(0, (int) $r->last_seq - max((int) $r->last_read_seq, $floor)),
                'preview' => $preview,
                'at_ms' => (int) $r->last_activity_ms,
            ];
        })->all();
        $last = $rows->last();

        return [
            'data' => $data,
            'next' => $more && $last !== null ? $last->last_activity_ms.'.'.$last->id : null,
            'other' => $cursor === null ? $this->otherChannels($me) : [],
        ];
    }

    // ── Starting a conversation ──────────────────────────────────────────────────────────────

    /**
     * Starts, or finds, the conversation with the person who holds this address.
     *
     * @return array{state: string, id?: string, problem?: string}
     */
    public function start(User $me, string $address): array
    {
        if (! $this->ready()) {
            return ['state' => 'invalid', 'problem' => __('This box is not ready for messages yet.')];
        }
        try {
            $found = $this->book->resolve($address);
        } catch (InvalidArgumentException) {
            return ['state' => 'invalid', 'problem' => __('Enter the address of a person, for example alex@place.earth.')];
        }
        if (! in_array($found['address']['form'] ?? '', ['mailbox', 'web', 'unique'], true)) {
            return ['state' => 'invalid', 'problem' => __('Enter the address of a person, for example alex@place.earth.')];
        }
        $uid = (string) $me->id;
        $owner = $found['owner'];

        if ($owner !== null) {
            if ($owner['type'] !== 'user') {
                return ['state' => 'not_person', 'problem' => __('That address belongs to a group. Enter the address of one person.')];
            }
            if ($owner['id'] === $uid) {
                return ['state' => 'self', 'problem' => __('That is your own address.')];
            }
            $person = RealPeople::query()->where('id', $owner['id'])->first(['id', 'name', 'display_name']);
            if ($person === null) {
                return ['state' => 'unknown', 'problem' => __('Nobody has that address.')];
            }
            if ($this->blockedBy($uid, (string) $person->id)) {
                return ['state' => 'blocked', 'problem' => __('This person does not take messages from you.')];
            }

            return ['state' => 'ready', 'id' => $this->direct($me, $person)];
        }

        // Nobody on this node holds the address. The boxes that serve it are other nodes.
        $servers = [];
        foreach ($found['boxes'] as $box) {
            $server = strtolower((string) ($box['server_id'] ?? ''));
            // The id of a node is a uuid. Anything else is not a node this box can name in a member row.
            if (Str::isUuid($server) && ($box['tier'] ?? '') !== 'this_box') {
                $servers[] = $server;
            }
        }
        if ($servers === []) {
            return ['state' => 'unknown', 'problem' => __('Nobody has that address.')];
        }
        $route = $this->transport->route($me, $servers);
        if ($route === null) {
            return ['state' => 'no_link', 'problem' => __('That person is on another box. It is not reachable yet. On the Sharing page, ask that person for a link that covers messages, then share your messages with them.')];
        }
        $text = strtolower((string) ($found['text']['full'] ?? $found['text']['short'] ?? trim($address)));
        if (strlen($text) > 320) {
            return ['state' => 'invalid', 'problem' => __('This address is too long.')];
        }
        if ($this->addressBlocked($uid, $text)) {
            return ['state' => 'blocked', 'problem' => __('You blocked this person. Unblock them to write to them.')];
        }
        $room = $this->remoteRoom($me, $route, $text, (string) ($found['address']['name'] ?? $text));
        if ($room !== null) {
            return ['state' => 'ready', 'id' => $room];
        }

        return ['state' => 'ready', 'id' => $this->remoteDirect($uid, $this->nameOf($me), $text, $route['server_id'], (string) ($found['address']['name'] ?? $text))];
    }

    /**
     * W-0548: the people of the person's own households, for a conversation or a call with one touch.
     *
     * @return list<array{id: string, name: string}>
     */
    public function housemates(User $me): array
    {
        if (! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }
        $homes = $this->households->ids((string) $me->id);
        $ids = $homes === [] ? [] : DB::table('household_members')->whereIn('household_id', $homes)->where('status', 'active')
            ->whereNotNull('user_id')->where('user_id', '!=', $me->id)->distinct()->limit(50)->pluck('user_id')->all();

        return $ids === [] ? [] : RealPeople::query()->whereIn('id', $ids)->get(['id', 'name', 'display_name'])
            ->map(fn ($p) => ['id' => (string) $p->id, 'name' => $this->nameOf($p)])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** Opens the conversation with a person of one of my households. Anybody else needs an address. */
    public function startWithHousemate(User $me, string $userId): array
    {
        if (! $this->ready()) {
            return ['state' => 'invalid', 'problem' => __('This box is not ready for messages yet.')];
        }
        $person = in_array(strtolower($userId), array_column($this->housemates($me), 'id'), true)
            ? RealPeople::query()->where('id', $userId)->first(['id', 'name', 'display_name']) : null;
        if ($person === null) {
            return ['state' => 'unknown', 'problem' => __('That person is not in your household. Enter their address.')];
        }
        if ($this->blockedBy((string) $me->id, (string) $person->id)) {
            return ['state' => 'blocked', 'problem' => __('This person does not take messages from you.')];
        }

        return ['state' => 'ready', 'id' => $this->direct($me, $person)];
    }

    /**
     * Starts a group. The people come from a household, from a circle of the person, or from a
     * list of addresses. One of the three is given.
     *
     * @param  list<string>  $addresses
     * @return array{id?: string, problem?: string, status?: int}
     */
    public function startGroup(User $me, ?string $title, ?string $householdId, ?string $circleId, array $addresses): array
    {
        if (! $this->ready()) {
            return $this->no(__('This box is not ready for messages yet.'));
        }
        $uid = (string) $me->id;
        $max = max(2, (int) config('messages.group_max', 50));
        $title = mb_substr(trim((string) $title), 0, 120);
        $ids = [];

        if ($householdId !== null) {
            if (! Schema::hasTable('household_members') || ! $this->households->membership($uid, $householdId)) {
                return $this->no(__('You are not in that household.'));
            }
            $have = DB::table('dm_conversations')->where('household_id', $householdId)->orderBy('created_at')->value('id');
            if ($have !== null) {
                $this->joinHouseholdGroups($me, [$householdId]);

                return ['id' => (string) $have];
            }
            $ids = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->limit($max)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
            if ($title === '') {
                $title = mb_substr((string) DB::table('households')->where('id', $householdId)->value('name'), 0, 120);
            }
        } elseif ($circleId !== null) {
            $circle = Schema::hasTable('feed_circles') ? DB::table('feed_circles')->where('id', $circleId)->where('owner_id', $uid)->whereNull('deleted_at')->first() : null;
            if ($circle === null) {
                return $this->no(__('That circle is not yours.'));
            }
            $ids = DB::table('feed_circle_members')->where('circle_id', $circleId)->limit($max)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
            if ($title === '') {
                $title = mb_substr((string) $circle->name, 0, 120);
            }
        } else {
            foreach (array_slice(array_values(array_unique(array_map(fn ($a) => trim((string) $a), $addresses))), 0, $max) as $address) {
                if ($address === '') {
                    continue;
                }
                try {
                    $owner = $this->book->resolve($address)['owner'];
                } catch (InvalidArgumentException) {
                    $owner = null;
                }
                if ($owner === null || $owner['type'] !== 'user') {
                    return $this->no(__(':address is not a person on this box. A group holds people of this box for now.', ['address' => $address]));
                }
                $ids[] = (string) $owner['id'];
            }
        }
        if ($title === '') {
            return $this->no(__('Give the group a name.'));
        }

        $ids = array_values(array_unique(array_diff($ids, [$uid])));
        // A person who blocked the one who makes the group is not put in it.
        $refusing = $ids === [] ? [] : DB::table('dm_blocks')->whereIn('user_id', $ids)->where('blocked_user_id', $uid)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        $ids = array_values(array_diff($ids, $refusing));
        $people = $ids === [] ? collect() : RealPeople::query()->whereIn('id', $ids)->limit($max)->get(['id', 'name', 'display_name']);
        if ($people->isEmpty()) {
            return $this->no(__('A group needs one more person.'));
        }

        $members = [['user_id' => $uid, 'label' => $this->nameOf($me), 'role' => 'owner']];
        foreach ($people as $person) {
            $members[] = ['user_id' => (string) $person->id, 'label' => $this->nameOf($person), 'role' => 'member'];
        }

        return ['id' => $this->create('group', $title, null, $householdId, $uid, $members)];
    }

    // ── Inside one conversation ──────────────────────────────────────────────────────────────

    /**
     * The conversation and one page of its messages, oldest first. `before` is the `next_before`
     * value of the page that came after it.
     */
    public function thread(User $me, string $id, ?int $before = null, int $limit = self::PAGE): array
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c, $m] = $found;
        $uid = (string) $me->id;
        $detail = $this->detail($c, $m, $me);
        if ($c->mode === MessagePrivacy::MATRIX) {
            return ['conversation' => $detail, 'messages' => [], 'next_before' => null];
        }
        $limit = max(1, min(100, $limit));
        $blocked = $c->kind === 'group' ? $this->blockedIds($uid) : [];
        // W-0504: under the rule "from joining" the member reads the messages after the one that was last when that member joined.
        $floor = $this->floor($c, $m);
        $rows = DB::table('dm_messages')->where('conversation_id', $c->id)->whereNull('deleted_at')
            ->when($floor > 0, fn ($q) => $q->where('seq', '>', $floor))
            ->when($before !== null, fn ($q) => $q->where('seq', '<', $before))
            // In a group the messages of a person I blocked are not shown to me.
            ->when($blocked !== [], fn ($q) => $q->where(fn ($w) => $w->whereNull('sender_user_id')->orWhereNotIn('sender_user_id', $blocked)))
            ->orderByDesc('seq')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        return [
            'conversation' => $detail,
            'messages' => array_reverse($this->shapes($c, $rows, $uid, $floor)),
            'next_before' => $more && $rows->isNotEmpty() ? (int) $rows->last()->seq : null,
        ];
    }

    /** Sends one message: a text, a file, or both. A reply names the message it answers. */
    public function send(User $me, string $id, ?string $body, ?string $replyTo = null, ?UploadedFile $file = null): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        if ($c->mode === MessagePrivacy::MATRIX) {
            return $this->no(__('This conversation is end-to-end encrypted. Write in your Matrix app. This page cannot send encrypted messages.'), 409);
        }
        $body = trim((string) $body);
        if ($body === '' && $file === null) {
            return $this->no(__('Write a message or choose a file.'));
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            return $this->no(__('This message is too long. Send it in parts.'));
        }

        $route = null;
        $other = null;
        $from = null;
        if ($c->kind === 'direct') {
            $other = $this->other((string) $c->id, $uid);
            if ($other === null) {
                return $this->no(__('Nobody else is in this conversation.'));
            }
            if ($this->iBlocked($uid, $other)) {
                return $this->no(__('You blocked this person. Unblock them to write to them.'), 403);
            }
            if ($other->user_id !== null && $this->blockedBy($uid, (string) $other->user_id)) {
                return $this->no(__('Your message was not delivered. This person does not take messages from you.'), 403);
            }
            if ($other->user_id === null) {
                if ($file !== null) {
                    return $this->no(__('A file cannot go to a person on another box yet. Send text only.'));
                }
                $route = $this->transport->route($me, [(string) $other->remote_server_id]);
                if ($route === null) {
                    return $this->no(__('That person is on another box. It is not reachable yet.'), 409);
                }
                $from = $this->myAddress($me);
                if ($from === null) {
                    return $this->no(__('Add an address for yourself first, so the other person can answer. Open Settings, then Domains and addresses.'));
                }
            }
        }

        $reply = null;
        if ($replyTo !== null && $replyTo !== '') {
            $reply = Str::isUuid($replyTo) ? DB::table('dm_messages')->where('id', $replyTo)->where('conversation_id', $c->id)->whereNull('deleted_at')->first(['id', 'wire_id']) : null;
            if ($reply === null) {
                return $this->no(__('The message you answer is no longer there.'));
            }
        }

        $stored = null;
        $fileRow = null;
        if ($file !== null) {
            $name = HouseholdFiles::safeName((string) $file->getClientOriginalName());
            $mime = HouseholdFiles::typeOf($name);
            if ($mime === null) {
                return $this->no(__('This kind of file is not sent here. Use a document, a picture, a sheet, a sound or video file, or a zip file.'));
            }
            $bytes = (int) $file->getSize();
            if ($bytes > self::maxFileBytes()) {
                return $this->no(__('This file is too large. The limit is :value MB.', ['value' => self::maxFileMb()]));
            }
            $fileId = (string) Str::uuid();
            $stored = $file->storeAs("messages/{$c->id}", $fileId, ['disk' => self::disk()]);
            if (! is_string($stored) || $stored === '') {
                return $this->no(__('The file could not be saved. Try again.'));
            }
            $fileRow = ['id' => $fileId, 'conversation_id' => (string) $c->id, 'user_id' => $uid, 'name' => $name, 'mime' => $mime, 'bytes' => $bytes, 'path' => $stored, 'created_at' => now()];
        }

        $messageId = (string) Str::uuid();
        $wire = $route !== null ? (string) Str::uuid() : null;
        try {
            $this->append((string) $c->id, [
                'id' => $messageId, 'sender_user_id' => $uid, 'sender_label' => $this->nameOf($me), 'kind' => $fileRow !== null ? 'file' : 'text',
                'body_sealed' => $body === '' ? null : $this->privacy->seal((string) $c->id, $body), 'reply_to_id' => $reply?->id,
                'wire_id' => $wire, 'delivery' => $wire !== null ? 'queued' : 'here',
            ], $fileRow, $uid);
        } catch (\Throwable $e) {
            // No row, so no bytes: a file with no row is never listed or deleted.
            if ($stored !== null) {
                Storage::disk(self::disk())->delete($stored);
            }
            throw $e;
        }

        if ($route !== null && $other !== null) {
            $this->handOver($route, $messageId, [
                'type' => 'message', 'wire_id' => $wire, 'from' => $from, 'from_label' => $this->nameOf($me),
                'to' => (string) $other->remote_address, 'body' => $body, 'reply_wire_id' => $reply?->wire_id, 'sent_at' => now()->toIso8601String(),
            ]);
        }
        // The other people of this node get a notice on their devices.
        $this->notice->newMessage((string) $c->id, $messageId, $uid);

        return ['message' => $this->one($c, $messageId, $uid)];
    }

    /** Sends again a message that the other box did not take. */
    public function retry(User $me, string $id, string $messageId): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        $row = $found !== null && Str::isUuid($messageId)
            ? DB::table('dm_messages')->where('id', $messageId)->where('conversation_id', $id)->where('sender_user_id', $uid)->whereNull('deleted_at')->first()
            : null;
        if ($found === null || $row === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        $other = $this->other((string) $c->id, $uid);
        if ($row->delivery !== 'failed' || $row->wire_id === null || $other === null || $other->user_id !== null) {
            return $this->no(__('This message does not need to be sent again.'));
        }
        if ($this->iBlocked($uid, $other)) {
            return $this->no(__('You blocked this person. Unblock them to write to them.'), 403);
        }
        $route = $this->transport->route($me, [(string) $other->remote_server_id]);
        $from = $this->myAddress($me);
        if ($route === null || $from === null) {
            return $this->no(__('That person is on another box. It is not reachable yet.'), 409);
        }
        $reply = $row->reply_to_id !== null ? DB::table('dm_messages')->where('id', $row->reply_to_id)->value('wire_id') : null;
        $this->handOver($route, (string) $row->id, [
            'type' => 'message', 'wire_id' => (string) $row->wire_id, 'from' => $from, 'from_label' => $this->nameOf($me),
            'to' => (string) $other->remote_address, 'body' => $this->privacy->open((string) $c->id, $row->body_sealed), 'reply_wire_id' => $reply,
            'sent_at' => now()->toIso8601String(),
        ]);

        return ['message' => $this->one($c, (string) $row->id, $uid)];
    }

    /** The sender takes back a message. Its file goes with it. */
    public function delete(User $me, string $id, string $messageId): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null || ! Str::isUuid($messageId)) {
            return ['missing' => true];
        }
        $changed = DB::table('dm_messages')->where('id', $messageId)->where('conversation_id', $id)->where('sender_user_id', $uid)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'body_sealed' => null]);
        if ($changed !== 1) {
            return ['missing' => true];
        }
        foreach (DB::table('dm_attachments')->where('message_id', $messageId)->get(['id', 'path']) as $file) {
            Storage::disk(self::disk())->delete((string) $file->path);
        }
        DB::table('dm_attachments')->where('message_id', $messageId)->delete();
        // Lane translate-button (W-0694): a removed message keeps no translation.
        app(Translation\MessageTranslations::class)->forget('dm', $messageId);

        return ['deleted' => true];
    }

    /** Marks the conversation as read up to a message number. The mark only moves forward. */
    public function read(User $me, string $id, int $seq): array
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c, $m] = $found;
        $seq = max((int) $m->last_read_seq, min($seq, (int) $c->last_seq));
        DB::table('dm_members')->where('id', $m->id)->update(['last_read_seq' => $seq, 'updated_at' => now()]);
        // A person on another node sees how far this person has read.
        if ($seq > (int) $m->last_read_seq && $c->kind === 'direct' && $c->mode !== MessagePrivacy::MATRIX) {
            $this->courier->tellRead($me, (string) $c->id);
        }

        return ['last_read_seq' => $seq];
    }

    /** A muted conversation stays in the list and raises no alert. */
    public function mute(User $me, string $id, bool $on): array
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        DB::table('dm_members')->where('id', $found[1]->id)->update(['muted_at' => $on ? now() : null, 'updated_at' => now()]);

        return ['muted' => $on];
    }

    /** A person leaves a group. A conversation of two people is not left: it is muted or blocked. */
    public function leave(User $me, string $id): array
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c, $m] = $found;
        if ($c->kind !== 'group') {
            return $this->no(__('You cannot leave a conversation of two people. Mute it or block the person.'));
        }
        DB::table('dm_members')->where('id', $m->id)->update(['left_at' => now(), 'updated_at' => now()]);
        if ($c->mode === MessagePrivacy::MATRIX && $c->matrix_room_id !== null) {
            $this->privacy->removeFromRoom((string) $c->matrix_room_id, (string) $me->id);
        }

        return ['left' => true];
    }

    /** The file of a message, for a member of its conversation. Null for anybody else. */
    public function attachment(User $me, string $id, string $fileId): ?object
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null || ! Str::isUuid($fileId)) {
            return null;
        }

        $floor = $this->floor($found[0], $found[1]);

        return DB::table('dm_attachments as a')->join('dm_messages as g', 'g.id', '=', 'a.message_id')
            ->where('a.id', $fileId)->where('a.conversation_id', $id)->whereNull('g.deleted_at')
            ->when($floor > 0, fn ($q) => $q->where('g.seq', '>', $floor))->select('a.*')->first();
    }

    /**
     * Starts a call in a conversation. The call room belongs to the conversation, so every
     * member who joins is in the same call. A sealed conversation gets a line that says who
     * started it.
     */
    public function call(User $me, string $id, bool $announce = true): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        $matrix = $c->mode === MessagePrivacy::MATRIX && $c->matrix_room_id !== null;
        if ($c->kind === 'direct') {
            $other = $this->other((string) $c->id, $uid);
            if ($other === null || ($other->user_id === null && ! $matrix)) {
                return $this->no(__('A call to a person on another box needs an encrypted conversation. Both boxes need Matrix.'), 409);
            }
            if ($this->iBlocked($uid, $other) || ($other->user_id !== null && $this->blockedBy($uid, (string) $other->user_id))) {
                return $this->no(__('A call is not possible with this person.'), 403);
            }
        }
        // W-0546: the call of an encrypted room is made in the Matrix app, in that room. Its media
        // is end-to-end encrypted with the keys of the room. This node has none of them.
        if ($matrix) {
            return ['matrix_link' => 'https://matrix.to/#/'.rawurlencode((string) $c->matrix_room_id), 'end_to_end' => true, 'title' => $this->detail($c, $found[1], $me)['title']];
        }
        if ($announce && $c->mode !== MessagePrivacy::MATRIX) {
            $messageId = (string) Str::uuid();
            $this->append((string) $c->id, [
                'id' => $messageId, 'sender_user_id' => $uid, 'sender_label' => $this->nameOf($me), 'kind' => 'call',
                'body_sealed' => null, 'reply_to_id' => null, 'wire_id' => null, 'delivery' => 'here',
            ], null, $uid);
            // W-0548: the phones of the other members ring. A notice that fails never stops the call.
            rescue(fn () => $this->notice->newCall((string) $c->id, $messageId, $uid));
        }

        return ['room' => 'dm-'.$c->id, 'title' => $this->detail($c, $found[1], $me)['title']];
    }

    // ── Block and report ─────────────────────────────────────────────────────────────────────

    /**
     * Blocks a person of a conversation. In a conversation of two people that is the other
     * person. In a group the person is named.
     */
    public function block(User $me, string $id, ?string $userId = null): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        $target = $c->kind === 'direct'
            ? $this->other((string) $c->id, $uid)
            : ($userId !== null && Str::isUuid($userId) && $userId !== $uid ? DB::table('dm_members')->where('conversation_id', $c->id)->where('user_id', $userId)->first() : null);
        if ($target === null) {
            return $this->no(__('Choose the person to block.'));
        }
        if (! $this->iBlocked($uid, $target)) {
            DB::table('dm_blocks')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $uid, 'blocked_user_id' => $target->user_id,
                'blocked_address' => $target->user_id === null ? strtolower((string) $target->remote_address) : null,
                'label' => (string) $target->label, 'created_at' => now(),
            ]);
        }
        // In an encrypted room of two people the node takes the blocked person out of the room.
        $removed = false;
        if ($c->kind === 'direct' && $c->mode === MessagePrivacy::MATRIX && $c->matrix_room_id !== null && $target->user_id !== null) {
            $removed = $this->privacy->removeFromRoom((string) $c->matrix_room_id, (string) $target->user_id);
        }

        return ['blocked' => true, 'encrypted_group' => $c->kind === 'group' && $c->mode === MessagePrivacy::MATRIX, 'removed_from_room' => $removed, 'blocks' => $this->blocks($me)];
    }

    public function unblock(User $me, string $blockId): array
    {
        if (Str::isUuid($blockId) && $this->ready()) {
            DB::table('dm_blocks')->where('id', $blockId)->where('user_id', (string) $me->id)->delete();
        }

        return ['blocks' => $this->blocks($me)];
    }

    /** @return list<array{id: string, label: string}> the people this person blocked */
    public function blocks(User $me): array
    {
        if (! $this->ready() || ! Schema::hasTable('dm_blocks')) {
            return [];
        }

        return DB::table('dm_blocks')->where('user_id', (string) $me->id)->orderByDesc('created_at')->limit(self::MAX_BLOCKS)->get(['id', 'label'])
            ->map(fn ($b) => ['id' => (string) $b->id, 'label' => (string) $b->label])->all();
    }

    /**
     * Reports a conversation, or one message of it, to the people who run this node. A copy of
     * the reported message goes with the report when the node can read the message.
     */
    public function report(User $me, string $id, ?string $messageId, string $reason): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        $reason = mb_substr(trim($reason), 0, 500);
        if ($reason === '') {
            return $this->no(__('Say what is wrong.'));
        }
        $message = $messageId !== null && Str::isUuid($messageId)
            ? DB::table('dm_messages')->where('id', $messageId)->where('conversation_id', $c->id)->whereNull('deleted_at')->first()
            : null;
        if ($messageId !== null && $messageId !== '' && $message === null) {
            return $this->no(__('That message is no longer there.'));
        }
        $other = $c->kind === 'direct' ? $this->other((string) $c->id, $uid) : null;
        $reportId = (string) Str::uuid();
        $copy = $message !== null ? $this->privacy->open((string) $c->id, $message->body_sealed) : '';
        DB::table('dm_reports')->insert([
            'id' => $reportId, 'reporter_user_id' => $uid, 'reporter_label' => $this->nameOf($me), 'conversation_id' => (string) $c->id,
            'message_id' => $message?->id,
            'reported_user_id' => $message !== null ? $message->sender_user_id : $other?->user_id,
            'reported_label' => $message !== null ? (string) $message->sender_label : ($other !== null ? (string) $other->label : null),
            'reason' => $reason, 'copy_sealed' => $copy === '' ? null : $this->privacy->seal('report:'.$reportId, $copy),
            'status' => 'open', 'created_at' => now(),
        ]);
        // A message that came from another node is also reported to the people who run that node.
        $told = $message !== null && $message->sender_user_id === null && $message->wire_id !== null && $this->courier->tellReport($reportId);

        return ['reported' => true, 'copy_sent' => $copy !== '', 'told_other_box' => $told];
    }

    /** The open reports, for a person who runs this node. Anybody else gets an empty list. */
    public function reports(User $by): array
    {
        if (! (bool) $by->is_operator || ! $this->ready() || ! Schema::hasTable('dm_reports')) {
            return [];
        }

        return DB::table('dm_reports')->where('status', 'open')->orderByDesc('created_at')->limit(100)->get()->map(fn ($r) => [
            'id' => (string) $r->id, 'reporter' => (string) $r->reporter_label, 'reported' => $r->reported_label, 'reason' => (string) $r->reason,
            'copy' => $r->copy_sealed === null ? null : $this->privacy->open('report:'.$r->id, $r->copy_sealed),
            'at' => (string) $r->created_at,
        ])->all();
    }

    /** A person who runs this node closes a report. */
    public function closeReport(User $by, string $reportId): array
    {
        if (! (bool) $by->is_operator) {
            return $this->no(__('Only the people who run this box close a report.'), 403);
        }
        $changed = Str::isUuid($reportId) && $this->ready()
            ? DB::table('dm_reports')->where('id', $reportId)->where('status', 'open')->update(['status' => 'closed', 'closed_by' => (string) $by->id, 'closed_at' => now()])
            : 0;

        return $changed === 1 ? ['reports' => $this->reports($by)] : ['missing' => true];
    }

    // ── A message from another node ──────────────────────────────────────────────────────────

    /**
     * Takes one message that a trusted node delivered. Returns the HTTP status and the answer.
     * A message that arrives twice makes no second row.
     *
     * @return array{0: int, 1: array{state: string}}
     */
    public function receive(string $serverId, array $body): array
    {
        $serverId = strtolower($serverId);
        $wire = (string) ($body['wire_id'] ?? '');
        $from = strtolower(trim((string) ($body['from'] ?? '')));
        $to = trim((string) ($body['to'] ?? ''));
        $text = trim((string) ($body['body'] ?? ''));
        if (! $this->ready() || ($body['type'] ?? '') !== 'message' || ! Str::isUuid($wire) || ! Str::isUuid($serverId)
            || $from === '' || strlen($from) > 320 || $to === '' || $text === '' || mb_strlen($text) > self::MAX_BODY) {
            return [422, ['state' => 'invalid']];
        }
        if (DB::table('dm_messages')->where('wire_id', $wire)->exists()) {
            return [200, ['state' => 'duplicate']];
        }
        try {
            $owner = $this->book->resolve($to)['owner'];
        } catch (InvalidArgumentException) {
            $owner = null;
        }
        $person = $owner !== null && $owner['type'] === 'user' ? User::query()->find($owner['id']) : null;
        if ($person === null) {
            return [404, ['state' => 'unknown']];
        }
        $uid = (string) $person->id;
        // The same answer for "no link" and "blocked", so the other node does not learn of a block.
        if (! $this->transport->accepts($person, $serverId) || $this->addressBlocked($uid, $from)) {
            return [403, ['state' => 'refused']];
        }

        $label = mb_substr(trim((string) ($body['from_label'] ?? '')), 0, 160);
        $id = $this->remoteDirect($uid, $this->nameOf($person), $from, $serverId, $label !== '' ? $label : $from);
        $replyWire = (string) ($body['reply_wire_id'] ?? '');
        $reply = Str::isUuid($replyWire) ? DB::table('dm_messages')->where('wire_id', $replyWire)->where('conversation_id', $id)->value('id') : null;
        $messageId = (string) Str::uuid();
        try {
            $this->append($id, [
                'id' => $messageId, 'sender_user_id' => null, 'sender_label' => $label !== '' ? $label : $from, 'kind' => 'text',
                'body_sealed' => $this->privacy->seal($id, $text), 'reply_to_id' => $reply, 'wire_id' => $wire, 'delivery' => 'received',
            ], null, null);
        } catch (QueryException) {
            // The same message arrived in two requests at once. The first one stands.
            return [200, ['state' => 'duplicate']];
        }
        // The person gets a notice on their devices, under their own settings.
        $this->notice->newMessage($id, $messageId, null);

        return [200, ['state' => 'stored']];
    }

    /**
     * W-0546: the Matrix part of a conversation across two nodes. Another node asks for the
     * Matrix name of a person here ("matrix_id"), or tells this node the encrypted room it made
     * for a person here ("matrix_room"). Both need the same link as a message.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receiveMatrix(string $serverId, array $body): array
    {
        $serverId = strtolower($serverId);
        $type = (string) ($body['type'] ?? '');
        $from = strtolower(trim((string) ($body['from'] ?? '')));
        $to = trim((string) ($body['to'] ?? ''));
        if (! $this->ready() || ! in_array($type, ['matrix_id', 'matrix_room'], true) || ! Str::isUuid($serverId)
            || $from === '' || strlen($from) > 320 || $to === '' || strlen($to) > 320) {
            return [422, ['state' => 'invalid']];
        }
        try {
            $owner = $this->book->resolve($to)['owner'];
        } catch (InvalidArgumentException) {
            $owner = null;
        }
        $person = $owner !== null && $owner['type'] === 'user' ? User::query()->find($owner['id']) : null;
        if ($person === null) {
            return [404, ['state' => 'unknown']];
        }
        $uid = (string) $person->id;
        // The same answer for "no link" and "blocked", as for a message.
        if (! $this->transport->accepts($person, $serverId) || $this->addressBlocked($uid, $from)) {
            return [403, ['state' => 'refused']];
        }
        if ($this->privacy->wanted() !== MessagePrivacy::MATRIX) {
            return [200, ['state' => 'sealed']];
        }
        if ($type === 'matrix_id') {
            $mxid = $this->privacy->mxidOf($uid);

            return $mxid !== null ? [200, ['state' => 'matrix', 'mxid' => $mxid]] : [200, ['state' => 'sealed']];
        }

        // The room must be on the homeserver of the node that made it.
        $room = trim((string) ($body['room_id'] ?? ''));
        $peer = \App\Models\FederationPeer::query()->where('server_id', $serverId)->first();
        if ($peer === null || ! MessagePrivacy::onServer($room, (string) $peer->matrixServerName(), '!')) {
            return [422, ['state' => 'invalid']];
        }
        $key = 'r:'.$uid.':'.$serverId.':'.sha1($from);
        if (DB::table('dm_conversations')->where('direct_key', $key)->exists()) {
            // A conversation of these two people stands here already. It keeps its mode.
            return [200, ['state' => 'kept']];
        }
        $label = mb_substr(trim((string) ($body['from_label'] ?? '')), 0, 160);
        $this->create('direct', null, $key, null, $uid, [
            ['user_id' => $uid, 'label' => $this->nameOf($person), 'role' => 'owner'],
            ['user_id' => null, 'label' => $label !== '' ? $label : $from, 'role' => 'member', 'remote_address' => $from, 'remote_server_id' => $serverId],
        ], $room);

        return [200, ['state' => 'stored']];
    }

    /**
     * W-0546: a new conversation with a person of another node as an encrypted Matrix room, when
     * both nodes run Matrix. Returns its id, or null when the conversation stays on the signed
     * node link.
     *
     * @param  array{link_id: string, server_id: string}  $route
     */
    private function remoteRoom(User $me, array $route, string $address, string $label): ?string
    {
        $uid = (string) $me->id;
        $key = 'r:'.$uid.':'.$route['server_id'].':'.sha1($address);
        if (! $this->transport instanceof PeerQuestions || $this->privacy->wanted() !== MessagePrivacy::MATRIX
            || DB::table('dm_conversations')->where('direct_key', $key)->exists()) {
            return null;
        }
        $from = $this->myAddress($me);
        if ($from === null) {
            return null;
        }
        $envelope = ['from' => $from, 'from_label' => $this->nameOf($me), 'to' => $address];
        $answer = $this->transport->ask($route, ['type' => 'matrix_id'] + $envelope);
        $mxid = is_array($answer) && ($answer['state'] ?? null) === 'matrix' ? (string) ($answer['mxid'] ?? '') : '';
        // Only a name on the homeserver of that node is invited. A node cannot bring in a third server.
        $peer = \App\Models\FederationPeer::query()->where('server_id', $route['server_id'])->first();
        if ($peer === null || ! MessagePrivacy::onServer($mxid, (string) $peer->matrixServerName(), '@')) {
            return null;
        }
        $room = $this->privacy->openRoom(null, [$uid], true, [$mxid]);
        if ($room === null) {
            return null;
        }
        $id = $this->create('direct', null, $key, null, $uid, [
            ['user_id' => $uid, 'label' => $this->nameOf($me), 'role' => 'owner'],
            ['user_id' => null, 'label' => mb_substr($label, 0, 160), 'role' => 'member', 'remote_address' => $address, 'remote_server_id' => $route['server_id']],
        ], $room);
        // The other node is told the room, so the conversation shows in its list too. The invitation
        // itself reaches the person through Matrix whether this message arrives or not.
        $this->transport->ask($route, ['type' => 'matrix_room', 'room_id' => $room] + $envelope);

        return $id;
    }

    // ── Limits ───────────────────────────────────────────────────────────────────────────────

    /** The largest file of one message in megabytes, from the settings of this node. */
    public static function maxFileMb(): int
    {
        return max(1, (int) config('messages.attachments.max_mb', (int) config('household.files.max_mb', 25)));
    }

    public static function maxFileBytes(): int
    {
        return self::maxFileMb() * 1024 * 1024;
    }

    public static function disk(): string
    {
        return (string) config('messages.attachments.disk', config('household.files.disk', 'local'));
    }

    // ── Private parts ────────────────────────────────────────────────────────────────────────

    /**
     * The gate of every read and write: the conversation and this person's row in it, or null.
     *
     * @return array{0: object, 1: object}|null
     */
    private function mine(string $uid, string $id): ?array
    {
        if (! Str::isUuid($id) || ! $this->ready()) {
            return null;
        }
        $member = DB::table('dm_members')->where('conversation_id', $id)->where('user_id', $uid)->whereNull('left_at')->first();
        $conversation = $member !== null ? DB::table('dm_conversations')->where('id', $id)->first() : null;
        if ($conversation === null) {
            return null;
        }
        // A group of a household is open only while the person is in that household.
        if ($conversation->household_id !== null && (! Schema::hasTable('household_members') || ! $this->households->membership($uid, (string) $conversation->household_id))) {
            return null;
        }

        return [$conversation, $member];
    }

    /** What the page shows about one conversation. */
    private function detail(object $c, object $m, User $me): array
    {
        $uid = (string) $me->id;
        $members = DB::table('dm_members')->where('conversation_id', $c->id)->whereNull('left_at')->orderBy('created_at')->limit(max(2, (int) config('messages.group_max', 50)) + 1)->get();
        $other = $c->kind === 'direct' ? $members->first(fn ($x) => (string) $x->user_id !== $uid) : null;
        $remote = $other !== null && $other->user_id === null;

        return [
            'id' => (string) $c->id,
            'kind' => (string) $c->kind,
            'title' => $c->kind === 'direct' ? (string) ($other->label ?? '') : (string) $c->title,
            'encryption' => $this->privacy->label((string) $c->mode),
            // The link opens the room in the person's Matrix app. It holds no key.
            'matrix_link' => $c->mode === MessagePrivacy::MATRIX && $c->matrix_room_id !== null ? 'https://matrix.to/#/'.rawurlencode((string) $c->matrix_room_id) : null,
            'household' => $c->household_id !== null,
            'muted' => $m->muted_at !== null,
            'blocked_by_me' => $other !== null && $this->iBlocked($uid, $other),
            'other_box' => $remote,
            // Lane messages-across: how the conversation travels. "node_link" is the signed link between two nodes, with a sealed copy on each.
            'protection' => $c->mode === MessagePrivacy::MATRIX ? 'matrix' : ($remote ? 'node_link' : 'sealed'),
            'address' => $remote ? (string) $other->remote_address : null,
            'reachable' => ! $remote || $this->transport->route($me, [(string) $other->remote_server_id]) !== null,
            'last_seq' => (int) $c->last_seq,
            'last_read_seq' => (int) $m->last_read_seq,
            'file_max_mb' => self::maxFileMb(),
            // W-0504: who reads the earlier messages, who the admins are, and whether this person sets it. Null for two people.
            'rules' => $this->rulesView($c, $members, $uid),
            'members' => $members->map(fn ($x) => [
                'user_id' => $x->user_id !== null ? (string) $x->user_id : null, 'label' => (string) $x->label,
                'me' => (string) $x->user_id === $uid, 'other_box' => $x->user_id === null,
            ])->values()->all(),
        ];
    }

    /** The conversation of two people of this node. It is made when there is none. */
    private function direct(User $me, object $other): string
    {
        $a = (string) $me->id;
        $b = (string) $other->id;
        $key = 'u:'.(strcmp($a, $b) < 0 ? $a.':'.$b : $b.':'.$a);
        $have = DB::table('dm_conversations')->where('direct_key', $key)->value('id');
        if ($have !== null) {
            return (string) $have;
        }

        return $this->create('direct', null, $key, null, $a, [
            ['user_id' => $a, 'label' => $this->nameOf($me), 'role' => 'owner'],
            ['user_id' => $b, 'label' => $this->nameOf($other), 'role' => 'member'],
        ]);
    }

    /** The conversation of a person of this node with a person of another node. */
    private function remoteDirect(string $uid, string $myLabel, string $address, string $serverId, string $label): string
    {
        $key = 'r:'.$uid.':'.$serverId.':'.sha1($address);
        $have = DB::table('dm_conversations')->where('direct_key', $key)->value('id');
        if ($have !== null) {
            return (string) $have;
        }

        return $this->create('direct', null, $key, null, $uid, [
            ['user_id' => $uid, 'label' => $myLabel, 'role' => 'owner'],
            ['user_id' => null, 'label' => mb_substr($label, 0, 160), 'role' => 'member', 'remote_address' => $address, 'remote_server_id' => $serverId],
        ]);
    }

    /**
     * Makes a conversation and its members. When every person is on this node and the node runs
     * Matrix, the conversation is an encrypted room. When the room cannot be made, or a person is
     * on another node, the conversation is sealed storage, and its label says so.
     *
     * W-0546: $room is an encrypted room that is already made, for a conversation across nodes.
     *
     * @param  list<array<string, mixed>>  $members
     */
    private function create(string $kind, ?string $title, ?string $key, ?string $householdId, string $by, array $members, ?string $room = null): string
    {
        $id = (string) Str::uuid();
        $local = array_values(array_filter(array_map(fn ($m) => $m['user_id'] ?? null, $members)));
        $mode = $room !== null ? MessagePrivacy::MATRIX : MessagePrivacy::SEALED;
        if ($room === null && count($local) === count($members) && $this->privacy->wanted() === MessagePrivacy::MATRIX) {
            $room = $this->privacy->openRoom($title, $local, $kind === 'direct');
            $mode = $room !== null ? MessagePrivacy::MATRIX : MessagePrivacy::SEALED;
        }
        $now = now();
        try {
            DB::transaction(function () use ($id, $kind, $title, $key, $householdId, $by, $members, $mode, $room, $now) {
                DB::table('dm_conversations')->insert([
                    'id' => $id, 'kind' => $kind, 'title' => $title, 'direct_key' => $key, 'household_id' => $householdId, 'created_by' => $by,
                    'mode' => $mode, 'matrix_room_id' => $room, 'last_seq' => 0, 'last_activity_ms' => self::nowMs(), 'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($members as $member) {
                    DB::table('dm_members')->insert([
                        'id' => (string) Str::uuid(), 'conversation_id' => $id, 'user_id' => $member['user_id'] ?? null,
                        'remote_address' => $member['remote_address'] ?? null, 'remote_server_id' => $member['remote_server_id'] ?? null,
                        'label' => (string) $member['label'], 'role' => (string) $member['role'], 'last_read_seq' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ] + ($this->hasJoinedSeq() ? ['joined_seq' => 0] : []));
                }
            });
        } catch (QueryException $e) {
            // Another request made the conversation of the same two people first. That one stands.
            $have = $key !== null ? DB::table('dm_conversations')->where('direct_key', $key)->value('id') : null;
            if ($have === null) {
                throw $e;
            }

            return (string) $have;
        }

        return $id;
    }

    /**
     * Writes one message at the end of a conversation. The message number is taken under a lock
     * on the conversation row, so two messages never share a number.
     *
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>|null  $file
     */
    private function append(string $conversationId, array $message, ?array $file, ?string $senderId): void
    {
        DB::transaction(function () use ($conversationId, $message, $file, $senderId) {
            $row = DB::table('dm_conversations')->where('id', $conversationId)->lockForUpdate()->first(['last_seq']);
            $seq = (int) ($row->last_seq ?? 0) + 1;
            DB::table('dm_messages')->insert($message + ['conversation_id' => $conversationId, 'seq' => $seq, 'created_at' => now()]);
            if ($file !== null) {
                DB::table('dm_attachments')->insert($file + ['message_id' => $message['id']]);
            }
            DB::table('dm_conversations')->where('id', $conversationId)->update(['last_seq' => $seq, 'last_activity_ms' => self::nowMs(), 'updated_at' => now()]);
            if ($senderId !== null) {
                // The sender has read their own message.
                DB::table('dm_members')->where('conversation_id', $conversationId)->where('user_id', $senderId)->update(['last_read_seq' => $seq, 'updated_at' => now()]);
            }
        });
    }

    /** Gives a stored message to the other node and records the answer. A message that was not taken waits for the next try. */
    private function handOver(array $route, string $messageId, array $envelope): void
    {
        $this->courier->handOver($route, $messageId, $envelope);
    }

    /** One message in the shape the page shows. */
    private function one(object $c, string $messageId, string $uid): ?array
    {
        $rows = DB::table('dm_messages')->where('id', $messageId)->get();

        return $this->shapes($c, $rows, $uid)[0] ?? null;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>> in the order of $rows
     */
    private function shapes(object $c, Collection $rows, string $uid, int $floor = 0): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $cid = (string) $c->id;
        $replyIds = $rows->pluck('reply_to_id')->filter()->unique()->values()->all();
        $replies = $replyIds === [] ? collect() : DB::table('dm_messages')->whereIn('id', $replyIds)->where('conversation_id', $cid)->get()->keyBy('id');
        $files = DB::table('dm_attachments')->whereIn('message_id', $rows->pluck('id')->all())->get()->keyBy('message_id');

        return $rows->map(function ($r) use ($cid, $uid, $replies, $files, $floor) {
            $reply = $r->reply_to_id !== null ? ($replies[$r->reply_to_id] ?? null) : null;
            $file = $files[$r->id] ?? null;

            return [
                'id' => (string) $r->id,
                'seq' => (int) $r->seq,
                'mine' => $r->sender_user_id !== null && (string) $r->sender_user_id === $uid,
                'sender' => (string) $r->sender_label,
                'kind' => (string) $r->kind,
                'body' => $this->privacy->open($cid, $r->body_sealed),
                'reply_to' => $reply === null ? null : [
                    'id' => (string) $reply->id, 'sender' => (string) $reply->sender_label,
                    // W-0504: the text of an answered message from before the member joined is not shown.
                    'body' => $reply->deleted_at !== null || (int) $reply->seq <= $floor ? '' : mb_strimwidth($this->privacy->open($cid, $reply->body_sealed), 0, 140, '...'),
                ],
                'file' => $file === null ? null : [
                    'id' => (string) $file->id, 'name' => (string) $file->name, 'mime' => (string) $file->mime, 'bytes' => (int) $file->bytes,
                    'url' => "/messages/{$cid}/files/{$file->id}",
                ],
                'delivery' => (string) $r->delivery,
                'at' => (string) $r->created_at,
            ];
        })->values()->all();
    }

    /** The other person of a conversation of two people. */
    private function other(string $conversationId, string $uid): ?object
    {
        return DB::table('dm_members')->where('conversation_id', $conversationId)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $uid))->orderBy('created_at')->first();
    }

    /**
     * The name of the other person of each conversation of two people.
     *
     * @param  list<string>  $conversationIds
     * @return array<string, string>
     */
    private function otherLabels(array $conversationIds, string $uid): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return DB::table('dm_members')->whereIn('conversation_id', $conversationIds)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $uid))
            ->get(['conversation_id', 'label'])->mapWithKeys(fn ($m) => [(string) $m->conversation_id => (string) $m->label])->all();
    }

    /** Did this person block that member? */
    private function iBlocked(string $uid, object $member): bool
    {
        return $member->user_id !== null
            ? DB::table('dm_blocks')->where('user_id', $uid)->where('blocked_user_id', $member->user_id)->exists()
            : $this->addressBlocked($uid, strtolower((string) $member->remote_address));
    }

    /** Did that person block this person? */
    private function blockedBy(string $uid, string $otherId): bool
    {
        return DB::table('dm_blocks')->where('user_id', $otherId)->where('blocked_user_id', $uid)->exists();
    }

    private function addressBlocked(string $uid, string $address): bool
    {
        return DB::table('dm_blocks')->where('user_id', $uid)->where('blocked_address', $address)->exists();
    }

    /** @return list<string> the people of this node that this person blocked */
    private function blockedIds(string $uid): array
    {
        return DB::table('dm_blocks')->where('user_id', $uid)->whereNotNull('blocked_user_id')->limit(self::MAX_BLOCKS)->pluck('blocked_user_id')->map(fn ($v) => (string) $v)->all();
    }

    /** @return list<string> the households this person is in */
    private function homes(string $uid): array
    {
        return Schema::hasTable('household_members') ? $this->households->ids($uid) : [];
    }

    /**
     * Puts the person in the group of each of their households, when they are not in it yet. A
     * person who left such a group stays out of it.
     *
     * @param  list<string>  $homes
     */
    private function joinHouseholdGroups(User $me, array $homes): void
    {
        if ($homes === []) {
            return;
        }
        $uid = (string) $me->id;
        $groups = DB::table('dm_conversations')->whereIn('household_id', $homes)->limit(100)->pluck('id')->map(fn ($v) => (string) $v)->all();
        if ($groups === []) {
            return;
        }
        $have = DB::table('dm_members')->where('user_id', $uid)->whereIn('conversation_id', $groups)->pluck('conversation_id')->map(fn ($v) => (string) $v)->all();
        $new = array_values(array_diff($groups, $have));
        // W-0504: the number of the last message at the time the person joins. The rule "from joining" reads after it.
        $last = $new !== [] && $this->hasJoinedSeq() ? DB::table('dm_conversations')->whereIn('id', $new)->pluck('last_seq', 'id')->all() : null;
        foreach ($new as $conversationId) {
            try {
                DB::table('dm_members')->insert([
                    'id' => (string) Str::uuid(), 'conversation_id' => $conversationId, 'user_id' => $uid, 'label' => $this->nameOf($me),
                    'role' => 'member', 'last_read_seq' => 0, 'created_at' => now(), 'updated_at' => now(),
                ] + ($last !== null ? ['joined_seq' => (int) ($last[$conversationId] ?? 0)] : []));
            } catch (QueryException) {
                // Another request added the row first.
            }
        }
    }

    /** Threads of other channels, for the first page of the list. A channel that fails shows nothing. */
    private function otherChannels(User $me): array
    {
        $out = [];
        foreach (app()->tagged('messages.thread_sources') as $source) {
            try {
                if ($source instanceof ThreadSource) {
                    array_push($out, ...array_slice($source->threads($me, self::PAGE), 0, self::PAGE));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        usort($out, fn ($a, $b) => ((int) ($b['at_ms'] ?? 0)) <=> ((int) ($a['at_ms'] ?? 0)));

        return $out;
    }

    /** The address this person writes from, for the other node to answer. Null when they have none. */
    private function myAddress(User $me): ?string
    {
        return $this->courier->addressOf($me);
    }

    /** @return array{0: int, 1: string}|null the place in the list that a `next` value names */
    private function cursor(?string $after): ?array
    {
        if ($after === null || ! preg_match('/^(\d{1,18})\.([0-9a-fA-F-]{36})$/', $after, $m)) {
            return null;
        }

        return [(int) $m[1], strtolower($m[2])];
    }

    private function nameOf(object $person): string
    {
        return mb_substr((string) (($person->display_name ?? '') ?: ($person->name ?? '')), 0, 160);
    }

    /** @return array{problem: string, status: int} */
    private function no(string $sentence, int $status = 422): array
    {
        return ['problem' => $sentence, 'status' => $status];
    }

    // ── The rules of a group (W-0504) ────────────────────────────────────────────────────────

    private ?RoomRules $roomRules = null;

    private bool $joinedSeq = false;

    private function roomRules(): RoomRules
    {
        return $this->roomRules ??= app(RoomRules::class);
    }

    /** True when the members table holds the join number. Only a true answer is kept. */
    private function hasJoinedSeq(): bool
    {
        return $this->joinedSeq = $this->joinedSeq || Schema::hasColumn('dm_members', 'joined_seq');
    }

    /** The first history rule of a conversation: an encrypted room starts "from joining", sealed storage starts with all of it. */
    private function firstHistory(object $c): string
    {
        return $c->mode === MessagePrivacy::MATRIX ? RoomRules::JOINED : RoomRules::ALL;
    }

    /** The message number a member reads after. 0 when the member reads every message. */
    private function floor(object $c, object $m): int
    {
        return $this->roomRules()->conversationFloor($c, $m);
    }

    /**
     * The floors of one page of the list.
     *
     * @param  array<string, string>  $memberRows  conversation id => this person's member row id, for sealed groups
     * @return array<string, int> conversation id => floor, for the groups with the rule "from joining"
     */
    private function floors(array $memberRows): array
    {
        $joined = $this->roomRules()->joinedOnly(RoomRules::CONVERSATION, array_map('strval', array_keys($memberRows)));
        if ($joined === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('dm_members')->whereIn('id', array_values(array_intersect_key($memberRows, array_flip($joined))))->get() as $m) {
            $out[(string) $m->conversation_id] = $this->roomRules()->joinFloor($m);
        }

        return $out;
    }

    /**
     * What the page shows about the rules of a group. Null for a conversation of two people: both
     * are in it from its first message, so there is no earlier history and nothing to set.
     *
     * @param  Collection<int, object>  $members  the members who are in the conversation now
     * @return array<string, mixed>|null
     */
    private function rulesView(object $c, Collection $members, string $uid): ?array
    {
        if ($c->kind !== 'group') {
            return null;
        }
        $store = $this->roomRules();
        $ids = $members->pluck('user_id')->filter()->map(fn ($v) => (string) $v)->values()->all();
        $rule = $store->of(RoomRules::CONVERSATION, (string) $c->id, $this->firstHistory($c), (string) $c->created_by);
        $admins = $store->admins($rule, $ids, (string) $c->created_by);

        return [
            'history' => $rule['history'],
            'admins' => $admins['admins'],
            'admin_ids' => $admins['admin_ids'],
            'can_set' => $store->ready() && in_array($uid, $admins['admin_ids'], true),
            'url' => '/messages/'.$c->id.'/rules',
        ];
    }

    /**
     * An admin of a group changes its rules. A null value keeps what the group has.
     *
     * @param  list<string>  $adminIds
     */
    public function setRules(User $me, string $id, ?string $history, ?string $mode, array $adminIds): array
    {
        $uid = (string) $me->id;
        $found = $this->mine($uid, $id);
        if ($found === null) {
            return ['missing' => true];
        }
        [$c] = $found;
        if ($c->kind !== 'group') {
            return $this->no(__('A conversation of two people has no rules to set.'));
        }
        $store = $this->roomRules();
        if (! $store->ready()) {
            return $this->no(__('This box is not ready for room rules yet.'), 503);
        }
        $members = DB::table('dm_members')->where('conversation_id', $c->id)->whereNull('left_at')->whereNotNull('user_id')
            ->limit(max(2, (int) config('messages.group_max', 50)) + 1)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        $rule = $store->of(RoomRules::CONVERSATION, (string) $c->id, $this->firstHistory($c), (string) $c->created_by);
        if (! in_array($uid, $store->admins($rule, $members, (string) $c->created_by)['admin_ids'], true)) {
            return $this->no(__('Only an admin of this group changes its rules.'), 403);
        }
        if ($history !== null && ! in_array($history, RoomRules::HISTORIES, true)) {
            return $this->no(__('Choose who reads the earlier messages.'));
        }
        $adminIds = array_values(array_unique(array_map('strval', $adminIds)));
        if ($mode !== null && ($problem = $store->refuses($mode, $adminIds, $members)) !== null) {
            return $this->no($problem);
        }
        // An encrypted room keeps its history rule on the homeserver. The rule is stored here only when the homeserver took it.
        if ($history !== null && $history !== $rule['history'] && $c->mode === MessagePrivacy::MATRIX && $c->matrix_room_id !== null
            && ! $this->privacy->setRoomHistory((string) $c->matrix_room_id, $history === RoomRules::JOINED)) {
            return $this->no(__('The chat server did not take the change. Try again.'), 503);
        }
        $store->save(RoomRules::CONVERSATION, (string) $c->id, $history, $mode, $mode !== null ? $adminIds : null, $uid);
        $fresh = $this->mine($uid, $id);

        return ['rules' => $this->rulesView($fresh[0], DB::table('dm_members')->where('conversation_id', $c->id)->whereNull('left_at')->limit(max(2, (int) config('messages.group_max', 50)) + 1)->get(), $uid)];
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // Lane translate-button (W-0694): what the translate control may read. Only a member gets an answer.

    /**
     * For a member: whether the conversation is end-to-end encrypted, and the text of one message
     * when $messageId is given. The body is null for an encrypted conversation, because this node
     * cannot read it. Null when the person is not in the conversation or the message is gone.
     *
     * @return array{e2ee: bool, body: ?string}|null
     */
    public function translationSource(User $me, string $id, ?string $messageId): ?array
    {
        $found = $this->mine((string) $me->id, $id);
        if ($found === null) {
            return null;
        }
        [$c, $m] = $found;
        if ($c->mode === MessagePrivacy::MATRIX) {
            return ['e2ee' => true, 'body' => null];
        }
        if ($messageId === null) {
            return ['e2ee' => false, 'body' => null];
        }
        if (! Str::isUuid($messageId)) {
            return null;
        }
        $floor = $this->floor($c, $m);
        $row = DB::table('dm_messages')->where('id', $messageId)->where('conversation_id', $c->id)->whereNull('deleted_at')
            ->when($floor > 0, fn ($q) => $q->where('seq', '>', $floor))->first(['body_sealed']);

        return $row === null ? null : ['e2ee' => false, 'body' => $this->privacy->open((string) $c->id, $row->body_sealed)];
    }
}
