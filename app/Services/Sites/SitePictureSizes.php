<?php

namespace App\Services\Sites;

use App\Support\PictureResizer;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * W-1102: a large picture of a site gets smaller copies at upload, and a page names them so the
 * browser of a visitor takes the one that fits its screen (the srcset of the picture).
 *
 * The copies are JPEG or PNG files beside the picture, one for each width of WIDTHS that is at
 * least a fifth narrower than the picture. A picture of another type, or one this box cannot work
 * on, is kept as it was sent and has no copy.
 */
class SitePictureSizes
{
    /** The widths of the copies, in pixels: a phone, a tablet, a desktop column. */
    public const WIDTHS = [480, 960, 1600];

    private static bool $ready = false;

    /** Does this box keep the widths of a picture? Only a true answer is kept. */
    public static function ready(): bool
    {
        if (self::$ready && ! app()->runningUnitTests()) {
            return true;
        }

        return self::$ready = Schema::hasColumn('site_files', 'widths');
    }

    /**
     * Makes the copies of one stored picture.
     *
     * @return array{width: ?int, widths: list<int>}
     */
    public function make(string $disk, string $stored): array
    {
        $store = Storage::disk($disk);
        $path = $store->path($stored);
        $facts = PictureResizer::facts($path);
        if ($facts === null) {
            return ['width' => null, 'widths' => []];
        }
        $made = [];
        foreach (self::WIDTHS as $w) {
            if ($w > $facts[0] * 0.8) {
                break;
            }
            $bytes = PictureResizer::narrower($path, $w);
            if ($bytes === null || ! $store->put(self::path($stored, $w), $bytes)) {
                break;
            }
            $made[] = $w;
        }

        return ['width' => $facts[0], 'widths' => $made];
    }

    /** Removes the copies of a picture. */
    public function remove(string $disk, string $stored, ?string $widths): void
    {
        foreach (self::parse($widths) as $w) {
            Storage::disk($disk)->delete(self::path($stored, $w));
        }
    }

    public static function path(string $stored, int $width): string
    {
        return $stored.'-w'.$width;
    }

    /** @return list<int> */
    public static function parse(?string $widths): array
    {
        $out = [];
        foreach (explode(',', (string) $widths) as $w) {
            if (ctype_digit($w) && in_array((int) $w, self::WIDTHS, true)) {
                $out[] = (int) $w;
            }
        }

        return $out;
    }
}
