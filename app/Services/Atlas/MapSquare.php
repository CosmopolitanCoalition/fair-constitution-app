<?php

namespace App\Services\Atlas;

/**
 * W-1116: a square of the fixed world grid. A square is three whole numbers: its size in kilometres,
 * its row counted from the south pole and its column counted from the date line. The corners follow
 * from the three numbers, so a kept square never holds the point that was tapped.
 *
 * Every square is at least as wide and as high as its size. The columns of a row are measured at the
 * edge of the row nearest to a pole, where they are narrowest.
 *
 * resources/js/lib/mapSquare.js holds the same sum for the page: the page turns a tap into the
 * smallest square before anything is sent. tests/js/mapSquare.test.mjs holds the two together.
 */
final class MapSquare
{
    /** The smallest and the largest size, in kilometres. A size is the smallest one doubled some times. */
    public const MIN_KM = 2;

    public const MAX_KM = 256;

    /** The shortest degree of latitude, rounded down, so a square is never smaller than its size. */
    public const KM_PER_DEGREE = 110.5;

    public function __construct(
        public readonly int $km,
        public readonly int $row,
        public readonly int $col,
    ) {}

    /** The square of this size that holds a point. */
    public static function at(float $lat, float $lng, int $km): self
    {
        $step = $km / self::KM_PER_DEGREE;
        $lat = max(-90.0, min(90.0, $lat));
        $lng = fmod($lng + 180.0, 360.0);
        if ($lng < 0) {
            $lng += 360.0;
        }
        $row = min(self::rows($km) - 1, (int) floor(($lat + 90.0) / $step));
        $cols = self::columns($km, $row);

        return new self($km, $row, min($cols - 1, (int) floor($lng / (360.0 / $cols))));
    }

    /** The square three numbers name, or null when the grid has no such square. */
    public static function of(mixed $km, mixed $row, mixed $col): ?self
    {
        if (! is_numeric($km) || ! is_numeric($row) || ! is_numeric($col) || ! in_array((int) $km, self::sizes(), true)) {
            return null;
        }
        if ((int) $row < 0 || (int) $row >= self::rows((int) $km) || (int) $col < 0 || (int) $col >= self::columns((int) $km, (int) $row)) {
            return null;
        }

        return new self((int) $km, (int) $row, (int) $col);
    }

    /** @return list<int> */
    public static function sizes(): array
    {
        $out = [];
        for ($km = self::MIN_KM; $km <= self::MAX_KM; $km *= 2) {
            $out[] = $km;
        }

        return $out;
    }

    /** The square of a larger size that holds the middle of this one. */
    public function widened(int $km): self
    {
        if ($km <= $this->km) {
            return $this;
        }
        $b = $this->bounds();

        return self::at(($b['south'] + $b['north']) / 2, ($b['west'] + $b['east']) / 2, $km);
    }

    /** @return array{south: float, west: float, north: float, east: float} */
    public function bounds(): array
    {
        $step = $this->km / self::KM_PER_DEGREE;
        $width = 360.0 / self::columns($this->km, $this->row);

        return [
            'south' => round(-90.0 + $this->row * $step, 6),
            'west' => round(-180.0 + $this->col * $width, 6),
            'north' => round(min(90.0, -90.0 + ($this->row + 1) * $step), 6),
            'east' => round(-180.0 + ($this->col + 1) * $width, 6),
        ];
    }

    /** @return array{km: int, row: int, col: int, bounds: array{south: float, west: float, north: float, east: float}} */
    public function shape(): array
    {
        return ['km' => $this->km, 'row' => $this->row, 'col' => $this->col, 'bounds' => $this->bounds()];
    }

    private static function rows(int $km): int
    {
        return (int) ceil(180.0 * self::KM_PER_DEGREE / $km);
    }

    private static function columns(int $km, int $row): int
    {
        $step = $km / self::KM_PER_DEGREE;
        $edge = min(90.0, max(abs(-90.0 + $row * $step), abs(-90.0 + ($row + 1) * $step)));

        return max(1, (int) floor(360.0 * cos(deg2rad($edge)) / $step));
    }
}
