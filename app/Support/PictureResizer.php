<?php

namespace App\Support;

/**
 * Wave W (W-1102, W-1103): makes a smaller copy of a JPEG or PNG picture with the GD library.
 *
 * A picture that this box cannot work on is left as it is: another type, a picture whose pixels
 * do not fit in the memory this process may still use, or a file GD cannot read. The caller then
 * keeps the picture as it was sent. Nothing here is a fixed size of memory: the room is read from
 * the memory limit of the process at the moment of the call.
 */
final class PictureResizer
{
    public const TYPES = ['image/jpeg', 'image/png'];

    /** Bytes GD needs for one pixel while it holds a picture (four channels and its own bookkeeping). */
    private const BYTES_PER_PIXEL = 5;

    /** @return array{0: int, 1: int, 2: string}|null  width, height and type, or null when the file is no picture GD reads */
    public static function facts(string $path): ?array
    {
        $info = function_exists('getimagesize') ? @getimagesize($path) : false;
        if (! is_array($info) || (int) $info[0] < 1 || (int) $info[1] < 1 || ! in_array((string) ($info['mime'] ?? ''), self::TYPES, true)) {
            return null;
        }

        return [(int) $info[0], (int) $info[1], (string) $info['mime']];
    }

    /** Can this process hold the picture and its copy in memory now? */
    public static function fits(int $width, int $height, int $copyWidth, int $copyHeight): bool
    {
        $need = ($width * $height + $copyWidth * $copyHeight) * self::BYTES_PER_PIXEL;
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return true; // no limit is set for this process
        }

        // Half of what is still free: the request itself goes on after the copy is made.
        return $need <= intdiv(max(0, $limit - memory_get_usage(true)), 2);
    }

    /**
     * The picture scaled to this width (the height follows), as the bytes of a file of the same
     * type. Null when the picture is not wider than that, or when the box cannot make the copy.
     */
    public static function narrower(string $path, int $toWidth): ?string
    {
        $facts = self::facts($path);
        if ($facts === null || $toWidth < 1 || $facts[0] <= $toWidth) {
            return null;
        }
        [$w, $h, $mime] = $facts;
        $toHeight = max(1, (int) round($h * $toWidth / $w));

        return self::copy($path, $mime, 0, 0, $w, $h, $toWidth, $toHeight);
    }

    /** The middle square of the picture, scaled to this many pixels on each side. Null when the box cannot make it. */
    public static function square(string $path, int $side): ?string
    {
        $facts = self::facts($path);
        if ($facts === null || $side < 1) {
            return null;
        }
        [$w, $h, $mime] = $facts;
        $edge = min($w, $h);

        return self::copy($path, $mime, intdiv($w - $edge, 2), intdiv($h - $edge, 2), $edge, $edge, $side, $side);
    }

    private static function copy(string $path, string $mime, int $x, int $y, int $w, int $h, int $toW, int $toH): ?string
    {
        $facts = self::facts($path);
        if ($facts === null || ! function_exists('imagecreatetruecolor') || ! self::fits($facts[0], $facts[1], $toW, $toH)) {
            return null;
        }
        $from = $mime === 'image/png' ? @imagecreatefrompng($path) : @imagecreatefromjpeg($path);
        if ($from === false) {
            return null;
        }
        $to = imagecreatetruecolor($toW, $toH);
        if ($to === false) {
            imagedestroy($from);

            return null;
        }
        if ($mime === 'image/png') {
            imagealphablending($to, false);
            imagesavealpha($to, true);
        }
        imagecopyresampled($to, $from, 0, 0, $x, $y, $toW, $toH, $w, $h);
        ob_start();
        $ok = $mime === 'image/png' ? imagepng($to, null, 6) : imagejpeg($to, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($from);
        imagedestroy($to);

        return $ok && $bytes !== '' ? $bytes : null;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $n = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
