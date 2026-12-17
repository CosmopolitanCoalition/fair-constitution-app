<?php

namespace App\Services\Rooms;

use App\Models\GuestCallSeat;
use App\Models\MatrixIdentity;
use App\Http\Presenters\CandidacyPanel;

/** Public pseudonyms only. Never resolve a Matrix handle to a legal name or email. */
class PublicRoomNames
{
    /** Resolve only the supplied room/message roster, not a global people directory. */
    public function forHandles(array $handles): array
    {
        $handles = array_values(array_unique(array_filter($handles)));
        if ($handles === []) {
            return [];
        }

        $guests = $this->guestSeats($handles);
        $handles = array_values(array_diff($handles, array_keys($guests)));
        if ($handles === []) {
            return $guests;
        }

        $identities = MatrixIdentity::query()->whereIn('matrix_user_id', $handles)
            ->get(['user_id', 'matrix_user_id']);
        $profiles = $this->forUsers($identities->pluck('user_id')->all());

        return $identities->mapWithKeys(fn ($identity) => [
            $identity->matrix_user_id => $profiles[(string) $identity->user_id] ?? null,
        ])->filter()->all() + $guests;
    }

    /**
     * Setup flow 19 (W-0784, step G9): the names of call guests, from the seat table: 'Name (guest)'.
     * A guest who made an account during the call shows the typed name with no tag. Only guest
     * identities are read, and only for the given room entity when one is given. Never a people directory.
     *
     * @return array<string, string> identity => public name
     */
    public function guestSeats(array $handles, ?string $roomEntityId = null): array
    {
        $guestHandles = array_values(array_filter($handles, fn ($h) => GuestCallSeat::isGuestIdentity($h)));
        if ($guestHandles === [] || ! GuestCalls::available()) {
            return [];
        }

        return GuestCallSeat::query()->whereIn('identity', $guestHandles)
            ->when($roomEntityId !== null, fn ($q) => $q->where('room_entity_id', $roomEntityId))
            ->get(['identity', 'display_name', 'user_id'])
            ->mapWithKeys(fn (GuestCallSeat $seat) => [$seat->identity => $seat->user_id !== null ? $seat->display_name : $seat->publicName()])
            ->all();
    }

    public function forUsers(array $userIds): array
    {
        // Same chosen public pseudonym as the person's profile. This shared helper
        // selects id/display_name only; users.name and email are unreachable.
        return CandidacyPanel::displayNames($userIds);
    }
}
