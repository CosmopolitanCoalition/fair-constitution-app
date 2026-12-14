<?php

namespace App\Services\Media\Play;

/**
 * Lane player-gaps (W-0745). Can a browser play this file as it is?
 *
 * The answer comes from the container and the codecs the probe program read. Before a probe, or
 * when no probe can run, the file ending gives a first answer: an AVI or a WMV file needs a copy,
 * an MP4 or a WebM file is tried directly.
 *
 * "direct"   the browser plays the file.
 * "convert"  the browser needs a copy in MP4 with H.264 video and AAC sound.
 */
final class PlayCheck
{
    public const DIRECT = 'direct';

    public const CONVERT = 'convert';

    /** Video file endings a browser cannot play. The library lists them, and the player asks for a copy. */
    public const CONVERT_EXT = ['avi', 'wmv', 'asf', 'mpg', 'mpeg', 'vob', 'ts', 'm2ts', 'mts', 'flv', '3gp', 'divx', 'rm', 'rmvb'];

    /** Containers a browser opens, as the probe program names them. */
    private const CONTAINERS = ['mov', 'mp4', 'm4a', 'matroska', 'webm', 'ogg', 'mp3', 'wav', 'flac'];

    /** Video codecs a browser decodes. */
    private const VIDEO = ['h264', 'vp8', 'vp9', 'av1', 'theora'];

    /** Picture codecs that are cover art in a sound or video file, not the film. */
    private const COVER = ['mjpeg', 'png', 'bmp', 'gif'];

    /** Sound codecs a browser decodes. */
    private const AUDIO = ['aac', 'mp3', 'opus', 'vorbis', 'flac'];

    /** The first answer from the file name, before any probe. */
    public static function fromName(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($ext, self::CONVERT_EXT, true) ? self::CONVERT : self::DIRECT;
    }

    /** True when the file ending is one the library lists only to play from a copy. */
    public static function needsCopyByName(string $path): bool
    {
        return self::fromName($path) === self::CONVERT;
    }

    /**
     * The facts and the answer from the JSON the probe program wrote, or null when the text is
     * not a probe answer.
     *
     * @return array{container: string, video: ?string, audio: ?string, verdict: string}|null
     */
    public static function fromProbe(string $json): ?array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ! isset($data['format']) || ! is_array($data['format'])) {
            return null;
        }
        $container = strtolower((string) ($data['format']['format_name'] ?? ''));
        $video = null;
        $audio = null;
        $streams = is_array($data['streams'] ?? null) ? $data['streams'] : [];
        foreach ($streams as $s) {
            if (! is_array($s)) {
                continue;
            }
            $type = (string) ($s['codec_type'] ?? '');
            $codec = strtolower((string) ($s['codec_name'] ?? ''));
            if ($type === 'video' && $video === null && $codec !== '' && ! in_array($codec, self::COVER, true)) {
                $video = $codec;
            } elseif ($type === 'audio' && $audio === null && $codec !== '') {
                $audio = $codec;
            }
        }
        $parts = array_filter(array_map('trim', explode(',', $container)));
        $boxOk = array_intersect($parts, self::CONTAINERS) !== [];
        $videoOk = $video === null || in_array($video, self::VIDEO, true);
        // Plain PCM sound plays in a WAV file only.
        $audioOk = $audio === null || in_array($audio, self::AUDIO, true) || (str_starts_with($audio, 'pcm_') && in_array('wav', $parts, true));

        return [
            'container' => mb_substr($container, 0, 120),
            'video' => $video === null ? null : mb_substr($video, 0, 40),
            'audio' => $audio === null ? null : mb_substr($audio, 0, 40),
            'verdict' => $boxOk && $videoOk && $audioOk ? self::DIRECT : self::CONVERT,
        ];
    }
}
