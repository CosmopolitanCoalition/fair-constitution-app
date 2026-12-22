<?php

namespace App\Http\Controllers;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\InstitutionMap;
use App\Models\Judiciary;
use App\Models\Jurisdiction;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\Organization;
use App\Models\User;
use App\Services\Maps\InstitutionMaps;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The maps of one institution (work row W-0711).
 *
 *   GET  /institution-maps/{type}/{id}  the maps of a legislature, a court, a municipal area's place or an organization; anyone reads it
 *   POST /institution-maps/{type}/{id}  file a map: F-LEG-054 (a chamber vote) or F-ORG-015 (the agent)
 *
 * The engine decides who may file. The page flag only shows or hides the form.
 */
class InstitutionMapController extends Controller
{
    public function __construct(private readonly InstitutionMaps $maps) {}

    public function show(Request $request, string $type, string $id): Response
    {
        [$holder, $name, $href, $placeId] = $this->holder($type, $id);
        $user = $request->user();
        $legislature = Legislature::ofPlace($placeId);

        return Inertia::render('Maps/InstitutionMaps', [
            'surface' => SurfaceMeta::for($type === InstitutionMap::HOLDER_ORGANIZATION ? 'organizations/org-detail' : 'judiciary/judiciary-home'),
            'holder' => ['type' => $type, 'id' => (string) $holder->getKey(), 'name' => $name, 'href' => $href,
                'subject' => $holder instanceof Judiciary ? $holder->subject : null],
            'maps' => fn () => $this->maps->of($type, (string) $holder->getKey()),
            'canFile' => $holder instanceof Organization
                ? $user !== null && $this->maps->mayRecord($user, $holder)
                : $this->member($legislature, $user),
            'postUrl' => '/institution-maps/'.$type.'/'.$holder->getKey(),
        ]);
    }

    public function store(Request $request, string $type, string $id, ConstitutionalEngine $engine): RedirectResponse
    {
        [$holder, , , $placeId] = $this->holder($type, $id);
        $map = $request->validate([
            'name' => 'required|string|max:160',
            'purpose' => 'required|string|max:120',
            'description' => 'nullable|string|max:4000',
            'areas' => 'required|array|min:1|max:'.InstitutionMaps::MAX_AREAS,
            'areas.*.name' => 'required|string|max:160',
            'areas.*.places' => 'required|array|min:1|max:'.InstitutionMaps::MAX_PLACES,
            'areas.*.places.*' => 'required|uuid',
        ]);

        if ($holder instanceof Organization) {
            $engine->file(InstitutionMaps::ORG_FORM, $request->user(), $map + ['organization_id' => (string) $holder->getKey()]);

            return back()->with('status', __('The map is recorded.'));
        }
        $legislature = $holder instanceof Legislature ? $holder : Legislature::ofPlace($placeId);
        $engine->file(InstitutionMaps::FORM, $request->user(), $map + [
            'legislature_id' => $legislature !== null ? (string) $legislature->id : null, 'jurisdiction_id' => $placeId,
            'holder_type' => $type, 'holder_id' => (string) $holder->getKey(),
        ]);

        return back()->with('status', __('The map is proposed. A chamber vote is open.'));
    }

    /** @return array{0: \Illuminate\Database\Eloquent\Model, 1: string, 2: string, 3: ?string} the holder, its name, its page, its place */
    private function holder(string $type, string $id): array
    {
        if ($type === InstitutionMap::HOLDER_COURT) {
            $c = Judiciary::query()->findOrFail($id);

            return [$c, (string) $c->court_name, '/judiciaries/'.$c->id, (string) $c->jurisdiction_id];
        }
        if ($type === InstitutionMap::HOLDER_LEGISLATURE) {
            $l = Legislature::query()->with('jurisdiction:id,name')->findOrFail($id);

            return [$l, __(':name legislature', ['name' => $l->jurisdiction?->name ?? '']), '/legislatures/'.$l->id.'/chamber', (string) $l->jurisdiction_id];
        }
        if ($type === InstitutionMap::HOLDER_ORGANIZATION) {
            $o = Organization::query()->findOrFail($id);

            return [$o, (string) $o->name, '/organizations/'.$o->id, null];
        }
        $j = Jurisdiction::query()->select(['id', 'name', 'slug'])->findOrFail($id);

        return [$j, (string) $j->name, '/jurisdictions/'.$j->slug, (string) $j->id];
    }

    private function member(?Legislature $legislature, ?User $user): bool
    {
        return $legislature !== null && $user !== null && LegislatureMember::query()->where('legislature_id', $legislature->id)
            ->where('user_id', $user->getKey())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->exists();
    }
}
