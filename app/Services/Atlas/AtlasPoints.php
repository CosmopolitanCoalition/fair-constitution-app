<?php

namespace App\Services\Atlas;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Node\ReachDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane atlas-boot (W-0693) - organization and node points on the Atlas, each an opt-in of its owner.
 *
 * An organization shows when the person who acts for it (its agent, AssetOwners) chooses to show
 * its place. The point is the centre of the organization's place, snapped to the Atlas grid.
 *
 * This node shows when its operator chooses to list it. The point is the centre of a place the
 * operator names, snapped to the grid. A listed node puts
 * that point in its signed 'where to reach me' document (ReachDocument), so a linked node that
 * reads the document shows it too. A linked node shows only when it listed itself.
 *
 * Methods that change something return null when they succeed, or one plain sentence.
 */
class AtlasPoints
{
    public const TABLE = 'atlas_listed_points';

    /** The subject id of this node's own listing. */
    public const SELF = 'self';

    public const MAX_ORGS = 200;

    public const MAX_NODES = 200;

    public function __construct(
        private readonly AtlasSettings $settings,
        private readonly ResidencePoint $residence,
    ) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    public function listOrganization(User $by, string $orgId): ?string
    {
        if (! $this->ready()) {
            return __('The map is not ready on this node yet.');
        }
        if (! app(AssetOwners::class)->manages($by, 'organization', $orgId)) {
            return __('Only the person who acts for the organization can show it on the map.');
        }
        $org = DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->first(['id', 'name', 'jurisdiction_id']);
        if ($org === null) {
            return __('That organization was not found.');
        }
        $point = $this->residence->forPlace((string) $org->jurisdiction_id);
        if ($point === null) {
            return __('The place of this organization has no point on the map yet.');
        }
        $this->put('organization', $orgId, (string) $org->name, $point, (string) $by->id);

        return null;
    }

    public function unlistOrganization(User $by, string $orgId): ?string
    {
        if (! app(AssetOwners::class)->manages($by, 'organization', $orgId)) {
            return __('Only the person who acts for the organization can change this.');
        }
        $this->remove('organization', $orgId);

        return null;
    }

    /**
     * List this node at a place the operator names. The home place of the operator is never taken
     * on its own: a box at home would show where the operator lives (W-1116).
     */
    public function listNode(User $by, ?string $placeId = null): ?string
    {
        if (! $this->ready()) {
            return __('The map is not ready on this node yet.');
        }
        if (! ($by->is_operator ?? false)) {
            return __('Only the operator of this node can list it on the map.');
        }
        if ($placeId === null || $placeId === '') {
            return __('Choose a place for this node first. Your home place is never used on its own.');
        }
        $point = $this->residence->forPlace($placeId);
        if ($point === null) {
            return __('Choose a place for this node first. That place has no point on the map yet.');
        }
        $label = app(ReachDocument::class)->treeName();
        if ($label === null) {
            try {
                $label = DB::table('instance_settings')->whereNull('deleted_at')->value('instance_name');
            } catch (\Throwable) {
                $label = null;
            }
        }
        $this->put('node', self::SELF, $label === null ? null : (string) $label, $point, (string) $by->id);
        app(ReachDocument::class)->forgetEnvelope();

        return null;
    }

    public function unlistNode(User $by): ?string
    {
        if (! ($by->is_operator ?? false)) {
            return __('Only the operator of this node can change this.');
        }
        $this->remove('node', self::SELF);
        app(ReachDocument::class)->forgetEnvelope();

        return null;
    }

    /** Takes a point away. The caller has checked who may do it (MapChoices). */
    public function drop(string $kind, string $subjectId): void
    {
        $this->remove($kind, $subjectId);
        if ($kind === 'node') {
            app(ReachDocument::class)->forgetEnvelope();
        }
    }

    public function isListed(string $kind, string $subjectId): bool
    {
        return $this->ready() && DB::table(self::TABLE)->where('kind', $kind)->where('subject_id', $subjectId)->exists();
    }

