<?php

namespace App\Services\Media\Recording;

/**
 * Lane raw-recording (W-0635). Writes a caption file in the WebVTT format, which every web player
 * and most video programs read.
 */
final class WebVtt
{
    /** A time as WebVTT writes it: hours:minutes:seconds.milliseconds, for example 00:01:02.500. */
    public static function stamp(float $seconds): string
    {
        $ms = (int) round(max(0.0, $seconds) * 1000);
        $h = intdiv($ms, 3600000);
        $m = intdiv($ms % 3600000, 60000);
        $s = intdiv($ms % 60000, 1000);

        return sprintf('%02d:%02d:%02d.%03d', $h, $m, $s, $ms % 1000);
    }

    /**
     * The whole caption file.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function build(array $cues): string
    {
        $out = "WEBVTT\n\n";
        foreach (array_values($cues) as $n => $cue) {
            // The text cannot hold an arrow or a blank line, and the marks < > & are written as entities.
            $text = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $cue['text']);
            $text = trim((string) preg_replace('/\n\s*\n+/', "\n", str_replace('-->', '->', $text)));
            $out .= ($n + 1)."\n".self::stamp((float) $cue['start']).' --> '.self::stamp((float) $cue['end'])."\n".$text."\n\n";
        }

        return $out;
    }
}
