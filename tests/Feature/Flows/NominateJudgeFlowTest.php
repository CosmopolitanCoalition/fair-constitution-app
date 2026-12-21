<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Civic\JudgeNominationGuide;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Lane GF14: the guided flow `nominate-judge` (a member of the chamber of a place below a court
 * proposes a resident for a vacant seat of that place, F-LEG-037; the chamber authorizes it by a
 * majority of all serving members; the chamber that created the court consents; the judge sits).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end on the sample bench: the proposal, the two votes and the seating run
 *     through the real forms and their gates. Then nothing stays;
 *   - real mode: a person with no seat in the town's chamber is told so, and the engine refuses;
 *   - a member of a real town chamber still practises, and the practice adds nothing.
 */
class NominateJudgeFlowTest extends TestCase
{
    use RoleFlowSupport;

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    private function answers(): array
    {
        return ['nominee' => fn (array $reads) => array_intersect_key($reads['nominee']['items'][0], array_flip(['id', 'name']))]
            + $this->proofAnswers('nominate-judge');
    }

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('nominate-judge', JudgeNominationGuide::WHO, JudgeNominationGuide::KEYS);
    }

    public function test_practice_proposes_authorizes_and_consents_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('nominate-judge', self::P, $this->answers() + ['check' => $this->checks('nominate-judge')]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $court = $walk['reads']['court'];
        $this->assertTrue($court['may_act'], json_encode($court));
        $this->assertSame(['n' => 1], $this->line($court, 'jn_vacant')['args']);
        $this->assertCount(2, $walk['reads']['nominee']['items']);
        $this->assertStringStartsWith('Sample resident', $walk['reads']['nominee']['items'][0]['name']);
        foreach (['propose' => 'F-LEG-037', 'vote' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $this->assertContains('jn_nom_seated', $this->keys($walk['reads']['seated']), json_encode($walk['reads']['seated']));

        // Work row W-0881: the committee path. The chamber that created the sample town court names
        // its committee (F-LEG-038); then the person proposes in the committee (F-LEG-037) and the
        // committee votes (F-LEG-005); the chamber consents and the judge sits.
        $first = $walk['reads']['committee'];
        $this->assertTrue($first['found'], json_encode($first));
        $this->assertFalse($first['designated']);
        $this->assertNotSame($court['judiciary_id'], $first['judiciary_id'], 'the committee path is on the town court');
        $this->assertContains('jn_c_committee_none', $this->keys($first));
        $this->assertSame(['n' => 1], $this->line($first, 'jn_c_vacant')['args']);
        foreach (['designate' => 'F-LEG-038', 'dvote' => 'F-LEG-004', 'cpropose' => 'F-LEG-037', 'cvote' => 'F-LEG-005', 'cconsent' => 'F-LEG-004'] as $step => $form) {
            $act = $walk['acts'][$step];
            $this->assertSame('accepted', $act['status'], $step.' '.$this->told($act));
            $this->assertSame($form, $act['form']);
            $this->assertTrue($act['practice']);
        }
        $named = $walk['reads']['named'];
        $this->assertTrue($named['designated'], json_encode($named));
        $this->assertSame(['name' => 'Sample committee on the courts'], $this->line($named, 'jn_c_committee')['args']);
        $this->assertContains('jn_c_you_on', $this->keys($named));
        $this->assertContains('jn_nom_seated', $this->keys($walk['reads']['cresult']), json_encode($walk['reads']['cresult']));
        $this->postJson('/api/flows/nominate-judge/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('judicial_nominations')->count());
        $this->assertSame(0, DB::table('appointments')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_with_the_reason(): void
    {
        [$court, , $region] = $this->realBench([$this->person('Ann'), $this->person('Di')]);
        $cy = $this->person('Cy');
        $this->resident($cy, $region);
        $residency = (string) DB::table('residency_confirmations')->where('user_id', $cy->id)->value('id');
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = $this->getJson('/api/flows?surface=judiciary.home.nominate&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertSame('nominate-judge', $card['id']);
        $this->assertFalse($card['may_act']);
        $this->assertSame('no_seat', $card['why']);

        $walk = $this->walkMore('nominate-judge', '?subject=judiciary:'.$court, [
            'nominee' => ['id' => $residency, 'name' => 'Cy'],
            'statement' => $this->proofAnswers('nominate-judge')['statement'],
        ], 'stance');
        $this->assertContains('jn_you_not', $this->keys($walk['reads']['court']));
        $act = $walk['acts']['propose'];
        $this->assertSame('refused', $act['status'], $this->told($act));
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertArrayNotHasKey('practice', $act);
        $this->assertSame(0, DB::table('chamber_vote_proposals')->count());
    }

    /**
     * Work row W-0881: a seated member with the training passed proposes a real nominee through the
     * flow. The proposal is a real row, and the authorisation vote of the member's chamber is open.
     * A real run shows no step of the committee path (that part is practice only).
     */
    public function test_a_seated_member_proposes_a_real_nominee_and_the_authorisation_vote_opens(): void
    {
        $ann = $this->person('Ann');
        [$court, $townChamber, $region] = $this->realBench([$ann, $this->person('Di'), $this->person('Eve')]);
        $cy = $this->person('Cy');
        $this->resident($cy, $region);
        app(\App\Services\AuditService::class)->append('education', 'education.training_completed', ['track_key' => 'legislature'], 'F-EDU-001', (string) $ann->id);
        $this->actingAs($ann);
        $q = '?subject=judiciary:'.$court;

        $walk = $this->walkMore('nominate-judge', $q, [
            'nominee' => fn (array $reads) => array_intersect_key($reads['nominee']['items'][0], array_flip(['id', 'name'])),
            'statement' => $this->proofAnswers('nominate-judge')['statement'],
        ], 'stance');
        $this->assertTrue($walk['reads']['court']['may_act'], json_encode($walk['reads']['court']));
        $this->assertSame('Cy', $walk['reads']['nominee']['items'][0]['name']);
        $act = $walk['acts']['propose'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-LEG-037', $act['form']);
        $this->assertArrayNotHasKey('practice', $act);

        // The real proposal, for the real nominee, in the member's own chamber.
        $proposal = DB::table('chamber_vote_proposals')->where('proposal_kind', 'judicial_nomination')->sole();
        $this->assertSame($townChamber, (string) $proposal->legislature_id);
        $payload = json_decode((string) $proposal->payload, true);
        $this->assertSame((string) $cy->id, $payload['nominee_user_id']);
        $this->assertSame($court, $payload['judiciary_id']);
        $this->assertSame((string) $ann->id, $payload['proposer_user_id']);
        // The authorisation vote is open: a majority of all three serving members.
        $vote = DB::table('chamber_votes')->where('id', $proposal->vote_id)->sole();
        $this->assertSame('open', $vote->status);
        $this->assertSame('judicial_nominate', $vote->vote_type);
        $this->assertSame('majority', $vote->threshold_basis);
        $this->assertSame($townChamber, (string) $vote->body_id);
        $this->assertSame(2, (int) DB::table('chamber_vote_tallies')->where('vote_id', $vote->id)->sum('required_yes'));
        $seated = $this->getJson('/api/flows/nominate-judge/steps/seated'.$q)->assertOk()->json();
        $this->assertSame('open', $seated['authorization'], json_encode($seated));
        $this->assertSame((string) $vote->id, $seated['vote_id']);
        $this->assertSame(['name' => 'Cy', 'yes' => 0, 'no' => 0, 'need' => 2], $this->line($seated, 'jn_nom_auth_open')['args']);
        // No judge sits yet, and no step of the committee path shows in a real run.
        $this->assertSame(0, DB::table('judicial_nominations')->count());
        $run = DB::table('flow_runs')->where('user_id', $ann->id)->where('mode', 'real')->first();
        $this->assertNotNull($run);
        $def = app(\App\Services\Flows\FlowRegistry::class)->get('nominate-judge');
        $path = \App\Services\Flows\FlowPath::path($def, [], ['mode' => 'real']);
        $this->assertSame([], array_values(array_intersect($path, ['committee', 'designate', 'dvote', 'named', 'cpropose', 'cvote', 'cconsent', 'cresult'])));
        $this->assertContains('committee', \App\Services\Flows\FlowPath::path($def, [], ['mode' => 'practice']));
    }

    public function test_a_member_of_a_real_town_chamber_still_practises_and_the_practice_adds_nothing(): void
    {
        $ann = $this->person('Ann');
        [$court] = $this->realBench([$ann, $this->person('Di')]);
        $this->actingAs($ann);
        $card = $this->getJson('/api/flows?surface=judiciary.home.nominate&subject=judiciary:'.$court)->assertOk()->json('flows.0');
        $this->assertTrue($card['may_act'], json_encode($card));
        $before = $this->everything();

        $walk = $this->walkMore('nominate-judge', self::P, $this->answers(), 'consent');
        $this->assertNotSame($court, $walk['reads']['court']['judiciary_id'], 'practice nominates to the sample court');
        $this->assertSame('accepted', $walk['acts']['vote']['status'], $this->told($walk['acts']['vote']));
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
    }
}
