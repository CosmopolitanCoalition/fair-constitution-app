<?php

namespace App\Services\OutsideArchive;

use App\Services\OutsideArchive\Readers\DiscordExport;
use App\Services\OutsideArchive\Readers\ExportReader;
use App\Services\OutsideArchive\Readers\FacebookExport;
use App\Services\OutsideArchive\Readers\InstagramExport;
use App\Services\OutsideArchive\Readers\LinkedInExport;
use App\Services\OutsideArchive\Readers\TikTokExport;
use App\Services\OutsideArchive\Readers\XExport;
use App\Services\OutsideArchive\Readers\YouTubeExport;

/** W-1114. The platforms whose export file this box reads. A new reader is one line here. */
final class ExportReaders
{
    /** @var array<string, class-string<ExportReader>> */
    public const ALL = [
        'facebook' => FacebookExport::class,
        'instagram' => InstagramExport::class,
        'tiktok' => TikTokExport::class,
        'youtube' => YouTubeExport::class,
        'linkedin' => LinkedInExport::class,
        'x' => XExport::class,
        'discord' => DiscordExport::class,
    ];

    /** @return list<string> */
    public static function platforms(): array
    {
        return array_keys(self::ALL);
    }

    public static function make(string $platform): ?ExportReader
    {
        $class = self::ALL[$platform] ?? null;

        return $class !== null ? new $class : null;
    }

    /** The one reader that finds posts in this export, or the refusal that says why there is none. */
    public static function detect(ExportSource $source): ExportReader
    {
        $form = false;
        $messages = null;
        foreach (self::platforms() as $platform) {
            $reader = self::make($platform);
            $parts = $reader->parts($source);
            // Own posts name the platform. The files of private messages look alike on two platforms.
            if (array_filter($parts, fn ($p) => $p['needs'] === null) !== []) {
                return $reader;
            }
            $messages ??= $parts !== [] ? $reader : null;
            $form = $form || $reader->wrongForm($source);
        }
        if ($messages !== null) {
            return $messages;
        }
        throw new ExportRefused($form ? 'wrong_form' : 'no_posts');
    }
}
