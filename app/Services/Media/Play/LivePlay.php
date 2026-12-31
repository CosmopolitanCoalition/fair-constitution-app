<?php

namespace App\Services\Media\Play;

use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\Worker\MediaHost;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\ProcessMediaRunner;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Plays a film the browser cannot decode at once, while it is changed: an MKV with AC3 sound, a film in HEVC, an AVI
 * file. ffmpeg writes MP4 with H.264 and AAC straight to the player. Picture and sound that the browser can decode
 * are taken over as they are, so an MKV in H.264 costs almost nothing. The player asks again with a new start time
 * when the person moves in the film. Nothing is stored on the disk.
 *
 * A web app with little memory takes this way only when the picture needs no work, or is not too large (needsMb). CGA_MEDIA_LIVE=0 turns it off;
 * the copies of the media worker (PlayCopies) then answer as before.
 */
class LivePlay
{
    public function __construct(private readonly MediaRunner $runner, private readonly MediaHost $host) {}

    public function ready(): bool
    {
        // Tests bind another runner: no real program starts there.
        return $this->runner instanceof ProcessMediaRunner && (string) config('media_worker.live', '1') !== '0'
            && $this->runner->has('ffmpeg') && $this->runner->has('ffprobe');
    }

    /**
     * What this file needs: null when it is no film, cannot be read, or this box is too small for it.
     * $most: the widest picture the box that plays it can show. A wider film is made smaller.
     *
     * @return array{direct: bool, seconds: float, copy_video: bool, copy_audio: bool, width: int}|null
     */
    public function plan(string $file, ?int $most = null): ?array
    {
        if (! $this->ready() || PersonalMediaFolder::playKind($file) !== 'video') {
            return null;
        }
        $key = 'media:live:'.hash('sha256', $file.'|'.@filesize($file).'|'.@filemtime($file));
        $json = rescue(fn () => Cache::get($key), null, false);
        if (! is_string($json)) {
            $r = $this->runner->run(['ffprobe', '-v', 'error', '-show_entries', 'format=format_name,duration:stream=codec_type,codec_name,pix_fmt,width', '-of', 'json', $file], dirname($file), 20);
            if (! $r->ok()) {
                return null;
            }
            $json = $r->output;
            rescue(fn () => Cache::put($key, $json, now()->addDays(7)), null, false);
        }

        $plan = self::fromProbe($json, PlayCheck::needsCopyByName($file));

        $plan = $plan === null ? null : self::within($plan, $most);

        return $plan === null || (! $plan['direct'] && self::needsMb($plan) > $this->host->memoryMb() - self::PAGES_MB) ? null : $plan;
    }

    /** The widest picture of a box with little memory, in points. */
    public const SMALL_BOX_WIDTH = 1280;

    /**
     * The widest picture this box plays well, or null for no limit. On a Raspberry Pi 3 the pictures of a film in 1080p
     * take the memory of the programs: 15 pictures a second, against 30 at 1280 wide (Discovery, 2026-12-31).
     */
    public static function boxWidth(?string $meminfo = null): ?int
    {
        $meminfo ??= (string) @file_get_contents('/proc/meminfo');

        return preg_match('/^MemTotal:\s+(\d+) kB/m', $meminfo, $m) === 1 && (int) $m[1] < 1500 * 1024 ? self::SMALL_BOX_WIDTH : null;
    }

    /** The plan for a box that shows $most points in the width at the most. */
    public static function within(array $plan, ?int $most): array
    {
        return $most === null || $plan['width'] <= $most ? $plan : ['direct' => false, 'copy_video' => false, 'most' => $most] + $plan;
    }

    /** The memory the pages of the web app take beside a film, in MB. */
    private const PAGES_MB = 220;

    /** The memory the program takes for one film, in MB. Measured 2026-12-30: 155 for 1080p, 353 for 4K with 10 bits. */
    public static function needsMb(array $plan): int
    {
        return $plan['copy_video'] ? 40 : ($plan['width'] > 1920 ? 360 : 180);
    }

