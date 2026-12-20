<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Tour\FlowTour;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Work row W-1028: the tour plays the first start and the meeting-transcript guide.
 *
 *   - both flows have a practice mode, a lawful file and a lawful scenario;
 *   - the proof walks of both run and leave no row; the audit chain head is unchanged;
 *   - a practice answer of a server step of the first start makes nothing real: no setting of the
 *     person, of the session or of the box changes; the node keeps the answer in the practice run only;
 *   - the tour page of the first start plays the walk of a new box on a tour run with that variant;
 *   - the practice act of the meeting-transcript guide leaves no caption choice.
 *
 * FlowPracticeProofTest walks every other practice flow and leaves these two to this test (WALKS).
 */
class TourGateFlowsTest extends TestCase
{
    use CivicFlowFixture;

    public const WALKS = ['first-start', 'meeting-transcript'];

    private const TRANSCRIPT_TABLES = ['meeting_caption_choices', 'meeting_transcript_translations', 'meeting_transcript_chunks', 'meeting_transcript_segments', 'meeting_transcripts'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic([]);
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2027_01_17_100000_create_meeting_transcripts_tables.php'))->up();
    }

    protected function tearDown(): void
    {
        foreach (self::TRANSCRIPT_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_both_flows_are_lawful_practice_flows_and_their_proof_walks_leave_nothing(): void
    {
        $ann = $this->person('Ann');
        $prover = app(PracticeProver::class);
        $this->assertSame([], $prover->guard());
        $flows = array_intersect_key($prover->practiceFlows(), array_flip(self::WALKS));
        $this->assertSame(self::WALKS, array_keys($flows));
        $before = $this->everything();
        $head = $this->chainHead();
        $lines = [];
        foreach ($flows as $def) {
            $this->assertSame([], app(FlowValidator::class)->validate($def, $def['id'].'.json'), $def['id']);
            $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)), $def['id']);
            $this->assertNull(app(FlowTour::class)->unplayable($def), $def['id']);
            array_push($lines, ...$prover->flow($def, $ann));
            array_push($lines, ...$prover->tour($def, $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode($failed, JSON_PRETTY_PRINT));
        // Every branch of the first start was walked: a new box, a box that joins, a restore, a new person.
        $walks = array_values(array_unique(array_column(array_filter($lines, fn ($l) => $l['flow'] === 'first-start'), 'walk')));
        $this->assertSame(['new-box', 'join-a-box', 'restore-a-backup', 'new-person'], $walks);
        // The walk of a new box shows the screens of a box before any account, and every extra step.
        $steps = array_column(array_filter($lines, fn ($l) => $l['flow'] === 'first-start' && $l['walk'] === 'new-box'), 'step');
        foreach (['welcome', 'language', 'assistant', 'voice', 'start', 'who', 'home', 'uses', 'where', 'places', 'ready', 'accounts', 'people', 'reach', 'orgstart', 'community', 'done'] as $step) {
            $this->assertContains($step, $steps, $step);
        }
        $restore = array_column(array_filter($lines, fn ($l) => $l['flow'] === 'first-start' && $l['walk'] === 'restore-a-backup'), 'step');
        $this->assertContains('restore', $restore);
        $this->assertNotContains('who', $restore);
        $this->assertSame($before, $this->everything(), 'A proof walk leaves no row.');
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('flow_runs')->count());
        $this->assertSame(0, DB::table('meeting_caption_choices')->count());
    }

    public function test_a_practice_answer_of_the_first_start_makes_nothing_real(): void
    {
        $ann = $this->person('Ann');
        DB::table('users')->where('id', $ann->id)->update(['locale' => 'en']);
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        // The tour page of the first start: the walk of a new box, on a tour run that follows the box list.
        $this->get('/tour/flows/first-start')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Flows/Run')
            ->where('run.mode', 'practice')->where('run.subject', 'tour')->where('run.variant', 'box')->where('run.at', 'welcome')
            ->where('tour.flow', 'first-start')->where('tour.index', 0)->where('tour.walk', 'new-box')->where('tour.walk_of', 4)
            ->where('tour.walks.2.label', 'walk_first_start__restore_a_backup')
            ->where('tour.next_stop', ['flow' => 'first-start', 'walk' => 'join-a-box'])
            ->where('tour.script.answers.start', ['choice' => 'new']));
        $path = $this->getJson('/api/flows/first-start?mode=practice&subject=tour')->assertOk()->json('path');
        $this->assertContains('who', $path);
        $this->assertContains('start', $path);

