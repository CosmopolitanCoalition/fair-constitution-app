<?php

namespace App\Services\HomeRooms;

use App\Services\Household\Households;
use App\Services\Media\SpeakerOutput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The rooms of a household and what is in them (room-behaviour lane, W-0560).
 *
 * Every active member reads the rooms of their household. The head and the adults add, change and
 * remove rooms and set each room's rules. A person places only their own things in a room: their
 * own paired screens and microphones, and the speakers and TVs of the services they connected.
 * The person who placed a thing, the head and the adults can take it out again.
 *
 * A screen or a microphone is in one room at a time. Placing it in another room moves it.
 */
class HomeRooms
{
    public const KINDS = ['screen', 'microphone', 'speaker', 'tv'];

    /** The most rooms one household keeps, and the most things in one room. */
    public const MAX_ROOMS = 40;

    public const MAX_DEVICES = 30;

    public function __construct(private readonly Households $households, private readonly SpeakerOutput $speakers) {}

    /** True when the person may change the rooms of the household: the head or an adult. */
    public function mayEdit(string $userId, string $householdId): bool
    {
        $m = $this->households->membership($userId, $householdId);

        return $m !== null && in_array((string) $m->role, ['head', 'adult'], true);
    }

    /**
     * The page: the person's households with their rooms, and the things the person can place.
     *
     * @return array<string, mixed>
     */
    public function view(string $userId): array
    {
        $this->households->home($userId);
        $ids = $this->households->ids($userId);
        $homes = DB::table('households')->whereIn('id', $ids)->orderBy('created_at')->get(['id', 'name']);
        $rooms = DB::table('home_rooms')->whereIn('household_id', $ids)->whereNull('deleted_at')->orderBy('name')->limit(self::MAX_ROOMS * 5)->get();
        $things = DB::table('home_room_devices')->whereIn('room_id', $rooms->pluck('id')->all())->orderBy('kind')->orderBy('name')->get();
        $out = [];
        foreach ($homes as $h) {
            $edit = $this->mayEdit($userId, (string) $h->id);
            $out[] = ['id' => (string) $h->id, 'name' => (string) $h->name, 'may_edit' => $edit,
                'rooms' => $rooms->where('household_id', $h->id)->values()->map(fn ($r) => $this->roomRow($r, $things->where('room_id', $r->id)->values(), $userId, $edit))->all()];
        }

        return ['households' => $out, 'mine' => $this->mine($userId), 'kinds' => self::KINDS];
    }

