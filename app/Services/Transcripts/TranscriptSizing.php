<?php

namespace App\Services\Transcripts;

use App\Services\Media\Worker\MediaHost;
use Illuminate\Support\Facades\Cache;

/**
 * Work row W-0967. How much speech-to-text work the box does at once, derived from the box
 * (the ETL paradigm: derive from the host, bounded pieces, it still runs on a small box).
 *
 *   piece length   the seconds of room audio in one piece: 8 on a large box, up to 30 on a small
 *                  one. A small box makes fewer, longer pieces, so the service starts less often.
 *   lanes          the pieces turned into text at the same time: one for each four cores, and no
 *                  more than one for each 1024 MB of memory. Never less than one.
 *   backlog        the audio that may wait on the disk: one sixteenth of the memory, 32 to 512 MB.
 *                  Past it the box takes no new audio and says so. The waiting pieces are kept.
 *   small box      fewer than two cores or less than 1500 MB: the work runs, slowly, and the page says so.
 *
 * Env overrides (config/transcripts.php): CGA_TRANSCRIPT_CHUNK_SECONDS, CGA_TRANSCRIPT_LANES,
 * CGA_TRANSCRIPT_BACKLOG_MB, CGA_CAPTION_SECONDS.
 */
class TranscriptSizing
{
    /** Room audio is sent as 16 kHz, one channel, 16 bit: bytes for one second. */
    public const BYTES_PER_SECOND = 32000;

    public function __construct(private readonly MediaHost $host) {}

    public function chunkSeconds(): int
    {
        $set = self::set('chunk_seconds');
        if ($set !== null) {
            return max(3, min(60, $set));
        }

        return max(8, min(30, (int) round(48 / $this->host->cores())));
    }

    /**
     * Work row W-0935: the seconds of room audio in one piece for live captions that are not kept.
     * Shorter than a transcript piece, so the words show within a few seconds: 3 on a box of six
     * cores or more, up to 10 on a box of one core. Never longer than a transcript piece.
     */
    public function captionSeconds(): int
    {
        $set = self::set('caption_seconds');
        if ($set !== null) {
            return max(2, min(30, $set));
        }

        return min($this->chunkSeconds(), max(3, min(10, (int) round(16 / $this->host->cores()))));
    }

    public function lanes(): int
    {
        $set = self::set('lanes');
        if ($set !== null) {
            return max(1, $set);
        }

        return max(1, min(intdiv($this->host->cores(), 4), intdiv($this->host->memoryMb(), 1024)));
    }

    /** The most bytes one piece may hold: twice the piece length, so a late piece is still taken. */
    public function chunkBytes(): int
    {
        return 44 + 2 * $this->chunkSeconds() * self::BYTES_PER_SECOND;
    }

    public function backlogMb(): int
    {
        $set = self::set('backlog_mb');

        return $set !== null ? max(1, $set) : max(32, min(512, intdiv($this->host->memoryMb(), 16)));
    }

    /** The most pieces that may wait. */
    public function backlogLimit(): int
    {
        return max(4, intdiv($this->backlogMb() * 1048576, $this->chunkSeconds() * self::BYTES_PER_SECOND));
    }

    public function small(): bool
    {
        return $this->host->cores() < 2 || $this->host->memoryMb() < 1500;
    }

    /** The time limit of one piece, in seconds. A slow box still ends. */
    public function jobSeconds(): int
    {
        return max(180, $this->chunkSeconds() * 30);
    }

    /**
     * Takes one of the lanes for the length of a piece, or null when every lane is busy.
     *
     * @return \Illuminate\Contracts\Cache\Lock|null
     */
    public function claimLane()
    {
        for ($i = 0; $i < $this->lanes(); $i++) {
            $lock = Cache::lock('meeting-transcripts:lane:'.$i, $this->jobSeconds() + 30);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** @return array<string, int|bool> */
    public function summary(): array
    {
        return [
            'cores' => $this->host->cores(), 'memory_mb' => $this->host->memoryMb(), 'chunk_seconds' => $this->chunkSeconds(),
            'lanes' => $this->lanes(), 'backlog_limit' => $this->backlogLimit(), 'small' => $this->small(),
        ];
    }

    private static function set(string $key): ?int
    {
        $v = config('transcripts.'.$key);

        return $v !== null && $v !== '' && is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }
}
