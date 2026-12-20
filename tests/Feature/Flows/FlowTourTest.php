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
 *   - the script of a flow is its first proof walk and the right answers of its check questions.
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

        $all = array_keys((new FlowRegistry(resource_path('flows')))->all());
        $placed = array_merge(...array_column($tour->chapters(), 'flows'));
        sort($placed);
        $this->assertSame($all, $placed, 'Every flow file once.');

        // The flows the tour cannot play today, and why. A change here is a change of the report of the tour.
        $this->assertSame(['first-start' => 'why_first_start', 'meeting-transcript' => 'why_no_practice'], $tour->cannot());
        $this->assertCount(count($all) - 2, $tour->order());
        foreach ($tour->order() as $id) {
            $def = (new FlowRegistry(resource_path('flows')))->get($id);
            $this->assertNull($tour->unplayable($def), $id);
            $this->assertNotNull($tour->walk($def), $id);
        }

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
        $this->assertSame('voice-setup', $tour->order()[0]);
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
            $plan['cannot']['leave-mesh'] = 'why_no_practice';
            unset($plan['cannot']['meeting-transcript']);
            File::put($dir.'/tour.json', json_encode($plan));
            $faults = implode("\n", $this->tour($dir.'/tour.json')->faults());
            $this->assertStringContainsString('Flow add-task is in no chapter of the tour.', $faults);
            $this->assertStringContainsString('Flow chamber-vote is in two chapters', $faults);
            $this->assertStringContainsString('names no-such-flow, which is no flow file', $faults);
            $this->assertStringContainsString('Flow leave-mesh is named in `cannot`, and the tour can play it.', $faults);
            $this->assertStringContainsString('Flow meeting-transcript has no practice mode.', $faults);

            File::put($dir.'/tour.json', '{}');
            $this->assertNotSame([], $this->tour($dir.'/tour.json')->faults());
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_the_script_of_a_flow_is_its_first_proof_walk_and_the_right_answers_of_its_checks(): void
    {
        $def = (new FlowRegistry(resource_path('flows')))->get('chamber-vote');
        $script = $this->tour()->script($def);
        $this->assertSame('pass', $script['walk']);
        $this->assertSame(['value' => 'pass'], ((array) $script['answers'])['branch']);
        $check = collect($def['steps'])->firstWhere('kind', 'check');
        $this->assertSame(array_column($check['questions'], 'answer', 'id'), ((array) $script['checks'])[$check['id']]);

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
}
