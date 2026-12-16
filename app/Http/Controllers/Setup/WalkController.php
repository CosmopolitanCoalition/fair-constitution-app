<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Services\ResidencyService;
use App\Services\Setup\SetupProgress;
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
 *                                is not asked of.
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
        // One run per change of place: a reload of the same page writes nothing.
        if ($stored === null || $stored['state'] !== 'running' || $stored['summary'] !== $summary) {
            $progress->record(self::STEP, 'person', (string) $user->id, 'running', $summary);
        }

        return response()->json(['ok' => true, 'state' => 'running', 'summary' => $summary]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $residency = app(ResidencyService::class);

        return response()->json($residency->checkIn($request->user()) + ['rule' => $residency->rule()]);
    }
}
