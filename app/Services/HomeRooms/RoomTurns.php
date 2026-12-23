<?php

namespace App\Services\HomeRooms;

use App\Services\Media\SpeakerOutput;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One turn of the assistant in a room, and the sound of the room around it (room-behaviour lane, W-0562).
 *
 * When a turn begins, each speaker and TV of the room goes down to the room's listening level.
 * The level each one had is written on the turn row before the next one is lowered, so a turn
 * that stops half way still knows what to return.
 *
 * The return step always runs:
 *   - the microphone ends the turn (done or failed), or
 *   - during() ends it in a finally block when the work throws, or
 *   - the sweep (every minute, and before each new turn of the household) ends a turn past its time.
 * end() claims the turn with one update of an open row, so the sound is returned once.
 *
 * Speakers and TVs are reached through SpeakerOutput: Home Assistant by default, or a direct
 * connector. Each one is reached with the connected service of the person who placed it in the room.
 * A level the person changed during the turn is kept. A speaker that still reports the level from before
 * the turn is slow to report, or the person put it back: its level is set again, which is right in both
 * cases. A speaker that does not report its level is not lowered, because its level could not be returned.
 */
class RoomTurns
{
    /** Seconds a turn may stay open. Follow-up questions are part of the turn. */
    public const MAX_SECONDS = 180;

    /** Hours a closed turn row is kept. The tie rule reads the last fifteen minutes only. */
    public const KEEP_HOURS = 24;

    /** A level within this many points of the lowered level counts as unchanged. */
    private const SAME_LEVEL = 2;

    public function __construct(private readonly SpeakerOutput $speakers) {}

    /** Opens a turn in the room and lowers the room's sound. Returns the turn id. */
    public function begin(object $room, string $deviceId, string $userId): string
    {
        $this->restoreStale((string) $room->household_id);
        $id = (string) Str::uuid();
        DB::table('home_room_turns')->insert([
            'id' => $id, 'household_id' => $room->household_id, 'room_id' => $room->id, 'device_id' => $deviceId, 'user_id' => $userId,
            'status' => 'open', 'started_at' => now(), 'ends_by' => now()->addSeconds(self::MAX_SECONDS), 'sound' => '[]',
        ]);
        $duck = max(0, min(100, (int) ($room->duck_level ?? 15)));
        $sound = [];
        $outputs = DB::table('home_room_devices')->where('room_id', $room->id)->whereIn('kind', ['speaker', 'tv'])->orderBy('id')->limit(30)->get(['id', 'speaker_id', 'owner_id']);
        foreach ($outputs as $o) {
            $entry = ['row' => (string) $o->id, 'speaker' => (string) $o->speaker_id, 'owner' => (string) $o->owner_id, 'volume' => null, 'lowered' => false, 'returned' => false];
            try {
                $now = $this->speakers->byId((string) $o->owner_id, (string) $o->speaker_id);
                $volume = is_numeric($now['volume'] ?? null) ? (int) $now['volume'] : null;
                $entry['volume'] = $volume;
                if ($volume !== null && $volume > $duck) {
                    $entry['lowered'] = $this->speakers->act((string) $o->owner_id, (string) $o->speaker_id, 'volume', $duck) === '';
                }
            } catch (\Throwable) {
                // A speaker that fails is left as it is. The others are still lowered.
            }
            $sound[] = $entry;
            // Written after each speaker, so a stop half way still returns what was lowered.
            DB::table('home_room_turns')->where('id', $id)->update(['sound' => json_encode($sound)]);
        }

        return $id;
    }

    /**
     * Closes an open turn and returns the room's sound. Returns false when the turn was already
     * closed, so the sound is returned once.
     *
     * @param  'done'|'failed'|'timed_out'  $status
     */
    public function end(string $turnId, string $status = 'done'): bool
    {
        $status = in_array($status, ['done', 'failed', 'timed_out'], true) ? $status : 'done';
        $claimed = DB::table('home_room_turns')->where('id', $turnId)->where('status', 'open')->update(['status' => $status, 'ended_at' => now()]);
        if ($claimed !== 1) {
            return false;
        }
        $row = DB::table('home_room_turns')->where('id', $turnId)->first(['room_id', 'sound']);
        $duck = (int) (DB::table('home_rooms')->where('id', $row->room_id)->value('duck_level') ?? 15);
        $sound = json_decode((string) ($row->sound ?? '[]'), true) ?: [];
        foreach ($sound as $i => $entry) {
            if (empty($entry['lowered']) || ! is_numeric($entry['volume'] ?? null)) {
                continue;
            }
            try {
                $now = $this->speakers->byId((string) $entry['owner'], (string) $entry['speaker']);
                $current = is_numeric($now['volume'] ?? null) ? (int) $now['volume'] : null;
                if ($current !== null && abs($current - $duck) > self::SAME_LEVEL && abs($current - (int) $entry['volume']) > self::SAME_LEVEL) {
                    // The person set another level during the turn. That level stays.
                    $sound[$i]['kept'] = true;

                    continue;
                }
                $sound[$i]['returned'] = $this->speakers->act((string) $entry['owner'], (string) $entry['speaker'], 'volume', (int) $entry['volume']) === '';
            } catch (\Throwable) {
                $sound[$i]['returned'] = false;
            }
        }
        DB::table('home_room_turns')->where('id', $turnId)->update(['sound' => json_encode($sound), 'restored_at' => now()]);

        return true;
    }

    /**
     * Runs work inside a turn. The sound is returned when the work ends, also when it throws.
     *
     * @template T
     *
     * @param  callable(string): T  $work  gets the turn id
     * @return T
     */
    public function during(object $room, string $deviceId, string $userId, callable $work): mixed
    {
        $id = $this->begin($room, $deviceId, $userId);
        $status = 'failed';
        try {
            $out = $work($id);
            $status = 'done';

            return $out;
        } finally {
            $this->end($id, $status);
        }
    }

    /**
     * Closes every open turn past its time and returns its sound. With a household, only that
     * household's turns. Old closed turns are removed. Returns how many turns were closed.
     */
    public function restoreStale(?string $householdId = null): int
    {
        $ids = DB::table('home_room_turns')->where('status', 'open')->where('ends_by', '<', now())
            ->when($householdId !== null, fn ($q) => $q->where('household_id', $householdId))
            ->orderBy('ends_by')->limit(50)->pluck('id');
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->end((string) $id, 'timed_out') ? 1 : 0;
        }
        // The table holds one day of turns of one node's households, so this removal stays small.
        DB::table('home_room_turns')->where('status', '!=', 'open')->where('ends_by', '<', now()->subHours(self::KEEP_HOURS))->delete();

        return $n;
    }
}
