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
 *                              the place in the tour, the flow before and after). ?walk=<name>
 *                              plays another branch of the flow (work row W-1029). A finished run
 *                              plays from its first step again.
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
        $resume = $holder !== null ? $this->tour->resumeStop($holder) : null;
        $stops = $this->tour->stops();

        return Inertia::render('Tour/Flows', [
            'chapters' => $this->chapters($runs),
            'count' => count($this->tour->order()),
            // Work row W-1029: every branch of every guide is a stop of the tour.
            'stops' => count($stops),
            'first' => $this->tour->order()[0] ?? null,
            'resume' => $resume['flow'] ?? null,
            'resume_walk' => $resume !== null && $resume['n'] > 0 ? $resume['walk'] : null,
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
        // Work row W-1029: ?walk=<name> plays one branch of the flow. No name: the first branch.
        $name = $request->query('walk');
        $walk = $this->tour->walk($def, is_string($name) && preg_match(FlowTour::WALK, $name) ? $name : null);
        if ($walk === null) {
            return redirect('/tour/flows/'.$flow);
        }
        $holder = FlowHolder::person($user);
        $row = $this->runs->row($def, $holder, 'practice', $this->tour->subject($def, (string) $walk['name']));
        if ($row->finished_at !== null) {
            // A flow seen to its end plays from its first step again.
            $row = $this->runs->restart($row, $def, $holder);
        } else {
            // This run is where the viewer is now (FlowTour::resume reads the run touched last).
            $this->runs->write((string) $row->id, []);
        }
        // A walk may name the variant of the flow it follows (the first start: the list of a new box).
        if (is_string($walk['variant'] ?? null) && (string) ($row->variant ?? '') !== $walk['variant']) {
            $this->runs->write((string) $row->id, ['variant' => $walk['variant']]);
            $row = $this->runs->fresh($row);
        }
        $around = $this->tour->around($flow, (string) $walk['name']);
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
                // The right answers of the check questions are not in the script (work row W-1030).
                'script' => $this->tour->script($def, (string) $walk['name']),
                'index' => $around['index'],
                'of' => $around['of'],
                'prev' => $around['prev'],
                'next' => $around['next'],
                // Work row W-1029: the branch that plays, the branches of this flow, the stop after this one.
                'walk' => (string) $walk['name'],
                'walk_index' => $around['walk_index'],
                'walk_of' => $around['walk_of'],
                'walks' => $this->walksOf($flow, $def),
                'next_stop' => $around['next_stop'] === null ? null : ['flow' => $around['next_stop']['flow'], 'walk' => $around['next_stop']['n'] > 0 ? $around['next_stop']['walk'] : null],
                'chapter' => $chapter,
                'chapters' => $this->chapters($this->tour->runs($holder)),
            ],
        ]);
    }

    /**
     * The branches of a flow as the pages name them: the walk and the key of its plain words
     * (catalogue c_flow_tour). A flow with one walk has one entry with no key.
     *
     * @return list<array{walk: string, label: ?string}>
     */
    private function walksOf(string $flow, array $def): array
    {
        $walks = $this->tour->walks($def);

        return array_map(fn ($w) => ['walk' => (string) $w['name'], 'label' => count($walks) > 1 ? FlowTour::walkKey($flow, (string) $w['name']) : null], $walks);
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
                    'walks' => $this->walksOf($id, $def),
                    'walks_seen' => array_keys(array_filter((array) ($runs[$id]['walks'] ?? []), fn ($w) => ! empty($w['finished']))),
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
