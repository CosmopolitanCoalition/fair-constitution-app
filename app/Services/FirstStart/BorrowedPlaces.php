<?php

namespace App\Services\FirstStart;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use App\Services\Node\MapSources;
use App\Services\Node\RemoteRead;
use App\Services\ResidencyService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A small box holds no map data. Its places come from a box it is linked to (order of 2026-12-30: a light box is a
 * full and independent node, and it gets the map from the other boxes).
 *
 *   asking     search() finds a typed name, point() the smallest place that holds a point, place() one place by id.
 *              The question goes to each trusted box in turn, signed, until one answers. The answer is signed too
 *              (RemoteRead). A point goes in the body of the request and is kept on neither box.
 *   keeping    A chosen place is kept here with every place above it, up to the planet: about seven small rows with
 *              the same ids as on every other box, and no borders. Then this box works with them when the other one
 *              is off. SOURCE marks these rows, so they never count as the map data of this box (MapSources::loaded),
 *              and the load of a full map replaces them (scripts/baseline/load_baseline.sh).
 *   answering  serve() answers another trusted box when this one holds the map data.
 */
class BorrowedPlaces
{
    public const PATH = '/api/federation/places';

    public const WHAT = 'places';

    /** jurisdictions.source of a row that came from a linked box. */
    public const SOURCE = 'linked_box';

    /** The most boxes one question goes to, and the seconds each one has. */
    private const BOXES = 4;

    private const SECONDS = 4;

    private const TEXTS = ['name' => 255, 'slug' => 255, 'iso_code' => 255, 'timezone' => 255];

    private const NUMBERS = ['population', 'population_year'];

    public function __construct(
        private readonly FederationClient $client,
        private readonly RemoteRead $remote,
        private readonly MapSources $map,
        private readonly ResidencyService $residency,
    ) {}

    /** @return list<array{id: string, name: string, adm_level: int, level: string, within: ?string}> */
    public function search(string $typed): array
    {
        return $this->ask(['q' => mb_substr($typed, 0, 200)])['matches'] ?? [];
    }

    /** The id of the smallest place that holds the point, kept here now, or null. */
    public function point(float $lat, float $lng): ?string
    {
        return $this->keep($this->ask(['lat' => $lat, 'lng' => $lng])['chain'] ?? []);
    }

    /** The place of this id, kept here now, or null. */
    public function place(string $id): ?string
    {
        return Str::isUuid($id) ? $this->keep($this->ask(['id' => strtolower($id)])['chain'] ?? []) : null;
    }

    /** @return array{matches: list<array<string, mixed>>, chain: list<array<string, mixed>>}|null */
    private function ask(array $question): ?array
    {
        if ($this->map->loaded()) {
            return null;
        }
        $peers = rescue(fn () => FederationPeer::query()->whereNotNull('url')->whereNotNull('public_key')->orderBy('created_at')->limit(50)->get()
            ->filter(fn ($p) => $p->isTrusted() && trim((string) $p->url) !== '')->take(self::BOXES), collect(), false);
        foreach ($peers as $peer) {
            $nonce = Str::random(32);
            try {
                $answer = $this->client->post((string) $peer->url, self::PATH, $question + ['nonce' => $nonce], self::SECONDS);
                if (! $answer->successful()) {
                    continue;
                }
                $data = $this->remote->open($answer->json(), (string) $peer->server_id, (string) $peer->public_key, self::WHAT, null, $nonce)['data'];
            } catch (\Throwable) {
                continue;
            }
            if ($data !== null && ($data['matches'] !== [] || $data['chain'] !== [])) {
                return $data;
            }
        }

        return null;
    }

    /** Keeps a chain, the planet first. Answers the id of its last and smallest place. */
    private function keep(array $chain): ?string
    {
        if ($chain === []) {
            return null;
        }
        $now = Carbon::now();
        DB::transaction(function () use ($chain, $now) {
            foreach ($chain as $row) {
                DB::table('jurisdictions')->insertOrIgnore(array_merge($row, ['source' => self::SOURCE, 'created_at' => $now, 'updated_at' => $now]));
            }
        });
        $last = (string) end($chain)['id'];

        return DB::table('jurisdictions')->where('id', $last)->whereNull('deleted_at')->exists() ? $last : null;
    }

    /**
     * The answer of this box, or null when it does not hold the map data.
     *
     * @return array{matches: list<array<string, mixed>>, chain: list<array<string, mixed>>}|null
     */
    public function serve(array $question): ?array
    {
        if (! $this->map->loaded()) {
            return null;
        }
        if (isset($question['q'])) {
            return ['matches' => app(PlaceChain::class)->byName((string) $question['q']), 'chain' => []];
        }
        $id = $question['id'] ?? $this->residency->locateJurisdiction((float) $question['lat'], (float) $question['lng'])?->id;
        $ids = $id === null ? [] : array_map(fn ($r) => (string) $r->id, $this->residency->ancestorChain((string) $id));
        $rows = DB::table('jurisdictions')->whereIn('id', $ids)->whereNull('deleted_at')
            ->get(array_merge(['id', 'adm_level', 'parent_id'], array_keys(self::TEXTS), self::NUMBERS))->keyBy(fn ($r) => (string) $r->id);

        return ['matches' => [], 'chain' => array_values(array_filter(array_map(fn ($i) => isset($rows[$i]) ? (array) $rows[$i] : null, $ids)))];
    }

    /**
     * Keeps the known fields of an answer. A chain must hang together: the planet first, and each place right
     * under the one before it. Any other chain is dropped whole.
     *
     * @return array{matches: list<array<string, mixed>>, chain: list<array<string, mixed>>}
     */
    public static function clean(array $data): array
    {
        $text = fn ($v, int $max) => is_string($v) && trim(strip_tags($v)) !== '' ? mb_substr(trim(strip_tags($v)), 0, $max) : null;
        $level = fn ($v) => is_int($v) && $v >= 0 && $v <= 20 ? $v : null;
        $list = fn ($v, int $most) => array_slice(array_values(array_filter(is_array($v) ? $v : [], fn ($r) => is_array($r) && is_string($r['id'] ?? null) && Str::isUuid($r['id'])
            && $text($r['name'] ?? null, 255) !== null && $level($r['adm_level'] ?? null) !== null)), 0, $most);

        $matches = array_map(fn ($r) => ['id' => strtolower($r['id']), 'name' => $text($r['name'], 255), 'adm_level' => $r['adm_level'],
            'level' => PlaceChain::level($r['adm_level']), 'within' => $text($r['within'] ?? null, 255)], $list($data['matches'] ?? null, PlaceChain::MATCHES));

        $chain = [];
        $above = null;
        $given = is_array($data['chain'] ?? null) ? $data['chain'] : [];
        foreach ($list($given, 20) as $r) {
            $row = ['id' => strtolower($r['id']), 'adm_level' => $r['adm_level'], 'parent_id' => is_string($r['parent_id'] ?? null) ? strtolower($r['parent_id']) : null];
            foreach (self::TEXTS as $k => $max) {
                $row[$k] = $text($r[$k] ?? null, $max);
            }
            foreach (self::NUMBERS as $k) {
                $row[$k] = is_int($r[$k] ?? null) && $r[$k] >= 0 ? $r[$k] : null;
            }
            $row['timezone'] ??= 'UTC';
            if ($row['slug'] === null || $row['parent_id'] !== $above) {
                return ['matches' => $matches, 'chain' => []];
            }
            $above = $row['id'];
            $chain[] = $row;
        }

        return ['matches' => $matches, 'chain' => count($chain) === count($given) ? $chain : []];
    }
}
