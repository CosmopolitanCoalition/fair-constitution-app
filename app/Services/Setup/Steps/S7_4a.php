<?php

namespace App\Services\Setup\Steps;

use App\Models\Invite;
use App\Models\SocialSpace;
use App\Models\User;
use App\Services\Social\PrivateRoomService;
use Illuminate\Http\Request;
use Throwable;

/**
 * Setup flow S7.4a (W-0784): your first call, and a guest link.
 *
 * Shown after the chat and calls row of S7.4 reports running. 'Calls work now. Try one.' One
 * button opens a room of this person (a private group room, made once and used again). In that
 * room the host panel 'Invite a guest' shows a short link and a QR code. Skip.
 *
 * The step is done for a person who made a guest link.
 */
class S7_4a extends BaseStepPage
{
    public const ROOM_TITLE = 'Household call';

    public function component(): string
    {
        return 'Setup/Steps/FirstCall';
    }

    public function part(): string
    {
        return 'first_call';
    }

    public function props(Request $request, array $ctx): array
    {
        $user = $request->user();
        $room = $user !== null ? $this->ownRoom($user) : null;

        return [
            'step' => 'first_call',
            'calls_ready' => self::callsReady(),
            'room' => $room === null ? null : ['id' => (string) $room->id, 'title' => (string) $room->title, 'href' => $room->shortPath()],
            'secure' => $request->isSecure(),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'step' => 'first_call',
            'calls_ready' => true,
            'room' => ['id' => '00000000-0000-4000-8000-0000000074a1', 'title' => __(self::ROOM_TITLE), 'href' => '/civic/rooms/00000000-0000-4000-8000-0000000074a1'],
            'secure' => false,
        ];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['choice' => ['required', 'in:open,skip']];
    }

    /** 'open' makes the person's call room once and opens it. 'skip' goes on. Safe to call twice. */
    public function save(Request $request, array $data, array $ctx): array
    {
        if (($data['choice'] ?? 'skip') !== 'open') {
            return ['next' => null, 'summary' => __('Skipped'), 'reload' => false];
        }
        $user = $request->user();
        $room = $this->ownRoom($user) ?? app(PrivateRoomService::class)->create($user, __(self::ROOM_TITLE));

        return ['next' => $room->shortPath().'?guests=1', 'summary' => __('Call room opened'), 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }
        try {
            return Invite::query()->where('kind', Invite::KIND_GUEST_CALL)->where('inviter_user_id', $user->getKey())->exists()
                ? 'done' : 'not_started';
        } catch (Throwable) {
            return null;
        }
    }

    /** True when the box has a call server key and secret (the chat and calls row of S7.4). */
    public static function callsReady(): bool
    {
        return (string) config('matrix.livekit.api_key') !== '' && (string) config('matrix.livekit.api_secret') !== '';
    }

    /** The person's own call room: the first open private group room the person owns, or null. S8.6 page 2 uses it too. */
    public function ownRoom(User $user): ?SocialSpace
    {
        try {
            return SocialSpace::query()->where('owner_user_id', $user->getKey())->where('is_private', true)
                ->where('space_type', SocialSpace::TYPE_GROUP)->where('status', SocialSpace::STATUS_OPEN)
                ->orderBy('created_at')->first();
        } catch (Throwable) {
            return null;
        }
    }
}
