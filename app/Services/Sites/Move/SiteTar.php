<?php

namespace App\Services\Sites\Move;

/**
 * W-1037: the one file a site travels in. It is a plain tar file, so any computer can open it.
 *
 * The file is written and read one entry after another. A stopped writer cuts the file at the last
 * finished entry and goes on there; a stopped reader goes on at the byte it noted. No entry is held
 * in memory except the small JSON ones.
 */
final class SiteTar
{
    private const BLOCK = 512;

    /** The largest JSON entry read into memory. A page of a site is far smaller. */
    public const MAX_JSON = 16 * 1024 * 1024;

    /** @param resource $out */
    public static function addText($out, string $name, string $text): void
    {
        self::put($out, self::header($name, strlen($text)).$text.self::fill(strlen($text)));
    }

    /** Adds a file. False when it cannot be read; then nothing of it is in the archive.
     *
     * @param  resource  $out
     * @param  resource  $in
     */
    public static function addStream($out, string $name, $in, int $bytes): void
    {
        self::put($out, self::header($name, $bytes));
        $copied = stream_copy_to_stream($in, $out, $bytes);
        if ($copied !== $bytes) {
            throw new \RuntimeException(__('A file of the site could not be read whole.'));
        }
        self::put($out, self::fill($bytes));
    }

    /** The two empty blocks that end a tar file. @param resource $out */
    public static function end($out): void
    {
        self::put($out, str_repeat("\0", self::BLOCK * 2));
    }

    /**
     * The entry that starts at this byte: its name, where its content starts, its size and where the
     * next entry starts. Null at the end of the file.
     *
     * @param  resource  $in
     * @return array{name: string, at: int, size: int, next: int}|null
     */
    public static function entry($in, int $at): ?array
    {
        if (fseek($in, $at) !== 0) {
            return null;
        }
        $h = (string) fread($in, self::BLOCK);
        if (strlen($h) !== self::BLOCK || trim($h, "\0") === '') {
            return null;
        }
        $sum = octdec(trim(substr($h, 148, 8), " \0"));
        if ($sum !== array_sum(array_map('ord', str_split(substr_replace($h, '        ', 148, 8))))) {
            throw new \RuntimeException(__('This file is damaged. Bring it over again.'));
        }
        $name = rtrim(substr($h, 0, 100), "\0");
        $size = (int) octdec(trim(substr($h, 124, 12), " \0"));

        return ['name' => $name, 'at' => $at + self::BLOCK, 'size' => $size, 'next' => $at + self::BLOCK + $size + strlen(self::fill($size))];
    }

    /** The content of a JSON entry. @param resource $in */
    public static function json($in, array $entry): array
    {
        if ($entry['size'] > self::MAX_JSON || fseek($in, $entry['at']) !== 0) {
            throw new \RuntimeException(__('This file is damaged. Bring it over again.'));
        }
        $text = $entry['size'] === 0 ? '' : (string) stream_get_contents($in, $entry['size']);
        $data = json_decode($text, true);
        if (strlen($text) !== $entry['size'] || ! is_array($data)) {
            throw new \RuntimeException(__('This file is damaged. Bring it over again.'));
        }

        return $data;
    }

    private static function header(string $name, int $size): string
    {
        $h = str_pad($name, 100, "\0")."0000600\0"."0000000\0"."0000000\0".sprintf('%011o', $size)."\0".sprintf('%011o', time())."\0"
            .'        '.'0'.str_repeat("\0", 100)."ustar\0".'00';
        $h = str_pad($h, self::BLOCK, "\0");

        return substr_replace($h, sprintf('%06o', array_sum(array_map('ord', str_split($h))))."\0 ", 148, 8);
    }

    private static function fill(int $size): string
    {
        return $size % self::BLOCK === 0 ? '' : str_repeat("\0", self::BLOCK - $size % self::BLOCK);
    }

    /** @param resource $out */
    private static function put($out, string $bytes): void
    {
        if ($bytes !== '' && fwrite($out, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException(__('The file could not be written. Look at the free space of the disk of this box.'));
        }
    }
}
