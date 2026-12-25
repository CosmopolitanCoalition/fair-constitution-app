<?php

namespace App\Services\Signing\Paper;

/**
 * Row W-1115: writes the lines of a paper as a PDF. Papers::blocks makes the lines, so every writer writes the
 * same text, letter for letter.
 */
interface PaperWriter
{
    /**
     * The bytes of the PDF, or null when this writer is not on this box or cannot write a letter of the paper.
     *
     * @param  list<array{style: string, text?: string, gap?: int}>  $blocks  style: title, heading, fact, body, mark or page (a new page)
     */
    public function write(string $title, array $blocks): ?string;
}