    /**
     * The plan from what the probe program wrote. $byName: the file ending is one the browser never opens.
     *
     * @return array{direct: bool, seconds: float, copy_video: bool, copy_audio: bool, width: int}|null
     */
    public static function fromProbe(string $json, bool $byName): ?array
    {
        $known = PlayCheck::fromProbe($json);
        $data = json_decode($json, true);
        if ($known === null || $known['video'] === null) {
            return null;
        }
        $deep = false;
        $width = 0;
        foreach ($data['streams'] ?? [] as $s) {
            if (($s['codec_type'] ?? '') === 'video' && strtolower((string) ($s['codec_name'] ?? '')) === $known['video']) {
                // A browser decodes H.264 with 8 bits and 4:2:0 only.
                $deep = ! in_array((string) ($s['pix_fmt'] ?? 'yuv420p'), ['yuv420p', 'yuvj420p'], true);
                $width = (int) ($s['width'] ?? 0);
                break;
            }
        }
        $h264 = $known['video'] === 'h264' && ! $deep;

        return [
            'direct' => $known['verdict'] === PlayCheck::DIRECT && ! $byName && ! ($known['video'] === 'h264' && $deep),
            'seconds' => max(0.0, (float) ($data['format']['duration'] ?? 0)),
            'copy_video' => $h264,
            'copy_audio' => $known['audio'] === 'aac',
            'width' => $width,
        ];
    }

    /**
     * The command that writes the film from $at seconds on.
     *
     * @param  array{seconds: float, copy_video: bool, copy_audio: bool, width: int}  $plan
     * @return list<string>
     */
    public static function command(string $file, array $plan, float $at, int $cores): array
    {
        $cmd = ['ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'fatal'];
        if ($at > 0) {
            // A picture that is taken over starts at a full picture. The sound then starts there too, so both stay together.
            $cmd = [...$cmd, ...($plan['copy_video'] ? ['-noaccurate_seek'] : []), '-ss', sprintf('%.2F', $at)];
        }
        // Two threads read the picture: each more one keeps its own pictures in memory (a film in 4K: 350 MB against 1 GB).
        $cmd = [...$cmd, '-threads', '2', '-i', $file, '-map', '0:v:0', '-map', '0:a:0?', '-sn', '-dn', '-map_chapters', '-1'];
        if ($plan['copy_video']) {
            $cmd = [...$cmd, '-c:v', 'copy'];
        } else {
            $cmd = [...$cmd, '-c:v', 'libx264', '-threads', (string) max(1, min(4, $cores - 1)), '-preset', 'superfast', '-tune', 'zerolatency', '-crf', '23', '-maxrate', '8M', '-bufsize', '16M', '-pix_fmt', 'yuv420p', '-g', '60'];
            // A box with few cores keeps the pace of the film at 1280 wide.
            $most = min($cores >= 8 ? 1920 : 1280, $plan['most'] ?? PHP_INT_MAX);
            if ($plan['width'] > $most) {
                $cmd = [...$cmd, '-vf', 'scale='.$most.':-2'];
            }
        }
        $cmd = [...$cmd, ...($plan['copy_audio'] ? ['-c:a', 'copy'] : ['-c:a', 'aac', '-b:a', '192k', '-ac', '2', '-af', 'aresample=async=1000'])];

        return [...$cmd, '-max_muxing_queue_size', '4096', '-avoid_negative_ts', 'make_zero', '-movflags', 'frag_keyframe+empty_moov+default_base_moof', '-frag_duration', '1000000', '-f', 'mp4', 'pipe:1'];
    }

    /** The film from $at seconds on, as it is made. The program stops when the player goes away. */
    public function stream(string $file, array $plan, float $at, bool $other = false): StreamedResponse
    {
        $at = $plan['seconds'] > 0 ? max(0.0, min($at, $plan['seconds'] - 1)) : max(0.0, $at);
        $cmd = self::command($file, $plan, $at, $this->host->cores());

        return response()->stream(function () use ($cmd, $file) {
            @set_time_limit(0);
            ignore_user_abort(true);
            while (ob_get_level() > 0 && @ob_end_flush()) {
                // Nothing is held back.
            }
            $this->runner instanceof ProcessMediaRunner && $this->runner->stream($cmd, dirname($file), function (string $part): bool {
                echo $part;
                flush();

                return connection_aborted() === 0;
            });
        }, 200, ['Content-Type' => 'video/mp4', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no', 'Accept-Ranges' => 'none',
            // The page of another box reads this stream (resources/js/lib/liveStream.js). Its address is the only key, and no sign-in is used.
            ...($other ? ['Access-Control-Allow-Origin' => '*'] : [])]);
    }
}
