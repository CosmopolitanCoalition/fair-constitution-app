<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Tour\FlowTour;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane T1: the order and the coverage of the grand tour (resources/flows/tour/tour.json).
 *
 *   - every flow file is in exactly one chapter;
 *   - every flow has a `prove` walk the tour can play (the first walk of its scenario answers every
 *     step on its path that needs an answer), or is named in `cannot` with a reason the page holds;
 *   - a flow named in `cannot` that the tour can play is a fault: the list never hides a playable flow;
 *   - the chapters come in the order a first-time viewer sees them;
 *   - the script of a flow is a proof walk; it holds no right answer of a check question (W-1030);
 *   - every walk of a flow is a stop of the tour and has its plain words (W-1029);
 *   - every built page family has a tour or a listed reason (W-1024).
 *
 * Reads files only. No database. The play of the tour on a database: FlowPracticeTest (the page and
 * the run) and FlowPracticeProofTest (`tour:prove`).
 */
class FlowTourTest extends TestCase
{
    private function tour(?string $file = null): FlowTour
    {
        return new FlowTour(new FlowRegistry(resource_path('flows')), new Scenarios(resource_path('flows/scenarios')), $file);
    }

    public function test_every_flow_is_in_exactly_one_chapter_and_has_a_walk_the_tour_can_play_or_a_reason(): void
    {
        $tour = $this->tour();
        $this->assertSame([], $tour->faults());
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_tour.json')), true);

        $all = array_keys((new FlowRegistry(resource_path('flows')))->all());
        $placed = array_merge(...array_column($tour->chapters(), 'flows'));
        sort($placed);
        $this->assertSame($all, $placed, 'Every flow file once.');

        // Work row W-1028: the tour plays every flow file. A flow named here is a change of the report of the tour.
        $this->assertSame([], $tour->cannot());
        $this->assertCount(count($all), $tour->order());
        foreach ($tour->order() as $id) {
            $def = (new FlowRegistry(resource_path('flows')))->get($id);
            $this->assertNull($tour->unplayable($def), $id);
            $this->assertNotNull($tour->walk($def), $id);
            // Work row W-1029: every branch of a flow with more than one has its plain words.
            $walks = $tour->walks($def);
            foreach (count($walks) > 1 ? $walks : [] as $w) {
                $this->assertArrayHasKey(FlowTour::walkKey($id, $w['name']), $words, $id.' '.$w['name']);
            }
        }
        // Every walk of every flow is a stop, in the order of the tour; the first walk keeps the plain subject.
        $stops = $tour->stops();
        $this->assertSame(array_sum(array_map(fn ($id) => count($tour->walks((new FlowRegistry(resource_path('flows')))->get($id))), $tour->order())), count($stops));
        $this->assertGreaterThan(count($tour->order()), count($stops));
        $task = (new FlowRegistry(resource_path('flows')))->get('add-task');
        $this->assertSame('tour', $tour->subject($task));
        $this->assertSame('tour', $tour->subject($task, 'no-day'));
        $this->assertSame('tour:tomorrow', $tour->subject($task, 'tomorrow'));
        $this->assertSame('tomorrow', $tour->walk($task, 'tomorrow')['name']);
        $this->assertNull($tour->walk($task, 'no-such-walk'));
        $around = $tour->around('add-task', 'no-day');
        $this->assertSame(['flow' => 'add-task', 'walk' => 'tomorrow', 'n' => 1, 'of' => 2], $around['next_stop']);
        $this->assertSame('calendar-event', $tour->around('add-task', 'tomorrow')['next_stop']['flow']);
        $this->assertTrue(FlowTour::is((object) ['mode' => 'practice', 'subject_ref' => 'tour:tomorrow']));
        $this->assertFalse(FlowTour::is((object) ['mode' => 'practice', 'subject_ref' => 'tourist']));

        // The words of the page: each chapter title and each reason is a key of the tour catalogue.
        $words = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_tour.json')), true);
        foreach ($tour->chapters() as $c) {
            $this->assertArrayHasKey($c['title'], $words, $c['id']);
        }
        foreach ($tour->cannot() as $why) {
            $this->assertArrayHasKey($why, $words);
        }
    }

    public function test_the_chapters_come_in_the_order_of_a_first_time_viewer(): void
    {
        $this->assertSame(['box', 'household', 'resident', 'legislator', 'speaker', 'executive', 'governor', 'elections', 'judge', 'advocate', 'juror',
            'organizations', 'mesh'], array_column($this->tour()->chapters(), 'id'));
        $tour = $this->tour();
        $this->assertSame('first-start', $tour->order()[0]);
        $this->assertSame('leave-mesh', $tour->order()[count($tour->order()) - 1]);
        $around = $tour->around('chamber-vote');
        $this->assertSame('make-agreement', $around['prev']);
        $this->assertSame('propose-bill', $around['next']);
        $this->assertSame('legislator', $tour->chapterOf('chamber-vote'));
        $this->assertNull($tour->around('leave-mesh')['next']);
    }

