<?php

namespace App\Services\Sites;

/**
 * W-1107: where the search figures of a site come from. One small interface, so a test gives a
 * made-up service and the real one (GoogleSearchFigures) stays behind it.
 */
interface SearchFigureSource
{
    /**
     * The figures of the first of the host names the search service knows, for the days given.
     *
     * @param  list<string>  $hosts  the verified host names of the site
     * @return array{ok: bool, message: string, property?: string, clicks?: int, views?: int, queries?: list<array{query: string, clicks: int, views: int}>}
     */
    public function figures(string $userId, string $provider, array $hosts, string $fromDay, string $toDay): array;
}
