<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\PetitionStartGuide;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Lane GF9: the guided flow `start-petition` (a resident files a petition for a law of their place).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end in the sample town: the petition files through the real form (F-IND-009)
 *     and its gates, and the share read shows it with its snapshot. Then nothing stays;
 *   - real mode: a person who does not live in the place is told so, and the engine refuses the
 *     petition with the reason;
 *   - a resident files a petition for real through the flow, and the practice still runs for that
 *     person afterwards: the real petition stays and the practice adds nothing.
 */
class StartPetitionFlowTest extends TestCase
{
    use MoreFlowSupport;

    private const P = '?mode=practice';

    private const DRAFT = ['title' => 'Open the library on Sundays', 'law_text' => 'The town library opens on Sundays from ten to four.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMore();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $def = app(FlowRegistry::class)->get('start-petition');
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertKeysHaveWords(PetitionStartGuide::KEYS);
    }

    public function test_practice_files_a_petition_in_the_sample_town_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('start-petition', self::P, [
            'kind' => ['value' => 'ordinary'],
            'draft' => self::DRAFT,
            'check' => $this->checks('start-petition'),
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $place = $walk['reads']['place'];
        $this->assertTrue($place['may_act'], json_encode($place));
        $this->assertContains('ps_rule', $this->keys($place));
        $act = $walk['acts']['file'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-IND-009', $act['form']);
        $this->assertTrue($act['practice']);
        $mine = $walk['reads']['mine'];
        $this->assertContains('ps_mine_made', $this->keys($mine), json_encode($mine));
        $this->assertSame(self::DRAFT['title'], $this->line($mine, 'ps_mine_made')['args']['title']);
        $this->assertSame(0, $this->line($mine, 'ps_mine_count')['args']['n'], 'filing does not sign');
        // Lane Q2: no page address in the words. The screen links the page; a voice hears where it is and is offered the screen.
        $this->assertStringNotContainsString('/civic/', json_encode($mine['lines']), 'no address in a line');
        $this->assertSame('/civic/petitions/'.$mine['petition_id'], $mine['link']['href']);
        $this->assertSame('ps_mine_open', $mine['link']['key']);
        $this->assertNotSame('', (string) $this->line($mine, 'ps_mine_where')['args']['place']);
        $this->assertSame('voice', $this->line($mine, 'ps_mine_show')['only']);
        $this->postJson('/api/flows/start-petition/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('petitions')->count());
    }

    public function test_real_mode_tells_a_person_who_does_not_live_there_and_the_engine_refuses_with_the_reason(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=civic.petitions.create&subject=jurisdiction:'.$place)->assertOk()->json('flows.0');
        $this->assertSame('start-petition', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('not_resident', $card['why']);

        $walk = $this->walkMore('start-petition', '?subject=jurisdiction:'.$place, [
            'kind' => ['value' => 'ordinary'],
            'draft' => self::DRAFT,
        ], 'mine');
        $this->assertContains('ps_you_not_resident', $this->keys($walk['reads']['place']));
        $act = $walk['acts']['file'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('petitions')->count());
    }

    public function test_a_resident_files_for_real_and_the_practice_still_runs_for_them_and_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $this->actingAs($ann);

        $real = $this->walkMore('start-petition', '?subject=jurisdiction:'.$place, [
            'kind' => ['value' => 'supermajority'],
            'draft' => self::DRAFT,
        ], 'check');
        $this->assertSame('accepted', $real['acts']['file']['status'], $this->told($real['acts']['file']));
        $this->assertSame(1, DB::table('petitions')->where('jurisdiction_id', $place)->where('act_type', 'supermajority')->count());
        $this->assertSame('ps_kind_super', $this->line($real['reads']['mine'], 'ps_mine_made')['keys']['kind']);
        $this->reported = [];

        $before = $this->everything();
        $walk = $this->walkMore('start-petition', self::P, ['kind' => ['value' => 'ordinary'], 'draft' => self::DRAFT], 'next');
        $this->assertSame('accepted', $walk['acts']['file']['status'], $this->told($walk['acts']['file']));
        $this->assertNotSame($place, $walk['reads']['place']['jurisdiction_id'], 'practice files in the sample town');
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
