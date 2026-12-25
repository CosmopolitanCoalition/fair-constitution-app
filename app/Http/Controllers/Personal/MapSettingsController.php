<?php

namespace App\Http\Controllers\Personal;

use App\Http\Controllers\Controller;
use App\Services\Atlas\AtlasPeople;
use App\Services\Atlas\AtlasPoints;
use App\Services\Atlas\AtlasSettings;
use App\Services\Atlas\MapChoices;
use App\Services\Credentials\AssetOwners;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Lane atlas-boot (W-0693, W-0718) - the Map settings page and its writes.
 *
 * W-1116: a person, an organization and this node each choose how they show: hidden, counted, an
 * area or a closer square, who sees it and what shows. MapChoices holds every rule of it.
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
        private readonly MapChoices $choices,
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
        if (! $this->choices->ready()) {
            $problem = $d['on'] ? $this->people->optIn($uid) : $this->people->optOut($uid);
        } else {
            $problem = $d['on'] ? $this->choices->choose($r->user(), 'person', $uid, ['level' => 'counted']) : $this->choices->hide($r->user(), 'person', $uid);
        }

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
            return response()->json(['message' => __('Only the operator of this box changes the map background.')], 403);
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
            return response()->json(['message' => __('Only the operator of this box changes these settings.')], 403);
        }
        $grid = ($d['grid_degrees'] ?? null) === null ? null : (float) $d['grid_degrees'];
        $floor = ($d['k_floor'] ?? null) === null ? null : (int) $d['k_floor'];

        return $this->answer($r, $this->settings->saveLayer((string) $r->user()->id, $grid, $floor));
    }

    public function organization(Request $r, string $org)
    {
        $d = $r->validate(['on' => 'required|boolean']);
        $problem = $d['on'] ? $this->points->listOrganization($r->user(), $org) : $this->points->unlistOrganization($r->user(), $org);
        if ($problem === null) {
            $this->choices->quiet('organization', $org, (string) $r->user()->id);
        }

        return $this->answer($r, $problem);
    }

    public function node(Request $r)
    {
        $d = $r->validate(['on' => 'required|boolean', 'place_id' => 'nullable|uuid']);
        $problem = $d['on'] ? $this->points->listNode($r->user(), $d['place_id'] ?? null) : $this->points->unlistNode($r->user());
        if ($problem === null) {
            $this->choices->quiet('node', MapChoices::SELF, (string) $r->user()->id);
        }

        return $this->answer($r, $problem);
    }

    /** The square the rules make of a tapped one. It arrives as three whole numbers, never as a position. */
    public function square(Request $r): JsonResponse
    {
        $d = $r->validate($this->rules());
        $answer = $this->choices->square($r->user(), (string) $d['type'], (string) $d['id'], $d);

        return is_string($answer) ? response()->json(['message' => $answer], 422) : response()->json($answer);
    }

    /** What each kind of reader would see. Nothing is saved. */
    public function preview(Request $r): JsonResponse
    {
        $d = $r->validate($this->rules());
        $answer = $this->choices->preview($r->user(), (string) $d['type'], (string) $d['id'], $d);

        return is_string($answer) ? response()->json(['message' => $answer], 422) : response()->json($answer);
    }

    /** Save a choice. */
    public function choice(Request $r)
    {
        $d = $r->validate($this->rules());
        $problem = $d['level'] === 'hidden'
            ? $this->choices->hide($r->user(), (string) $d['type'], (string) $d['id'])
            : $this->choices->choose($r->user(), (string) $d['type'], (string) $d['id'], $d);

        return $this->answer($r, $problem);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(MapChoices::TYPES)],
            'id' => ['required', 'string', 'max:64'],
            'level' => ['required', 'string', Rule::in(MapChoices::LEVELS)],
            'place_id' => ['nullable', 'uuid'],
            'square' => ['nullable', 'array:km,row,col'],
            'square.km' => ['required_with:square', 'integer'],
            'square.row' => ['required_with:square', 'integer', 'min:0'],
            'square.col' => ['required_with:square', 'integer', 'min:0'],
            'audience' => ['nullable', 'string', 'max:16'],
            'audience_ref' => ['nullable', 'uuid'],
            'fields' => ['nullable', 'array', 'max:10'],
            'fields.*' => ['string', 'max:16'],
            'note' => ['nullable', 'string', 'max:'.MapChoices::NOTE_LENGTH],
            'confirm_public' => ['nullable', 'boolean'],
        ];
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
            $orgs[] = ['id' => $o['id'], 'name' => $o['label'], 'listed' => $this->points->isListed('organization', $o['id']),
                'choice' => $this->choices->ready() ? $this->choices->state($user, 'organization', $o['id']) : null];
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
            'choice' => $this->choices->ready() ? $this->choices->state($user, 'person', $uid) : null,
            'node_choice' => $this->choices->ready() ? $this->choices->state($user, 'node', MapChoices::SELF) : null,
            'groups' => $this->groups($uid),
            'k_floor_least' => AtlasSettings::MIN_K_FLOOR,
        ];
    }

    /** The groups a person can show themselves to. */
    private function groups(string $uid): array
    {
        $list = fn (string $kind) => collect($this->choices->groupsFor($uid, $kind))->map(fn ($name, $id) => ['id' => (string) $id, 'name' => (string) $name])->values()->all();

        return ['household' => $list('household'), 'organization' => $list('organization'), 'circle' => $list('circle')];
    }
}
