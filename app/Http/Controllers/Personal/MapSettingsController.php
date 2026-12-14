<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Atlas\AtlasPeople;
use App\Services\Atlas\AtlasPoints;
use App\Services\Atlas\AtlasSettings;
use App\Services\Credentials\AssetOwners;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Lane atlas-boot (W-0693, W-0718) - the Map settings page and its writes.
 *
 * A person puts themselves on the Atlas and takes themselves off. The person who acts for an
 * organization shows its place, or stops. The node operator lists this node, chooses the map
 * background and sets the grid and the smallest group of the people layer. Anyone signed in
 * reads the page. A role gates the writes, never the page.
 *
 * The map background choice is also read without signing in (background()), because every map
 * on this node needs it, the public ones too.
 */
class MapSettingsController extends Controller
{
    public function __construct(
        private readonly AtlasSettings $settings,
        private readonly AtlasPeople $people,
        private readonly AtlasPoints $points,
    ) {}

    public function page(Request $r)
    {
        return Inertia::render('Personal/MapSettings', $this->state($r));
    }

    public function data(Request $r): JsonResponse
    {
        return response()->json($this->state($r));
    }

    /** The map background choice, for every map page. Public: it names no person. */
    public function background(): JsonResponse
    {
        return response()->json($this->settings->basemap());
    }

    /**
     * Put the person on the map (on = true) or take them off (on = false). The Atlas page posts
     * here with Inertia and gets the page back. A JSON client gets the state.
     */
    public function presence(Request $r)
    {
        $d = $r->validate(['on' => 'required|boolean']);
        $uid = (string) $r->user()->id;
        $problem = $d['on'] ? $this->people->optIn($uid) : $this->people->optOut($uid);

        return $this->answer($r, $problem);
    }

    public function saveBackground(Request $r)
    {
        $d = $r->validate([
            'mode' => 'required|string|in:'.implode(',', AtlasSettings::MODES),
            'url' => 'nullable|string|max:500',
            'attribution' => 'nullable|string|max:300',
        ]);
        if (! ($r->user()->is_operator ?? false)) {
            return response()->json(['message' => __('Only the operator of this node changes the map background.')], 403);
        }
        $problem = $this->settings->saveBasemap((string) $r->user()->id, (string) $d['mode'], $d['url'] ?? null, $d['attribution'] ?? null);

        return $this->answer($r, $problem);
    }

    public function saveLayer(Request $r)
    {
        $d = $r->validate([
            'grid_degrees' => 'nullable|numeric',
            'k_floor' => 'nullable|integer',
        ]);
        if (! ($r->user()->is_operator ?? false)) {
            return response()->json(['message' => __('Only the operator of this node changes these settings.')], 403);
        }
        $grid = ($d['grid_degrees'] ?? null) === null ? null : (float) $d['grid_degrees'];
        $floor = ($d['k_floor'] ?? null) === null ? null : (int) $d['k_floor'];

        return $this->answer($r, $this->settings->saveLayer((string) $r->user()->id, $grid, $floor));
    }

    public function organization(Request $r, string $org)
    {
        $d = $r->validate(['on' => 'required|boolean']);
        $problem = $d['on'] ? $this->points->listOrganization($r->user(), $org) : $this->points->unlistOrganization($r->user(), $org);

        return $this->answer($r, $problem);
    }

    public function node(Request $r)
    {
        $d = $r->validate(['on' => 'required|boolean', 'place_id' => 'nullable|uuid']);
        $problem = $d['on'] ? $this->points->listNode($r->user(), $d['place_id'] ?? null) : $this->points->unlistNode($r->user());

        return $this->answer($r, $problem);
    }

    private function answer(Request $r, ?string $problem)
    {
        if ($r->header('X-Inertia')) {
            return $problem === null ? back() : back()->withErrors(['map' => $problem]);
        }
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        return response()->json($this->state($r));
    }

    /** @return array<string, mixed> */
    private function state(Request $r): array
    {
        $user = $r->user();
        $uid = (string) $user->id;
        $orgs = [];
        foreach (app(AssetOwners::class)->managed($user, ['organization']) as $o) {
            $orgs[] = ['id' => $o['id'], 'name' => $o['label'], 'listed' => $this->points->isListed('organization', $o['id'])];
        }
        $layer = $this->people->layer();

        return [
            'ready' => $this->settings->ready() && $this->people->ready(),
            'is_operator' => (bool) ($user->is_operator ?? false),
            'on_map' => $this->people->isOn($uid),
            'people_shown' => $layer['people'],
            'grid_degrees' => $this->settings->gridDegrees(),
            'k_floor' => $this->settings->kFloor(),
            'background' => $this->settings->basemap(),
            'organizations' => $orgs,
            'node_listed' => $this->points->isListed('node', AtlasPoints::SELF),
        ];
    }
}
