<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). Every kind of media job. The one list.
 *
 * A lane adds its kind with ONE line at the end of KINDS, after a comment that names the lane.
 * The key is the kind id stored in media_jobs.kind (lower case, at most 40 characters).
 * A test may add a kind for itself with extend(); that lasts for the life of the process.
 */
class MediaJobKinds
{
    /** @var array<string, class-string<MediaJobKind>> */
    public const KINDS = [
        // Lane media-worker (W-0633): a master from a recording, made piece by piece.
        'master' => Kinds\MasterJob::class,
        // Lane raw-recording (W-0635): the products of one raw recording. "Prepare this recording" queues them in this order.
        'rec_transcript' => Kinds\TranscriptJob::class,
        'rec_takes' => Kinds\TakesJob::class,
        'rec_trim' => Kinds\TrimJob::class,
        'rec_audio' => Kinds\AudioJob::class,
        'rec_captions' => Kinds\CaptionsJob::class,
        'rec_thumbs' => Kinds\ThumbnailsJob::class,
        // Lane cuts-formats (W-0636): cuts of a master, each with its captions cut to the same range.
        'cut_clip' => Kinds\ClipCutJob::class,
        'cut_vertical' => Kinds\VerticalCutJob::class,
        'cut_square' => Kinds\SquareCutJob::class,
        'cut_short' => Kinds\ShortCutJob::class,
        // Lane text-translation (W-0637): a caption file or a transcript translated into one language, a batch of lines per step.
        'translate_text' => Kinds\TranslateTextJob::class,
        // Lane player-gaps (W-0745): a browser-playable copy of a library file the browser cannot decode.
        'play_copy' => Kinds\PlayCopyJob::class,
        // Lane import-tools (W-0665): files of a folder on this box copied into the person's media folder (php artisan import:media).
        'import_copy' => Kinds\ImportCopyJob::class,
    ];

    /** @var array<string, class-string<MediaJobKind>> */
    private static array $extra = [];

    /** @return array<string, class-string<MediaJobKind>> */
    public static function all(): array
    {
        return self::KINDS + self::$extra;
    }

    public static function exists(string $kind): bool
    {
        return isset(self::all()[$kind]);
    }

    /** The kind object, made by the container, or null for an unknown kind. */
    public static function make(string $kind): ?MediaJobKind
    {
        $class = self::all()[$kind] ?? null;
        if ($class === null) {
            return null;
        }
        $made = app($class);

        return $made instanceof MediaJobKind ? $made : null;
    }

    /**
     * Adds a kind for this process. For tests.
     *
     * @param  class-string<MediaJobKind>  $class
     */
    public static function extend(string $kind, string $class): void
    {
        self::$extra[$kind] = $class;
    }

    /** Removes the kinds extend() added. */
    public static function forget(): void
    {
        self::$extra = [];
    }

    /**
     * Every kind with its plain name and the programs it needs.
     *
     * @return list<array{kind: string, label: string, programs: list<string>}>
     */
    public static function listing(): array
    {
        $out = [];
        foreach (array_keys(self::all()) as $kind) {
            $made = self::make($kind);
            if ($made !== null) {
                $out[] = ['kind' => $kind, 'label' => $made->label(), 'programs' => $made->programs()];
            }
        }

        return $out;
    }
}
