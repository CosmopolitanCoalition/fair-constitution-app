<?php

namespace App\Http\Controllers\Setup;

use App\Http\Controllers\Controller;
use App\Models\InstanceSettings;
use App\Services\Setup\SetupProgress;
use App\Support\DisplaySession;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Setup flow wave V1: the state of each setup step for the Finish setting up card (W-0774,
 * design steps R9, S1.4 and S9.12).
 *   GET  /api/setup/steps               the stages and the state of each step
 *   POST /api/setup/steps/{step}/state  mark an offered or deeper step skipped, parked or not_started;
 *                                       a step whose state reads done answers 409
 *
 * The owner (DisplaySession::operator) gets the box rows and own rows. Any other person gets own
 * rows only: the step list filter for the real context (SetupContext::real) hides the box steps.
 * The answers carry codes, never words; the page translates them.
 */
class SetupStepsController extends Controller
{
    /** The states a person may set by hand. */
    private const MARKS = ['skipped', 'parked', 'not_started'];

    /** The kinds of step a person may skip or park. A required or fixed step is never skipped. */
    private const MARKABLE = ['offered', 'deeper'];

    public function __construct(private readonly SetupProgress $progress) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $owner = DisplaySession::operator($request);
        $ctx = SetupContext::real($request);
        $card = $this->progress->card($ctx, $user);

        if ($user !== null) {
            if ($owner && $card['box_done']) {
                $this->progress->award($user, SetupProgress::BOX_JOURNEY);
            }
            if ($card['person_done']) {
                $this->progress->award($user, SetupProgress::PERSON_JOURNEY);
            }
        }

        [$personal, $community] = $this->stamps();

        return response()->json([
            'built' => true,
            'is_owner' => $owner,
            'personal_done' => $personal,
            'community_done' => $community,
            'continue' => $card['continue'],
            // Lane F2: the one count of setup progress, the box half and the person half.
            'progress' => $card['progress'],
            'stages' => $card['stages'],
        ]);
    }

    public function mark(Request $request, string $step): JsonResponse
    {
        $row = SetupSteps::find($step);
        if ($row === null) {
            return response()->json(['error' => 'step_unknown'], 404);
        }
        $ctx = SetupContext::real($request);
        if (SetupSteps::hiddenReason($step, $ctx) !== null) {
            return response()->json(['error' => 'step_not_asked'], 403);
        }
        $state = (string) $request->input('state', '');
        if (! in_array($state, self::MARKS, true)) {
            return response()->json(['error' => 'state_unknown'], 422);
        }
        if (! in_array((string) ($row['kind'] ?? ''), self::MARKABLE, true)) {
            return response()->json(['error' => 'step_required'], 422);
        }

        $user = $request->user();
        $userId = $user === null ? null : (string) $user->id;
        $halves = SetupSteps::scopes($step, $ctx);
        // A half that reads done (the same state the card shows: the probe wins over the stored row)
        // is refused. A stored done row that the probe makes stale is an open step on the card, so
        // the mark applies to it (SetupProgress::mark keeps its done_at and run_count).
        foreach ($halves as $half) {
            if ($half === 'person' && $userId === null) {
                continue;
            }
            if ($this->progress->halfState($step, $half, $userId, $user) === 'done') {
                return response()->json([
                    'error' => 'step_done',
                    'message' => __('This step is done. It cannot be skipped or put off now.'),
                ], 409);
            }
        }
        $written = false;
        foreach ($halves as $half) {
            if ($half === 'person' && $userId === null) {
                continue;
            }
            $written = $this->progress->mark($step, $half, $userId, $state, $user) || $written;
        }
        if (! $written) {
            return response()->json(['error' => 'not_saved'], 503);
        }

        return response()->json([
            'ok' => true,
            'step' => $step,
            'state' => $this->progress->state($step, $user, $halves),
        ]);
    }

    /** @return array{0: bool, 1: bool} the personal stamp and the community stamp */
    private function stamps(): array
    {
        return rescue(function () {
            if (! Schema::hasTable('instance_settings')) {
                return [false, false];
            }
            $settings = InstanceSettings::query()->first();
            if ($settings === null) {
                return [false, false];
            }

            return [$settings->isSetupComplete(), $settings->community_setup_completed_at !== null];
        }, [false, false], false);
    }
}
