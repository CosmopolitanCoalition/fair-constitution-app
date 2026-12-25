<?php

namespace App\Services\Signing\Paper;

/**
 * Row W-1115: the small parts of a PDF file that the built-in writers share: A4 pages, the two standard fonts
 * (F1 Helvetica, F2 Helvetica bold), and lines that are cut by the real width of the letters. A text is in
 * Windows-1252 here (BuiltInDeckPdf::latin).
 */
final class PdfFile
{
    public const W = 595;

    public const H = 842;

    /** The widths of the letters 32 to 126 of Helvetica, in thousandths of the size. */
    private const WIDTHS = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    /** The width of a line in points. Bold letters and letters outside the list count wide, so no line leaves the page. */
    public static function width(string $line, float $size, bool $bold = false): float
    {
        $sum = 0;
        foreach (unpack('C*', $line) ?: [] as $c) {
            $sum += self::WIDTHS[$c - 32] ?? ($c >= 0xDF ? 611 : ($c >= 0xC0 ? 780 : 1000));
        }

        return $sum * $size / 1000 * ($bold ? 1.12 : 1);
    }

    /** @return list<string> the text in lines of the given width. Spaces inside a line stay. A longer word is cut. */
    public static function wrap(string $text, float $size, bool $bold, float $width): array
    {
        $out = [];
        $line = '';
        foreach (preg_split('/(?<= )(?=[^ ])/', $text) ?: [] as $word) {
            if ($line !== '' && self::width($line.rtrim($word), $size, $bold) > $width) {
                $out[] = $line;
                $line = '';
            }
            while (self::width(rtrim($word), $size, $bold) > $width) {
                $n = strlen($word);
                while ($n > 1 && self::width(substr($word, 0, $n), $size, $bold) > $width) {
                    $n--;
                }
                $out[] = substr($word, 0, $n);
                $word = substr($word, $n);
            }
            $line .= $word;
        }
        $out[] = $line;

        return $out;
    }

    public static function text(string $font, float $size, float $x, float $y, string $line): string
    {
        return trim($line) === '' ? '' : sprintf("BT /%s %.1F Tf %.2F %.2F Td %s Tj ET\n", $font, $size, $x, $y, self::quoted($line));
    }

    /** @param list<string> $pages the drawing commands of each page */
    public static function make(string $title, array $pages): string
    {
        $kids = [];
        $objects = ['', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
        foreach ($pages as $stream) {
            $objects[] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::W.' '.self::H.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.count($objects).' 0 R >>';
            $kids[] = count($objects).' 0 R';
        }
        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).'] >>';
        $objects[] = '<< /Title '.self::quoted($title).' /Producer (Statecraft) >>';
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $table = "0000000000 65535 f \n";
        foreach ($objects as $i => $body) {
            $table .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $size = count($objects) + 1;

        return $out."xref\n0 $size\n$table"."trailer\n<< /Size $size /Root 1 0 R /Info ".count($objects)." 0 R >>\nstartxref\n".strlen($out)."\n%%EOF\n";
    }

    private static function quoted(string $text): string
    {
        return '('.strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\n" => ' ']).')';
    }
}
