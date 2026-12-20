<?php

namespace App\Services\Messages\Translation;

use App\Models\Board;
use App\Models\MatrixRoom;
use App\Models\SocialMembership;
use App\Models\User;
use App\Services\Matrix\MatrixClientService;
use App\Services\Matrix\Translation\TranslationGate;
use App\Services\Messages\DirectMessages;
use App\Services\Rooms\BoardRoomAccess;
use Illuminate\Support\Facades\Schema;

/**
 * Lane translate-button (W-0694). Where a message to translate comes from, and whether the reader
 * may read it.
 *
 *   dm    a direct conversation. Only a member reads it (DirectMessages). It is always private.
 *   room  a Matrix room, named by its room id. A public room is read by every signed-in person. A
 *         private room of people is read by its members. A board room is read by its seated
 *         members, and by everybody when the board is of a public body. Any other private room
 *         answers "not found" (fail closed).
 *
 * Privacy follows TranslationGate::isPrivate, the rail the server route already uses. The text of
 * a room message is read from the homeserver of this node by its event id. The text a browser
 * sends is never trusted.
 */
class MessageSources
{
    public const KINDS = ['dm', 'room'];

    public function __construct(
        private readonly DirectMessages $messages,
        private readonly TranslationGate $gate,
    ) {}

    /**
     * What a conversation or room is for this reader, or null when they cannot read it.
     *
     * @return array{private: bool, e2ee: bool, room: ?MatrixRoom}|null
     */
    public function place(User $me, string $kind, string $source): ?array
    {
        if ($kind === 'dm') {
            $found = $this->messages->translationSource($me, $source, null);

            return $found === null ? null : ['private' => true, 'e2ee' => (bool) $found['e2ee'], 'room' => null];
        }
        if ($kind !== 'room' || $source === '' || ! Schema::hasTable('matrix_rooms')) {
            return null;
        }
        $room = MatrixRoom::query()->where('matrix_room_id', $source)->first();
        if ($room === null || $room->tombstoned_at !== null) {
            return null;
        }
        $private = $this->gate->isPrivate($room);
        if (! $private) {
            return ['private' => false, 'e2ee' => false, 'room' => $room];
        }
        if (! $this->privateReader($me, $room)) {
            return null;
        }

        return ['private' => true, 'e2ee' => (bool) $room->is_encrypted, 'room' => $room];
    }

    /**
     * The text of one message, or null when it is gone, removed or not a text.
     *
     * @param  array{private: bool, e2ee: bool, room: ?MatrixRoom}  $place
     */
    public function text(User $me, string $kind, string $source, string $messageKey, array $place): ?string
    {
        if ($place['e2ee']) {
            return null; // the server never takes the text of an encrypted conversation
        }
        if ($kind === 'dm') {
            $found = $this->messages->translationSource($me, $source, $messageKey);

            return $found === null || $found['body'] === null ? null : (string) $found['body'];
        }
        if ($messageKey === '' || ! str_starts_with($messageKey, '$') || mb_strlen($messageKey) > 255) {
            return null;
        }
        try {
            $event = app(MatrixClientService::class)->getEvent($source, $messageKey);
        } catch (\Throwable) {
            return null;
        }
        $content = is_array($event['content'] ?? null) ? $event['content'] : [];
        $removed = ! empty($event['unsigned']['redacted_because']) || $content === [];
        if ($removed || ($event['type'] ?? '') !== 'm.room.message' || ($event['room_id'] ?? $source) !== $source
            || ! in_array($content['msgtype'] ?? '', ['m.text', 'm.notice', 'm.emote'], true) || ! is_string($content['body'] ?? null)) {
            return null;
        }
        // W-0504: a member of a private room does not get the text of a message from before the time that member joined, when the room has that rule.
        $room = $place['room'] ?? null;
        if ($room !== null && $room->entity_type === MatrixRoom::ENTITY_SOCIAL_SPACE && $room->entity_id !== null) {
            // The reader is a member of the room (place() checked it). A node with no table of private rooms has no rule to ask.
            $space = rescue(fn () => \App\Models\SocialSpace::query()->find((string) $room->entity_id), null, false);
            $since = $space !== null ? app(\App\Services\Social\PrivateRoomService::class)->sinceMs($space, $me) : null;
            if ($since !== null && (! isset($event['origin_server_ts']) || (int) $event['origin_server_ts'] < $since)) {
                return null;
            }
        }

        return $content['body'];
    }

    /** True when the reader may read this private room. */
    private function privateReader(User $me, MatrixRoom $room): bool
    {
        $uid = (string) $me->getKey();
        if ($room->entity_type === MatrixRoom::ENTITY_SOCIAL_SPACE && $room->entity_id !== null) {
            return Schema::hasTable('social_memberships')
                && SocialMembership::query()->where('space_id', (string) $room->entity_id)->where('user_id', $uid)->exists();
        }
        if ($room->entity_type === MatrixRoom::ENTITY_BOARD && $room->entity_id !== null && Schema::hasTable('boards')) {
            $board = Board::query()->find((string) $room->entity_id);
            if ($board === null) {
                return false;
            }
            $access = app(BoardRoomAccess::class);

            return $access->isPublic($board) || $access->allows($me, $board);
        }

        return false;
    }
}
