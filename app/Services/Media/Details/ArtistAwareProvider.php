<?php

namespace App\Services\Media\Details;

/**
 * Lane media (W-0727): a catalogue that finds an album better when it also gets the artist.
 * The details run calls this search for an album when the catalogue has it.
 */
interface ArtistAwareProvider
{
    /**
     * Search by a name, a year and the artist of an album.
     *
     * @return array{status: string, retry_after: ?int, results: list<array{ref: string, title: string, year: ?int, summary: ?string}>}
     */
    public function searchWithArtist(string $userId, string $kind, string $title, ?int $year, ?string $artist): array;
}
