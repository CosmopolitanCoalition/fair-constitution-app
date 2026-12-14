<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Engine\ConstitutionalEngine;
use App\Http\Controllers\Controller;
use App\Services\Rooms\InstitutionRooms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * W-0696 (lane minutes-rooms): the standing rooms of one legislature or court.
 *
 * The page is open to everyone, signed in or not. Only the institution's officer sees the
 * controls, and every change is one F-SPK-010 filing, so the engine checks the office again
 * and the change lands in the audit log.
 */
class StandingRoomController extends Controller
{
    public function __construct(private readonly InstitutionRooms $rooms) {}

    public function show(Request $request, string $type, string $institution): Response
    {
        abort_unless(in_array($type, InstitutionRooms::TYPES, true) && $this->rooms->exists($type, $institution), 404);

        return Inertia::render('Rooms/StandingRooms', $this->props($request, $type, $institution));
    }

    public function store(Request $request, string $type, string $institution, ConstitutionalEngine $engine): JsonResponse
    {
        abort_unless(in_array($type, InstitutionRooms::TYPES, true) && $this->rooms->exists($type, $institution), 404);
        $data = $request->validate([
            'action' => ['required', Rule::in(\App\Domain\Forms\Handlers\StandingRoomArrangement::ACTIONS)],
            'name' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', Rule::in(InstitutionRooms::categories())],
            'room_id' => ['nullable', 'uuid'],
            'order' => ['nullable', 'array', 'max:'.InstitutionRooms::MAX_ROOMS],
            'order.*' => ['uuid'],
        ]);

        $engine->file('F-SPK-010', $request->user(), array_filter([
            'action' => $data['action'],
            'institution_type' => $type,
            'institution_id' => $institution,
            'jurisdiction_id' => $this->jurisdictionOf($type, $institution),
            'name' => $data['name'] ?? null,
            'category' => $data['category'] ?? null,
            'room_id' => $data['room_id'] ?? null,
            'order' => $data['order'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json($this->props($request, $type, $institution));
    }

    private function props(Request $request, string $type, string $institution): array
    {
        $jurisdictionId = $this->jurisdictionOf($type, $institution);
        $place = $jurisdictionId !== null ? DB::table('jurisdictions')->where('id', $jurisdictionId)->first(['id', 'name', 'slug']) : null;
        $title = $type === 'legislature'
            ? __(':place legislature', ['place' => $place->name ?? ''])
            : (string) (DB::table('judiciaries')->where('id', $institution)->value('court_name') ?: __(':place court', ['place' => $place->name ?? '']));

        return [
            'institution' => ['type' => $type, 'id' => $institution, 'title' => $title,
                'place' => $place ? ['name' => $place->name, 'slug' => $place->slug] : null],
            'rooms' => $this->rooms->listFor($type, $institution, $place->name ?? null),
            'categories' => InstitutionRooms::categories(),
            'canArrange' => $this->rooms->isOfficer($request->user(), $type, $institution),
            'signedIn' => $request->user() !== null,
        ];
    }

    private function jurisdictionOf(string $type, string $institution): ?string
    {
        $value = DB::table($type === 'legislature' ? 'legislatures' : 'judiciaries')->where('id', $institution)->value('jurisdiction_id');

        return $value !== null ? (string) $value : null;
    }
}
