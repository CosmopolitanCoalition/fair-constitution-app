<?php

namespace App\Services\Social;

use App\Models\SocialSpace;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * The personal room of a person (work row W-0545): one private room that the person owns and that
 * is always theirs to open. It is an ordinary private room (PrivateRoomService): members only, a
 * call, text, guest links and a broadcast. The mark social_spaces.is_personal names it.
 *
 * The room is made the first time the person asks for it: by the words "start my personal room"
 * (App\Services\Assistant\Voice\PersonalRoomVoice) or by the page /civic/rooms/mine.
 * A person owns few rooms, so the read through the owner index is small.
 */
class PersonalRooms
{
    public function __construct(private readonly PrivateRoomService $rooms) {}

    /** True when this box holds the mark. Asked each time: a box that is updated later answers true then. */
    public static function ready(): bool
    {
        return rescue(fn () => Schema::hasColumn('social_spaces', 'is_personal'), false, false);
    }

    /** The person's personal room, or null when none was made yet. */
    public function find(User $person): ?SocialSpace
    {
        if (! self::ready()) {
            return null;
        }

        return SocialSpace::query()
            ->where('owner_user_id', (string) $person->getKey())
            ->where('is_personal', true)
            ->where('is_private', true)
            ->where('status', SocialSpace::STATUS_OPEN)
            ->orderBy('created_at')
            ->first();
    }

    /** The person's personal room. Made on the first call. Null when this box does not hold the mark yet. */
    public function open(User $person): ?SocialSpace
    {
        if (! self::ready()) {
            return null;
        }
        $room = $this->find($person);
        if ($room !== null) {
            return $room;
        }
        $name = trim((string) ($person->display_name ?: $person->name));
        $room = $this->rooms->create($person, $name !== '' ? __(':name: personal room', ['name' => $name]) : __('Personal room'));
        $room->forceFill(['is_personal' => true])->save();

        return $room->fresh();
    }
}
