<?php

namespace App\Services\Media\Decks;

/**
 * Lane media (W-0646). The built-in PDF writer of a pitch deck. It needs no outside program.
 *
 * One landscape page (16 by 9) for each slide, in the order of the deck. A page holds the heading
 * and the text of its slide. A two-column slide has two columns. A slide with a picture shows the
 * picture when it is a JPEG file, or when the box can read it as a picture and write it as JPEG.
 * Speaker notes are not written.
 *
 * The writer uses the standard fonts of every PDF reader (Helvetica). These hold the Western
 * European letters. write() returns null for a deck with a letter outside that set. The caller
 * then sends the person to the print view, where the browser writes every script.
 */
class BuiltInDeckPdf implements DeckPdfWriter
{
    /** The page: 16 by 9, in points. */
    private const W = 960;

    private const H = 540;

    private const MARGIN = 60;

    /** The width of an average letter as a part of the font size. Wide on purpose, so a line never leaves the page. */
    private const LETTER = 0.56;

    /** @var list<string> the objects of the file, from object 1 */
    private array $objects = [];

    public function write(array $deck, array $pictures = []): ?string
    {
        $slides = array_values((array) ($deck['slides'] ?? []));
        $title = self::latin((string) ($deck['name'] ?? ''));
        if ($title === null) {
            return null;
        }
        $pages = [];
        foreach ($slides as $slide) {
            $heading = self::latin((string) ($slide['heading'] ?? ''));
            $body = self::latin((string) ($slide['body'] ?? ''));
            if ($heading === null || $body === null) {
                return null;
            }
            $pages[] = [$slide, $heading, $body];
        }

        $this->objects = [];
        $catalog = $this->add('');
        $tree = $this->add('');
        $regular = $this->add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $bold = $this->add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $kids = [];
        foreach ($pages as [$slide, $heading, $body]) {
            $picture = $this->picture($pictures[(string) ($slide['id'] ?? '')] ?? null);
            $stream = $this->page((string) ($slide['layout'] ?? 'statement'), $heading, $body, $picture);
            $content = $this->add('<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream");
            $xobjects = $picture === null ? '' : ' /XObject << /P '.$picture['object'].' 0 R >>';
            $kids[] = $this->add("<< /Type /Page /Parent $tree 0 R /MediaBox [0 0 ".self::W.' '.self::H."] /Resources << /Font << /F1 $regular 0 R /F2 $bold 0 R >>$xobjects >> /Contents $content 0 R >>");
        }
        $this->objects[$catalog - 1] = "<< /Type /Catalog /Pages $tree 0 R >>";
        $this->objects[$tree - 1] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', array_map(fn ($k) => "$k 0 R", $kids)).'] >>';
        $info = $this->add('<< /Title '.self::quoted($title).' /Producer (Pitch deck) >>');

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($this->objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($out);
        $count = count($this->objects) + 1;
        $out .= "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out."trailer\n<< /Size $count /Root $catalog 0 R /Info $info 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /**
     * The text in the letters of the standard fonts (Windows-1252), or null when a letter is
     * outside that set.
     */
    public static function latin(string $text): ?string
    {
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);
        if ($text === '') {
            return '';
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $out = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return mb_convert_encoding($out, 'UTF-8', 'Windows-1252') === $text ? $out : null;
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    private function add(string $body): int
    {
        $this->objects[] = $body;

        return count($this->objects);
    }

    /** The drawing commands of one page. */
    private function page(string $layout, string $heading, string $body, ?array $picture): string
    {
        $full = self::W - 2 * self::MARGIN;
        $out = '';
        if ($layout === 'title') {
            $top = self::H - 200;
            [$out, $y] = $this->block($heading, 'F2', 48, self::MARGIN, $top, $full, 150, true);
            $out .= $this->block($body, 'F1', 24, self::MARGIN, $y - 50, $full, max(40, $y - 50 - self::MARGIN), true)[0];

            return $out;
        }
        [$out, $y] = $this->block($heading, 'F2', 36, self::MARGIN, self::H - self::MARGIN - 36, $full, 120, false);
        $top = $y - 46;
        $room = max(40, $top - self::MARGIN + 20);
        $half = ($full - 40) / 2;
        if ($layout === 'two_columns') {
            [$left, $right] = self::columns($body);
            $out .= $this->block(self::bullets($left), 'F1', 22, self::MARGIN, $top, $half, $room, false)[0];
            $out .= $this->block(self::bullets($right), 'F1', 22, self::MARGIN + $half + 40, $top, $half, $room, false)[0];

            return $out;
        }
        if ($picture !== null) {
            $scale = min($half / $picture['w'], $room / $picture['h']);
            [$pw, $ph] = [$picture['w'] * $scale, $picture['h'] * $scale];
            $out .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /P Do Q\n", $pw, $ph, self::MARGIN, $top + 22 - $ph);
            $out .= $this->block($body, 'F1', 22, self::MARGIN + $half + 40, $top, $half, $room, false)[0];

            return $out;
        }

        return $out.$this->block($layout === 'statement' || $layout === 'ask' ? $body : self::bullets(self::lines($body)), 'F1', $layout === 'numbers' ? 28 : 24, self::MARGIN, $top, $full, $room, false)[0];
    }

    /**
     * One block of text, wrapped to the width. The letters are made smaller until the block fits
     * the room. Returns the commands and the height of the base line of the last line.
     *
     * @return array{0: string, 1: float}
     */
    private function block(string $text, string $font, float $size, float $x, float $top, float $width, float $room, bool $centred): array
    {
        if (trim($text) === '') {
            return ['', $top];
        }
        do {
            $lines = self::wrap($text, max(8, (int) floor($width / ($size * self::LETTER))));
            $fits = count($lines) * $size * 1.25 <= $room + $size;
            $size = $fits ? $size : $size - 2;
        } while (! $fits && $size >= 8);
        $size = max(8, $size);
        $out = '';
        $y = $top;
        foreach ($lines as $line) {
            if ($line !== '') {
                $lx = $centred ? $x + max(0, ($width - strlen($line) * $size * 0.5) / 2) : $x;
                $out .= sprintf("BT /%s %.1F Tf %.2F %.2F Td %s Tj ET\n", $font, $size, $lx, $y, self::quoted($line));
            }
            $y -= $size * 1.25;
        }

        return [$out, $y + $size * 1.25];
    }

    /** @return list<string> the text in lines of at most $max letters; a word is never cut unless it is longer than a line */
    private static function wrap(string $text, int $max): array
    {
        $out = [];
        foreach (explode("\n", $text) as $para) {
            $out = array_merge($out, trim($para) === '' ? [''] : explode("\n", wordwrap(trim($para), $max, "\n", true)));
        }
        while ($out !== [] && end($out) === '') {
            array_pop($out);
        }

        return $out;
    }

    /** @return list<string> the lines of a text, without the empty ones */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($l) => $l !== ''));
    }

