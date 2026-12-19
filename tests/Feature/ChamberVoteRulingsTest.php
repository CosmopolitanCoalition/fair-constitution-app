<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\ChamberVote;
use App\Models\LegislatureMember;
use App\Models\LegislatureSession;
use App\Models\User;
use App\Services\BillService;
use App\Services\ChamberVoteService;
use App\Services\SessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * The operator's rulings of 2026-12-19 on chamber votes (rubric ids in each test name's comment).
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture): the tables are made from the
 * baseline and the migrations after it. The vote service, the session service and the bill service
 * run for real.
 */
class ChamberVoteRulingsTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions',
            'chamber_votes', 'chamber_vote_tallies', 'vote_casts']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    // ── vote-counts-as-present ──────────────────────────────────────────────────────────────────

    public function test_a_vote_where_every_member_votes_yes_never_fails_on_quorum(): void
    {
        // Five serving members, an open sitting, and nobody marked present.
        [$vote, $members, $session] = $this->chamber(present: []);
        $votes = app(ChamberVoteService::class);

        foreach ($members as $member) {
            $votes->cast($vote->fresh(), $member, 'yes');
        }

        $vote->refresh();
        $this->assertSame(ChamberVote::STATUS_CLOSED, $vote->status);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->outcome);
        $tally = $vote->tallies()->first();
        $this->assertSame(5, (int) $tally->present);
        $this->assertTrue((bool) $tally->quorate);
        // Each voter is marked present for the sitting, by the form of the vote.
        $this->assertSame(5, DB::table('session_attendance')->where('session_id', $session)->where('status', 'present')
            ->where('recorded_via_form', 'F-LEG-004')->count());
        $count = SessionService::quorumCount(LegislatureSession::query()->findOrFail($session));
        $this->assertSame(5, $count['present']);
        $this->assertTrue($count['met']);
    }

    public function test_a_voter_and_a_member_marked_present_are_each_counted_once(): void
    {
        // Ann and Bo are marked present. Ann and Cy vote. Present = Ann, Bo, Cy.
        [$vote, $members, $session] = $this->chamber(present: ['ann', 'bo']);
        $votes = app(ChamberVoteService::class);
        $votes->cast($vote->fresh(), $members['ann'], 'yes');
        $votes->cast($vote->fresh(), $members['cy'], 'no');

        $this->assertSame(3, $votes->presenceFor($vote->fresh(), 'all'));
        $this->assertSame(3, SessionService::quorumCount(LegislatureSession::query()->findOrFail($session))['present']);
        // The row of a member already present keeps its own record.
        $this->assertSame('F-LEG-002', DB::table('session_attendance')->where('session_id', $session)
            ->where('member_id', $members['ann']->id)->value('recorded_via_form'));
    }

    public function test_the_bulk_cast_marks_every_voter_present(): void
    {
        [$vote, $members, $session] = $this->chamber(present: []);
        $cast = app(ChamberVoteService::class)->castManyYes($vote, array_values($members));

        $this->assertSame(5, $cast);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->fresh()->outcome);
        $this->assertSame(5, DB::table('session_attendance')->where('session_id', $session)->where('status', 'present')->count());
    }

    /**
     * A chamber of five with one bill on the floor of an open sitting.
     *
     * @param  list<string>  $present  the members marked present by F-LEG-002
     * @return array{ChamberVote, array<string, LegislatureMember>, string}
     */
    protected function chamber(array $present, ?string $speaker = null): array
    {
        $now = now();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(6)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active']);
        $members = [];
        foreach (['ann', 'bo', 'cy', 'di', 'eve'] as $i => $name) {
            $user = $this->person(ucfirst($name));
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => $user->id,
                'seat_type' => 'a', 'status' => 'seated', 'seat_no' => $i + 1]);
            $members[$name] = LegislatureMember::query()->findOrFail($id);
        }
        if ($speaker !== null) {
            DB::table('legislatures')->where('id', $legislature)->update(['speaker_id' => $members[$speaker]->id]);
        }
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1, 'status' => 'open',
            'opened_at' => $now, 'serving_at_open' => 5, 'quorum_required' => 3, 'agenda' => '[]']);
        foreach ($members as $name => $member) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $member->id,
                'status' => in_array($name, $present, true) ? 'present' : 'absent',
                'recorded_via_form' => in_array($name, $present, true) ? 'F-LEG-002' : 'system']);
        }
        $bill = (string) Str::uuid();
        DB::table('bills')->insert(['id' => $bill, 'legislature_id' => $legislature, 'jurisdiction_id' => $place, 'sponsor_member_id' => $members['ann']->id,
            'title' => 'Clean Water Act', 'act_type' => 'ordinary', 'scale' => json_encode([$place]), 'status' => 'introduced']);
        DB::table('bill_versions')->insert(['id' => (string) Str::uuid(), 'bill_id' => $bill, 'version_no' => 1, 'law_text' => 'Water is kept clean.',
            'change_kind' => 'introduction']);
        $vote = app(BillService::class)->moveToFloor(Bill::query()->findOrFail($bill), LegislatureSession::query()->findOrFail($session),
            $members['ann']);

        return [$vote, $members, $session];
    }

    protected function userOf(LegislatureMember $member): User
    {
        return User::query()->findOrFail($member->user_id);
    }
}