    /** Adds a room. Returns a sentence when it cannot be done, else null. */
    public function create(string $userId, string $householdId, string $name, ?int $floor): ?string
    {
        if (! $this->mayEdit($userId, $householdId)) {
            return __('Only the head or an adult of the household adds rooms.');
        }
        $name = trim($name);
        if ($name === '') {
            return __('Give the room a name.');
        }
        if (DB::table('home_rooms')->where('household_id', $householdId)->whereNull('deleted_at')->count() >= self::MAX_ROOMS) {
            return __('This household has the most rooms it can keep.');
        }
        $zone = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');
        DB::table('home_rooms')->insert([
            'id' => (string) Str::uuid(), 'household_id' => $householdId, 'name' => mb_substr($name, 0, 60), 'floor' => $floor,
            'timezone' => in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC',
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /**
     * Changes a room's name, floor and rules. Only the given keys change.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $userId, string $roomId, array $data): ?string
    {
        $room = $this->room($roomId);
        if ($room === null || ! $this->mayEdit($userId, (string) $room->household_id)) {
            return __('Only the head or an adult of the household changes a room.');
        }
        $set = [];
        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                return __('Give the room a name.');
            }
            $set['name'] = mb_substr($name, 0, 60);
        }
        if (array_key_exists('floor', $data)) {
            $set['floor'] = $data['floor'] === null || $data['floor'] === '' ? null : (int) $data['floor'];
        }
        if (array_key_exists('quiet_from', $data) || array_key_exists('quiet_to', $data)) {
            $from = $data['quiet_from'] ?? null;
            $to = $data['quiet_to'] ?? null;
            $from = $from === '' ? null : $from;
            $to = $to === '' ? null : $to;
            if (($from === null) !== ($to === null) || ($from !== null && (! RoomRules::validTime($from) || ! RoomRules::validTime($to)))) {
                return __('Set both quiet hours as a time like 22:00, or leave both empty.');
            }
            $set['quiet_from'] = $from;
            $set['quiet_to'] = $to;
        }
        if (array_key_exists('timezone', $data)) {
            if (! in_array((string) $data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                return __('That time zone is not known.');
            }
            $set['timezone'] = (string) $data['timezone'];
        }
        foreach (['no_listening', 'no_camera'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $set[$flag] = (bool) $data[$flag];
            }
        }
        if (array_key_exists('duck_level', $data)) {
            $set['duck_level'] = max(0, min(100, (int) $data['duck_level']));
        }
        if ($set !== []) {
            DB::table('home_rooms')->where('id', $roomId)->update($set + ['updated_at' => now()]);
        }

        return null;
    }

    public function delete(string $userId, string $roomId): ?string
    {
        $room = $this->room($roomId);
        if ($room === null || ! $this->mayEdit($userId, (string) $room->household_id)) {
            return __('Only the head or an adult of the household removes a room.');
        }
        DB::table('home_room_devices')->where('room_id', $roomId)->delete();
        DB::table('home_rooms')->where('id', $roomId)->update(['deleted_at' => now(), 'updated_at' => now()]);

        return null;
    }

    /**
     * Places one of the person's own things in a room. $ref is a paired device id for a screen or
     * a microphone, and a speaker id for a speaker or a TV.
     */
    public function addDevice(string $userId, string $roomId, string $kind, string $ref): ?string
    {
        $room = $this->room($roomId);
        if ($room === null || ! $this->mayEdit($userId, (string) $room->household_id)) {
            return __('Only the head or an adult of the household places things in a room.');
        }
        if (! in_array($kind, self::KINDS, true)) {
            return __('That kind of thing cannot be placed in a room.');
        }
        if (DB::table('home_room_devices')->where('room_id', $roomId)->count() >= self::MAX_DEVICES) {
            return __('This room has the most things it can hold.');
        }
        $row = ['id' => (string) Str::uuid(), 'room_id' => $roomId, 'household_id' => $room->household_id, 'kind' => $kind,
            'owner_id' => $userId, 'created_at' => now(), 'updated_at' => now()];
        if (in_array($kind, ['screen', 'microphone'], true)) {
            $allowed = $kind === 'screen' ? ['display', 'both'] : ['voice', 'both'];
            $device = DB::table('device_pairings')->where('id', $ref)->where('user_id', $userId)->where('status', 'paired')->whereIn('allowed', $allowed)->first(['id', 'name']);
            if ($device === null) {
                return $kind === 'screen' ? __('Pick one of your own paired screens.') : __('Pick one of your own paired microphones.');
            }
            // A screen or a microphone is in one room at a time.
            DB::table('home_room_devices')->where('device_id', $device->id)->where('kind', $kind)->delete();
            DB::table('home_room_devices')->insert($row + ['device_id' => $device->id, 'name' => mb_substr((string) $device->name, 0, 80)]);

            return null;
        }
        $speaker = null;
        try {
            $speaker = $this->speakers->byId($userId, $ref);
        } catch (\Throwable) {
            $speaker = null;
        }
        if ($speaker === null) {
            return __('Pick a speaker or a TV from a service you connected.');
        }
        // A speaker or a TV is in one room of the household at a time.
        DB::table('home_room_devices')->where('household_id', $room->household_id)->where('speaker_id', $ref)->delete();
        DB::table('home_room_devices')->insert($row + ['speaker_id' => mb_substr($ref, 0, 160), 'name' => mb_substr((string) $speaker['name'], 0, 80)]);

        return null;
    }

    public function removeDevice(string $userId, string $roomId, string $rowId): ?string
    {
        $row = DB::table('home_room_devices')->where('id', $rowId)->where('room_id', $roomId)->first();
        if ($row === null) {
            return __('That thing is not in this room.');
        }
        if ((string) $row->owner_id !== $userId && ! $this->mayEdit($userId, (string) $row->household_id)) {
            return __('Only the person who placed it, the head or an adult takes it out.');
        }
        DB::table('home_room_devices')->where('id', $rowId)->delete();

        return null;
    }

    /** A room that is not removed, or null. */
    public function room(string $roomId): ?object
    {
        return DB::table('home_rooms')->where('id', $roomId)->whereNull('deleted_at')->first();
    }

    /**
     * The things the person can place: their own paired screens and microphones, and the speakers
     * and TVs of the services they connected. Read only when the page opens.
     *
     * @return array{screens: list<array<string, string>>, microphones: list<array<string, string>>, speakers: list<array<string, string>>}
     */
    private function mine(string $userId): array
    {
        $paired = DB::table('device_pairings')->where('user_id', $userId)->where('status', 'paired')->orderBy('name')->limit(50)->get(['id', 'name', 'allowed']);
        $speakers = [];
        try {
            if ($this->speakers->connected($userId)) {
                foreach (array_slice($this->speakers->speakers($userId), 0, 100) as $s) {
                    $speakers[] = ['id' => (string) $s['id'], 'name' => (string) $s['name']];
                }
            }
        } catch (\Throwable) {
            // A service that does not answer lists no speakers. The page still opens.
        }

        return [
            'screens' => $paired->whereIn('allowed', ['display', 'both'])->map(fn ($d) => ['id' => (string) $d->id, 'name' => (string) $d->name])->values()->all(),
            'microphones' => $paired->whereIn('allowed', ['voice', 'both'])->map(fn ($d) => ['id' => (string) $d->id, 'name' => (string) $d->name])->values()->all(),
            'speakers' => $speakers,
        ];
    }

    /** @return array<string, mixed> */
    private function roomRow(object $r, $things, string $userId, bool $edit): array
    {
        return [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'floor' => $r->floor !== null ? (int) $r->floor : null,
            'timezone' => (string) $r->timezone, 'quiet_from' => $r->quiet_from, 'quiet_to' => $r->quiet_to,
            'no_listening' => (bool) $r->no_listening, 'no_camera' => (bool) $r->no_camera, 'duck_level' => (int) $r->duck_level,
            'quiet_now' => RoomRules::quietNow($r),
            'devices' => $things->map(fn ($d) => ['id' => (string) $d->id, 'kind' => (string) $d->kind, 'name' => (string) $d->name,
                'mine' => (string) $d->owner_id === $userId, 'may_remove' => $edit || (string) $d->owner_id === $userId])->all(),
        ];
    }
}
