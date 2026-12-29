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
 * The map background: the local file, the web, or both. A node whose operator chose nothing
 * uses both (his order of 2026-12-29): the local file when it is present, else the public map
 * file on the internet, which the browser reads in parts (config cga.maps.stream_url). The
 * operator can enter another address: a link to a .pmtiles file, or a web tile service.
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

    /** The choice of a node whose operator chose nothing. */
    public const DEFAULT_MODE = 'both';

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
     * web_url is the address of a web tile service (pictures, with {z}, {x}, {y}). stream_url is
     * a link to a .pmtiles file that the browser reads in parts. At most one of the two is set:
     * the address the operator typed, else the public map file of this node's settings. address
     * is what the operator typed, for the settings form; null when the public map file is used.
     *
     * @return array{mode: string, web_url: string|null, stream_url: string|null, address: string|null, attribution: string|null, web_origin: string|null}
     */
    public function basemap(): array
    {
        $row = $this->row();
        $mode = in_array($row?->basemap_mode, self::MODES, true) ? (string) $row->basemap_mode : self::DEFAULT_MODE;
        $url = is_string($row?->basemap_url) && $row->basemap_url !== '' ? (string) $row->basemap_url : null;

        $tiles = null;
        $stream = null;
        if ($mode !== 'local') {
            if ($url !== null && self::isFileLink($url)) {
                $stream = $url;
            } elseif ($url !== null) {
                $tiles = $url;
            } else {
                $stream = self::defaultStream();
            }
            if ($tiles === null && $stream === null) {
                // No address at all (the node turned the internet file off): only the local file is left.
                $mode = 'local';
            }
        }

        return [
            'mode' => $mode,
            'web_url' => $tiles,
            'stream_url' => $stream,
            'address' => $mode === 'local' ? null : $url,
            'attribution' => $mode === 'local' ? null : ($row?->basemap_attribution ?: null),
            'web_origin' => self::origin($tiles ?? $stream),
        ];
    }

    /** The public map file of this node, or null when the node turned it off or the value is not usable. */
    public static function defaultStream(): ?string
    {
        $url = config('cga.maps.stream_url');
        $url = is_string($url) ? trim($url) : '';

        return $url !== '' && self::isFileLink($url) && self::checkUrl($url) === null ? $url : null;
    }

    /** True for a link to one map file (.pmtiles), false for the address of a tile service. */
    public static function isFileLink(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');

        return ! str_contains($url, '{') && str_ends_with(strtolower($path), '.pmtiles');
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
     * Save the map background choice. With the web or both, the address may be empty (the public
     * map file is then used), a link to a .pmtiles file, or the address of a tile service with the
     * {z}, {x} and {y} places. An address must be https and must name a host. The attribution
     * text is required with a tile service, because a tile service asks for its credit to be shown.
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
        if ($url === null || $url === '') {
            if (self::defaultStream() === null) {
                return __('Enter the address of the tile service.');
            }
            $this->write(['basemap_mode' => $mode, 'basemap_url' => null, 'basemap_attribution' => null, 'updated_by' => $actorId]);

            return null;
        }
        $problem = self::checkUrl($url);
        if ($problem !== null) {
            return $problem;
        }
        if (mb_strlen((string) $attribution) > 300) {
            return __('The credit text is too long. Keep it under 300 characters.');
        }
        if (! self::isFileLink($url) && ($attribution === null || $attribution === '')) {
            return __('Enter the credit text the tile service asks you to show.');
        }
        $this->write(['basemap_mode' => $mode, 'basemap_url' => $url, 'basemap_attribution' => ($attribution === '' ? null : $attribution), 'updated_by' => $actorId]);

        return null;
    }

    /** Null when the address is a usable https tile address or a link to a .pmtiles file, else one plain sentence. */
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
        if (! self::isFileLink($url)) {
            foreach (['{z}', '{x}', '{y}'] as $place) {
                if (! str_contains($url, $place)) {
                    return __('The address must hold {z}, {x} and {y}, the places of a map tile.');
                }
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
