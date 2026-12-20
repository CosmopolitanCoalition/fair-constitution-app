<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Services\Flows\FlowCitations;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Tour\FlowTour;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lane T1: the grand tour of the guided flows (App\Services\Flows\Tour\FlowTour has the contract).
 *
 *   GET /tour/flows            the door (Pages/Tour/Flows.vue): the chapters in order, every flow,
 *                              where the viewer stopped, and the statement that the sample people
 *                              and places of the tour are not real.
 *   GET /tour/flows/{flow}     plays one flow of the tour: the flow page (Pages/Flows/Run.vue) on
 *                              the person's tour run of the flow, with the prop `tour` (the script,
 *                              the place in the tour, the flow before and after). ?again=1 starts a
 *                              finished run again.
 *
 * A tour run is a practice run with the subject "tour". The flow page reads and moves it through
 * the flow API (/api/flows/{flow}?mode=practice&subject=tour): the same reads, the same rehearsed
 * acts, nothing saved. A signed-in person only: the tour resumes per person.
 */
class FlowTourController extends Controller
{
    public function __construct(private readonly FlowRegistry $flows, private readonly FlowRuns $runs, private readonly FlowTour $tour) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $holder = $user !== null ? FlowHolder::person($user) : null;
        $runs = $holder !== null ? $this->tour->runs($holder) : [];
        $resume = $holder !== null ? $this->tour->resume($holder) : null;

        return Inertia::render('Tour/Flows', [
            'chapters' => $this->chapters($runs),
            'count' => count($this->tour->order()),
            'first' => $this->tour->order()[0] ?? null,
            'resume' => $resume,
            'started' => $runs !== [],
            'signed_in' => $user !== null,
        ]);
    }

    public function play(Request $request, string $flow): Response|RedirectResponse
    {
        $def = $this->flows->get($flow);
        abort_if($def === null, 404);
        $user = $request->user();
        if ($user === null) {
            return redirect('/login');
        }
        // A flow the tour cannot play opens the door, which says why.
        if (! FlowRuns::available() || ! in_array($flow, $this->tour->order(), true) || ! in_array('person', (array) ($def['holders'] ?? []), true)) {
            return redirect('/tour/flows');
        }
        $holder = FlowHolder::person($user);
        $row = $this->runs->row($def, $holder, 'practice', FlowTour::SUBJECT);
        if ($row->finished_at !== null) {
            // A flow seen to its end plays from its first step again.
            $row = $this->runs->restart($row, $def, $holder);
        } else {
            // This run is where the viewer is now (FlowTour::resume reads the run touched last).
            $this->runs->write((string) $row->id, []);
        }
        $around = $this->tour->around($flow);
        $chapter = $this->tour->chapterOf($flow);

        return Inertia::render('Flows/Run', [
            'definition' => $this->flows->forPage($def),
            'run' => $this->runs->state($def, $row, $holder),
            'signed_in' => true,
            'practice_built' => true,
            'citations' => (object) app(FlowCitations::class)->forFlow($def, ''),
            'sources' => (object) app(FlowCitations::class)->sources($def),
            'completion' => null,
            'tour' => [
                'flow' => $flow,
                'script' => $this->tour->script($def),
                'index' => $around['index'],
                'of' => $around['of'],
                'prev' => $around['prev'],
                'next' => $around['next'],
                'chapter' => $chapter,
                'chapters' => $this->chapters($this->tour->runs($holder)),
            ],
        ]);
    }

    /**
     * The chapters as the pages draw them: each flow with its catalogue and title key (the page
     * reads the words from the flow's own catalogue), its minutes, whether the tour plays it, the
     * key of the reason when it does not, and whether this viewer saw it to its end.
     *
     * @param  array<string, array{finished: bool, at: ?string, touched: string}>  $runs
     * @return list<array<string, mixed>>
     */
    private function chapters(array $runs): array
    {
        $cannot = $this->tour->cannot();
        $out = [];
        foreach ($this->tour->chapters() as $c) {
            $flows = [];
            foreach ($c['flows'] as $id) {
                $def = $this->flows->get($id);
                if ($def === null) {
                    continue;
                }
                $flows[] = [
                    'id' => $id,
                    'catalogue' => (string) ($def['catalogue'] ?? 'c_flow'),
                    'title' => (string) ($def['title'] ?? ''),
                    'minutes' => (int) ($def['minutes'] ?? 0),
                    'plays' => ! isset($cannot[$id]),
                    'why' => $cannot[$id] ?? null,
                    'seen' => ! empty($runs[$id]['finished']),
                    'open' => isset($runs[$id]) && ! $runs[$id]['finished'] && $runs[$id]['at'] !== null,
                ];
            }
            $out[] = ['id' => $c['id'], 'title' => $c['title'], 'flows' => $flows];
        }

        return $out;
    }
}
