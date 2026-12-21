<?php

namespace Tests\Feature\Flows;

use App\Services\AuditService;
use App\Services\Flows\Civic\UnionVoteGuide;
use App\Services\Flows\FlowHolder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0888: the guided flow `union-vote` (a legislature votes to join a union, F-LEG-029, Art. V §7).
 *
 *   - the flow file and its scenario are sound, and every line key of the guide has its words;
 *   - practice, end to end: the person moves to join the sample union, the chamber adopts the motion,
 *     and the practice shows both constituent chambers of the union agreeing. Then nothing stays;
 *   - real mode: a seated member files the real motion through the guide and the vote of the chamber
 *     opens. The practice move refuses outside a practice.
 */
class UnionVoteFlowTest extends TestCase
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

    public function test_the_flow_and_its_scenario_are_sound_and_every_line_key_has_its_words(): void
    {
        $this->assertSoundFlow('union-vote', UnionVoteGuide::WHO, array_merge(UnionVoteGuide::KEYS, ['un_move_voted', 'un_move_agreed']));
    }

    public function test_practice_shows_both_constituent_chambers_agreeing(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $walk = $this->walkMore('union-vote', self::P, $this->proofAnswers('union-vote') + ['check' => $this->checks('union-vote')]);
        $this->assertSame('', $walk['at'], 'the walk finished');

        // The person's chamber, the union and its two constituent places.
        $chamber = $walk['reads']['chamber'];
        $this->assertTrue($chamber['may_act'], json_encode($chamber));
        $this->assertSame(['Sample union', 3, 3, 2], [$chamber['union'], $chamber['serving'], $chamber['need'], $chamber['constituents']]);
        $this->assertSame(['n' => 2, 'places' => 'Sample town B, Sample town C'], $this->line($chamber, 'un_constituents')['args']);

        // The motion files through the real form, and the person votes.
        $this->assertSame(['accepted', 'F-LEG-029'], [$walk['acts']['propose']['status'], $walk['acts']['propose']['form']], $this->told($walk['acts']['propose']));
        $cast = $walk['acts']['cast'];
        $this->assertSame(['accepted', 'F-LEG-004', true], [$cast['status'], $cast['form'], $cast['practice']], $this->told($cast));
        // The other members vote, then one member of each constituent chamber moves its answer.
        $this->assertSame(['accepted', 'accepted', 'accepted', 'accepted'], array_column($cast['others'], 'status'), $this->told($cast['others']));
        $this->assertSame(['Sample member A', 'Sample member B', 'Sample council member A', 'Sample council member D'], array_column($cast['others'], 'by'));

        // The practice shows both constituent chambers agreeing.
        $result = $walk['reads']['result'];
        $this->assertSame('adopted', $result['own'], json_encode($result));
        $this->assertSame(['yes' => 3, 'no' => 0, 'need' => 3, 'place' => 'Sample town A'], $this->line($result, 'un_p_vote_adopted')['args']);
        $this->assertSame([
            ['place' => 'Sample town B', 'result' => 'yes', 'yes' => 3, 'no' => 0],
            ['place' => 'Sample town C', 'result' => 'yes', 'yes' => 3, 'no' => 0],
        ], $result['constituents']);
        $agreed = array_values(array_filter($result['lines'], fn ($l) => $l['key'] === 'un_p_agreed'));
        $this->assertSame([['place' => 'Sample town B', 'yes' => 3, 'no' => 0], ['place' => 'Sample town C', 'yes' => 3, 'no' => 0]], array_column($agreed, 'args'));
        $this->assertSame([2, 2, 2, 'passed'], [$result['agreed'], $result['required'], $result['total'], $result['constituent_status']]);
        $this->assertSame(['yes' => 2, 'total' => 2, 'required' => 2], $this->line($result, 'un_p_count')['args']);
        $this->assertContains('un_p_all_agreed', $this->keys($result));
        // The other meter, the referendum of the residents, is still to come: the place has not joined.
        $this->assertSame(['open', false], [$result['process_status'], $result['referendum_met']]);
        $this->assertContains('un_p_referendum_next', $this->keys($result));
        $this->assertNotContains('un_p_refused', $this->keys($result));
        $this->assertNotContains('un_p_waiting', $this->keys($result));
        $this->postJson('/api/flows/union-vote/finish'.self::P)->assertOk()->assertJsonPath('completion.passed', true);

        // Nothing stays.
        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('union_processes')->count());
        $this->assertSame(0, DB::table('constituent_consents')->count());
    }

    public function test_a_seated_member_files_the_real_motion_and_the_vote_of_the_chamber_opens(): void
    {
        $ann = $this->person('Ann');
        $union = $this->realPlace('Riverland Union');
        $east = $this->realPlace('Eastfield');
        $west = $this->realPlace('Westfield');
        DB::table('jurisdictions')->whereIn('id', [$east, $west])->update(['parent_id' => $union]);
        $this->realChamber([$this->person('Eve'), $this->person('Eli'), $this->person('Edo')], $east);
        [$legislature, $place] = $this->realChamber([$ann, $this->person('Bo'), $this->person('Cy')]);
        app(AuditService::class)->append('education', 'education.training_completed', ['track_key' => 'legislature'], 'F-EDU-001', (string) $ann->id);
        $this->actingAs($ann);
        $q = '?subject=jurisdiction:'.$union;

        $card = $this->getJson('/api/flows?surface=jurisdictions.union.join&subject=jurisdiction:'.$union)->assertOk()->json('flows.0');
        $this->assertSame('union-vote', $card['id'] ?? null, json_encode($card));

        $walk = $this->walkMore('union-vote', $q, ['value' => ['value' => 'yes']], 'result');
        $this->assertSame(['Riverland Union', 3, 3, 2], array_map(fn ($k) => $walk['reads']['chamber'][$k], ['union', 'serving', 'need', 'constituents']));
        $act = $walk['acts']['propose'];
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertArrayNotHasKey('practice', $act);

        // The real proposal: the member's place asks to join, and the two places of the union answer.
        $proposal = DB::table('chamber_vote_proposals')->where('proposal_kind', 'union')->sole();
        $this->assertSame($legislature, (string) $proposal->legislature_id);
        $payload = json_decode((string) $proposal->payload, true);
        $this->assertSame(['join', [$place], $union], [$payload['kind'], $payload['applicant_ids'], $payload['union_jurisdiction_id']]);
        $this->assertEqualsCanonicalizing([$east, $west], $payload['constituent_ids']);
        // The vote of the chamber is open: two thirds of all serving members, and never less than a majority plus one (three of three here). The member's vote is cast.
        $vote = DB::table('chamber_votes')->where('id', $proposal->vote_id)->sole();
        $this->assertSame(['open', $legislature], [$vote->status, (string) $vote->body_id]);
        $this->assertSame(3, (int) DB::table('chamber_vote_tallies')->where('vote_id', $vote->id)->sum('required_yes'));
        $this->assertSame('accepted', $walk['acts']['cast']['status'], $this->told($walk['acts']['cast']));
        $this->assertSame(1, DB::table('vote_casts')->where('vote_id', $vote->id)->where('value', 'yes')->count());
        $result = $this->getJson('/api/flows/union-vote/steps/result'.$q)->assertOk()->json();
        $this->assertSame('open', $result['own'], json_encode($result));
        $this->assertSame(['yes' => 1, 'no' => 0, 'need' => 3, 'place' => 'Riverton'], $this->line($result, 'un_p_vote_open')['args']);
        // No union process opens before the chamber adopts.
        $this->assertSame(0, DB::table('union_processes')->count());

        // The practice move refuses outside a practice.
        $this->assertSame('refused', app(UnionVoteGuide::class)->run('un.consent', FlowHolder::person($ann), ['union_id' => $union])['status']);
        $this->assertSame(0, DB::table('constituent_consents')->count());
    }

    public function test_a_person_with_no_seat_is_sent_to_the_practice(): void
    {
        $ann = $this->person('Ann');
        $union = $this->realPlace('Riverland Union');
        $this->actingAs($ann);
        $read = $this->getJson('/api/flows/union-vote/steps/chamber?subject=jurisdiction:'.$union)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertSame(['un_no_seat', 'gate_practice'], $this->keys($read));
        $this->assertSame([], $this->getJson('/api/flows?surface=jurisdictions.union.join&subject=jurisdiction:'.$union)->assertOk()->json('flows'));
    }
}
