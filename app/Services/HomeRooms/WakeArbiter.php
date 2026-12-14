<?php

namespace App\Services\HomeRooms;

use App\Services\Node\NodeKits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One wake word, several microphones (room-behaviour lane, W-0563).
 *
 * Each microphone that hears the wake word reports it with its sound level: decibels above the
 * room's own noise. The first report of a household opens a short window. Every report in that
 * window takes part. When the window closes, ONE microphone takes the turn:
 *   1. the loudest report (levels within one decibel count as equal), then
 *   2. the room nearest to the last active person: the room of the household's last turn in the
 *      last fifteen minutes, then a room on the same floor, then any other room, then
 *   3. the lowest microphone id.
 * Every microphone asks for the result. All get the same answer, because the choice is made once
 * and written on the window. The others stay silent and their screens name the room that answers.
 *
 * A microphone in a room with no listening, or in its quiet hours, takes no part and stays silent.
 * A microphone placed in no room answers as before: it takes its own turn and nothing is lowered.
 * No report holds audio or words. Windows and reports are removed after an hour.
 */
class WakeArbiter
{
    /** Milliseconds a window stays open for more reports. */
    public const WINDOW_MS = 700;

    /** Reports whose levels differ by no more than this many decibels count as equally loud. */
    public const LEVEL_TOLERANCE = 1.0;

    /** Minutes the room of the last turn counts as where the last active person is. */
    public const LAST_ACTIVE_MINUTES = 15;

    /** Minutes windows and reports are kept. */
    private const KEEP_MINUTES = 60;

    public function __construct(private readonly RoomTurns $turns, private readonly RoomScreens $screens, private readonly NodeKits $kits) {}

    /**
     * A microphone heard the wake word.
     *
     * @return array<string, mixed> take true (alone, no room), take false (silent), or a report id and the wait
     */
    public function report(string $userId, string $apiKeyId, float $level): array
    {
        $mic = $this->microphone($userId, $apiKeyId);
        if ($mic === null) {
            return ['take' => true, 'alone' => true, 'report' => null, 'turn' => null, 'room' => null];
        }
        [$device, $room] = $mic;
        if (($why = RoomRules::refusal($room)) !== null) {
            return ['take' => false, 'silent' => true, 'reason' => $why, 'report' => null, 'room' => (string) $room->name];
        }
        $level = max(-60.0, min(120.0, $level));
        $nowMs = now()->getTimestampMs();
        $out = Cache::lock('rmb:wake:'.$room->household_id, 15)->block(12, function () use ($room, $device, $userId, $level, $nowMs) {
            // Old windows and reports are removed first. The indexes on created_at bound this.
            DB::table('home_wake_reports')->where('created_at', '<', now()->subMinutes(self::KEEP_MINUTES))->delete();
            DB::table('home_wake_windows')->where('created_at', '<', now()->subMinutes(self::KEEP_MINUTES))->delete();
            $window = DB::table('home_wake_windows')->where('household_id', $room->household_id)->whereNull('decided_at')
                ->where('closes_ms', '>', $nowMs)->orderBy('opened_ms')->first();
            if ($window === null) {
                $window = (object) ['id' => (string) Str::uuid(), 'closes_ms' => $nowMs + self::WINDOW_MS];
                DB::table('home_wake_windows')->insert(['id' => $window->id, 'household_id' => $room->household_id,
                    'opened_ms' => $nowMs, 'closes_ms' => $window->closes_ms, 'created_at' => now()]);
            }
            $id = (string) Str::uuid();
            DB::table('home_wake_reports')->insert(['id' => $id, 'window_id' => $window->id, 'household_id' => $room->household_id,
                'room_id' => $room->id, 'device_id' => $device, 'user_id' => $userId, 'level' => $level, 'outcome' => 'waiting', 'created_at' => now()]);

            return ['report' => $id, 'wait_ms' => max(0, (int) $window->closes_ms - $nowMs)];
        });

        return ['take' => null, 'room' => (string) $room->name] + $out;
    }

    /**
     * The result for one report. Before the window closes the answer says how long to wait.
     * The first call after it closes makes the choice for every report of the window and opens
     * the turn in the winning room, which lowers that room's sound.
     *
     * @return array<string, mixed>|null null when the report is not this person's
     */
    public function decide(string $userId, string $reportId): ?array
    {
        $report = DB::table('home_wake_reports')->where('id', $reportId)->where('user_id', $userId)->first();
        if ($report === null) {
            return null;
        }
        $window = DB::table('home_wake_windows')->where('id', $report->window_id)->first();
        if ($window === null) {
            return null;
        }
        $nowMs = now()->getTimestampMs();
        if ($window->decided_at === null && $nowMs < (int) $window->closes_ms) {
            return ['take' => null, 'wait_ms' => (int) $window->closes_ms - $nowMs];
        }
        if ($window->decided_at === null) {
            Cache::lock('rmb:wake:'.$window->household_id, 15)->block(12, fn () => $this->choose((string) $window->id));
            $window = DB::table('home_wake_windows')->where('id', $window->id)->first();
        }
        $winner = DB::table('home_wake_reports')->where('id', $window->winner_report_id)->first();
        $winRoom = $winner ? DB::table('home_rooms')->where('id', $winner->room_id)->value('name') : null;
        $ownRoom = DB::table('home_rooms')->where('id', $report->room_id)->first();
        if ($winner !== null && (string) $winner->id === (string) $report->id) {
            return ['take' => true, 'turn' => $window->turn_id, 'room' => (string) ($ownRoom->name ?? ''), 'decided_by' => $window->decided_by,
                'camera_allowed' => $ownRoom ? RoomRules::cameraAllowed($ownRoom) : true];
        }

        return ['take' => false, 'answered_in' => $winRoom, 'room' => (string) ($ownRoom->name ?? ''), 'decided_by' => $window->decided_by];
    }

