<?php

namespace App\Services\Rooms;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Controllers\Rooms\RoomDirectoryController;
use App\Models\LegislatureMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0696 (lane minutes-rooms): the standing rooms an institution adds, names and arranges
 * itself.
 *
 * Rooms are infrastructure, not courts. Adding a room never creates a court, a case or a
 * committee. The formula rooms stay the starting set: a legislature's chamber room is always
 * listed first and is never stored here, so it is never duplicated. A court's hearing rooms
 * open per case, as before.
 *
 * Who may arrange: for a legislature, its Speaker or a seated member of its administrative
 * office; for a court, a seated judge of that court (no court clerk office exists, so the
 * court's own judges hold this task). The check is scoped to the one institution. Reading the
 * list is open to everyone.
 *
 * Every change is filed through form F-SPK-010 (StandingRoomArrangement), which calls the
 * methods below inside the engine's transaction.
 */
class InstitutionRooms
{
    public const TYPES = ['legislature', 'judiciary'];

    /** The most rooms one institution may hold. Keeps every listing bounded. */
    public const MAX_ROOMS = 100;

    /** The most institutions of one kind listed for one place. */
    private const PER_PLACE = 5;

    /** Room categories: the public sections of the room directory. Board rooms are private, so they are left out. */
    public static function categories(): array
    {
        return array_values(array_diff(RoomDirectoryController::SECTIONS, ['boards']));
    }

    /** True when the tables this feature needs exist on this box. */
    public function available(): bool
    {
        return Schema::hasTable('institution_rooms');
    }

    /**
     * The institution's rooms in order: the formula rooms first, then its own active rooms by
     * position.
     *
     * @return list<array{id: ?string, name: string, category: string, position: ?int, formula: bool, href: ?string, in_use: bool}>
     */
    public function listFor(string $type, string $institutionId, ?string $placeName = null): array
    {
        $rooms = [];
        if ($type === 'legislature') {
            $rooms[] = ['id' => null, 'name' => __(':place chamber', ['place' => $placeName ?? __('Legislature')]), 'category' => 'chambers',
                'position' => null, 'formula' => true, 'href' => '/rooms/chamber/'.$institutionId, 'in_use' => false];
        }
        if (! $this->available()) {
            return $rooms;
        }
        $own = DB::table('institution_rooms')
            ->where('institution_type', $type)->where('institution_id', $institutionId)->where('status', 'active')
            ->orderBy('position')->orderBy('created_at')->orderBy('id')->limit(self::MAX_ROOMS)
            ->get(['id', 'name', 'category', 'position', 'in_use_by']);
        foreach ($own as $room) {
            $rooms[] = ['id' => (string) $room->id, 'name' => (string) $room->name, 'category' => (string) $room->category,
                'position' => (int) $room->position, 'formula' => false, 'href' => null, 'in_use' => $room->in_use_by !== null];
        }

        return $rooms;
    }

    /**
     * The legislatures and courts of one place, each with its rooms in order. Bounded: a few
     * institutions per place and at most MAX_ROOMS rooms each.
     *
     * @return list<array{type: string, id: string, title: string, manage_href: string, rooms: list<array>}>
     */
    public function forPlace(string $jurisdictionId): array
    {
        if (! $this->available()) {
            return [];
        }
        $place = DB::table('jurisdictions')->where('id', $jurisdictionId)->value('name');
        $out = [];
        foreach (DB::table('legislatures')->where('jurisdiction_id', $jurisdictionId)->whereNull('deleted_at')
            ->orderBy('id')->limit(self::PER_PLACE)->pluck('id') as $id) {
            $out[] = ['type' => 'legislature', 'id' => (string) $id, 'title' => __(':place legislature', ['place' => $place ?? '']),
                'manage_href' => '/rooms/institution/legislature/'.$id, 'rooms' => $this->listFor('legislature', (string) $id, $place)];
        }
        if (Schema::hasTable('judiciaries')) {
            foreach (DB::table('judiciaries')->where('jurisdiction_id', $jurisdictionId)->whereNull('deleted_at')
                ->orderBy('id')->limit(self::PER_PLACE)->get(['id', 'court_name']) as $court) {
                $out[] = ['type' => 'judiciary', 'id' => (string) $court->id, 'title' => (string) ($court->court_name ?: __(':place court', ['place' => $place ?? ''])),
                    'manage_href' => '/rooms/institution/judiciary/'.$court->id, 'rooms' => $this->listFor('judiciary', (string) $court->id, $place)];
            }
        }

        return $out;
    }

    /**
     * Does this person hold the office that arranges this institution's rooms?
     * Legislature: its Speaker, or a seated member of its administrative office.
     * Court: a seated judge of that court.
     */
    public function isOfficer(?User $user, string $type, string $institutionId): bool
    {
        if ($user === null) {
            return false;
        }
        $userId = (string) $user->getKey();

        if ($type === 'legislature') {
            $speaker = DB::table('legislatures')->where('id', $institutionId)->whereNull('deleted_at')->value('speaker_id');
            if ($speaker !== null && DB::table('legislature_members')->where('id', $speaker)->where('legislature_id', $institutionId)
                ->where('user_id', $userId)->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->exists()) {
                return true;
            }
            if (! Schema::hasTable('admin_offices') || ! Schema::hasTable('appointments')) {
                return false;
            }

            return DB::table('appointments as a')
                ->join('admin_offices as o', 'o.id', '=', 'a.appointable_id')
                ->where('a.appointable_type', 'admin_offices')
                ->where('a.nominee_user_id', $userId)
                ->where('a.status', 'seated')
                ->whereNull('a.deleted_at')
                ->where('o.legislature_id', $institutionId)
                ->where('o.status', '!=', 'dissolved')
                ->whereNull('o.deleted_at')
                ->exists();
        }

        if ($type === 'judiciary') {
            return Schema::hasTable('judicial_seats') && DB::table('judicial_seats')
                ->where('judiciary_id', $institutionId)->where('user_id', $userId)
                ->where('status', 'seated')->whereNull('deleted_at')->exists();
        }

        return false;
    }

    /** Does the institution exist? */
    public function exists(string $type, string $institutionId): bool
    {
        return match ($type) {
            'legislature' => DB::table('legislatures')->where('id', $institutionId)->whereNull('deleted_at')->exists(),
            'judiciary' => Schema::hasTable('judiciaries') && DB::table('judiciaries')->where('id', $institutionId)->whereNull('deleted_at')->exists(),
            default => false,
        };
    }

    // -------------------------------------------------------------------------
    // Changes. Called by the F-SPK-010 handler inside the engine transaction.
    // -------------------------------------------------------------------------

    public function add(string $type, string $institutionId, string $name, string $category, ?string $userId): array
    {
        $name = $this->cleanName($name);
        if (! in_array($category, self::categories(), true)) {
            throw new ConstitutionalViolation(__('Choose a room category from the list.'), 'Rooms · as implemented');
        }
        $active = DB::table('institution_rooms')->where('institution_type', $type)->where('institution_id', $institutionId)->where('status', 'active');
        if ((clone $active)->count() >= self::MAX_ROOMS) {
            throw new ConstitutionalViolation(__('This institution already has the most rooms it can hold.'), 'Rooms · as implemented');
        }
        if ((clone $active)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new ConstitutionalViolation(__('A room with this name already exists here.'), 'Rooms · as implemented');
        }
        $id = (string) Str::uuid();
        $position = (int) (clone $active)->max('position') + 1;
        DB::table('institution_rooms')->insert([
            'id' => $id, 'institution_type' => $type, 'institution_id' => $institutionId, 'name' => $name,
            'category' => $category, 'position' => $position, 'status' => 'active', 'created_by_user_id' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['room_id' => $id, 'name' => $name, 'category' => $category, 'position' => $position];
    }

    public function rename(string $type, string $institutionId, string $roomId, string $name): array
    {
        $room = $this->activeRoom($type, $institutionId, $roomId);
        $name = $this->cleanName($name);
        if (DB::table('institution_rooms')->where('institution_type', $type)->where('institution_id', $institutionId)
            ->where('status', 'active')->where('id', '!=', $roomId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw new ConstitutionalViolation(__('A room with this name already exists here.'), 'Rooms · as implemented');
        }
        DB::table('institution_rooms')->where('id', $roomId)->update(['name' => $name, 'updated_at' => now()]);

        return ['room_id' => $roomId, 'old_name' => (string) $room->name, 'name' => $name];
    }

    /** @param list<string> $order every active room id of the institution, in the new order */
    public function reorder(string $type, string $institutionId, array $order): array
    {
        $order = array_values(array_map('strval', $order));
        $ids = DB::table('institution_rooms')->where('institution_type', $type)->where('institution_id', $institutionId)
            ->where('status', 'active')->limit(self::MAX_ROOMS)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $sortedGiven = $order;
        $sortedHave = $ids;
        sort($sortedGiven);
        sort($sortedHave);
        if ($sortedGiven !== $sortedHave) {
            throw new ConstitutionalViolation(__('The new order must list every room of this institution once.'), 'Rooms · as implemented');
        }
        foreach ($order as $i => $id) {
            DB::table('institution_rooms')->where('id', $id)->update(['position' => $i + 1, 'updated_at' => now()]);
        }

        return ['order' => $order];
    }

    public function retire(string $type, string $institutionId, string $roomId): array
    {
        $room = $this->activeRoom($type, $institutionId, $roomId);
        if ($room->in_use_by !== null) {
            throw new ConstitutionalViolation(__('This room is in use. A room can be retired only when it is empty.'), 'Rooms · as implemented');
        }
        DB::table('institution_rooms')->where('id', $roomId)->update(['status' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);

        return ['room_id' => $roomId, 'name' => (string) $room->name];
    }

    private function activeRoom(string $type, string $institutionId, string $roomId): object
    {
        $room = DB::table('institution_rooms')->where('id', $roomId)->where('institution_type', $type)
            ->where('institution_id', $institutionId)->where('status', 'active')->first();
        if ($room === null) {
            throw new ConstitutionalViolation(__('This room is not an active room of this institution.'), 'Rooms · as implemented');
        }

        return $room;
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ConstitutionalViolation(__('A room name has 1 to 120 characters.'), 'Rooms · as implemented');
        }

        return $name;
    }
}
