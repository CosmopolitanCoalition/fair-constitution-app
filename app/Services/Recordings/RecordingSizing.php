<?php

namespace App\Services\Recordings;

/**
 * Work row W-1119, lane 3. How much a recording may take of this box, derived from its disk.
 *
 *   reserve   the free space a recording never uses: 5 percent of the disk, 512 MB at least and
 *             20 GB at most. The database and the other parts of the box need it.
 *   picture   1280 by 720 at 1500 kilobits a second, about 0.7 GB for one hour. On a disk with
 *             less than 20 GB free over the reserve: 854 by 480 at 700 kilobits, about 0.35 GB.
 *   start     a recording starts only with room for ten minutes. It stops at the reserve.
 *
 * The browser of the person who records makes the picture, so the box only writes it to the disk.
 * Env overrides: config/meeting_recordings.php.
 */
class RecordingSizing
{
    public const AUDIO_KBPS = 96;

    /** The seconds of one piece. A crash loses one piece at most. */
    public const PIECE_SECONDS = 2;

    /** The room a recording needs to start, in seconds of recording. */
    public const START_SECONDS = 600;

    private const GB = 1073741824;

    protected function free(string $folder): int|false
    {
        $free = @disk_free_space($folder);

        return $free === false ? false : (int) $free;
    }

    protected function total(string $folder): int
    {
        return (int) (@disk_total_space($folder) ?: 0);
    }

    public function reserveBytes(string $folder): int
    {
        $set = self::set('reserve_mb');
        if ($set !== null) {
            return $set * 1048576;
        }

        return max(536870912, min(20 * self::GB, intdiv($this->total($folder), 20)));
    }

    /** The bytes a recording may still use. Null when the disk does not say. */
    public function room(string $folder): ?int
    {
        $free = $this->free($folder);

        return $free === false ? null : max(0, $free - $this->reserveBytes($folder));
    }

    /** @return array{width: int, height: int, video_kbps: int, audio_kbps: int, piece_seconds: int} */
    public function picture(string $folder): array
    {
        $room = $this->room($folder);
        [$w, $h, $k] = $room !== null && $room < 20 * self::GB ? [854, 480, 700] : [1280, 720, 1500];

        return ['width' => self::set('width') ?? $w, 'height' => self::set('height') ?? $h, 'video_kbps' => self::set('video_kbps') ?? $k,
            'audio_kbps' => self::AUDIO_KBPS, 'piece_seconds' => self::PIECE_SECONDS];
    }

    /** The bytes of one second of recording. */
    public function bytesPerSecond(string $folder): int
    {
        return intdiv(($this->picture($folder)['video_kbps'] + self::AUDIO_KBPS) * 1000, 8);
    }

    public function mayStart(string $folder): bool
    {
        $room = $this->room($folder);

        return $room === null || $room >= self::START_SECONDS * $this->bytesPerSecond($folder);
    }

    /** The whole hours of recording this box has room for, or null when the disk does not say. */
    public function hours(string $folder): ?int
    {
        $room = $this->room($folder);

        return $room === null ? null : intdiv($room, max(1, 3600 * $this->bytesPerSecond($folder)));
    }

    /** The most bytes one piece may hold: many times one piece, because a late browser sends more in one. */
    public function pieceBytes(): int
    {
        return 16 * 1048576;
    }

    public function silentSeconds(): int
    {
        return max(20, self::set('silent_seconds') ?? 120);
    }

    private static function set(string $key): ?int
    {
        $v = config('meeting_recordings.'.$key);

        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }
}
