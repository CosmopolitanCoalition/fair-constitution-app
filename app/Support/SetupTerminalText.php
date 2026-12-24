<?php

namespace App\Support;

/**
 * Setup flow wave V1: the terminal text of the install steps (S0.0, S0.1).
 *
 * The text is kept in one file, scripts/install/setup_text.env, so the install scripts and the
 * rehearsal show the same words. Each line is KEY=text. A line that starts with # is a comment.
 * Each key starts with the slug of its step (S0_0_, S0_1_). Words in braces, such as {URL}, are
 * filled in by the script that prints the line.
 */
final class SetupTerminalText
{
    /**
     * The lines of programs that make a stick, a card or a cloud box, of the Windows script, and of the
     * start of such a box. They are in the same file and are not steps of the install the rehearsal shows.
     */
    private const OTHER_PROGRAMS = '/^S0_1_(usb|live|stick|pi|card|cloud|windows|screen)_/';

    public static function path(): string
    {
        return base_path('scripts/install/setup_text.env');
    }

    /** The text file of one language, written by scripts/i18n/installer_text.mjs from the catalogue. */
    public static function pathFor(string $locale): ?string
    {
        $file = base_path("scripts/install/setup_text.{$locale}.env");

        return preg_match('/^[A-Za-z-]{2,12}$/', $locale) === 1 && is_file($file) ? $file : null;
    }

    /**
     * The lines of one step, key => text, in the order of the English file. A line is in the language
     * of the reader when that language has it, else in English. Empty when the English file is missing.
     *
     * @return array<string, string>
     */
    public static function lines(string $stepId, ?string $locale = null): array
    {
        $english = self::read(self::path(), $stepId);
        $own = self::pathFor(str_replace('_', '-', $locale ?? app()->getLocale()));

        return $own === null ? $english : array_replace($english, array_intersect_key(self::read($own, $stepId), $english));
    }

    /** @return array<string, string> */
    private static function read(string $file, string $stepId): array
    {
        if (! is_file($file)) {
            return [];
        }
        $prefix = SetupSteps::slug($stepId).'_';
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) as $line) {
            $trim = ltrim($line);
            if ($trim === '' || str_starts_with($trim, '#')) {
                continue;
            }
            $at = strpos($line, '=');
            if ($at === false) {
                continue;
            }
            $key = trim(substr($line, 0, $at));
            if (str_starts_with($key, $prefix) && preg_match(self::OTHER_PROGRAMS, $key) !== 1) {
                $out[$key] = substr($line, $at + 1);
            }
        }

        return $out;
    }
}
