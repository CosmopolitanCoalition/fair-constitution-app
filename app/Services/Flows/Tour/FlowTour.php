<?php

namespace App\Services\Flows\Tour;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowPath;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;

/**
 * Lane T1: the grand tour. The built guided flows played one after another in a fixed order, each in
 * practice mode on its sample world, with the look and the voice of the first start (the flow page,
 * Pages/Flows/Run.vue, with its `tour` prop).
 *
 * THE ORDER AND THE COVERAGE. One data file, resources/flows/tour/tour.json: the chapters in order,
 * every flow file in exactly one chapter, and `cannot`: the flows the tour cannot play today, each
 * with the key of its reason. faults() is the rule; tests/Feature/Flows/FlowTourTest.php and
 * `php artisan tour:prove` hold it.
 *
 * THE SCRIPT. The tour writes no second script. The script of a flow is the first `prove` walk of
 * its scenario (Practice/PracticeProver has the contract): the sample answers, the sealed values of
 * its acts, and for "watch" the right answers of its check questions.
 *
 * NOTHING A TOUR DOES IS REAL. A tour run is a practice run (mode practice) with the subject
 * SUBJECT. Every read and act goes through FlowActs::read and FlowActs::rehearse, as practice does:
 * the sample world is built inside a rehearsal and rolled back. A tour run records no practice
 * completion and no training (PracticeCompletions::record): the tour may answer the check questions
 * itself, so it proves nothing about its viewer.
 *
 * WHERE THE VIEWER STOPPED. Per person, with no table of its own: the tour runs of the person in
 * flow_runs. The run touched last is where the viewer stopped (resume()).
 */
final class FlowTour
{
    /** The subject of a tour run. One tour run per person and flow, apart from the person's own practice run. */
    public const SUBJECT = 'tour';

    /** @var array<string, mixed>|null */
    private ?array $plan = null;

    public function __construct(private readonly FlowRegistry $flows, private readonly Scenarios $scenarios, private readonly ?string $file = null) {}

    public function file(): string
    {
        return $this->file ?? $this->flows->dir().'/tour/tour.json';
    }

    /** @return array<string, mixed> */
    public function plan(): array
    {
        if ($this->plan === null) {
            $raw = is_file($this->file()) ? json_decode((string) file_get_contents($this->file()), true) : null;
            $this->plan = is_array($raw) ? $raw : [];
        }

        return $this->plan;
    }

    /** @return list<array{id: string, title: string, flows: list<string>}> */
    public function chapters(): array
    {
        $out = [];
        foreach ((array) ($this->plan()['chapters'] ?? []) as $c) {
            if (is_array($c) && is_string($c['id'] ?? null)) {
                $out[] = ['id' => $c['id'], 'title' => (string) ($c['title'] ?? ''),
                    'flows' => array_values(array_filter((array) ($c['flows'] ?? []), 'is_string'))];
            }
        }

        return $out;
    }

    /** @return array<string, string> flow id => the key of the reason (c_flow_tour) */
    public function cannot(): array
    {
        return array_filter((array) ($this->plan()['cannot'] ?? []), 'is_string');
    }

