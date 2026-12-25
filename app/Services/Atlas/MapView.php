<?php

namespace App\Services\Atlas;

use Illuminate\Database\Query\Builder;

/**
 * W-1116: the part of the world a map shows. A read takes only the entries whose shape touches it.
 * An entry with no known edges has no shape to draw. It counts as in view, so the list still names it.
 */
final class MapView
{
    private function __construct(
        public readonly float $south,
        public readonly float $west,
        public readonly float $north,
        public readonly float $east,
        public readonly bool $allRound,
    ) {}

    /** The view of four edges, or null when they name no view. A map that was dragged around the world gives edges past 180. */
    public static function of(mixed $south, mixed $west, mixed $north, mixed $east): ?self
    {
        foreach ([$south, $west, $north, $east] as $v) {
            if (! is_numeric($v) || ! is_finite((float) $v)) {
                return null;
            }
        }
        $south = max(-90.0, min(90.0, (float) $south));
        $north = max(-90.0, min(90.0, (float) $north));
        if ($south > $north || (float) $east < (float) $west) {
            return null;
        }

        return new self($south, self::wrap((float) $west), $north, self::wrap((float) $east), (float) $east - (float) $west >= 360.0);
    }

    /** Keeps the rows whose edges (south, west, north, east) touch this view. */
    public function narrow(Builder $q): void
    {
        $q->where(fn (Builder $w) => $w->whereNull('south')->orWhere(function (Builder $in) {
            $in->where('south', '<=', $this->north)->where('north', '>=', $this->south);
            if ($this->allRound) {
                return;
            }
            if ($this->west <= $this->east) {
                $in->where('west', '<=', $this->east)->where('east', '>=', $this->west);
            } else {
                // The view crosses the date line: two strips.
                $in->where(fn (Builder $strip) => $strip->where('east', '>=', $this->west)->orWhere('west', '<=', $this->east));
            }
        }));
    }

    /**
     * The same question for one shape that is not in a table. A shape with no known edges is in view.
     *
     * @param  array{south: float, west: float, north: float, east: float}|null  $edges
     */
    public function touches(?array $edges): bool
    {
        if ($edges === null) {
            return true;
        }
        if ($edges['south'] > $this->north || $edges['north'] < $this->south) {
            return false;
        }

        return $this->allRound || ($this->west <= $this->east
            ? $edges['west'] <= $this->east && $edges['east'] >= $this->west
            : $edges['east'] >= $this->west || $edges['west'] <= $this->east);
    }

    private static function wrap(float $lng): float
    {
        $lng = fmod($lng + 180.0, 360.0);

        return ($lng < 0 ? $lng + 360.0 : $lng) - 180.0;
    }
}