    public function test_a_tour_file_that_misses_a_flow_names_one_twice_or_hides_a_playable_flow_is_a_fault(): void
    {
        $dir = storage_path('framework/testing/tour-'.Str::random(8));
        File::ensureDirectoryExists($dir);
        try {
            $plan = json_decode((string) file_get_contents(resource_path('flows/tour/tour.json')), true);
            // add-task leaves its chapter; chamber-vote is in two; leave-mesh is said to be unplayable; a flow that does not exist.
            $plan['chapters'][1]['flows'] = array_values(array_diff($plan['chapters'][1]['flows'], ['add-task']));
            $plan['chapters'][0]['flows'][] = 'chamber-vote';
            $plan['chapters'][0]['flows'][] = 'no-such-flow';
            $plan['cannot'] = ['leave-mesh' => 'why_no_practice'];
            File::put($dir.'/tour.json', json_encode($plan));
            $faults = implode("\n", $this->tour($dir.'/tour.json')->faults());
            $this->assertStringContainsString('Flow add-task is in no chapter of the tour.', $faults);
            $this->assertStringContainsString('Flow chamber-vote is in two chapters', $faults);
            $this->assertStringContainsString('names no-such-flow, which is no flow file', $faults);
            $this->assertStringContainsString('Flow leave-mesh is named in `cannot`, and the tour can play it.', $faults);
            // A flow with no practice mode that the file does not name in `cannot` is a fault.
            $flows = $dir.'/flows';
            File::ensureDirectoryExists($flows.'/tour');
            $def = json_decode((string) file_get_contents(resource_path('flows/add-task.json')), true);
            $def['modes'] = ['real'];
            $def['practice'] = null;
            File::put($flows.'/add-task.json', json_encode($def));
            File::put($flows.'/tour/tour.json', json_encode(['chapters' => [['id' => 'household', 'title' => 'ch_household', 'flows' => ['add-task']]], 'cannot' => []]));
            $bare = new FlowTour(new FlowRegistry($flows), new Scenarios(resource_path('flows/scenarios')));
            $this->assertStringContainsString('Flow add-task has no practice mode.', implode("\n", $bare->faults()));

            File::put($dir.'/tour.json', '{}');
            $this->assertNotSame([], $this->tour($dir.'/tour.json')->faults());
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_the_script_of_a_flow_is_a_proof_walk_and_holds_no_right_answer_of_its_checks(): void
    {
        $def = (new FlowRegistry(resource_path('flows')))->get('chamber-vote');
        $script = $this->tour()->script($def);
        $this->assertSame('pass', $script['walk']);
        $this->assertSame(['value' => 'pass'], ((array) $script['answers'])['branch']);
        // Work row W-1029: the script of another branch is its own walk.
        $second = $this->tour()->script($def, 'quorum');
        $this->assertSame('quorum', $second['walk']);
        $this->assertSame(['value' => 'quorum'], ((array) $second['answers'])['branch']);
        // Work row W-1030: the script names the check steps and holds no right answer.
        $check = collect($def['steps'])->firstWhere('kind', 'check');
        $this->assertSame([$check['id']], $script['checks']);
        foreach ((new FlowRegistry(resource_path('flows')))->all() as $id => $flow) {
            $text = json_encode($this->tour()->script($flow));
            foreach ((array) $flow['steps'] as $s) {
                if (($s['kind'] ?? null) === 'check') {
                    $this->assertStringNotContainsString(json_encode(array_column($s['questions'], 'answer', 'id')), $text, $id);
                }
            }
        }

        // A walk with no answer for a step that needs one: the tour cannot play it, and says where.
        $walk = $this->tour()->walk($def);
        $this->assertNotNull($walk);
        $dir = storage_path('framework/testing/tour-'.Str::random(8));
        File::ensureDirectoryExists($dir.'/scenarios');
        try {
            File::copy(resource_path('flows/chamber-vote.json'), $dir.'/chamber-vote.json');
            $s = json_decode((string) file_get_contents(resource_path('flows/scenarios/sample-chamber.json')), true);
            unset($s['prove'][0]['answers']['value']);
            File::put($dir.'/scenarios/sample-chamber.json', json_encode($s));
            $tour = new FlowTour(new FlowRegistry($dir), new Scenarios($dir.'/scenarios'));
            $this->assertStringContainsString('no answer for step value', (string) $tour->unplayable($def));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** Work row W-1024: a built page family with no tour and no listed reason is a fault. */
    public function test_every_built_page_family_has_a_tour_or_a_listed_reason(): void
    {
        $tour = $this->tour();
        $this->assertSame([], $tour->pageFaults());
        $families = $tour->pageFamilies();
        $this->assertContains('Legislature', $families);
        $this->assertContains('top', $families);
        $report = $tour->pageReport();
        $this->assertSame($families, collect($report)->flatten()->sort()->values()->all(), 'Every family is in one state.');

        // A new folder of pages with no entry, a tour the tour does not play, a reason with no kind, a family that is gone.
        $dir = storage_path('framework/testing/tour-'.Str::random(8));
        File::ensureDirectoryExists($dir.'/pages/Legislature');
        File::ensureDirectoryExists($dir.'/pages/NewFamily');
        File::ensureDirectoryExists($dir.'/pages/Tools');
        File::ensureDirectoryExists($dir.'/pages/Bare');
        try {
            File::copy(resource_path('flows/tour/tour.json'), $dir.'/tour.json');
            File::put($dir.'/pages.json', json_encode(['families' => [
                'Legislature' => ['tours' => ['chamber-vote', 'no-such-flow']],
                'Tools' => ['reason' => 'A tool of the desk.'],
                'Bare' => ['tours' => []],
                'Gone' => ['reason' => 'Removed.', 'kind' => 'tool'],
            ]]));
            $faults = implode("\n", $this->tour($dir.'/tour.json')->pageFaults($dir.'/pages'));
            $this->assertStringContainsString('Page family NewFamily has no tour and no listed reason.', $faults);
            $this->assertStringContainsString('Page family Bare has no tour and no listed reason.', $faults);
            $this->assertStringContainsString('Page family Legislature names no-such-flow, which the tour does not play.', $faults);
            $this->assertStringContainsString('Page family Tools has a reason with no kind', $faults);
            $this->assertStringContainsString('names Gone, which is no folder of the pages', $faults);
            $this->assertStringNotContainsString('chamber-vote', $faults);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
