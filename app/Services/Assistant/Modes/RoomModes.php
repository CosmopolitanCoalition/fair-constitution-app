<?php

namespace App\Services\Assistant\Modes;

use App\Services\HomeRooms\HomeRooms;
use App\Services\Household\Households;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane voice-join - the default mode of a room.
 *
 * A room with several screens has one default mode. Each screen of the room goes back to it after
 * the idle time, unless the screen set a default of its own. A screen that set its own can follow
 * the room again. The head or an adult of the household sets the room's default; every member reads it.
 *
 * A screen is placed in a room on the Rooms page (home_room_devices, kind "screen"). Its display
 * is named "key:" and the id of its device key (DisplayKey), so the room is found by that key.
 */
class RoomModes
{
    /** Seconds the room of one screen is kept before it is read again. */
    private const ROOM_SECONDS = 60;

    private static ?bool $ready = null;

    public function __construct(private readonly ModeBook $book) {}

    /** True when rooms carry a default mode (the box ran its database update). */
    public static function ready(): bool
    {
        return (self::$ready ?? false) ?: (self::$ready = (bool) rescue(fn () => Schema::hasTable('home_rooms') && Schema::hasColumn('home_rooms', 'default_mode')
            && Schema::hasTable('home_room_devices') && Schema::hasTable('device_pairings'), false, false));
    }

    /** Forgets what was read about the tables. Tests call it after they make the tables. */
    public static function forget(): void
    {
        self::$ready = null;
    }

    /** The id of the room this display is a screen of, or null. Two small reads by index, kept for a minute. */
    public function roomOf(string $displayKey): ?string
    {
        if (! str_starts_with($displayKey, 'key:') || ! self::ready()) {
            return null;
        }
        $apiKey = substr($displayKey, 4);
        if (preg_match('/^[A-Za-z0-9\-]{1,60}$/', $apiKey) !== 1) {
            return null;
        }
        $id = Cache::remember(self::roomKey($apiKey), self::ROOM_SECONDS, function () use ($apiKey): string {
            $device = DB::table('device_pairings')->where('api_key_id', $apiKey)->where('status', 'paired')->value('id');
            $room = $device ? DB::table('home_room_devices')->where('device_id', $device)->where('kind', 'screen')->value('room_id') : null;

            return $room ? (string) $room : '';
        });

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** The default mode of the room of this display, or null when the room has none or the display is in no room. */
    public function defaultFor(string $displayKey): ?string
    {
        $room = $this->roomOf($displayKey);
        if ($room === null) {
            return null;
        }
        $mode = DB::table('home_rooms')->where('id', $room)->whereNull('deleted_at')->value('default_mode');

        return is_string($mode) && $mode !== '' ? $mode : null;
    }

    /**
     * Sets the default mode of one room, or clears it with null (the room then uses Home).
     * Returns a plain sentence when it cannot be done, else null.
     */
    public function setForRoom(string $userId, string $roomId, ?string $modeKey): ?string
    {
        if (! self::ready()) {
            return __('Rooms are not ready on this box yet.');
        }
        $rooms = app(HomeRooms::class);
        $row = $rooms->room($roomId);
        if ($row === null || ! $rooms->mayEdit($userId, (string) $row->household_id)) {
            return __('Only the head or an adult of the household changes a room.');
        }
        $modeKey = $modeKey !== null && trim($modeKey) !== '' ? trim($modeKey) : null;
        if ($modeKey !== null) {
            $mode = $this->book->find($userId, $modeKey);
            if ($mode === null) {
                return DisplayModes::unknown($modeKey, $this->book->forPerson($userId));
            }
            if ($mode['dictation']) {
                return __('Dictation cannot be the default mode.');
            }
        }
        DB::table('home_rooms')->where('id', $roomId)->update(['default_mode' => $modeKey, 'updated_at' => now()]);

        return null;
    }

    /** The screen drops its own default and follows the default of its room again. */
    public function followRoom(string $displayKey): void
    {
        if (Schema::hasTable('display_modes')) {
            DB::table('display_modes')->where('display_key', $displayKey)->update(['default_mode' => null, 'updated_at' => now()]);
        }
    }

    /** True when this screen set a default mode of its own. */
    public function hasOwnDefault(string $displayKey): bool
    {
        if (! Schema::hasTable('display_modes')) {
            return false;
        }
        $own = DB::table('display_modes')->where('display_key', $displayKey)->value('default_mode');

        return is_string($own) && $own !== '';
    }

    /**
     * The rooms of the person's households with their default mode, for the modes page.
     * Bounded: the rooms of one person's households.
     *
     * @return list<array{id: string, name: string, household: string, default: ?string, screens: int, may_edit: bool}>
     */
    public function rooms(string $userId): array
    {
        if (! self::ready() || ! Schema::hasTable('household_members') || ! Schema::hasTable('households')) {
            return [];
        }
        $ids = app(Households::class)->ids($userId);
        if ($ids === []) {
            return [];
        }
        $names = DB::table('households')->whereIn('id', $ids)->pluck('name', 'id')->all();
        $rooms = DB::table('home_rooms')->whereIn('household_id', $ids)->whereNull('deleted_at')->orderBy('name')
            ->limit(HomeRooms::MAX_ROOMS * 5)->get(['id', 'household_id', 'name', 'default_mode']);
        if ($rooms->isEmpty()) {
            return [];
        }
        $screens = DB::table('home_room_devices')->whereIn('room_id', $rooms->pluck('id')->all())->where('kind', 'screen')
            ->selectRaw('room_id, count(*) as n')->groupBy('room_id')->pluck('n', 'room_id')->all();
        $edit = [];
        foreach ($ids as $id) {
            $edit[$id] = app(HomeRooms::class)->mayEdit($userId, $id);
        }

        return $rooms->map(fn ($r) => [
            'id' => (string) $r->id, 'name' => (string) $r->name, 'household' => (string) ($names[(string) $r->household_id] ?? ''),
            'default' => $r->default_mode !== null && $r->default_mode !== '' ? (string) $r->default_mode : null,
            'screens' => (int) ($screens[(string) $r->id] ?? 0), 'may_edit' => $edit[(string) $r->household_id] ?? false,
        ])->values()->all();
    }

    private static function roomKey(string $apiKey): string
    {
        return 'vcj:room:'.$apiKey;
    }
}