    /**
     * The choice among reports. Pure: the same reports give the same winner on every call.
     *
     * @param  list<array{id: string, device_id: string, room_id: string, level: float}>  $reports
     * @param  array<string, ?int>  $floors  room id => floor
     * @return array{winner: array{id: string, device_id: string, room_id: string, level: float}, by: string}|null
     */
    public static function pick(array $reports, ?string $lastRoomId, array $floors): ?array
    {
        if ($reports === []) {
            return null;
        }
        $top = max(array_map(fn ($r) => (float) $r['level'], $reports));
        $loud = array_values(array_filter($reports, fn ($r) => (float) $r['level'] >= $top - self::LEVEL_TOLERANCE));
        if (count($loud) === 1) {
            return ['winner' => $loud[0], 'by' => 'loudest'];
        }
        $distance = function (array $r) use ($lastRoomId, $floors): int {
            if ($lastRoomId === null) {
                return 2;
            }
            if ($r['room_id'] === $lastRoomId) {
                return 0;
            }
            $mine = $floors[$r['room_id']] ?? null;
            $last = $floors[$lastRoomId] ?? null;

            return $mine !== null && $last !== null && $mine === $last ? 1 : 2;
        };
        $near = min(array_map($distance, $loud));
        $nearest = array_values(array_filter($loud, fn ($r) => $distance($r) === $near));
        if (count($nearest) === 1) {
            return ['winner' => $nearest[0], 'by' => 'nearest'];
        }
        usort($nearest, fn ($a, $b) => strcmp($a['device_id'], $b['device_id']));

        return ['winner' => $nearest[0], 'by' => 'lowest-id'];
    }

    /** Makes the choice for a window once, opens the turn and tells the screens. Runs under the household lock. */
    private function choose(string $windowId): void
    {
        $window = DB::table('home_wake_windows')->where('id', $windowId)->first();
        if ($window === null || $window->decided_at !== null) {
            return;
        }
        $rows = DB::table('home_wake_reports')->where('window_id', $windowId)->orderBy('created_at')->limit(50)->get();
        $roomIds = $rows->pluck('room_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
        $last = DB::table('home_room_turns')->where('household_id', $window->household_id)
            ->where('started_at', '>=', now()->subMinutes(self::LAST_ACTIVE_MINUTES))->orderByDesc('started_at')->value('room_id');
        $last = $last !== null ? (string) $last : null;
        $rooms = DB::table('home_rooms')->whereIn('id', array_values(array_unique(array_filter(array_merge($roomIds, [$last])))))->get()->keyBy('id');
        $floors = [];
        foreach ($rooms as $id => $r) {
            $floors[(string) $id] = $r->floor !== null ? (int) $r->floor : null;
        }
        $reports = $rows->map(fn ($r) => ['id' => (string) $r->id, 'device_id' => (string) $r->device_id, 'room_id' => (string) $r->room_id, 'level' => (float) $r->level])->all();
        $pick = self::pick(array_values($reports), $last, $floors);
        if ($pick === null) {
            DB::table('home_wake_windows')->where('id', $windowId)->update(['decided_at' => now()]);

            return;
        }
        $win = $pick['winner'];
        $winRoom = $rooms[$win['room_id']] ?? null;
        $winRow = $rows->firstWhere('id', $win['id']);
        $turnId = $winRoom !== null ? $this->turns->begin($winRoom, $win['device_id'], (string) $winRow->user_id) : null;
        DB::table('home_wake_reports')->where('window_id', $windowId)->update(['outcome' => 'yields']);
        DB::table('home_wake_reports')->where('id', $win['id'])->update(['outcome' => 'takes']);
        DB::table('home_wake_windows')->where('id', $windowId)->update(['winner_report_id' => $win['id'], 'turn_id' => $turnId, 'decided_by' => $pick['by'], 'decided_at' => now()]);
        $winName = $winRoom !== null ? (string) $winRoom->name : null;
        if ($winRoom !== null) {
            $this->screens->put((string) $winRoom->id, 'listening', $winName, null, null, (string) $winRow->user_id);
        }
        foreach ($roomIds as $rid) {
            if ($rid !== $win['room_id'] && isset($rooms[$rid])) {
                $this->screens->put($rid, 'elsewhere', (string) $rooms[$rid]->name, $winName);
            }
        }
    }

    /**
     * The paired microphone behind a voice key, and its room.
     *
     * @return array{0: string, 1: object}|null
     */
    private function microphone(string $userId, string $apiKeyId): ?array
    {
        if ($apiKeyId === '' || ! Schema::hasTable('home_room_devices') || ! Schema::hasTable('device_pairings') || ! $this->kits->on('household')) {
            return null;
        }
        $device = DB::table('device_pairings')->where('api_key_id', $apiKeyId)->where('user_id', $userId)->where('status', 'paired')->value('id');
        if ($device === null) {
            return null;
        }
        $roomId = DB::table('home_room_devices')->where('device_id', $device)->where('kind', 'microphone')->value('room_id');
        $room = $roomId ? DB::table('home_rooms')->where('id', $roomId)->whereNull('deleted_at')->first() : null;

        return $room ? [(string) $device, $room] : null;
    }
}
