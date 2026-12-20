<?php

namespace App\Services\Rooms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0504 - the rules of a room of messages (operator ruling 2026-12-20: "standard messaging rules
 * apply").
 *
 * A room has two rules, and its admins set both:
 *   history  "all": every member reads the earlier messages.
 *            "joined": each member reads from the time that member joined.
 *   admins   "everyone": every member is an admin. "one": one person. "few": a list of people.
 *
 * A room with no stored rule keeps its first rule: the history the room kind starts with, and one
 * admin, the person who made the room.
 *
 * This class holds the rule only. Who is a member, and when a member joined, is the answer of the
 * owner of each room kind (PrivateRoomService, DirectMessages). Each of them asks this class
 * before it shows a message.
 */
class RoomRules
{
    public const PRIVATE_ROOM = 'private_room';

    public const CONVERSATION = 'conversation';

    public const ALL = 'all';

    public const JOINED = 'joined';

    public const HISTORIES = [self::ALL, self::JOINED];

    public const EVERYONE = 'everyone';

    public const ONE = 'one';

    public const FEW = 'few';

    public const ADMIN_MODES = [self::EVERYONE, self::ONE, self::FEW];

    /** The cache key that changes with every change of a rule. A kept list of rooms is read again after it. */
    public const STAMP = 'room_rules.stamp';

    /** The most people a "few" list holds. */
    public const MAX_FEW = 20;

    private bool $ready = false;

    /** True when this node holds the tables. Only a true answer is kept. */
    public function ready(): bool
    {
        return $this->ready = $this->ready || (Schema::hasTable('room_rules') && Schema::hasTable('room_rule_admins'));
    }

    /**
     * The rule of one room. $firstHistory and $firstAdminId are the first rule of the room kind.
     *
     * @return array{history: string, admins: string, admin_ids: list<string>, stored: bool}
     */
    public function of(string $kind, string $roomId, string $firstHistory, ?string $firstAdminId): array
    {
        $row = $this->ready() ? DB::table('room_rules')->where('room_kind', $kind)->where('room_id', $roomId)->first() : null;
        if ($row === null) {
            return ['history' => $firstHistory, 'admins' => self::ONE, 'admin_ids' => $firstAdminId !== null ? [$firstAdminId] : [], 'stored' => false];
        }
        $mode = in_array($row->admins, self::ADMIN_MODES, true) ? (string) $row->admins : self::ONE;
        $ids = $mode === self::EVERYONE ? [] : DB::table('room_rule_admins')->where('room_kind', $kind)->where('room_id', $roomId)
            ->orderBy('created_at')->orderBy('id')->limit(self::MAX_FEW)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        if ($mode !== self::EVERYONE && $ids === [] && $firstAdminId !== null) {
            $ids = [$firstAdminId];
        }

        return ['history' => in_array($row->history, self::HISTORIES, true) ? (string) $row->history : $firstHistory, 'admins' => $mode, 'admin_ids' => $ids, 'stored' => true];
    }

    /**
     * The admins of a room among the people who are in it now. A room is never left with no
     * admin: when no listed admin is in the room, the first admin is the admin, and when that
     * person is gone too, every member is.
     *
     * @param  array{history: string, admins: string, admin_ids: list<string>}  $rule
     * @param  list<string>  $memberIds
     * @return array{admins: string, admin_ids: list<string>}
     */
    public function admins(array $rule, array $memberIds, ?string $firstAdminId): array
    {
        if ($rule['admins'] === self::EVERYONE) {
            return ['admins' => self::EVERYONE, 'admin_ids' => array_values($memberIds)];
        }
        $here = array_values(array_intersect($rule['admin_ids'], $memberIds));
        if ($here === [] && $firstAdminId !== null && in_array($firstAdminId, $memberIds, true)) {
            $here = [$firstAdminId];
        }

        return $here === [] ? ['admins' => self::EVERYONE, 'admin_ids' => array_values($memberIds)] : ['admins' => $rule['admins'], 'admin_ids' => $here];
    }

    /**
     * Checks a new admin set. Returns a sentence when it is refused, or null.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $memberIds
     */
    public function refuses(string $mode, array $ids, array $memberIds): ?string
    {
        if (! in_array($mode, self::ADMIN_MODES, true)) {
            return __('Choose who the admins are: everybody, one person or a few people.');
        }
        if ($mode === self::EVERYONE) {
            return null;
        }
        if (array_diff($ids, $memberIds) !== []) {
            return __('An admin must be a person in this room.');
        }
        if ($mode === self::ONE && count($ids) !== 1) {
            return __('Name one person as the admin.');
        }
        if ($mode === self::FEW && (count($ids) < 2 || count($ids) > self::MAX_FEW)) {
            return __('Name two or more people as the admins, up to :max.', ['max' => self::MAX_FEW]);
        }

        return null;
    }

    /**
     * Stores the rule of a room. A null value keeps what the room has.
     *
     * @param  list<string>|null  $adminIds
     */
    public function save(string $kind, string $roomId, ?string $history, ?string $mode, ?array $adminIds, string $by): void
    {
        DB::transaction(function () use ($kind, $roomId, $history, $mode, $adminIds, $by) {
            $now = now();
            $row = DB::table('room_rules')->where('room_kind', $kind)->where('room_id', $roomId)->lockForUpdate()->first();
            $set = array_filter(['history' => $history, 'admins' => $mode], fn ($v) => $v !== null) + ['changed_by' => $by, 'updated_at' => $now];
            if ($row === null) {
                DB::table('room_rules')->insert($set + ['id' => (string) Str::uuid(), 'room_kind' => $kind, 'room_id' => $roomId, 'admins' => self::ONE, 'created_at' => $now]);
            } else {
                DB::table('room_rules')->where('id', $row->id)->update($set);
            }
            if ($mode !== null) {
                DB::table('room_rule_admins')->where('room_kind', $kind)->where('room_id', $roomId)->delete();
                foreach ($mode === self::EVERYONE ? [] : array_values(array_unique($adminIds ?? [])) as $userId) {
                    DB::table('room_rule_admins')->insert(['id' => (string) Str::uuid(), 'room_kind' => $kind, 'room_id' => $roomId, 'user_id' => $userId, 'created_at' => $now]);
                }
            }
        });
        // A kept list of rooms holds the last message of each room. It is read again after a change of a rule.
        Cache::forever(self::STAMP, (string) Str::uuid());
    }

    /** The value that changes with every change of a rule on this node. */
    public static function stamp(): string
    {
        return (string) Cache::get(self::STAMP, '');
    }

    /**
     * The message number a member of a conversation reads after. 0 when the member reads every
     * message. Under the rule "from joining" it is the number of the last message at the time the
     * member joined. A conversation of two people has no earlier history. An encrypted room starts
     * with "from joining", sealed storage starts with all of it.
     *
     * @param  object  $conversation  a dm_conversations row: id, kind, mode
     * @param  object  $member  the reader's dm_members row
     */
    public function conversationFloor(object $conversation, object $member): int
    {
        if (($conversation->kind ?? null) !== 'group') {
            return 0;
        }
        $first = ($conversation->mode ?? null) === 'matrix' ? self::JOINED : self::ALL;

        return $this->of(self::CONVERSATION, (string) $conversation->id, $first, null)['history'] === self::JOINED ? $this->joinFloor($member) : 0;
    }

    /** The number of the last message of a conversation at the time this member joined it. */
    public function joinFloor(object $member): int
    {
        if (isset($member->joined_seq)) {
            return (int) $member->joined_seq;
        }

        // A member row from before the join number was kept: the messages written before the row.
        return (int) DB::table('dm_messages')->where('conversation_id', $member->conversation_id)->where('created_at', '<', $member->created_at)->max('seq');
    }

    /**
     * Of these rooms, the ones whose stored history rule is "joined". One bounded read for a page
     * of a list.
     *
     * @param  list<string>  $roomIds
     * @return list<string>
     */
    public function joinedOnly(string $kind, array $roomIds): array
    {
        if ($roomIds === [] || ! $this->ready()) {
            return [];
        }

        return DB::table('room_rules')->where('room_kind', $kind)->whereIn('room_id', $roomIds)->where('history', self::JOINED)
            ->pluck('room_id')->map(fn ($v) => (string) $v)->all();
    }
}
