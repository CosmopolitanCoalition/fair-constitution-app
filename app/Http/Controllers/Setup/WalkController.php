<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\ResidencyService;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\S7_4a;
use App\Services\Social\PrivateRoomService;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Setup flow stage 8 (W-0788): the walk progress and the check-in days.
 *
 * POST /api/setup/walk/progress  {page: 1-3} from the walk page, or {stop: n} from the guided
 *                                tour. Stores step S8.6 for the signed-in person as 'running'
 *                                with 'Page n of 3' or 'Tour stop n' in setup_progress. A walk
 *                                that is done stays done. Nothing is stored for a person the step
 *                                is not asked of. One run is counted when the walk starts; a new
 *                                page or stop of a running walk updates the summary only. A tour
 *                                stop never opens a walk the person skipped or parked: only the
 *                                walk page itself does.
 * POST /api/setup/walk/guest-room page 2, 'Invite a guest': makes the person's call room once
 *                                (the room of S7.4a) and answers its address with the guest
 *                                panel open. 409 when calls are not set up on this box.
 * GET  /api/setup/checkin        the check-in days of the person's home, for the Finish card row
 *                                (ResidencyService::checkIn).
 */
class WalkController extends Controller
{
    public const STEP = 'S8.6';

    public function progress(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:3', 'required_without:stop'],
            'stop' => ['nullable', 'integer', 'min:1', 'max:500', 'required_without:page'],
        ]);
        $user = $request->user();
        $ctx = SetupContext::real($request);
        if (SetupSteps::hiddenReason(self::STEP, $ctx) !== null) {
            return response()->json(['ok' => false, 'state' => null]);
        }
        $progress = app(SetupProgress::class);
        $state = $progress->state(self::STEP, $user);
        if ($state === 'done') {
            return response()->json(['ok' => true, 'state' => 'done']);
        }
        $summary = isset($data['page'])
            ? __('Page :page of :pages', ['page' => (int) $data['page'], 'pages' => 3])
            : __('Tour stop :stop', ['stop' => (int) $data['stop']]);
        $stored = null;
        foreach ($progress->rows($user) as $row) {
            if ($row['scope'] === 'person' && $row['step_id'] === self::STEP) {
                $stored = $row;
            }
        }
        // The guided tour reports stops on every page. A walk the person skipped or parked stays
        // closed until the person opens the walk page itself.
        if (! isset($data['page']) && in_array($stored['state'] ?? null, ['skipped', 'parked'], true)) {
            return response()->json(['ok' => true, 'state' => $stored['state']]);
        }
        if ($stored === null || $stored['state'] !== 'running') {
            // The walk starts (again): one run.
            $progress->record(self::STEP, 'person', (string) $user->id, 'running', $summary);
        } elseif ($stored['summary'] !== $summary) {
            // The same run goes on to another page or stop: no new run.
            $progress->update(self::STEP, 'person', (string) $user->id, 'running', $summary);
        }

        return response()->json(['ok' => true, 'state' => 'running', 'summary' => $summary]);
    }

    public function guestRoom(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! S7_4a::callsReady()) {
            return response()->json(['ok' => false, 'message' => __('Calls are not set up on this box yet.')], 409);
        }
        $room = (new S7_4a)->ownRoom($user) ?? app(PrivateRoomService::class)->create($user, __(S7_4a::ROOM_TITLE));

        return response()->json(['ok' => true, 'href' => $room->shortPath().'?guests=1']);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $residency = app(ResidencyService::class);

        return response()->json($residency->checkIn($request->user()) + ['rule' => $residency->rule(null, $request->user())]);
    }
}
