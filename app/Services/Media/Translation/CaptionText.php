<?php

namespace App\Services\Media\Translation;

/**
 * Lane text-translation (W-0637). Reads a caption file or a transcript into lines, and writes it back.
 *
 * Three formats:
 *   srt   numbered cues. A cue is a number line, a time line ("00:00:01,000 --> 00:00:02,000") and text lines.
 *   vtt   WebVTT. A header block, then cues with an optional name line, a time line and text lines.
 *         NOTE, STYLE and REGION blocks are kept as they are.
 *   txt   a plain transcript. Every line that is not empty is text.
 *
 * Only text lines are translated. They are the "units". Every other line, the times included, is
 * kept exactly as it was, and the file keeps the same number of lines. A translated line is one line:
 * a line break in a translation becomes a space, so a cue never gains or loses a line.
 */
final class CaptionText
{
    public const FORMATS = ['srt', 'vtt', 'txt'];

    /**
     * @param  list<string>  $lines  every line of the file, without line ends
     * @param  list<int>  $units  the indexes of the text lines in $lines, in order
     */
    private function __construct(
        public readonly string $format,
        public readonly array $lines,
        public readonly array $units,
        public readonly string $eol,
        public readonly bool $bom,
    ) {}

    /** The format for a file name, or null when the file is not a caption file or a transcript. */
    public static function formatOf(string $name): ?string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return in_array($ext, self::FORMATS, true) ? $ext : null;
    }

    /** Reads the text of a file in one format. */
    public static function parse(string $content, string $format): self
    {
        $bom = str_starts_with($content, "\xEF\xBB\xBF");
        if ($bom) {
            $content = substr($content, 3);
        }
        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        // A file that ends with a line end gives one empty last part. It is kept, so the file is written back the same.
        $units = match ($format) {
            'srt' => self::cueUnits($lines, false),
            'vtt' => self::cueUnits($lines, true),
            default => self::textUnits($lines),
        };

        return new self($format, $lines, $units, $eol, $bom);
    }

    /** @return list<string> the text of every unit, in order */
    public function texts(): array
    {
        return array_map(fn (int $i): string => $this->lines[$i], $this->units);
    }

    public function count(): int
    {
        return count($this->units);
    }

    /**
     * The file with the text of the units replaced. $texts holds one text for each unit, in order.
     * Every other line stays as it was.
     *
     * @param  list<string>  $texts
     */
    public function render(array $texts): string
    {
        if (count($texts) !== count($this->units)) {
            throw new \InvalidArgumentException(__('One text for each line is needed.'));
        }
        $lines = $this->lines;
        foreach ($this->units as $n => $i) {
            $lines[$i] = self::oneLine((string) $texts[$n]);
        }

        return ($this->bom ? "\xEF\xBB\xBF" : '').implode($this->eol, $lines);
    }

    /** One line of text: line breaks become spaces, and the ends are trimmed. */
    public static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s*[\r\n]+\s*/u', ' ', $text));
    }

    /** True for a time line of a cue. */
    public static function isTiming(string $line): bool
    {
        return str_contains($line, '-->');
    }

    /**
     * The text lines of a cue file. A block is the lines between empty lines. In a block, the lines
     * after the time line are text. A block with no time line is not a cue (the VTT header, NOTE, STYLE).
     *
     * @param  list<string>  $lines
     * @return list<int>
     */
    private static function cueUnits(array $lines, bool $vtt): array
    {
        $units = [];
        $inText = false;
        $inBlock = false;
        $skip = false;
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                // An empty line ends the block.
                $inText = false;
                $inBlock = false;
                $skip = false;

                continue;
            }
            if (! $inBlock) {
                $inBlock = true;
                // The header of a VTT file and its NOTE, STYLE and REGION blocks are never text.
                $skip = $vtt && (bool) preg_match('/^(WEBVTT|NOTE|STYLE|REGION)\b/', ltrim($line));
            }
            if ($skip) {
                continue;
            }
            if (self::isTiming($line)) {
                $inText = true;

                continue;
            }
            if ($inText) {
                $units[] = $i;
            }
        }

        return $units;
    }

    /**
     * The text lines of a plain transcript: every line that is not empty.
     *
     * @param  list<string>  $lines
     * @return list<int>
     */
    private static function textUnits(array $lines): array
    {
        $units = [];
        foreach ($lines as $i => $line) {
            if (trim($line) !== '') {
                $units[] = $i;
            }
        }

        return $units;
    }
}
