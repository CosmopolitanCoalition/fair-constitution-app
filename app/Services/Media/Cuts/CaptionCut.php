<?php

namespace App\Services\Media\Cuts;

/**
 * Lane cuts-formats (W-0636). Caption files of a cut. Reads a caption file (SubRip .srt or
 * WebVTT .vtt), keeps the lines that fall inside a range, moves their times so the range starts
 * at zero, and writes the file again in the same format.
 *
 * A line that is only partly inside the range is kept for the part inside it. A line wholly
 * outside the range is gone. Nothing here runs a program or reads a file: the caller hands in
 * the text and gets text back.
 */
final class CaptionCut
{
    public const FORMATS = ['srt', 'vtt'];

    /** The largest caption file a cut reads. */
    public const MAX_BYTES = 5_000_000;

    /** The format of a caption file by its name, or null when it is not a caption file. */
    public static function formatOf(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($ext, self::FORMATS, true) ? $ext : null;
    }

    /** A language mark fit for a file name ("en", "pt-br"), or '' when the value is not one. */
    public static function langMark(?string $lang): string
    {
        $lang = strtolower(trim((string) $lang));

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang) ? $lang : '';
    }

    /** A caption time ("00:01:02,500", "01:02.500") as seconds, or null. */
    public static function time(string $text): ?float
    {
        if (! preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{1,2})[.,](\d{1,3})$/', trim($text), $m)) {
            return null;
        }
        $h = ($m[1] ?? '') !== '' ? (int) $m[1] : 0;

        return $h * 3600 + (int) $m[2] * 60 + (int) $m[3] + ((int) str_pad($m[4], 3, '0')) / 1000;
    }

    /** Seconds as a caption time. SubRip uses a comma before the thousandths, WebVTT a point. */
    public static function stamp(float $seconds, string $format): string
    {
        $ms = (int) round(max(0, $seconds) * 1000);

        return sprintf('%02d:%02d:%02d%s%03d', intdiv($ms, 3_600_000), intdiv($ms % 3_600_000, 60_000), intdiv($ms % 60_000, 1000),
            $format === 'srt' ? ',' : '.', $ms % 1000);
    }

    /**
     * Reads a caption file. Blocks that hold no time line (numbers alone, notes) are left out.
     * For WebVTT the head of the file and its style and region blocks are kept as the header.
     *
     * @return array{format: string, header: string, cues: list<array{id: string, start: float, end: float, settings: string, text: string}>}
     */
    public static function parse(string $text, string $format): array
    {
        $format = $format === 'srt' ? 'srt' : 'vtt';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $header = '';
        $cues = [];
        foreach (preg_split('/\n[ \t]*\n/', trim($text)) ?: [] as $i => $block) {
            $block = trim($block, "\n");
            if ($block === '') {
                continue;
            }
            if ($format === 'vtt') {
                if ($i === 0 && str_starts_with($block, 'WEBVTT')) {
                    $header = $block;

                    continue;
                }
                if (str_starts_with($block, 'NOTE')) {
                    continue;
                }
                if (str_starts_with($block, 'STYLE') || str_starts_with($block, 'REGION')) {
                    $header .= ($header === '' ? 'WEBVTT' : '')."\n\n".$block;

                    continue;
                }
            }
            $lines = explode("\n", $block);
            $at = null;
            foreach ($lines as $n => $line) {
                if (str_contains($line, '-->')) {
                    $at = $n;
                    break;
                }
            }
            if ($at === null || ! preg_match('/^\s*(\S+)\s+-->\s+(\S+)(.*)$/', $lines[$at], $m)) {
                continue;
            }
            $start = self::time($m[1]);
            $end = self::time($m[2]);
            if ($start === null || $end === null || $end <= $start) {
                continue;
            }
            $id = trim(implode("\n", array_slice($lines, 0, $at)));
            $cues[] = [
                // A SubRip number is given again on writing, so it is not kept.
                'id' => $format === 'srt' ? '' : $id,
                'start' => $start, 'end' => $end,
                'settings' => $format === 'vtt' ? rtrim($m[3]) : '',
                'text' => implode("\n", array_slice($lines, $at + 1)),
            ];
        }

        return ['format' => $format, 'header' => $header, 'cues' => $cues];
    }

    /**
     * The lines inside the range from $from to $to, with times moved so $from is zero.
     *
     * @param  array{format: string, header: string, cues: list<array<string, mixed>>}  $doc
     * @return array{format: string, header: string, cues: list<array<string, mixed>>}
     */
    public static function cut(array $doc, float $from, float $to): array
    {
        $kept = [];
        foreach ($doc['cues'] as $cue) {
            if ($cue['end'] <= $from || $cue['start'] >= $to) {
                continue;
            }
            $start = max($cue['start'], $from) - $from;
            $end = min($cue['end'], $to) - $from;
            if ($end - $start < 0.001) {
                continue;
            }
            $kept[] = ['start' => round($start, 3), 'end' => round($end, 3)] + $cue;
        }
        $doc['cues'] = $kept;

        return $doc;
    }

    /**
     * Writes a caption file in its own format.
     *
     * @param  array{format: string, header: string, cues: list<array<string, mixed>>}  $doc
     */
    public static function write(array $doc): string
    {
        if ($doc['format'] === 'srt') {
            $blocks = [];
            foreach (array_values($doc['cues']) as $n => $cue) {
                $blocks[] = ($n + 1)."\n".self::stamp($cue['start'], 'srt').' --> '.self::stamp($cue['end'], 'srt')."\n".$cue['text'];
            }

            return $blocks === [] ? '' : implode("\n\n", $blocks)."\n";
        }
        $blocks = [$doc['header'] !== '' ? $doc['header'] : 'WEBVTT'];
        foreach ($doc['cues'] as $cue) {
            $blocks[] = ($cue['id'] !== '' ? $cue['id']."\n" : '')
                .self::stamp($cue['start'], 'vtt').' --> '.self::stamp($cue['end'], 'vtt').($cue['settings'] !== '' ? ' '.ltrim($cue['settings']) : '')
                ."\n".$cue['text'];
        }

        return implode("\n\n", $blocks)."\n";
    }

    /** The same captions as WebVTT, the format a browser plays beside a video. */
    public static function toVtt(array $doc): string
    {
        if ($doc['format'] !== 'vtt') {
            $doc = ['format' => 'vtt', 'header' => 'WEBVTT', 'cues' => $doc['cues']];
        }

        return self::write($doc);
    }
}