    /**
     * The two columns of a two-column slide: the lines before the first empty line, and the rest.
     * With no empty line the lines are split in half. deckColumns() in resources/js/lib/deck.js
     * holds the same rule for the pages.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function columns(string $text): array
    {
        if (preg_match('/\n\s*\n/', $text, $m, PREG_OFFSET_CAPTURE)) {
            return [self::lines(substr($text, 0, $m[0][1])), self::lines(substr($text, $m[0][1]))];
        }
        $lines = self::lines($text);
        $half = (int) ceil(count($lines) / 2);

        return [array_slice($lines, 0, $half), array_slice($lines, $half)];
    }

    /** @param list<string> $lines */
    private static function bullets(array $lines): string
    {
        return implode("\n", array_map(fn ($l) => "\x95 ".$l, $lines));
    }

    /** A text as a PDF string. */
    private static function quoted(string $text): string
    {
        return '('.strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\n" => ' ']).')';
    }

    /**
     * The picture of a slide as an object of the file, or null when there is none or the box
     * cannot read it.
     *
     * @return array{object: int, w: int, h: int}|null
     */
    private function picture(?string $path): ?array
    {
        if ($path === null || ! is_file($path) || filesize($path) > 20 * 1024 * 1024) {
            return null;
        }
        $bytes = (string) file_get_contents($path);
        $size = @getimagesizefromstring($bytes);
        if ($size === false) {
            return null;
        }
        $channels = (int) ($size['channels'] ?? 3);
        if ($size[2] !== IMAGETYPE_JPEG) {
            if (! function_exists('imagecreatefromstring')) {
                return null;
            }
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                return null;
            }
            // A see-through picture is put on white.
            $flat = imagecreatetruecolor($size[0], $size[1]);
            imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, $size[0], $size[1]);
            ob_start();
            imagejpeg($flat, null, 88);
            $bytes = (string) ob_get_clean();
            $channels = 3;
        }
        $space = $channels === 1 ? '/DeviceGray' : ($channels === 4 ? '/DeviceCMYK' : '/DeviceRGB');
        $object = $this->add("<< /Type /XObject /Subtype /Image /Width {$size[0]} /Height {$size[1]} /ColorSpace $space /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($bytes)." >>\nstream\n".$bytes."\nendstream");

        return ['object' => $object, 'w' => (int) $size[0], 'h' => (int) $size[1]];
    }
}
