<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Rooms\InstitutionRooms;

/**
 * F-SPK-010 Standing Room Arrangement (lane minutes-rooms, W-0696).
 *
 * An institution adds, renames, reorders or retires its own standing rooms. Actions:
 * add (name, category), rename (room_id, name), reorder (order: every room id), retire
 * (room_id, only when the room is empty).
 *
 * The role gate lets a Speaker (R-10), administrative office staff (R-29) or a judge
 * (R-19, R-20) file. The handler then checks the office against THIS institution
 * (InstitutionRooms::isOfficer): the Speaker or office staff of this legislature, or a seated
 * judge of this court. A system filing (null actor) skips that check.
 *
 * Rooms are infrastructure. This form never creates a court, a case or a committee, and it
 * touches no vote, threshold or seat.
 */
class StandingRoomArrangement implements FormHandler
{
    public const ACTIONS = ['add', 'rename', 'reorder', 'retire'];

    public function __construct(private readonly InstitutionRooms $rooms) {}

    public function module(): string
    {
        return 'rooms';
    }

    public function event(): string
    {
        return 'standing_room.arranged';
    }

    public function requiredRoles(): array
    {
        return ['R-10', 'R-29', 'R-19', 'R-20'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $action = (string) ($payload['action'] ?? '');
        $type = (string) ($payload['institution_type'] ?? '');
        $institutionId = (string) ($payload['institution_id'] ?? '');

        if (! in_array($action, self::ACTIONS, true)) {
            throw new ConstitutionalViolation(__('Unknown room action.'), 'Rooms · as implemented');
        }
        if (! in_array($type, InstitutionRooms::TYPES, true) || ! $this->rooms->exists($type, $institutionId)) {
            throw new ConstitutionalViolation(__('Unknown institution.'), 'Rooms · as implemented');
        }
        if (! $this->rooms->available()) {
            throw new ConstitutionalViolation(__('Standing rooms are not set up on this box yet.'), 'Rooms · as implemented');
        }
        if ($actor !== null && ! $this->rooms->isOfficer($actor, $type, $institutionId)) {
            throw new ConstitutionalViolation(
                $type === 'legislature'
                    ? __('Only the Speaker or the administrative office of this legislature arranges its rooms.')
                    : __('Only a seated judge of this court arranges its rooms.'),
                'Art. II §3 · Art. IV §1 · as implemented'
            );
        }

        $done = match ($action) {
            'add' => $this->rooms->add($type, $institutionId, (string) ($payload['name'] ?? ''), (string) ($payload['category'] ?? ''), $actor !== null ? (string) $actor->getKey() : null),
            'rename' => $this->rooms->rename($type, $institutionId, (string) ($payload['room_id'] ?? ''), (string) ($payload['name'] ?? '')),
            'reorder' => $this->rooms->reorder($type, $institutionId, is_array($payload['order'] ?? null) ? $payload['order'] : []),
            'retire' => $this->rooms->retire($type, $institutionId, (string) ($payload['room_id'] ?? '')),
        };

        return ['action' => $action, 'institution_type' => $type, 'institution_id' => $institutionId] + $done;
    }
}
