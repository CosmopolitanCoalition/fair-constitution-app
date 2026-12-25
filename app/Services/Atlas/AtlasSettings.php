<?php

namespace App\Services\Atlas;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane atlas-boot (W-0693, W-0718) - the Atlas settings of this node, kept in one row.
 *
 * The people layer: the size of the coarse grid in degrees, and the smallest number of people a
 * shown cell may hold (the k-anonymity floor). A smaller cell merges into the next coarser one.
 *
 * The map background: the local file, a web tile service whose address the node operator
 * enters, or both. With both, the web service shows until the local file is present. No tile
 * service address ships as a default: the web choice needs an address the operator typed.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class AtlasSettings
{
    public const TABLE = 'atlas_settings';

    /** The grid size, in degrees, when the operator set none. About 55 km at the equator. */
    public const DEFAULT_GRID = 0.5;

    /** The smallest count a shown cell holds, when the operator set none. */
    public const DEFAULT_K_FLOOR = 3;

    /** The finest and the coarsest grid an operator may choose, in degrees. */
    public const MIN_GRID = 0.1;

    public const MAX_GRID = 10.0;

    /** The smallest group an operator may choose. A smaller one would show single people (W-1116). */
    public const MIN_K_FLOOR = 3;

    public const MAX_K_FLOOR = 1000;

    public const MODES = ['local', 'web', 'both'];

    private ?object $row = null;

    private bool $read = false;

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    public function gridDegrees(): float
    {
        $v = $this->row()?->grid_degrees;
        $g = $v === null ? self::DEFAULT_GRID : (float) $v;

        return min(self::MAX_GRID, max(self::MIN_GRID, $g));
    }

    public function kFloor(): int
    {
        $v = $this->row()?->k_floor;

        return $v === null ? self::DEFAULT_K_FLOOR : max(self::MIN_K_FLOOR, (int) $v);
    }

    /**
     * The map background choice as the browser reads it.
     *
     * @return array{mode: string, web_url: string|null, attribution: string|null, web_origin: string|null}
     */
    public function basemap(): array
    {
        $row = $this->row();
        $mode = in_array($row?->basemap_mode, self::MODES, true) ? (string) $row->basemap_mode : 'local';
        $url = is_string($row?->basemap_url) && $row->basemap_url !== '' ? (string) $row->basemap_url : null;
        if ($url === null && $mode !== 'local') {
            // A web choice without an address cannot show a web background. It reads as local.
            $mode = 'local';
        }

        return [
            'mode' => $mode,
            'web_url' => $mode === 'local' ? null : $url,
            'attribution' => $mode === 'local' ? null : ($row?->basemap_attribution ?: null),
            'web_origin' => $mode === 'local' ? null : self::origin($url),
        ];
    }

    /**
     * The sources a page security policy names for map images. Only the host of the chosen web
     * service is named, and only while the web service is chosen.
     *
     * @return list<string>
     */
    public function cspImgSources(): array
    {
        $origin = $this->basemap()['web_origin'];

        return $origin === null ? [] : [$origin];
    }

    /**
     * Save the people-layer settings. A null value clears the setting back to its default.
     */
    public function saveLayer(string $actorId, ?float $grid, ?int $floor): ?string
    {
        if (! $this->ready()) {
            return __('This node is not ready for these settings yet.');
        }
        if ($grid !== null && ($grid < self::MIN_GRID || $grid > self::MAX_GRID)) {
            return trans_choice('{1} Choose a grid between :min_grid and :max_grid degree.|[2,*] Choose a grid between :min_grid and :max_grid degrees.', self::MAX_GRID, ['min_grid' => self::MIN_GRID, 'max_grid' => self::MAX_GRID]);
        }
        if ($floor !== null && ($floor < self::MIN_K_FLOOR || $floor > self::MAX_K_FLOOR)) {
            return __('Choose a smallest group between :min_k_floor and :max_k_floor people.', ['min_k_floor' => self::MIN_K_FLOOR, 'max_k_floor' => self::MAX_K_FLOOR]);
        }
        $this->write(['grid_degrees' => $grid, 'k_floor' => $floor, 'updated_by' => $actorId]);

        return null;
    }

    /**
     * Save the map background choice. The web address must be https, must name a host, and must
     * hold the {z}, {x} and {y} places of a tile address. The attribution text is required with a
     * web service, because a tile service asks for its credit to be shown.
     */
    public function saveBasemap(string $actorId, string $mode, ?string $url, ?string $attribution): ?string
    {
        if (! $this->ready()) {
            return __('This node is not ready for these settings yet.');
        }
        if (! in_array($mode, self::MODES, true)) {
            return __('Choose the local file, a web service, or both.');
        }
        $url = $url === null ? null : trim($url);
        $attribution = $attribution === null ? null : trim(strip_tags($attribution));
        if ($mode === 'local') {
            $this->write(['basemap_mode' => 'local', 'updated_by' => $actorId]);

            return null;
        }
        $problem = self::checkUrl($url);
        if ($problem !== null) {
            return $problem;
        }
        if ($attribution === null || $attribution === '') {
            return __('Enter the credit text the tile service asks you to show.');
        }
        if (mb_strlen($attribution) > 300) {
            return __('The credit text is too long. Keep it under 300 characters.');
        }
        $this->write(['basemap_mode' => $mode, 'basemap_url' => $url, 'basemap_attribution' => $attribution, 'updated_by' => $actorId]);

        return null;
    }

    /** Null when the address is a usable https tile address, else one plain sentence. */
    public static function checkUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return __('Enter the address of the tile service.');
        }
        if (strlen($url) > 500) {
            return __('The address is too long.');
        }
        $parts = parse_url(str_replace(['{z}', '{x}', '{y}', '{s}', '{r}'], ['0', '0', '0', 'a', ''], $url));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return __('The address must start with https://');
        }
        $host = (string) ($parts['host'] ?? '');
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return __('The address must name a host, with no user name or password in it.');
        }
        foreach (['{z}', '{x}', '{y}'] as $place) {
            if (! str_contains($url, $place)) {
                return __('The address must hold {z}, {x} and {y}, the places of a map tile.');
            }
        }
        if (preg_match('/\s|["\'<>]/', $url) === 1) {
            return __('The address holds a character that is not allowed.');
        }

        return null;
    }

    /** The scheme and host of an address, for example https://tiles.example.test. */
    public static function origin(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $parts = parse_url(str_replace(['{z}', '{x}', '{y}', '{s}', '{r}'], ['0', '0', '0', 'sub-x', ''], $url));
        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        // A {s} place in the host stands for the service's own sub-hosts, so the policy names them with a star.
        $host = str_replace('sub-x', '*', $host);

        return 'https://'.$host.(isset($parts['port']) ? ':'.(int) $parts['port'] : '');
    }

    /** @param array<string, mixed> $values */
    private function write(array $values): void
    {
        $now = now();
        $id = DB::table(self::TABLE)->orderBy('created_at')->value('id');
        if ($id === null) {
            DB::table(self::TABLE)->insert(array_merge(['id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now], $values));
        } else {
            DB::table(self::TABLE)->where('id', $id)->update(array_merge($values, ['updated_at' => $now]));
        }
        $this->read = false;
        $this->row = null;
    }

    private function row(): ?object
    {
        if (! $this->read) {
            $this->read = true;
            try {
                $this->row = $this->ready() ? DB::table(self::TABLE)->orderBy('created_at')->first() : null;
            } catch (\Throwable) {
                $this->row = null;
            }
        }

        return $this->row;
    }
}
