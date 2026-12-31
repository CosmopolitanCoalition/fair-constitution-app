<?php

namespace App\Services\Media;

use App\Services\Media\Worker\MediaRunner;

/**
 * The small still picture of a picture file, for the tiles of the media library.
 *
 * A folder of the library showed each picture at its full size, and an animated GIF as a whole: 63 files of about
 * 5 MB for one page (Voyager, 2026-12-31). A film that the person started waited until they were read. This class
 * makes one small JPEG of the first picture of the file, one time, and keeps it on the disk of the node.
 *
 * The name of a kept picture is a hash of the file, its size and its time, so a changed file gets a new one. Who may
 * see it is decided for each request by the caller, as for the file itself.
 */
class StillPicture
{
    /** The width in points. A tile of a television is 300 points wide, or 450 on a dense screen. */
    public const WIDTH = 480;

    public const KINDS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** The most pictures that are made at the same time, so the pages of the app keep their programs. */
    private const AT_ONCE = 2;

    public function __construct(private readonly MediaRunner $runner) {}

    public static function folder(): string
    {
        return storage_path('app/media-stills');
    }

    /** The small picture of this file, made now when it is not there. Null: it cannot be made. */
    public function of(string $file): ?string
    {
        if (! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::KINDS, true)) {
            return null;
        }
        $dir = self::folder();
        $name = hash('sha256', $file.'|'.@filesize($file).'|'.@filemtime($file).'|'.self::WIDTH);
        $out = $dir.DIRECTORY_SEPARATOR.$name.'.jpg';
        if (is_file($out)) {
            return filesize($out) > 0 ? $out : null;
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            return null;
        }
        $turn = @fopen($dir.DIRECTORY_SEPARATOR.'turn-'.(crc32($name) % self::AT_ONCE), 'c');
        if ($turn === false) {
            return null;
        }
        try {
            flock($turn, LOCK_EX);
            clearstatcache(true, $out);
            if (! is_file($out)) {
                $this->make($file, $out);
            }
        } finally {
            flock($turn, LOCK_UN);
            fclose($turn);
        }

        return is_file($out) && filesize($out) > 0 ? $out : null;
    }

    private function make(string $file, string $out): void
    {
        $part = $out.'.part';
        $made = $this->runner->has('ffmpeg')
            ? $this->runner->run(self::command($file, $part, self::turnOf($file)), dirname($out), 20)->ok()
            : self::draw($file, $part);
        // An empty file says that this picture cannot be made, so nobody tries it at each look.
        if (! $made || ! is_file($part) || filesize($part) === 0) {
            @unlink($part);
            @file_put_contents($out, '');

            return;
        }
        @rename($part, $out);
        if (random_int(1, 200) === 1) {
            self::trim();
        }
    }

    /** @return list<string> */
    public static function command(string $file, string $out, ?string $turn = null): array
    {
        $filter = implode(',', array_filter([$turn, 'scale=min('.self::WIDTH.'\,iw):-2']));

        return ['ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'fatal', '-threads', '1', '-noautorotate', '-i', $file,
            '-map', '0:v:0', '-frames:v', '1', '-vf', $filter, '-q:v', '5', '-map_metadata', '-1', '-f', 'mjpeg', '-y', $out];
    }

    /** The same picture made by PHP itself, for a node without ffmpeg. A very large picture is left out: it takes too much memory. */
    public static function draw(string $file, string $out): bool
    {
        $size = @getimagesize($file);
        if (! $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 30_000_000) {
            return false;
        }
        $img = @imagecreatefromstring((string) @file_get_contents($file));
        if ($img === false) {
            return false;
        }
        $small = $size[0] > self::WIDTH ? imagescale($img, self::WIDTH) : $img;
        $flat = $small === false ? false : imagecreatetruecolor(imagesx($small), imagesy($small));
        $turn = ['transpose=1' => -90, 'transpose=2' => 90, 'hflip,vflip' => 180][self::turnOf($file)] ?? 0;

        return $flat !== false && imagecopy($flat, $small, 0, 0, 0, 0, imagesx($small), imagesy($small))
            && imagejpeg($turn === 0 ? $flat : imagerotate($flat, $turn, 0), $out, 82);
    }

    /** A photo of a phone lies on its side and says so in its data. The filter that puts it upright, or null. */
    private static function turnOf(string $file): ?string
    {
        if (! function_exists('exif_read_data') || ! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true)) {
            return null;
        }

        return self::filterOf((int) ((@exif_read_data($file) ?: [])['Orientation'] ?? 1));
    }

    public static function filterOf(int $orientation): ?string
    {
        return [2 => 'hflip', 3 => 'hflip,vflip', 4 => 'vflip', 5 => 'transpose=0', 6 => 'transpose=1', 7 => 'transpose=3', 8 => 'transpose=2'][$orientation] ?? null;
    }

    /** Keeps the newest pictures. The others are made again when somebody looks at them. */
    public static function trim(?int $keep = null): int
    {
        $keep ??= max(100, (int) config('cga.media_stills_keep', 20000));
        $all = [];
        foreach (glob(self::folder().DIRECTORY_SEPARATOR.'*.jpg') ?: [] as $f) {
            $all[$f] = (int) @filemtime($f);
        }
        arsort($all);
        $old = array_keys(array_slice($all, $keep, null, true));
        array_map(fn ($f) => @unlink($f), $old);

        return count($old);
    }
}