    /** @return list<string> the flows the tour plays, in order */
    public function order(): array
    {
        $cannot = $this->cannot();
        $out = [];
        foreach ($this->chapters() as $c) {
            foreach ($c['flows'] as $id) {
                if (! isset($cannot[$id]) && $this->flows->get($id) !== null) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    /** The chapter id of a flow, or null. */
    public function chapterOf(string $flow): ?string
    {
        foreach ($this->chapters() as $c) {
            if (in_array($flow, $c['flows'], true)) {
                return $c['id'];
            }
        }

        return null;
    }

    /** The walk the tour plays: the first `prove` walk of the flow's scenario. Null: the flow has none. */
    public function walk(array $def): ?array
    {
        if (! in_array('practice', (array) ($def['modes'] ?? []), true) || ! is_string($def['practice'] ?? null)) {
            return null;
        }
        $walk = ((array) ($this->scenarios->get($def['practice'])['prove'] ?? []))[0] ?? null;

        return is_array($walk) ? $walk : null;
    }

    /**
     * The faults of the tour file against the flow files. Empty: every flow is in exactly one
     * chapter, and every flow has a walk the tour can play or is named in `cannot` with its reason.
     *
     * @return list<string>
     */
    public function faults(): array
    {
        $out = [];
        $all = $this->flows->all();
        $cannot = $this->cannot();
        $seen = [];
        if ($this->chapters() === []) {
            return ['The tour file lists no chapter ('.$this->file().').'];
        }
        $chapterIds = [];
        foreach ($this->chapters() as $c) {
            if (isset($chapterIds[$c['id']])) {
                $out[] = 'Chapter '.$c['id'].' is listed twice.';
            }
            $chapterIds[$c['id']] = true;
            if ($c['title'] === '') {
                $out[] = 'Chapter '.$c['id'].' has no title key.';
            }
            if ($c['flows'] === []) {
                $out[] = 'Chapter '.$c['id'].' lists no flow.';
            }
            foreach ($c['flows'] as $id) {
                if (! isset($all[$id])) {
                    $out[] = 'Chapter '.$c['id'].' names '.$id.', which is no flow file.';

                    continue;
                }
                if (isset($seen[$id])) {
                    $out[] = 'Flow '.$id.' is in two chapters: '.$seen[$id].' and '.$c['id'].'.';
                }
                $seen[$id] = $c['id'];
            }
        }
        foreach ($all as $id => $def) {
            if (! isset($seen[$id])) {
                $out[] = 'Flow '.$id.' is in no chapter of the tour.';

                continue;
            }
            $why = $this->unplayable($def);
            if (isset($cannot[$id])) {
                if ($why === null) {
                    $out[] = 'Flow '.$id.' is named in `cannot`, and the tour can play it. Take it off that list.';
                } elseif (trim($cannot[$id]) === '') {
                    $out[] = 'Flow '.$id.' is named in `cannot` with no reason key.';
                }
            } elseif ($why !== null) {
                $out[] = 'Flow '.$id.' '.$why;
            }
        }
        foreach (array_keys($cannot) as $id) {
            if (! isset($seen[$id])) {
                $out[] = '`cannot` names '.$id.', which is in no chapter.';
            }
        }

        return $out;
    }

    /**
     * Why the tour cannot play a flow, or null when it can. The walk is followed along the path of
     * the flow with no database: every step that needs an answer has one in the walk.
     */
    public function unplayable(array $def): ?string
    {
        if (! in_array('practice', (array) ($def['modes'] ?? []), true)) {
            return 'has no practice mode.';
        }
        $walk = $this->walk($def);
        if ($walk === null) {
            return 'has no `prove` walk the tour can play.';
        }
        $facts = ['mode' => 'practice', 'variant' => null, 'signed_in' => true, 'subject' => ['named' => true]];
        $answers = [];
        $at = FlowPath::path($def, $answers, $facts)[0] ?? null;
        for ($n = 0; $at !== null && $n <= count($def['steps']) + 2; $n++) {
            $step = FlowPath::step($def, $at);
            $kind = (string) ($step['kind'] ?? 'own');
            if ($kind === 'act') {
                $answers[$at] = ['status' => (string) ($walk['expect'][$at] ?? 'accepted')];
            } elseif ($kind === 'check') {
                $values = [];
                foreach ((array) ($step['questions'] ?? []) as $q) {
                    if (! is_string($q['answer'] ?? null)) {
                        return 'has a check question with no right answer at step '.$at.'.';
                    }
                    $values[$q['id']] = $q['answer'];
                }
                $answers[$at] = FlowRuns::grade($step, ['values' => $values]);
            } elseif (array_key_exists($at, (array) ($walk['answers'] ?? []))) {
                $answers[$at] = (array) $walk['answers'][$at];
            } elseif (in_array($kind, ['choice', 'input'], true) && empty($step['optional'])) {
                return 'has a `prove` walk with no answer for step '.$at.': the tour cannot play it.';
            }
            $at = FlowPath::next($def, $at, $answers, $facts);
        }

        return null;
    }

    /**
     * The script of a flow for the page: what the first `prove` walk answers, seals and expects, and
     * the right answers of the check questions (the "watch" mode answers them). An answer that is a
     * text "read.<step>.<path>" is read by the page from what that step read, as the prover reads it.
     *
     * @return array{walk: string, answers: object, sealed: object, expect: object, checks: object}
     */
    public function script(array $def): array
    {
        $walk = $this->walk($def) ?? [];
        $checks = [];
        foreach ((array) ($def['steps'] ?? []) as $s) {
            if (($s['kind'] ?? null) !== 'check') {
                continue;
            }
            foreach ((array) ($s['questions'] ?? []) as $q) {
                $checks[$s['id']][$q['id']] = $q['answer'] ?? null;
            }
        }

        return ['walk' => (string) ($walk['name'] ?? 'walk 1'), 'answers' => (object) (array) ($walk['answers'] ?? []),
            'sealed' => (object) (array) ($walk['sealed'] ?? []), 'expect' => (object) (array) ($walk['expect'] ?? []), 'checks' => (object) $checks];
    }

    /** The flow before and the flow after a flow in the order of the tour, and its place. */
    public function around(string $flow): array
    {
        $order = $this->order();
        $i = array_search($flow, $order, true);
        if ($i === false) {
            return ['index' => -1, 'of' => count($order), 'prev' => null, 'next' => null];
        }

        return ['index' => $i, 'of' => count($order), 'prev' => $order[$i - 1] ?? null, 'next' => $order[$i + 1] ?? null];
    }

    /**
     * The tour runs of a person: flow id => { finished, at, touched }.
     *
     * @return array<string, array{finished: bool, at: ?string, touched: string}>
     */
    public function runs(FlowHolder $holder): array
    {
        if (! FlowRuns::available()) {
            return [];
        }
        $out = [];
        foreach (DB::table(FlowRuns::TABLE)->where('holder', $holder->key)->where('mode', 'practice')->where('subject_ref', self::SUBJECT)
            ->whereIn('flow_id', $this->order())->get(['flow_id', 'at', 'finished_at', 'updated_at']) as $r) {
            $out[(string) $r->flow_id] = ['finished' => $r->finished_at !== null, 'at' => $r->at !== null ? (string) $r->at : null, 'touched' => (string) $r->updated_at];
        }

        return $out;
    }

    /**
     * Where the viewer stopped: the flow of the tour run touched last, or the flow after it when
     * that run is finished. Null: the viewer has not started, or has seen the last flow to its end.
     */
    public function resume(FlowHolder $holder): ?string
    {
        $runs = $this->runs($holder);
        if ($runs === []) {
            return null;
        }
        uasort($runs, fn ($a, $b) => strcmp($b['touched'], $a['touched']));
        $last = array_key_first($runs);

        return $runs[$last]['finished'] ? $this->around($last)['next'] : $last;
    }

    /** True for a tour run. */
    public static function is(object $row): bool
    {
        return ($row->mode ?? null) === 'practice' && (string) ($row->subject_ref ?? '') === self::SUBJECT;
    }
}
