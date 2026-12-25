<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\ConstitutionalEngine;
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
 *     JurorScreening, then by script: the answers of the two sample jurors, the sample judge who
 *     clears each juror and seats the jury (F-JDG-016), the hearing order (F-JDG-011) and the
 *     deliberation order (F-JDG-012). The person's vote, the votes of the sample jurors, and the
 *     verdict the app computes (ruling 2026-12-19). The case read back with the jury verdict and
 *     the double jeopardy line, the check and the completion. Then nothing stays;
 *   - real mode: a person who holds no summons on the case is told so and the screening is refused
 *     with the reason; a summoned juror's answers are recorded and the summons moves to screening;
 *   - work row W-0954: a jury from the summons to the discharge through the real forms, with the
 *     guide of one juror run to its end in a real run.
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
        $this->assertSame(['pool' => 3, 'seats' => 3, 'count' => 3, 'alternates' => 0], $this->line($summons, 'cr_jy_drawn')['args']);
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
        // By script: the two sample jurors answer, the sample judge clears each juror and seats the
        // jury (F-JDG-016), opens the hearing and orders deliberation.
        $this->assertSame([['Sample juror B', 'accepted', 'jy_other_screening'], ['Sample juror C', 'accepted', 'jy_other_screening'],
            ['Sample judge A', 'accepted', 'jy_other_clear'], ['Sample judge A', 'accepted', 'jy_other_clear'], ['Sample judge A', 'accepted', 'jy_other_clear'],
            ['Sample judge A', 'accepted', 'jy_other_seat'], ['Sample judge A', 'accepted', 'jy_other_hearing'], ['Sample judge A', 'accepted', 'jy_other_deliberation']],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['label']], $act['others']), $this->told($act['others']));

        $this->walk(self::F, ['screen', 'attend', 'seated']);
        $seated = $this->getJson('/api/flows/jury-service/steps/seated'.self::P)->assertOk()->json();
        $this->assertSame(['deliberation', 'empaneled', true], [$seated['case_status'], $seated['screening'], $seated['may_vote']], $this->told($seated));
        $this->assertContains('cr_jy_status_empaneled', $this->keys($seated));
        $this->assertContains('cr_jy_room_open', $this->keys($seated));
        $this->assertSame(['cast' => 0, 'n' => 3], (array) $this->line($seated, 'cr_jy_votes')['args']);
        $this->assertContains('cr_jy_vote_open', $this->keys($seated));

        // The person's vote (ruling 2026-12-19). Then the two sample jurors vote the same by script,
        // and the app records the verdict of the jury. No judge types it.
        $this->walk(self::F, ['seated', 'deliberate', 'no-agree', 'jury-branch']); // ruling 2026-12-19, typed: the guide states the orders for a jury that does not agree
        $this->answerPractice(self::F, 'jury-branch', ['value' => 'agree']);
        $this->walk(self::F, ['jury-branch', 'vote']);
        $this->answerPractice(self::F, 'vote', ['value' => 'not-guilty']);
        $this->walk(self::F, ['vote', 'cast']);
        $cast = $this->postJson('/api/flows/jury-service/acts/cast'.self::P)->assertOk()->json('act');
        $this->assertSame(['accepted', 1, 3, false], [$cast['status'], $cast['votes_cast'] ?? null, $cast['seated'] ?? null, $cast['decided'] ?? null], $this->told($cast));
        $this->assertSame([['Sample juror B', 'accepted', false], ['Sample juror C', 'accepted', true]],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['decided'] ?? null], $cast['others']), $this->told($cast['others']));

        $this->walk(self::F, ['cast', 'verdict', 'now']);
        $now = $this->getJson('/api/flows/jury-service/steps/now'.self::P)->assertOk()->json();
        $this->assertSame('decided', $now['case_status']);
        $this->assertSame('empaneled', $now['screening']);
        $this->assertSame(['outcome' => 'cr_outcome_not_guilty'], $this->line($now, 'cr_verdict_jury')['keys']);
        $this->assertContains('cr_double_jeopardy', $this->keys($now));
        $this->passCheck(self::F, 'now');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('juries')->count());
        $this->assertSame(0, DB::table('jury_members')->count());
    }

    /**
     * Work row W-0863 (row W-0981): in the practice one sample juror votes differently. The jury does
     * not agree, no verdict is recorded, and the screen names the three orders a judge may give:
     * more time, a new jury, or an end of the case with no verdict (F-JDG-018).
     */
    public function test_practice_one_juror_votes_differently_and_no_verdict_is_recorded(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $this->walk(self::F, ['what', 'summons', 'may', 'q1']);
        foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $i => $q) {
            $this->answerPractice(self::F, $q, ['value' => 'no']);
            $this->walk(self::F, [$q, $i < 4 ? 'q'.($i + 2) : 'screen']);
        }
        $act = $this->postJson('/api/flows/jury-service/acts/screen'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));

        $this->walk(self::F, ['screen', 'attend', 'seated', 'deliberate', 'no-agree', 'jury-branch']);
        $this->answerPractice(self::F, 'jury-branch', ['value' => 'split']);
        $this->walk(self::F, ['jury-branch', 'vote']);
        $this->answerPractice(self::F, 'vote', ['value' => 'not-guilty']);
        $this->walk(self::F, ['vote', 'cast-split']);
        $cast = $this->postJson('/api/flows/jury-service/acts/cast-split'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $cast['status'], $this->told($cast));
        // Sample juror B votes as the person; sample juror C votes differently. The jury does not decide.
        $this->assertSame([['Sample juror B', 'accepted', false], ['Sample juror C', 'accepted', false]],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['decided'] ?? null], $cast['others']), $this->told($cast['others']));

        $this->walk(self::F, ['cast-split', 'stuck']);
        $stuck = $this->getJson('/api/flows/jury-service/steps/stuck'.self::P)->assertOk()->json();
        $this->assertSame('deliberation', $stuck['case_status'], 'no verdict: the case stays in deliberation');
        $this->assertSame(['cast' => 3, 'n' => 3], (array) $this->line($stuck, 'cr_jy_votes')['args']);
        $keys = $this->keys($stuck);
        foreach (['cr_jy_not_agreed', 'cr_jy_orders', 'cr_jy_order_more_time', 'cr_jy_order_new_jury', 'cr_jy_order_end'] as $key) {
            $this->assertContains($key, $keys);
        }
        $this->assertNotContains('cr_verdict_jury', $keys);

        // The verdict screen is not shown; the case screen follows, then the check.
        $this->walk(self::F, ['stuck', 'now']);
        $this->passCheck(self::F, 'now');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('juries')->count());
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

    public function test_a_jury_goes_from_summons_to_discharge_and_the_guide_runs_to_its_end_in_a_real_run(): void
    {
        // Work row W-0954. A criminal case with its panel; four residents; a draw of two jurors and one alternate.
        [$case, $place, $judges] = $this->realCourt('paneled', 'criminal');
        // No training is published on this box, so the training gate asks nothing of the real judges.
        DB::table('education_modules')->delete();
        DB::table('education_tracks')->delete();
        DB::table('cases')->where('id', $case)->update(['jury_entitled' => true, 'jury_waived' => false]);
        $people = [];
        foreach (['Bea', 'Cal', 'Dee', 'Eve'] as $name) {
            $people[] = $u = $this->person($name);
            $this->resident($u, $place);
        }
        $engine = app(ConstitutionalEngine::class);
        $file = function (string $form, User $who, array $payload) use ($engine, $case): array {
            try {
                return $engine->file($form, $who, ['case_id' => $case] + $payload)->recorded;
            } catch (\Throwable $e) {
                return ['refused' => $e->getMessage()];
            }
        };
        $ann = $judges['ann'];

        // The draw (F-JDG-002): three summonses, one resident left in the pool.
        $drawn = $file('F-JDG-002', $ann, ['seats' => 2, 'alternates' => 1, 'draw_seed' => 'seed-1']);
        $this->assertSame([2, 1], [$drawn['seats'] ?? null, $drawn['alternates'] ?? null], json_encode($drawn));
        $jury = (string) $drawn['jury_id'];
        $members = DB::table('jury_members')->where('jury_id', $jury)->orderBy('seat_kind', 'desc')->orderBy('id')->get();
        $this->assertSame(['juror', 'juror', 'alternate'], $members->pluck('seat_kind')->all());
        $userOf = fn (object $m): User => User::query()->findOrFail($m->user_id);
        $screening = app(\App\Services\Judiciary\JurorScreening::class);
        $votes = app(\App\Services\Judiciary\JuryVotes::class);

        // The court seats no jury while a juror waits, and clears no juror before the answers.
        $this->assertStringContainsString('wait for the court', $file('F-JDG-016', $ann, ['action' => 'seat'])['refused']);
        $this->assertStringContainsString('has not answered', $file('F-JDG-016', $ann, ['action' => 'clear', 'member_id' => $members[0]->id])['refused']);
        foreach ($members as $m) {
            $screening->record(\App\Models\JuryMember::query()->findOrFail($m->id), $userOf($m), ['q1' => 'no', 'q2' => 'no', 'q3' => 'no', 'q4' => 'no', 'q5' => 'no']);
        }

        // A judge of the court who is not on the panel does not clear a juror. A panel judge does.
        $di = $this->person('Di');
        DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => DB::table('cases')->where('id', $case)->value('judiciary_id'),
            'user_id' => $di->id, 'seat_number' => 9, 'status' => 'seated']);
        app(\App\Services\RoleService::class)->flush();
        $this->assertStringContainsString('panel of THIS case', $file('F-JDG-016', $di, ['action' => 'clear', 'member_id' => $members[0]->id])['refused']);
        $this->assertSame('cleared', $file('F-JDG-016', $ann, ['action' => 'clear', 'member_id' => $members[0]->id])['screening_status'] ?? null);

        // The second juror is excused: never for an opinion, only for a conflict or a hardship. The draw takes the last resident.
        $this->assertStringContainsString('CONFLICTS only', $file('F-JDG-016', $ann, ['action' => 'excuse', 'member_id' => $members[1]->id, 'reason' => 'political_opinion'])['refused']);
        $excused = $file('F-JDG-016', $ann, ['action' => 'excuse', 'member_id' => $members[1]->id, 'reason' => 'conflict']);
        $this->assertSame('excused', $excused['screening_status'] ?? null, json_encode($excused));
        $replacement = DB::table('jury_members')->where('id', $excused['replacement_member_id'])->first();
        $this->assertSame(['juror', 'summoned'], [$replacement->seat_kind, $replacement->screening_status]);
        $screening->record(\App\Models\JuryMember::query()->findOrFail($replacement->id), $userOf($replacement), ['q1' => 'no', 'q2' => 'no', 'q3' => 'no', 'q4' => 'no', 'q5' => 'no']);
        $file('F-JDG-016', $ann, ['action' => 'clear', 'member_id' => $replacement->id]);
        $file('F-JDG-016', $ann, ['action' => 'clear', 'juror_user_id' => $members[2]->user_id]);

        // The court seats the jury: two jurors and one alternate, each with a seat number, on the docket.
        $seated = $file('F-JDG-016', $ann, ['action' => 'seat']);
        $this->assertSame([2, 1, 'empaneled'], [$seated['jurors'] ?? null, $seated['alternates'] ?? null, $seated['jury_status'] ?? null], json_encode($seated));
        $this->assertSame(3, DB::table('jury_members')->where('jury_id', $jury)->where('screening_status', 'empaneled')->whereNotNull('seat_no')->count());
        $this->assertSame(1, DB::table('case_filings')->where('case_id', $case)->where('filing_form', 'F-JDG-016')->count());
        $this->assertStringContainsString('is seated', $file('F-JDG-016', $ann, ['action' => 'seat'])['refused']);

        // The hearing, then deliberation. A juror does not vote before deliberation.
        $j1 = \App\Models\JuryMember::query()->findOrFail($members[0]->id);
        $j2 = \App\Models\JuryMember::query()->findOrFail($replacement->id);
        $alt = \App\Models\JuryMember::query()->findOrFail($members[2]->id);
        $refusal = function (callable $f): string {
            try {
                $f();
            } catch (\Throwable $e) {
                return $e->getMessage();
            }

            return '';
        };
        $file('F-JDG-011', $ann, []);
        $this->assertStringContainsString('in deliberation', $refusal(fn () => $votes->cast($j1, $userOf($j1), 'guilty')));
        $file('F-JDG-012', $ann, []);
        $this->assertSame('deliberation', DB::table('cases')->where('id', $case)->value('status'));

        // The judges of the panel do not vote on a case its jury decides. An alternate does not vote.
        $this->assertStringContainsString('jury decides', $file('F-JDG-015', $ann, ['outcome' => 'guilty'])['refused']);
        $this->assertStringContainsString('alternate does not vote', $refusal(fn () => $votes->cast($alt, $userOf($alt), 'guilty')));
        $this->assertStringContainsString('only the vote of that juror', $refusal(fn () => $votes->cast($j1, $userOf($j2), 'guilty')));

        // The guide of the first juror runs to its end in a real run: the screening is closed and is
        // refused with the reason, the vote is taken, the check passes.
        $q = '?subject=case:'.$case;
        $this->actingAs($userOf($j1));
        $read = $this->getJson('/api/flows/jury-service/steps/summons'.$q)->assertOk()->json();
        $this->assertTrue($read['may_vote'], $this->told($read));
        $this->assertNull($read['practice'] ?? null);
        foreach (['q1', 'q2', 'q3', 'q4', 'q5'] as $step) {
            $this->putJson('/api/flows/jury-service/answer'.$q, ['step' => $step, 'answer' => ['value' => 'no']])->assertOk();
        }
        $this->putJson('/api/flows/jury-service/answer'.$q, ['step' => 'vote', 'answer' => ['value' => 'guilty']])->assertOk();
        $at = 'what';
        $acts = [];
        for ($i = 0; $i < 30 && $at !== 'check'; $i++) {
            if (in_array($at, ['screen', 'cast'], true)) {
                $acts[$at] = $this->postJson('/api/flows/jury-service/acts/'.$at.$q)->assertOk()->json('act');
            }
            $at = (string) $this->postJson('/api/flows/jury-service/next'.$q, ['from' => $at])->assertOk()->json('at');
        }
        $this->assertSame('check', $at);
        $this->assertSame(['refused', 'Screening is closed for this summons. Voir dire has moved on.'], [$acts['screen']['status'], $acts['screen']['reason']]);
        $this->assertSame(['accepted', 1, 2, false], [$acts['cast']['status'], $acts['cast']['votes_cast'], $acts['cast']['seated'], $acts['cast']['decided']], $this->told($acts['cast']));
        $this->putJson('/api/flows/jury-service/answer'.$q, ['step' => 'check', 'answer' => ['values' => $this->rightAnswers('jury-service')]])->assertOk()
            ->assertJsonPath('answers.check.passed', true);
        $this->postJson('/api/flows/jury-service/next'.$q, ['from' => 'check'])->assertOk()->assertJsonPath('finished', true);
        $this->postJson('/api/flows/jury-service/finish'.$q)->assertOk();   // a real run keeps no practice completion

        // The second juror votes not guilty: every juror has voted and the jury does not agree. No verdict.
        $out = $votes->cast($j2, $userOf($j2), 'not_guilty');
        $this->assertSame([2, 2, false, false], [$out['votes_cast'], $out['seated'], $out['agreed'], $out['decided']]);
        $this->assertSame(0, DB::table('verdicts')->where('case_id', $case)->count());
        // The second juror changes the vote: the jury agrees and the app records the verdict.
        $out = $votes->cast($j2, $userOf($j2), 'guilty');
        $this->assertSame([true, 'guilty'], [$out['decided'], $out['outcome']]);
        $verdict = DB::table('verdicts')->where('case_id', $case)->sole();
        $this->assertSame(['jury', 'guilty', 1], [$verdict->decided_by, $verdict->outcome, (int) $verdict->jury_unanimous]);
        $this->assertSame('decided', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame(2, DB::table('jury_votes')->where('jury_id', $jury)->count());
        // The chain keeps that a juror voted, and never the vote of a juror.
        $kept = DB::table('audit_log')->where('event', 'jury.vote_recorded')->get()->map(fn ($e) => json_decode((string) $e->payload, true));
        $this->assertSame(2, $kept->count());
        $this->assertSame([], $kept->filter(fn ($p) => array_key_exists('outcome', $p))->all());
        $this->assertStringContainsString('in deliberation', $refusal(fn () => $votes->cast($j1, $userOf($j1), 'not_guilty')));

        // The case closes: the jurors are discharged. The excused juror stays excused.
        $this->assertContains('R-22', app(\App\Services\RoleService::class)->rolesFor($userOf($j1)));
        app(\App\Services\Judiciary\CaseService::class)->close(\App\Models\CourtCase::query()->findOrFail($case));
        $this->assertSame('discharged', DB::table('juries')->where('id', $jury)->value('status'));
        $this->assertSame(['discharged' => 3, 'excused' => 1], DB::table('jury_members')->where('jury_id', $jury)->get()->countBy('screening_status')->sortKeys()->all());
        $this->assertNotContains('R-22', app(\App\Services\RoleService::class)->rolesFor($userOf($j1)));
        $this->assertSame(1, DB::table('audit_log')->where('event', 'jury.discharged')->count());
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
