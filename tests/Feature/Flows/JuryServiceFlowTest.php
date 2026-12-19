<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Lane GF6-A: the guided flow `jury-service`.
 *
 *   - practice, end to end: the sample criminal case and its real jury draw (JuryService::empanel),
 *     the person's summons, the five screening answers recorded through the one owner
 *     JurorScreening, then the sample judge by script: the hearing order (F-JDG-011), the
 *     deliberation order (F-JDG-012) and the jury's verdict as a judge records it (decided_by jury,
 *     unanimous). The case read back with the jury verdict and the double jeopardy line, the check
 *     and the completion. Then nothing stays;
 *   - real mode: a person who holds no summons on the case is told so and the screening is refused
 *     with the reason; a summoned juror's answers are recorded and the summons moves to screening.
 */
class JuryServiceFlowTest extends TestCase
{
    use CourtRoomFixture;

    private const F = 'jury-service';

    private const P = '?mode=practice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCourtRoom();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_practice_walks_a_summons_to_the_jury_verdict_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $this->walk(self::F, ['what', 'summons']);
        $summons = $this->getJson('/api/flows/jury-service/steps/summons'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($summons['may_act'], $this->told($summons));
        $this->assertSame('jury_empaneled', $summons['case_status']);
        $this->assertSame(['pool' => 3, 'seats' => 3, 'alternates' => 0], $this->line($summons, 'cr_jy_drawn')['args']);
        $this->assertContains('cr_jy_status_summoned', $this->keys($summons));
        $this->assertContains('cr_jy_room_closed', $this->keys($summons));
        $this->assertSame([], $summons['links'], 'practice links to no real page');

        $this->walk(self::F, ['summons', 'may', 'q1']);
        foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $i => $q) {
            $this->answerPractice(self::F, $q, ['value' => $q === 'q2' ? 'yes' : 'no']);
            $this->walk(self::F, [$q, $i < 4 ? 'q'.($i + 2) : 'screen']);
        }
        $act = $this->postJson('/api/flows/jury-service/acts/screen'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertTrue($act['flagged'], 'a yes is flagged for the judge to read');
        $this->assertSame([['Sample judge A', 'accepted', 'jy_other_hearing'], ['Sample judge A', 'accepted', 'jy_other_deliberation'], ['Sample judge A', 'accepted', 'jy_other_verdict']],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['label']], $act['others']), $this->told($act['others']));

        $this->walk(self::F, ['screen', 'attend', 'deliberate', 'verdict', 'now']);
        $now = $this->getJson('/api/flows/jury-service/steps/now'.self::P)->assertOk()->json();
        $this->assertSame('decided', $now['case_status']);
        $this->assertSame('screening', $now['screening']);
        $this->assertSame(['outcome' => 'cr_outcome_not_guilty'], $this->line($now, 'cr_verdict_jury')['keys']);
        $this->assertContains('cr_double_jeopardy', $this->keys($now));
        $this->passCheck(self::F, 'now');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('juries')->count());
        $this->assertSame(0, DB::table('jury_members')->count());
    }

    public function test_real_mode_refuses_a_person_with_no_summons_and_records_a_jurors_answers(): void
    {
        [$case, $place] = $this->realCourt('jury_empaneled', 'criminal');
        $q = '?subject=case:'.$case;
        $zed = $this->person('Zed');
        $this->resident($zed, $place);
        $this->actingAs($zed);

        $read = $this->getJson('/api/flows/jury-service/steps/summons'.$q)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertTrue($read['offer_practice']);
        $this->assertContains('cr_jy_none', $this->keys($read));
        foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $step) {
            $this->putJson('/api/flows/jury-service/answer'.$q, ['step' => $step, 'answer' => ['value' => 'no']])->assertOk();
        }
        $act = $this->postJson('/api/flows/jury-service/acts/screen'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertSame('You can answer only your own jury screening.', $act['reason']);
        $this->assertSame(0, DB::table('audit_log')->where('event', 'jury.screening_answered')->count());

        // A summoned juror of the case: the answers go on the record and the summons moves to screening.
        $bea = $this->summoned('Bea', $case, $place);
        $this->actingAs($bea);
        $read = $this->getJson('/api/flows/jury-service/steps/summons'.$q)->assertOk()->json();
        $this->assertTrue($read['may_act']);
        $member = (string) DB::table('jury_members')->where('user_id', $bea->id)->value('id');
        $this->assertSame([['key' => 'cr_link_summons', 'href' => '/judiciary/jury/'.$member]], $read['links']);
        foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $step) {
            $this->putJson('/api/flows/jury-service/answer'.$q, ['step' => $step, 'answer' => ['value' => 'no']])->assertOk();
        }
        $act = $this->postJson('/api/flows/jury-service/acts/screen'.$q)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertFalse($act['flagged']);
        $this->assertSame('screening', DB::table('jury_members')->where('user_id', $bea->id)->value('screening_status'));
        $entry = DB::table('audit_log')->where('event', 'jury.screening_answered')->sole();
        $this->assertSame(['q1' => 'no', 'q2' => 'no', 'q3' => 'no', 'q4' => 'no', 'q5' => 'no'], json_decode((string) $entry->payload, true)['answers']);
        $this->assertSame('jury_empaneled', DB::table('cases')->where('id', $case)->value('status'));
    }

    /** A resident summoned to the jury of the case (the row F-JDG-002 makes). */
    private function summoned(string $name, string $case, string $place): User
    {
        $user = $this->person($name);
        $this->resident($user, $place);
        $jury = (string) Str::uuid();
        DB::table('juries')->insert(['id' => $jury, 'case_id' => $case, 'pool_size' => 40, 'eligible_jurisdiction_id' => $place, 'seats' => 12,
            'alternates' => 2, 'draw_seed' => 'seed', 'status' => 'voir_dire']);
        DB::table('jury_members')->insert(['id' => (string) Str::uuid(), 'jury_id' => $jury, 'user_id' => $user->id, 'seat_kind' => 'juror',
            'screening_status' => 'summoned']);
        DB::table('cases')->where('id', $case)->update(['jury_id' => $jury, 'jury_entitled' => true]);

        return $user;
    }
}
