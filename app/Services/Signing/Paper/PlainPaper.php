<?php

namespace App\Services\Signing\Paper;

use App\Services\Media\Decks\BuiltInDeckPdf;

/**
 * Row W-1115: the built-in PDF writer of an agreement. It needs no outside program and writes the Western
 * European letters of the standard fonts. It gives null for a text with another letter.
 */
class PlainPaper implements PaperWriter
{
    private const LEFT = 54;

    private const TOP = 788;

    private const FOOT = 64;

    /** style: size, font */
    private const STYLES = ['title' => [18, 'F2'], 'heading' => [13, 'F2'], 'fact' => [9, 'F1'], 'body' => [11, 'F1'], 'mark' => [6, 'F1']];

    public function write(string $title, array $blocks): ?string
    {
        $pages = [''];
        $y = self::TOP;
        foreach ($blocks as $b) {
            if ($b['style'] === 'page') {
                $pages[] = '';
                $y = self::TOP;

                continue;
            }
            $latin = BuiltInDeckPdf::latin($b['text']);
            if ($latin === null) {
                return null;
            }
            [$size, $font] = self::STYLES[$b['style']];
            foreach (PdfFile::wrap($latin, $size, $font === 'F2', PdfFile::W - 2 * self::LEFT) as $line) {
                if ($y - $size * 1.4 < self::FOOT) {
                    $pages[] = '';
                    $y = self::TOP;
                }
                $y -= $size * 1.4;
                $pages[count($pages) - 1] .= PdfFile::text($font, $size, self::LEFT, $y, $line);
            }
            $y -= $b['gap'] ?? 0;
        }
        $name = BuiltInDeckPdf::latin($title);

        return $name === null ? null : PdfFile::make($name, array_map(
            fn ($p, $i) => $p.PdfFile::text('F1', 9, 285, 40, ($i + 1).' / '.count($pages)), $pages, array_keys($pages)));
    }
}
