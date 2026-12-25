<?php

namespace App\Http\Controllers\Civic;

use App\Http\Controllers\Controller;
use App\Models\SocialSpace;
use App\Services\Assistant\Rooms\RoomAssistants;
use App\Services\Social\PrivateRoomService;
use App\Support\DisplaySession;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * W-1113, lane 4 - the assistants of a private room. A member reads the terms and says yes or no. An
 * admin of the room adds, confirms and removes. A person who is not in the room gets "not found".
 */
class RoomAssistantsController extends Controller
{
    public function __construct(private readonly RoomAssistants $assistants, private readonly PrivateRoomService $rooms) {}

    /** GET /civic/rooms/{space}/assistants */
    public function index(Request $request, SocialSpace $space): JsonResponse
    {
        return $this->shown($request, $space);
    }

    /** POST /civic/rooms/{space}/assistants - add one. */
    public function store(Request $request, SocialSpace $space): JsonResponse
    {
        $d = $request->validate(['assistant_id' => ['required', 'uuid'], 'model' => ['required', 'string', 'max:48'], 'name' => ['nullable', 'string', 'max:120'], 'limit' => ['nullable', 'integer', 'min:1', 'max:'.RoomAssistants::LIMIT_MAX]]);

        return $this->done($request, $space, fn () => $this->assistants->add($space, $request->user(), $d['assistant_id'], $d['model'], $d['name'] ?? null, isset($d['limit']) ? (int) $d['limit'] : null));
    }

    /** POST /civic/rooms/{space}/assistants/rule - the admins decide, or every member has to agree. */
    public function rule(Request $request, SocialSpace $space): JsonResponse
    {
        $d = $request->validate(['consent' => ['required', 'string', 'max:12']]);

        return $this->done($request, $space, fn () => $this->assistants->setConsent($space, $request->user(), $d['consent']));
    }

    /** PATCH /civic/rooms/{space}/assistants/{seat} - the daily limit, or the new terms after a change. */
    public function update(Request $request, SocialSpace $space, string $seat): JsonResponse
    {
        $d = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:'.RoomAssistants::LIMIT_MAX], 'confirm' => ['nullable', 'boolean']]);

        return $this->done($request, $space, function (object $s) use ($request, $space, $d) {
            if (isset($d['limit'])) {
                $this->assistants->setLimit($space, $request->user(), $s, (int) $d['limit']);
            }
            if ($d['confirm'] ?? false) {
                $this->assistants->confirm($space, $request->user(), $s);
            }
        }, $seat);
    }

    /** POST /civic/rooms/{space}/assistants/{seat}/answer - a member says yes or no to the terms they read. */
    public function answer(Request $request, SocialSpace $space, string $seat): JsonResponse
    {
        $d = $request->validate(['yes' => ['required', 'boolean'], 'terms' => ['required', 'string', 'size:64']]);

        return $this->done($request, $space, fn (object $s) => $this->assistants->answer($space, $request->user(), $s, (bool) $d['yes'], $d['terms']), $seat);
    }

    /** DELETE /civic/rooms/{space}/assistants/{seat} */
    public function destroy(Request $request, SocialSpace $space, string $seat): JsonResponse
    {
        return $this->done($request, $space, fn (object $s) => $this->assistants->remove($space, $request->user(), $s), $seat);
    }

    private function done(Request $request, SocialSpace $space, Closure $act, ?string $seat = null): JsonResponse
    {
        DisplaySession::refuseGuestWrite($request);
        abort_unless($space->is_private && $this->rooms->isMember($space, $request->user()), 404);
        if (! $this->assistants->ready()) {
            return response()->json(['message' => __('This box needs its database update first.')], 503);
        }
        $row = $seat === null ? null : $this->assistants->seat((string) $space->id, $seat);
        abort_if($seat !== null && $row === null, 404);
        try {
            $seat === null ? $act() : $act($row);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->shown($request, $space);
    }

    private function shown(Request $request, SocialSpace $space): JsonResponse
    {
        abort_unless($space->is_private && $this->rooms->isMember($space, $request->user()), 404);

        return response()->json(['assistants' => $this->assistants->view($space, $request->user())]);
    }
}
