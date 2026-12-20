<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\HallGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0875: the guided flow `speak-in-hall` (a resident speaks in the public hall of their
 * place and files the statement as testimony, F-SOC-002).
 *
 *   - the flow file and its scenario are sound, every line key of the guide has its words, and the
 *     flow has its place in the tour;
 *   - practice in the sample town: the statement opens a thread in the hall (F-SOC-001) and is
 *     sealed as testimony (F-SOC-002); the hall read lists it as sealed. Then nothing stays;
 *   - real mode: a resident files testimony through the flow, and the hall page lists the thread as
 *     sealed, with the record in the public register;
 *   - real mode: a person who does not live in the place is told why and writes nothing.
 */
class SpeakInHallFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    private const SPEAK = ['title' => 'Benches for the square', 'body' => 'The square needs more benches and shade for older residents.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
        $this->pgTables(['social_spaces', 'social_subforums', 'social_threads', 'social_posts', 'social_profiles', 'public_records']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('speak-in-hall');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(HallGuide::KEYS);
        $this->assertSame(['R-03'], $def['audience']);
        $tour = json_decode((string) file_get_contents(resource_path('flows/tour/tour.json')), true);
        $resident = collect($tour['chapters'])->firstWhere('id', 'resident');
        $this->assertContains('speak-in-hall', $resident['flows']);
        // The step that says what the public square may remove, and why (the F-SOC-003 carve-out).
        $remove = collect($def['steps'])->firstWhere('id', 'remove');
        $this->assertSame(['founding:I'], $remove['cite']);
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_more.json')), true);
        $this->assertStringContainsString('judicial order', $catalogue['hl_remove_lede']);
    }

    public function test_practice_speaks_and_files_testimony_in_the_sample_hall_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('speak-in-hall', self::P, ['speak' => self::SPEAK, 'check' => $this->checks('speak-in-hall')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $hall = $walk['reads']['hall'];
        $this->assertTrue($hall['may_act'], json_encode($hall));
        $this->assertContains('hl_empty', $this->keys($hall));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-SOC-002', $act['form']);
        $this->assertTrue($act['practice']);
        $shown = $walk['reads']['shown'];
        $this->assertTrue($shown['sealed'], json_encode($shown));
        $this->assertSame(self::SPEAK['title'], $this->line($shown, 'hl_mine')['args']['title']);
        $this->assertContains('hl_mine_sealed', $this->keys($shown));
        $this->postJson('/api/flows/speak-in-hall/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('social_threads')->count());
        $this->assertSame(0, DB::table('public_records')->count());
    }

    public function test_a_resident_files_testimony_through_the_flow_and_it_shows_in_the_hall(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $this->actingAs($ann);

        $walk = $this->walkMore('speak-in-hall', '?subject=jurisdiction:'.$place, ['speak' => self::SPEAK], 'check');
        $this->assertTrue($walk['reads']['hall']['may_act']);
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertArrayNotHasKey('practice', $act);

        $thread = DB::table('social_threads')->sole();
        $record = DB::table('public_records')->sole();
        $this->assertSame((string) $record->id, (string) $thread->published_record_id);
        $this->assertSame(['testimony', 'F-SOC-002', self::SPEAK['body']], [(string) $record->kind, (string) $record->via_form, (string) $record->body]);
        $shown = $walk['reads']['shown'];
        $this->assertSame([(string) $thread->id, true], [$shown['thread_id'], $shown['sealed']]);
        $this->assertSame('/civic/halls?jurisdiction='.$place, $shown['link']['href']);

        // The hall page lists the testimony as sealed.
        $this->withoutVite();
        $this->get('/civic/halls?jurisdiction='.$place)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Civic/Halls')
            ->where('threads.0.id', (string) $thread->id)
            ->where('threads.0.title', self::SPEAK['title'])
            ->where('threads.0.sealed', true)
            ->where('threads.0.posts.0.body', self::SPEAK['body'])
            ->where('threads.0.posts.0.mine', true));

        // A later hall read lists it as sealed testimony.
        $again = $this->getJson('/api/flows/speak-in-hall/steps/hall?subject=jurisdiction:'.$place)->assertOk()->json();
        $this->assertSame(['title' => self::SPEAK['title']], $this->line($again, 'hl_thread_sealed')['args']);
    }

    public function test_a_person_who_does_not_live_in_the_place_is_told_why_and_writes_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton');
        $this->actingAs($ann);

        $walk = $this->walkMore('speak-in-hall', '?subject=jurisdiction:'.$place, ['speak' => self::SPEAK], 'shown');
        $this->assertFalse($walk['reads']['hall']['may_act']);
        $this->assertContains('hl_you_not_resident', $this->keys($walk['reads']['hall']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertSame(0, DB::table('social_threads')->count());
        $this->assertSame(0, DB::table('social_posts')->count());
        $this->assertSame(0, DB::table('public_records')->count());
    }
}
