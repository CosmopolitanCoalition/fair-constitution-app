<?php

namespace App\Services\Atlas;

/**
 * W-1116: the people, organizations and nodes one reader sees on the map: the entries of this box and
 * those its linked boxes gave it, in the part of the world the reader looks at.
 *
 * Each entry passed the rules of its owner before it is counted here. `more` is said about the
 * entries this reader may see and about nothing else, so the answer never hints at a hidden one.
 */
class MapLayer
{
    /** The most entries of one answer. */
    public const LIMIT = 300;

    private const ORDER = ['node' => 0, 'organization' => 1, 'person' => 2];

    public function __construct(
        private readonly MapChoices $choices,
        private readonly MapExchange $exchange,
    ) {}

    /** @return array{entries: list<array<string, mixed>>, more: bool} */
    public function read(MapViewer $viewer, ?MapView $view = null, int $limit = self::LIMIT): array
    {
        $all = array_merge($this->choices->layer($viewer, MapChoices::MAX_ENTRIES, $view), $this->exchange->layer($viewer, MapChoices::MAX_ENTRIES, $view));
        // Nodes first, then organizations, then people. The newest choice first in each: the sort keeps the order.
        usort($all, fn ($a, $b) => self::ORDER[$a['type']] <=> self::ORDER[$b['type']]);

        return ['entries' => array_slice($all, 0, $limit), 'more' => count($all) > $limit];
    }
}
