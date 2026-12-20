<?php

namespace App\Services\Media\Decks;

/**
 * Lane media (W-0646). Writes one pitch deck as a PDF file: one landscape page for each slide, in
 * the order of the deck.
 *
 * The node binds the built-in writer (BuiltInDeckPdf), which needs no outside program. Another
 * writer (a page renderer on the box, for example) takes its place behind this interface.
 */
interface DeckPdfWriter
{
    /**
     * The bytes of the PDF file, or null when this writer cannot write a letter of the deck.
     *
     * @param  array<string, mixed>  $deck  the deck as Decks::view() gives it
     * @param  array<string, string>  $pictures  slide id => the full path of its picture file
     */
    public function write(array $deck, array $pictures = []): ?string;
}
