<?php

namespace App\Http\Controllers\Social;

use App\Domain\Milestones\PlaceMilestoneCatalog;
use App\Http\Controllers\Controller;
use App\Services\Milestones\PlaceMilestones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane milestones (W-0706): the public milestone wall of a place.
 *
 * Two paged lists, both read from place_milestones only: the place's own milestones, and the
 * milestones of its child places. Reading is open to everyone, visitors included. No milestone
 * names a person. The page offers no action.
 */
class PlaceMilestonesController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private readonly PlaceMilestones $milestones)
    {
    }

    public function page(string $slug): Response
    {
        $place = $this->place($slug);
        $parent = $place->parent_id === null ? null
            : DB::table('jurisdictions')->where('id', $place->parent_id)->whereNull('deleted_at')->first(['name', 'slug']);

        return Inertia::render('Social/PlaceMilestones', [
            'place' => ['id' => (string) $place->id, 'name' => $place->name, 'slug' => $place->slug],
            'parent' => $parent === null ? null : ['name' => $parent->name, 'slug' => $parent->slug],
            'own' => $this->milestones->wall((string) $place->id, self::PER_PAGE),
            'children' => $this->milestones->childWall((string) $place->id, self::PER_PAGE),
            'catalog' => PlaceMilestoneCatalog::rows(),
        ]);
    }

    /** GET /jurisdictions/{slug}/milestones/data?list=own|children&cursor= : the next page of one list. */
    public function data(Request $request, string $slug): JsonResponse
    {
        $place = $this->place($slug);
        $list = $request->query('list') === 'children' ? 'children' : 'own';
        $cursor = is_string($request->query('cursor')) ? $request->query('cursor') : null;

        $page = $list === 'children'
            ? $this->milestones->childWall((string) $place->id, self::PER_PAGE, $cursor)
            : $this->milestones->wall((string) $place->id, self::PER_PAGE, $cursor);

        return response()->json(['list' => $list] + $page);
    }

    /** One place by its slug (a unique index), or 404. */
    private function place(string $slug): object
    {
        $place = DB::table('jurisdictions')->where('slug', $slug)->whereNull('deleted_at')
            ->first(['id', 'name', 'slug', 'parent_id']);
        abort_if($place === null, 404);

        return $place;
    }
}
