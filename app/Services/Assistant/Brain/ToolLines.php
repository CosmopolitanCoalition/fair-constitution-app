<?php

namespace App\Services\Assistant\Brain;

/**
 * The request lines a program brain prints among its words (W-0564, lane wj-typed-acts).
 *
 * A line that starts with a mark ("@@tool ", "@@write ") and holds one JSON object is a request, not
 * words for the person. The coding agent brain and the question brain read their output with this one
 * class, so both read the same protocol.
 */
class ToolLines
{
    public const TOOL = '@@tool ';

    /** The most requests of one kind that one output may hold. */
    public const MAX = 16;

    /**
     * The requests in the output, by kind.
     *
     * @param  array<string, string>  $marks  kind => mark
     * @return array<string, list<array<string, mixed>>>
     */
    public static function requests(string $output, array $marks): array
    {
        $out = array_fill_keys(array_keys($marks), []);
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            foreach ($marks as $kind => $mark) {
                if (str_starts_with($line, $mark)) {
                    $data = json_decode(substr($line, strlen($mark)), true);
                    if (is_array($data) && count($out[$kind]) < self::MAX) {
                        $out[$kind][] = $data;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The output without its request lines: the words for the person, as valid text.
     *
     * @param  list<string>  $marks
     */
    public static function words(string $output, array $marks): string
    {
        $keep = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $request = false;
            foreach ($marks as $mark) {
                $request = $request || str_starts_with(trim($line), $mark);
            }
            if (! $request) {
                $keep[] = $line;
            }
        }
        $text = trim(implode("\n", $keep));

        // Output cut in the middle of a character is still stored as valid text.
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
