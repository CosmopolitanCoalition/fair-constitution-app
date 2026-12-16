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
    public static function path(): string
    {
        return base_path('scripts/install/setup_text.env');
    }

    /** @return array<string, string> the lines of one step, key => text, in file order. Empty when the file is missing. */
    public static function lines(string $stepId): array
    {
        $file = self::path();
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
            if (str_starts_with($key, $prefix)) {
                $out[$key] = substr($line, $at + 1);
            }
        }

        return $out;
    }
}
