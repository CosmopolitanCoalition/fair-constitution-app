<?php

namespace App\Services\Import\Kinds;

/**
 * Lane import-tools (W-0665). Cuts a vCard or iCalendar export into its parts as text, so each
 * part is read alone by the readers of the phone sync, which hold a bound on the lines of one text.
 * An export file of many contacts or events is larger than that bound as a whole.
 */
final class Blocks
{
    /**
     * Every part from a "BEGIN:<name>" line to its "END:<name>" line, in order.
     *
     * @return list<string>
     */
    public static function of(string $text, string $name): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $name = preg_quote(strtoupper($name), '/');
        preg_match_all('/^BEGIN:'.$name.'[ \t]*\r?$.*?^END:'.$name.'[ \t]*\r?$/ims', $text, $m);

        return array_map(fn ($b) => str_replace(["\r\n", "\r"], "\n", $b)."\n", $m[0]);
    }
}