        // A server step in practice: the node keeps the answer in the practice run and writes no setting.
        $q = '?mode=practice&subject=tour';
        $this->putJson('/api/flows/first-start/answer'.$q, ['step' => 'language', 'answer' => ['locale' => 'fr']])->assertOk()
            ->assertJsonPath('answers.language.locale', 'fr');
        $this->putJson('/api/flows/first-start/answer'.$q, ['step' => 'look', 'answer' => ['theme' => 'dark', 'contrast' => 'high']])->assertOk()
            ->assertJsonPath('answers.look.theme', 'dark');
        $this->putJson('/api/flows/first-start/answer'.$q, ['step' => 'assistant', 'answer' => ['mode' => 'voice']])->assertOk();
        $this->putJson('/api/flows/first-start/answer'.$q, ['step' => 'start', 'answer' => ['choice' => 'new']])->assertOk();
        // The two sound buttons (an extra answer of the flow) are kept in the practice run only.
        $this->putJson('/api/flows/first-start/answer'.$q, ['step' => 'sound', 'answer' => ['all' => false, 'music' => false]])->assertOk();
        $this->assertSame('en', (string) DB::table('users')->where('id', $ann->id)->value('locale'), 'The language of the person did not change.');
        $this->assertNotSame('fr', session('locale'));
        $this->assertSame($before, $this->everything(), 'A practice answer of the first start leaves no row and changes none.');
        $this->assertSame($head, $this->chainHead());

        // The walk plays to its last step through the flow API; the finished tour run records no completion.
        $def = app(FlowRegistry::class)->get('first-start');
        $script = (array) app(FlowTour::class)->script($def, 'new-box');
        $state = $this->getJson('/api/flows/first-start'.$q)->assertOk()->json();
        $seen = [];
        for ($n = 0; ! $state['finished'] && $n < 40; $n++) {
            $at = $state['at'];
            $seen[] = $at;
            $step = collect($def['steps'])->firstWhere('id', $at);
            $answer = ((array) $script['answers'])[$at] ?? null;
            if ($answer !== null) {
                $this->putJson('/api/flows/first-start/answer'.$q, ['step' => $at, 'answer' => $answer])->assertOk();
            }
            $skip = ! empty($step['optional']) && $answer === null && ! isset($state['answers'][$at]);
            $state = $this->postJson('/api/flows/first-start/next'.$q, ['from' => $at] + ($skip ? ['skip' => true] : []))->assertOk()->json();
        }
        $this->assertTrue($state['finished']);
        $this->assertSame('done', end($seen));
        $this->assertContains('community', $seen);
        $this->assertSame(0, DB::table('flow_completions')->count());
        $this->assertSame($before, $this->everything());
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(['flow' => 'first-start', 'walk' => 'join-a-box', 'n' => 1, 'of' => 4], app(FlowTour::class)->resumeStop(FlowHolder::person($ann)));
    }

    public function test_the_practice_act_of_the_meeting_transcript_guide_leaves_no_caption_choice(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $q = '?mode=practice&subject=tour';
        $this->get('/tour/flows/meeting-transcript')->assertOk()->assertInertia(fn (Assert $p) => $p->where('run.mode', 'practice')->where('tour.walk', 'spoken-language')
            ->where('tour.script.checks', ['check'])->missing('definition.steps.7.questions.0.answer'));
        $state = $this->getJson('/api/flows/meeting-transcript'.$q)->assertOk()->json();
        for ($n = 0; ! $state['finished'] && $n < 20; $n++) {
            $at = $state['at'];
            if ($at === 'language') {
                $this->putJson('/api/flows/meeting-transcript/answer'.$q, ['step' => $at, 'answer' => ['value' => 'spoken']])->assertOk();
            } elseif ($at === 'save') {
                $this->postJson('/api/flows/meeting-transcript/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
            } elseif ($at === 'check') {
                $this->putJson('/api/flows/meeting-transcript/answer'.$q, ['step' => $at, 'answer' => ['watch' => true]])->assertOk()->assertJsonPath('answers.check.passed', true);
            }
            $state = $this->postJson('/api/flows/meeting-transcript/next'.$q, ['from' => $at])->assertOk()->json();
        }
        $this->assertTrue($state['finished']);
        $this->assertSame(0, DB::table('meeting_caption_choices')->count(), 'The practice act saved no caption language.');
        $this->assertSame(0, DB::table('flow_completions')->count());
        $this->assertSame($before, $this->everything());
    }
}
