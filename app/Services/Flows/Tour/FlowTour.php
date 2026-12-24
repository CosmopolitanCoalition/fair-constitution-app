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
 * THE SCRIPT. The tour writes no second script. The script of a flow is a `prove` walk of its
 * scenario (Practice/PracticeProver has the contract): the sample answers and the sealed values of
 * its acts.
 *
 * EVERY BRANCH (work row W-1029). A scenario with more than one walk holds the other branches of
 * the flow: a refusal, a second choice, another role. The tour plays each walk, one after another
 * (stops()). Each walk is a tour run of its own (subject()). The catalogue c_flow_tour names each
 * branch in plain words (walkKey()). A walk may name the `variant` of the flow it follows.
 *
 * THE CHECK QUESTIONS (work row W-1030). A passed check of a practice run is recorded and may
 * complete the training of an office (Practice/PracticeCompletions, Practice/PracticeTraining). The
 * right answers never go to a page. In "watch" the page asks the node to answer the check step of a
 * tour run (FlowRuns::answer with { watch: true }); the node keeps a passed check with no values.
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

    /** The name of a walk in an address and in a subject. */
    public const WALK = '/^[a-z][a-z0-9-]{0,39}$/';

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

    /**
     * The walks of a flow, in the order of its scenario. Empty: the flow has no practice or no walk.
     *
     * @return list<array<string, mixed>>
     */
    public function walks(array $def): array
    {
        if (! in_array('practice', (array) ($def['modes'] ?? []), true) || ! is_string($def['practice'] ?? null)) {
            return [];
        }
        $out = [];
        foreach (array_values(array_filter((array) ($this->scenarios->get($def['practice'])['prove'] ?? []), 'is_array')) as $i => $w) {
            $out[] = ['name' => is_string($w['name'] ?? null) ? $w['name'] : 'walk-'.($i + 1)] + $w;
        }

        return $out;
    }

    /** A walk of a flow by its name; with no name, the first walk. Null: the flow has none of that name. */
    public function walk(array $def, ?string $name = null): ?array
    {
        foreach ($this->walks($def) as $w) {
            if ($name === null || $w['name'] === $name) {
                return $w;
            }
        }

        return null;
    }

    /** The subject of the tour run of a walk: the first walk keeps the plain subject. */
    public function subject(array $def, ?string $name = null): string
    {
        $first = $this->walks($def)[0]['name'] ?? null;

        return $name === null || $name === $first ? self::SUBJECT : self::SUBJECT.':'.$name;
    }

    /** The key of the plain words of a branch in the catalogue c_flow_tour. */
    public static function walkKey(string $flow, string $walk): string
    {
        return 'walk_'.str_replace('-', '_', $flow).'__'.str_replace('-', '_', $walk);
    }

    /**
     * Every stop of the tour in order: each walk of each flow the tour plays.
     *
     * @return list<array{flow: string, walk: string, n: int, of: int}>
     */
    public function stops(): array
    {
        $out = [];
        foreach ($this->order() as $id) {
            $walks = $this->walks((array) $this->flows->get($id));
            foreach ($walks as $i => $w) {
                $out[] = ['flow' => $id, 'walk' => (string) $w['name'], 'n' => $i, 'of' => count($walks)];
            }
        }

        return $out;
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
            return [__('The tour file lists no chapter (:file).', ['file' => $this->file()])];
        }
        $chapterIds = [];
        foreach ($this->chapters() as $c) {
            if (isset($chapterIds[$c['id']])) {
                $out[] = __('Chapter :id is listed twice.', ['id' => $c['id']]);
            }
            $chapterIds[$c['id']] = true;
            if ($c['title'] === '') {
                $out[] = __('Chapter :id has no title key.', ['id' => $c['id']]);
            }
            if ($c['flows'] === []) {
                $out[] = __('Chapter :id lists no flow.', ['id' => $c['id']]);
            }
            foreach ($c['flows'] as $id) {
                if (! isset($all[$id])) {
                    $out[] = __('Chapter :id names :id_2, which is no flow file.', ['id' => $c['id'], 'id_2' => $id]);

                    continue;
                }
                if (isset($seen[$id])) {
                    $out[] = __('Flow :id is in two chapters: :seen and :id_2.', ['id' => $id, 'seen' => $seen[$id], 'id_2' => $c['id']]);
                }
                $seen[$id] = $c['id'];
            }
        }
        foreach ($all as $id => $def) {
            if (! isset($seen[$id])) {
                $out[] = __('Flow :id is in no chapter of the tour.', ['id' => $id]);

                continue;
            }
            $why = $this->unplayable($def);
            if (isset($cannot[$id])) {
                if ($why === null) {
                    $out[] = __('Flow :id is named in `cannot`, and the tour can play it. Take it off that list.', ['id' => $id]);
                } elseif (trim($cannot[$id]) === '') {
                    $out[] = __('Flow :id is named in `cannot` with no reason key.', ['id' => $id]);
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

    /** The file of the page families: each family of pages with its tours, or the reason it has none. */
    public function pagesFile(): string
    {
        return dirname($this->file()).'/pages.json';
    }

    /**
     * Work row W-1024: the page families of the box. A family is a folder of resources/js/Pages
     * (the pages that lie in no folder are the family "top").
     *
     * @return list<string>
     */
    public function pageFamilies(?string $pagesDir = null): array
    {
        $dir = $pagesDir ?? resource_path('js/Pages');
        $out = [];
        foreach (glob($dir.'/*', GLOB_ONLYDIR) ?: [] as $d) {
            $out[] = basename($d);
        }
        if ((glob($dir.'/*.vue') ?: []) !== []) {
            $out[] = 'top';
        }
        sort($out);

        return $out;
    }

    /**
     * Work row W-1024: the faults of the page-family file (tour/pages.json) against the built pages.
     * Empty: every built page family names a flow of the tour that shows it (`tours`), or a reason
     * it has no tour (`reason`, with `kind`: "tool" for a page that is no procedure of a person,
     * "open" for a family that waits for a guide). A family with no tour and no reason is a fault.
     *
     * @return list<string>
     */
    public function pageFaults(?string $pagesDir = null): array
    {
        $raw = is_file($this->pagesFile()) ? json_decode((string) file_get_contents($this->pagesFile()), true) : null;
        $listed = is_array($raw['families'] ?? null) ? $raw['families'] : null;
        if ($listed === null) {
            return [__('The page-family file lists no family (:pages_file).', ['pages_file' => $this->pagesFile()])];
        }
        $out = [];
        $order = $this->order();
        $built = $this->pageFamilies($pagesDir);
        foreach ($built as $family) {
            $entry = $listed[$family] ?? null;
            if (! is_array($entry)) {
                $out[] = __('Page family :family has no tour and no listed reason.', ['family' => $family]);

                continue;
            }
            $tours = array_values(array_filter((array) ($entry['tours'] ?? []), 'is_string'));
            $reason = is_string($entry['reason'] ?? null) ? trim($entry['reason']) : '';
            if ($tours === [] && $reason === '') {
                $out[] = __('Page family :family has no tour and no listed reason.', ['family' => $family]);
            }
            if ($tours === [] && $reason !== '' && ! in_array($entry['kind'] ?? null, ['tool', 'open'], true)) {
                $out[] = __('Page family :family has a reason with no kind (tool or open).', ['family' => $family]);
            }
            foreach ($tours as $id) {
                if (! in_array($id, $order, true)) {
                    $out[] = __('Page family :family names :id, which the tour does not play.', ['family' => $family, 'id' => $id]);
                }
            }
        }
        foreach (array_keys($listed) as $family) {
            if (! in_array($family, $built, true)) {
                $out[] = __('The page-family file names :family, which is no folder of the pages.', ['family' => $family]);
            }
        }

        return $out;
    }

    /**
     * The page families by state, for the report of `tour:prove`.
     *
     * @return array{toured: list<string>, tool: list<string>, open: list<string>}
     */
    public function pageReport(): array
    {
        $raw = is_file($this->pagesFile()) ? json_decode((string) file_get_contents($this->pagesFile()), true) : null;
        $out = ['toured' => [], 'tool' => [], 'open' => []];
        foreach ((array) ($raw['families'] ?? []) as $family => $entry) {
            $key = (array) ($entry['tours'] ?? []) !== [] ? 'toured' : (($entry['kind'] ?? null) === 'tool' ? 'tool' : 'open');
            $out[$key][] = (string) $family;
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
        $walks = $this->walks($def);
        if ($walks === []) {
            return 'has no `prove` walk the tour can play.';
        }
        $variants = (array) ($def['variants'] ?? []);
        foreach ($walks as $walk) {
            if (isset($walk['variant']) && ! in_array($walk['variant'], $variants, true)) {
                return 'has a `prove` walk '.$walk['name'].' that names a variant the flow does not have.';
            }
            $facts = ['mode' => 'practice', 'variant' => is_string($walk['variant'] ?? null) ? $walk['variant'] : null, 'signed_in' => true, 'subject' => ['named' => true]];
            $answers = [];
            $at = FlowPath::path($def, $answers, $facts)[0] ?? null;
            if ($at === null) {
                return 'has a `prove` walk '.$walk['name'].' that shows no step.';
            }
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
                // The page goes on only when the rule of the step holds (FlowRuns::next).
                if (empty($step['optional']) && ! FlowPath::canGoOn($def, $at, $answers, $facts)) {
                    return 'has a `prove` walk '.$walk['name'].' whose answer does not let step '.$at.' go on.';
                }
                $at = FlowPath::next($def, $at, $answers, $facts);
            }
        }

        return null;
    }

    /**
     * The script of a walk of a flow for the page: what the walk answers, seals and expects. An
     * answer that is a text "read.<step>.<path>" is read by the page from what that step read, as
     * the prover reads it. The right answers of the check questions are NOT in it (work row W-1030):
     * `checks` lists the ids of the check steps only, and the node answers them in "watch".
     *
     * @return array{walk: string, answers: object, sealed: object, expect: object, checks: list<string>}
     */
    public function script(array $def, ?string $name = null): array
    {
        $walk = Scenarios::walkWords($this->walk($def, $name) ?? []); // the sample answers in the language of the viewer
        $checks = [];
        foreach ((array) ($def['steps'] ?? []) as $s) {
            if (($s['kind'] ?? null) === 'check') {
                $checks[] = (string) $s['id'];
            }
        }

        return ['walk' => (string) ($walk['name'] ?? 'walk-1'), 'answers' => (object) (array) ($walk['answers'] ?? []),
            'sealed' => (object) (array) ($walk['sealed'] ?? []), 'expect' => (object) (array) ($walk['expect'] ?? []), 'checks' => $checks];
    }

    /**
     * The stop before and the stop after a walk of a flow, and the place of the flow in the tour.
     * `index` and `of` count the flows; `walk_index` and `walk_of` count the branches of this flow.
     */
    public function around(string $flow, ?string $walk = null): array
    {
        $order = $this->order();
        $i = array_search($flow, $order, true);
        $none = ['index' => -1, 'of' => count($order), 'prev' => null, 'next' => null, 'prev_stop' => null, 'next_stop' => null, 'walk' => null, 'walk_index' => 0, 'walk_of' => 0];
        if ($i === false) {
            return $none;
        }
        $stops = $this->stops();
        $at = null;
        foreach ($stops as $k => $s) {
            if ($s['flow'] === $flow && ($walk === null || $s['walk'] === $walk)) {
                $at = $k;
                break;
            }
        }
        if ($at === null) {
            return $none;
        }

        return ['index' => $i, 'of' => count($order), 'prev' => $order[$i - 1] ?? null, 'next' => $order[$i + 1] ?? null,
            'prev_stop' => $stops[$at - 1] ?? null, 'next_stop' => $stops[$at + 1] ?? null,
            'walk' => $stops[$at]['walk'], 'walk_index' => $stops[$at]['n'], 'walk_of' => $stops[$at]['of']];
    }

    /**
     * The tour runs of a person: flow id => { finished, at, touched, walks }. `finished`: every
     * branch of the flow was seen to its end. `walks`: walk name => { finished, at, touched }.
     *
     * @return array<string, array{finished: bool, at: ?string, touched: string, walks: array<string, array{finished: bool, at: ?string, touched: string}>}>
     */
    public function runs(FlowHolder $holder): array
    {
        if (! FlowRuns::available()) {
            return [];
        }
        $out = [];
        foreach (DB::table(FlowRuns::TABLE)->where('holder', $holder->key)->where('mode', 'practice')
            ->where(fn ($q) => $q->where('subject_ref', self::SUBJECT)->orWhere('subject_ref', 'like', self::SUBJECT.':%'))
            ->whereIn('flow_id', $this->order())->get(['flow_id', 'subject_ref', 'at', 'finished_at', 'updated_at']) as $r) {
            $flow = (string) $r->flow_id;
            $walks = $this->walks((array) $this->flows->get($flow));
            $name = (string) $r->subject_ref === self::SUBJECT ? ($walks[0]['name'] ?? null) : substr((string) $r->subject_ref, strlen(self::SUBJECT) + 1);
            if ($name === null || ! in_array($name, array_column($walks, 'name'), true)) {
                continue;
            }
            $out[$flow]['walks'][$name] = ['finished' => $r->finished_at !== null, 'at' => $r->at !== null ? (string) $r->at : null, 'touched' => (string) $r->updated_at];
        }
        foreach ($out as $flow => $o) {
            $walks = $this->walks((array) $this->flows->get($flow));
            $last = collect($o['walks'])->sortByDesc('touched')->first();
            $out[$flow] = ['finished' => count($o['walks']) === count($walks) && collect($o['walks'])->every(fn ($w) => $w['finished']),
                'at' => $last['at'], 'touched' => $last['touched'], 'walks' => $o['walks']];
        }

        return $out;
    }

    /**
     * Where the viewer stopped: the stop of the tour run touched last, or the stop after it when
     * that run is finished. Null: the viewer has not started, or has seen the last stop to its end.
     *
     * @return array{flow: string, walk: string, n: int, of: int}|null
     */
    public function resumeStop(FlowHolder $holder): ?array
    {
        // The run touched last. Two runs touched in the same second: the later stop of the tour.
        $place = [];
        foreach ($this->stops() as $k => $stop) {
            $place[$stop['flow'].' '.$stop['walk']] = $k;
        }
        $last = null;
        foreach ($this->runs($holder) as $flow => $r) {
            foreach ($r['walks'] as $name => $w) {
                $w += ['flow' => $flow, 'walk' => $name, 'place' => $place[$flow.' '.$name] ?? -1];
                $order = $last === null ? 1 : (strcmp($w['touched'], $last['touched']) ?: $w['place'] <=> $last['place']);
                if ($order > 0) {
                    $last = $w;
                }
            }
        }
        if ($last === null) {
            return null;
        }
        $around = $this->around($last['flow'], $last['walk']);
        if ($last['finished']) {
            return $around['next_stop'];
        }

        return ['flow' => $last['flow'], 'walk' => $last['walk'], 'n' => $around['walk_index'], 'of' => $around['walk_of']];
    }

    /** The flow where the viewer stopped (resumeStop), or null. */
    public function resume(FlowHolder $holder): ?string
    {
        return $this->resumeStop($holder)['flow'] ?? null;
    }

    /** True for a tour run. */
    public static function is(object $row): bool
    {
        $subject = (string) ($row->subject_ref ?? '');

        return ($row->mode ?? null) === 'practice' && ($subject === self::SUBJECT || str_starts_with($subject, self::SUBJECT.':'));
    }
}
