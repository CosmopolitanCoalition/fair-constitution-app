<?php

namespace App\Services\Media\Worker;

/**
 * Lane project-files. The text of a failed job as a person who is not the node operator reads it.
 *
 * The last lines a program wrote (output_tail) can name the folders of the server: the place of
 * the media folders, the app folder, the folder of a file in a stack trace. A member of a project
 * needs the message, not the server's folders. Every absolute path in the text is replaced with
 * its last part (the file name), so "/srv/media/people/x/Projects/talk.mp4" reads "talk.mp4".
 *
 * Paths of every form are read: Unix paths, drive paths, network paths, and quoted paths that
 * hold spaces. The node operator reads the text as the program wrote it.
 */
final class MediaJobText
{
    /** The text for this reader. The node operator gets it as written; anyone else without server paths. */
    public static function forReader(?string $text, bool $operator): ?string
    {
        if ($text === null || $text === '' || $operator) {
            return $text;
        }

        return self::stripPaths($text);
    }

    /** The text with every absolute path replaced by its last part. */
    public static function stripPaths(string $text): string
    {
        // A quoted path: the whole text between the quotes, spaces included.
        $text = (string) preg_replace_callback(
            '~([\'"])((?:[A-Za-z]:[\\\\/]|\\\\\\\\|/)[^\'"\r\n]*)\1~u',
            fn (array $m) => $m[1].self::lastPart($m[2]).$m[1],
            $text,
        );
        // A drive path (C:\... or C:/...), and a network path (\\server\share\...).
        $text = (string) preg_replace_callback(
            '~(?<![A-Za-z0-9])(?:[A-Za-z]:[\\\\/]|\\\\\\\\)[^\s\'"<>|]*~u',
            fn (array $m) => self::lastPart($m[0]),
            $text,
        );
        // A file address (file:/srv/... or file:///srv/...).
        $text = (string) preg_replace_callback(
            '~\bfile:/+[^\s\'"<>|]*~iu',
            fn (array $m) => self::lastPart($m[0]),
            $text,
        );
        // A Unix path: a slash that starts a word, not the slash inside "kbits/s", "16/9" or a web
        // address ("https://"). A path right after a colon ("input:/srv/a.mp4") is a path too.
        $text = (string) preg_replace_callback(
            '#(?<![\w.~\\\\/-])/(?!/)[^\s\'"<>|]+#u',
            fn (array $m) => self::lastPart($m[0]),
            $text,
        );

        return $text;
    }

    /** The last part of a path: the name of the file or the folder. Empty for the root alone. */
    private static function lastPart(string $path): string
    {
        $parts = array_values(array_filter(preg_split('~[\\\\/]+~', $path) ?: [], fn ($p) => $p !== ''));
        $last = $parts === [] ? '' : (string) end($parts);

        // A drive letter alone ("C:") is not a name.
        return preg_match('/^[A-Za-z]:$/', $last) ? '' : $last;
    }
}
