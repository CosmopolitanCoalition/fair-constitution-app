<?php

namespace App\Http\Controllers\Civic;

use App\Http\Controllers\Controller;
use App\Models\Achievement;
use App\Models\JourneyProgress;
use App\Services\JourneyService;
use App\Support\SurfaceMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * mockups-v3-wiring Phase 3c — the journeys engine (design contract
 * mockups/v3/journeys/journey.html + config/cga/journeys.php).
 *
 * GET  /journeys           — every journey merged with the user's progress
 * GET  /journeys/{id}      — one journey's arc + progress + medal (if earned)
 * POST /journeys/{id}/steps    — bring the steps up to the filed record (W-0850)
 * DELETE /journeys/{id}/steps  — refused: a step is never un-marked by hand (W-0850)
 *
 * Work row W-0850: a live arc opens its guided flow (`flow`, page /flows/<id>). A step is done
 * when the person's filed record holds it (JourneyService::recordedSteps), never by a hand tick.
 *
 * Soft-gate rule: journeys nudge, they never block. A medal never changes
 * a vote, a seat, or what you are allowed to do.
 */
class JourneysController extends Controller
{
    public function __construct(private readonly JourneyService $journeys)
    {
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $progressByJourney = $user === null ? collect() : JourneyProgress::query()
            ->where('user_id', (string) $user->id)
            ->get()
            ->keyBy('journey_id');

        $journeys = collect(\App\Support\Words::of(config('cga.journeys', [])))
            ->map(function (array $journey, string $id) use ($progressByJourney) {
                /** @var JourneyProgress|null $progress */
                $progress = $progressByJourney->get($id);

                return [
                    'id'          => $id,
                    'title'       => $journey['title'],
                    'status'      => $journey['status'],
                    'cls'         => $journey['cls'],
                    'steps_total' => count($journey['steps']),
                    'steps_done'  => count($progress->steps_done ?? []),
                    'completed'   => $progress?->completed_at !== null,
                    'flow'        => $journey['flow'] ?? null,
                ];
            })
            ->values()
            ->all();

        return Inertia::render('Civic/Journeys', [
            'surface'  => SurfaceMeta::for('civic/journeys'),
            'journeys' => $journeys,
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $journey = \App\Support\Words::of(config("cga.journeys.{$id}"));
        abort_if(! is_array($journey), 404);

        $user     = $request->user();
        $progress = $user === null ? null : $this->journeys->progress($user, $id);
        // Work row W-0850: the steps come from the filed record. A completed arc is frozen on the
        // ledger; otherwise the page shows what the record holds now (a read, no write).
        $stepsDone = $progress?->completed_at !== null
            ? array_values(array_map('intval', $progress->steps_done ?? []))
            : ($user === null ? [] : $this->journeys->recordedSteps($user, $id));
        $flowId = is_string($journey['flow'] ?? null) ? $journey['flow'] : null;
        $flowDef = $flowId !== null ? app(\App\Services\Flows\FlowRegistry::class)->get($flowId) : null;

        $achievement = $user === null ? null : Achievement::query()
            ->where('user_id', (string) $user->id)
            ->where('award_key', $id)
            ->first();

        // "Understand it first" (Wave 4 §③): if this journey's subject is a
        // role's work, point at that role's Learn track; otherwise the general
        // library. A nudge to the concepts — never a gate (journeys never
        // block; the ACT-gate is the only training gate, and it lives in the
        // engine, not here).
        $track = config("cga.education.journey_to_track.{$id}");
        $learn = [
            'track' => $track,
            'href'  => $track !== null
                ? config("cga.education.lesson_href_by_track.{$track}", '/learn')
                : '/learn',
        ];

        return Inertia::render('Civic/Journey', [
            'surface' => SurfaceMeta::for('civic/journey'),
            'journey' => [
                'id'     => $id,
                'title'  => $journey['title'],
                // Each step carries content (label, what happens, your part, where in the
                // app, the form filed); a legacy bare label still renders (2026-09-10 overhaul).
                'steps'  => array_map(
                    fn ($step) => is_array($step)
                        ? ['label' => $step['label'] ?? '', 'what' => $step['what'] ?? null, 'you' => $step['you'] ?? null, 'href' => $step['href'] ?? null, 'form' => $step['form'] ?? null]
                        : ['label' => (string) $step, 'what' => null, 'you' => null, 'href' => null, 'form' => null],
                    array_values($journey['steps'])
                ),
                'status' => $journey['status'],
                'cls'    => $journey['cls'],
                // The guided flow the arc opens: real, and practice when the flow has it.
                'flow'   => $flowDef === null ? null : [
                    'id'       => $flowId,
                    'href'     => '/flows/'.$flowId,
                    'practice' => in_array('practice', (array) ($flowDef['modes'] ?? []), true) ? '/flows/'.$flowId.'?mode=practice' : null,
                ],
            ],
            'learn' => $learn,
            'progress' => [
                'stepsDone'   => $stepsDone,
                'completedAt' => $progress?->completed_at?->toIso8601String(),
            ],
            'achievement' => $achievement === null ? null : [
                'id'        => (string) $achievement->id,
                'title'     => $achievement->title,
                'earned_at' => $achievement->earned_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Work row W-0850: brings the arc's steps up to the person's filed record. The step index of the
     * request, when sent, must be on the record (JourneyService::markStep refuses it otherwise).
     */
    public function step(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate(['step' => ['nullable', 'integer', 'min:0']]);

        if (isset($validated['step'])) {
            $this->journeys->markStep($request->user(), $id, (int) $validated['step']);
        } else {
            $this->journeys->syncFromRecord($request->user(), $id);
        }

        return back();
    }

    /** Work row W-0850: refused. A step is never un-marked by hand. */
    public function unstep(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate(['step' => ['required', 'integer', 'min:0']]);

        $this->journeys->unmarkStep($request->user(), $id, (int) $validated['step']);

        return back();
    }
}