    /**
     * The point this node lists in its signed document, or null when it is not listed.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function ownNodePoint(): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $row = DB::table(self::TABLE)->where('kind', 'node')->where('subject_id', self::SELF)->first(['lat', 'lng']);

        return $row === null ? null : ['lat' => (float) $row->lat, 'lng' => (float) $row->lng];
    }

    /**
     * The organization points, capped.
     *
     * @return list<array{name: string, lat: float, lng: float}>
     */
    public function organizations(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return DB::table(self::TABLE)->where('kind', 'organization')->orderBy('label')->limit(self::MAX_ORGS)
            ->get(['label', 'lat', 'lng'])
            ->map(fn ($r) => ['name' => (string) ($r->label ?? ''), 'lat' => (float) $r->lat, 'lng' => (float) $r->lng])
            ->values()->all();
    }

    /**
     * This node when listed, then the linked nodes whose checked documents carry a point.
     *
     * @return list<array{name: string, status: string, lat: float, lng: float, self: bool}>
     */
    public function nodes(): array
    {
        $out = [];
        $own = $this->ownNodePoint();
        if ($own !== null) {
            $label = DB::table(self::TABLE)->where('kind', 'node')->where('subject_id', self::SELF)->value('label');
            $out[] = ['name' => (string) ($label ?? ''), 'status' => 'trust_established', 'lat' => $own['lat'], 'lng' => $own['lng'], 'self' => true];
        }
        try {
            $peers = Schema::hasTable('federation_peers')
                ? FederationPeer::query()->where('status', '!=', 'departed')->orderBy('created_at')->limit(self::MAX_NODES)->get()
                : collect();
        } catch (\Throwable) {
            $peers = collect();
        }
        foreach ($peers as $peer) {
            $reach = (array) (((array) ($peer->metadata ?? []))['reach'] ?? []);
            $point = self::cleanPoint($reach['map_point'] ?? null);
            if ($point === null) {
                continue;
            }
            $out[] = [
                'name' => (string) ($reach['name'] ?? $peer->name ?? ''),
                'status' => (string) ($peer->status ?? ''),
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'self' => false,
            ];
        }

        return $out;
    }

    /**
     * A point read from another node's document: two numbers in range, or null.
     *
     * @return array{lat: float, lng: float}|null
     */
    public static function cleanPoint(mixed $p): ?array
    {
        if (! is_array($p) || ! is_numeric($p['lat'] ?? null) || ! is_numeric($p['lng'] ?? null)) {
            return null;
        }
        $lat = (float) $p['lat'];
        $lng = (float) $p['lng'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }

        return ['lat' => round($lat, 4), 'lng' => round($lng, 4)];
    }

    /** @param array{0: float, 1: float} $point */
    private function put(string $kind, string $subjectId, ?string $label, array $point, string $by): void
    {
        $cell = AtlasPeople::cell($point[0], $point[1], $this->settings->gridDegrees());
        $now = now();
        $values = ['label' => $label === null ? null : mb_substr($label, 0, 255), 'lat' => $cell['lat'], 'lng' => $cell['lng'], 'listed_by' => $by, 'updated_at' => $now];
        $exists = DB::table(self::TABLE)->where('kind', $kind)->where('subject_id', $subjectId)->exists();
        if ($exists) {
            DB::table(self::TABLE)->where('kind', $kind)->where('subject_id', $subjectId)->update($values);
        } else {
            DB::table(self::TABLE)->insert(array_merge($values, ['id' => (string) Str::uuid(), 'kind' => $kind, 'subject_id' => $subjectId, 'created_at' => $now]));
        }
    }

    private function remove(string $kind, string $subjectId): void
    {
        if ($this->ready()) {
            DB::table(self::TABLE)->where('kind', $kind)->where('subject_id', $subjectId)->delete();
        }
    }
}
