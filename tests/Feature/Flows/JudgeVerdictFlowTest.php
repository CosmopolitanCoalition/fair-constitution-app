<?php

namespace Tests\Feature\Flows;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\TestCase;

/**
 * Lane GF6-A: the guided flow `judge-verdict`.
 *
 *   - practice, end to end: the sample court of `court-hearing` with its hearing open, the person
 *     presiding; the deliberation order through the real F-JDG-012 (role and training gates); a
 *     vote of an outcome a civil case cannot carry refused with the reason; the person's vote with
 *     its reason through the real F-JDG-015, then the votes of the two sample judges by script; the
 *     case read back as decided with the count the app made, the reason and the appeal line; the
 *     check and the completion. Nothing stays;
 *   - real mode: a person with no seat on the court is told so, and the engine refuses the
 *     deliberation order with the reason and the roles that may file it. The case does not move.
 */
class JudgeVerdictFlowTest extends TestCase
{
    use CourtRoomFixture;

    private const F = 'judge-verdict';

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

    public function test_practice_deliberates_records_the_verdict_and_its_finding_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $before = $this->everything();
        $head = $this->chainHead();

        $case = $this->getJson('/api/flows/judge-verdict/steps/case'.self::P)->assertOk()->assertJsonPath('practice', true)->json();
        $this->assertTrue($case['may_act'], $this->told($case));
        $this->assertSame('heard', $case['case_status']);
        $this->assertSame(3, $case['panel_size']);
        $this->assertContains('cr_seat_panel', $this->keys($case));
        $this->assertContains('cr_jv_next_heard', $this->keys($case));

        $this->walk(self::F, ['case', 'close', 'deliberate']);
        $act = $this->postJson('/api/flows/judge-verdict/acts/deliberate'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-JDG-012', $act['form']);

        // Ruling 2026-12-19: each judge of the panel records a vote; the app counts. No count is typed.
        $this->walk(self::F, ['deliberate', 'private', 'outcome']);
        $this->answerPractice(self::F, 'outcome', ['value' => 'guilty']);
        $this->walk(self::F, ['outcome', 'finding']);
        $this->answerPractice(self::F, 'finding', ['summary' => 'Sample finding. The sample fence stands on the land of the neighbour.']);
        $this->walk(self::F, ['finding', 'decide']);
        // The sample case is a civil case: a vote of guilty is refused with the reason.
        $wrong = $this->postJson('/api/flows/judge-verdict/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('refused', $wrong['status']);
        $this->assertStringContainsString('not a lawful civil verdict', (string) $wrong['reason']);
        $this->answerPractice(self::F, 'outcome', ['value' => 'liable']);
        $act = $this->postJson('/api/flows/judge-verdict/acts/decide'.self::P)->assertOk()->json('act');
        $this->assertSame('accepted', $act['status'], $this->told($act));
        $this->assertSame('F-JDG-015', $act['form']);
        // The two sample judges vote by script through the same form: one for, one against.
        $this->assertSame([['Sample judge B', 'accepted', 'jv_other_vote_liable'], ['Sample judge C', 'accepted', 'jv_other_vote_not_liable']],
            array_map(fn ($o) => [$o['by'], $o['status'], $o['label']], $act['others']), $this->told($act['others']));

        $this->walk(self::F, ['decide', 'decided']);
        $decided = $this->getJson('/api/flows/judge-verdict/steps/decided'.self::P)->assertOk()->json();
        $this->assertSame('decided', $decided['case_status']);
        $this->assertSame(['for' => 2, 'count' => 2, 'against' => 1], $this->line($decided, 'cr_verdict_panel')['args']);
        $this->assertSame('Sample finding. The sample fence stands on the land of the neighbour.', $this->line($decided, 'cr_finding')['args']['text']);
        $this->assertContains('cr_jv_next_decided', $this->keys($decided));
        $this->assertNotContains('cr_double_jeopardy', $this->keys($decided), 'a civil verdict');
        $this->walk(self::F, ['decided', 'appeal']);
        $this->passCheck(self::F, 'appeal');

        $this->assertSame($before, $this->everything());
        $this->assertSame([], $this->reported);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('verdicts')->count());
    }

    public function test_real_mode_tells_a_person_with_no_seat_and_the_engine_refuses_the_order(): void
    {
        [$case] = $this->realCourt('heard');
        $q = '?subject=case:'.$case;
        $this->actingAs($this->person('Zed'));

        $read = $this->getJson('/api/flows/judge-verdict/steps/case'.$q)->assertOk()->json();
        $this->assertFalse($read['may_act']);
        $this->assertSame('no_seat', $read['why']);
        $this->assertContains('cr_seat_none', $this->keys($read));
        $this->assertContains('cr_try_practice', $this->keys($read));

        $act = $this->postJson('/api/flows/judge-verdict/acts/deliberate'.$q)->assertOk()->json('act');
        $this->assertSame('refused', $act['status']);
        $this->assertNotSame('', trim((string) $act['reason']));
        $this->assertSame(['R-19', 'R-20'], $act['who']);
        $this->assertSame('heard', DB::table('cases')->where('id', $case)->value('status'));
        $this->assertSame(0, DB::table('case_filings')->count());
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-JDG-012')->where('rejected', true)->count());
    }
}
