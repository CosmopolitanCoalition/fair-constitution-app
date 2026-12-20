<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Law;
use App\Models\User;
use App\Services\EnactmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\ExoFlowSupport;
use Tests\Feature\Flows\Concerns\MoreFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0947, operator ruling 2026-12-19 (rubric two-proposals-one-office): both proposals may
 * stand; the second fails where it would break the single office, with words that say so; the
 * proposer changes the kind or the name.
 *
 * One walk through the real page routes, the engine (F-LEG-016, F-LEG-004), the chamber vote service
 * and the department service on the sqlite fixture:
 *
 *   - two members each propose a treasury department; both acts stand and both votes open;
 *   - the first vote passes and the department is created;
 *   - the second vote passes and the act ends as not applied;
 *   - the proposals page shows the status "Not applied" and the reason in plain words;
 *   - the proposer files a third act with another kind and name; its vote passes and it creates the
 *     department.
 *
 * Stood in: the law number (EnactmentService::enactDirect numbers a law under a PostgreSQL lock);
 * the stand-in writes the charter law row.
 */
class NotAppliedActRefiledTest extends TestCase
{
    use MoreFlowSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['laws', 'law_versions', 'departments', 'department_reports', 'chamber_votes', 'chamber_vote_tallies',
            'chamber_vote_proposals', 'vote_casts', 'legislature_sessions', 'session_attendance', 'clock_timers', 'constitutional_settings']);
        ExoFlowSupport::pgLocks();
        $this->mock(\App\Services\AchievementService::class, function (MockInterface $m) {
            $m->shouldReceive('awardSelf')->andReturn(false);
            $m->shouldReceive('awardSubject')->andReturn(false);
            $m->shouldReceive('awardState')->andReturn(false);
        });
        $this->mock(EnactmentService::class, fn (MockInterface $m) => $m->shouldReceive('enactDirect')
            ->andReturnUsing(function ($legislature, string $kind, string $title) {
                $id = (string) Str::uuid();
                $number = 'Act '.now()->year.'-'.(DB::table('laws')->count() + 1);
                DB::table('laws')->insert(['id' => $id, 'jurisdiction_id' => $legislature->jurisdiction_id, 'legislature_id' => $legislature->id,
                    'act_number' => $number, 'title' => $title, 'kind' => $kind, 'scale' => json_encode([(string) $legislature->jurisdiction_id]),
                    'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => now(), 'enacted_at' => now(),
                    'created_at' => now(), 'updated_at' => now()]);

                return Law::query()->findOrFail($id);
            }));
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_second_act_ends_as_not_applied_with_its_reason_on_the_page_and_a_third_with_another_kind_creates_the_department(): void
    {
        $members = array_map(fn (int $i) => $this->person('Member '.$i), range(1, 5));
        [$legislature, $place] = $this->realChamber($members);
        DB::table('executives')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $base = '/legislatures/'.$legislature.'/institution-acts';
        $act = fn (string $kind, string $name) => ['action' => 'create-department', 'name' => $name, 'kind' => $kind,
            'function_text' => 'Keeps the money of the town.', 'owner_seats' => 3];

        // Two members each propose a treasury. No treasury exists, so both acts stand.
        $this->actingAs($members[0])->post($base, $act('treasury', 'Treasury of Riverton'))->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($members[1])->post($base, $act('treasury', 'The Second Treasury'))->assertRedirect()->assertSessionHasNoErrors();
        $first = ChamberVoteProposal::query()->where('payload->name', 'Treasury of Riverton')->sole();
        $second = ChamberVoteProposal::query()->where('payload->name', 'The Second Treasury')->sole();
        $this->assertSame([ChamberVoteProposal::STATUS_OPEN, ChamberVoteProposal::STATUS_OPEN], [$first->status, $second->status]);

        // The first passes its vote: the department is created.
        $this->pass($first, $members);
        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, $first->refresh()->status);
        $treasury = DB::table('departments')->where('jurisdiction_id', $place)->where('kind', 'treasury')->sole();
        $this->assertSame('Treasury of Riverton', $treasury->name);
        $this->assertSame($treasury->id, $first->result_id);

        // The second passes its vote too. It ends as not applied; nothing is created.
        $this->pass($second, $members);
        $second->refresh();
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, ChamberVote::query()->findOrFail($second->vote_id)->outcome, 'The vote keeps its result.');
        $this->assertSame(ChamberVoteProposal::STATUS_NOT_APPLIED, $second->status);
        $this->assertNull($second->result_id);
        $this->assertSame(1, DB::table('departments')->count());

        // The proposals page shows the status and the reason in plain words.
        $records = collect($this->proposalsOnThePage($base, $members[1]))->keyBy('id');
        $shown = $records[$second->id];
        $this->assertSame('not_applied', $shown['status']);
        $this->assertSame('Not applied', $shown['status_label']);
        $this->assertSame('A department of this kind exists already: Treasury of Riverton. Only one of this kind can exist. '
            .'This act passed its vote and was not applied. Change the kind or the name and propose it again.', $shown['not_applied_reason']);
        $this->assertNull($shown['result_href']);
        $this->assertSame('Adopted', $records[$first->id]['status_label']);
        $this->assertNull($records[$first->id]['not_applied_reason']);
        $this->assertSame('/departments/'.$treasury->id, $records[$first->id]['result_href']);
        // A visitor who is not signed in reads the same status and reason.
        $public = collect($this->proposalsOnThePage($base, null))->keyBy('id');
        $this->assertSame($shown['not_applied_reason'], $public[$second->id]['not_applied_reason']);
        // The page file prints both fields.
        $vue = (string) file_get_contents(resource_path('js/Pages/Legislature/InstitutionActs.vue'));
        $this->assertStringContainsString('proposal.status_label', $vue);
        $this->assertStringContainsString('{{ proposal.not_applied_reason }}', $vue);

        // The same kind again is refused when it is filed: the treasury exists now.
        $this->actingAs($members[1])->post($base, $act('treasury', 'A Third Treasury'))->assertSessionHasErrors();
        $this->assertSame(2, ChamberVoteProposal::query()->count());

        // The proposer files a third act with another kind and name. It passes and creates the department.
        $this->actingAs($members[1])->post($base, $act('other', 'Savings Office of Riverton'))->assertRedirect()->assertSessionHasNoErrors();
        $third = ChamberVoteProposal::query()->where('payload->name', 'Savings Office of Riverton')->sole();
        $this->pass($third, $members);
        $third->refresh();
        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, $third->status);
        $created = DB::table('departments')->where('id', $third->result_id)->sole();
        $this->assertSame(['Savings Office of Riverton', 'other', $place], [$created->name, $created->kind, $created->jurisdiction_id]);
        $this->assertSame(2, DB::table('departments')->count());
        $this->assertSame('/departments/'.$created->id, collect($this->proposalsOnThePage($base, $members[1]))->keyBy('id')[$third->id]['result_href']);
    }

    /** Each member casts a yes through the floor vote form until the vote closes itself. */
    private function pass(ChamberVoteProposal $proposal, array $members): void
    {
        foreach ($members as $member) {
            if (ChamberVote::query()->findOrFail($proposal->vote_id)->status !== ChamberVote::STATUS_OPEN) {
                break;
            }
            app(ConstitutionalEngine::class)->file('F-LEG-004', $member, ['vote_id' => (string) $proposal->vote_id, 'value' => 'yes']);
        }
        $vote = ChamberVote::query()->findOrFail($proposal->vote_id);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, $vote->outcome, json_encode($this->reported));
    }

    /** @return list<array<string, mixed>> the proposal records the page receives */
    private function proposalsOnThePage(string $base, ?User $reader): array
    {
        if ($reader !== null) {
            $this->actingAs($reader);
        } else {
            $this->app['auth']->forgetGuards();
        }

        return $this->get($base, ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Legislature/InstitutionActs',
            'X-Inertia-Partial-Data' => 'proposals'])->assertOk()->json('props.proposals.records');
    }
}
