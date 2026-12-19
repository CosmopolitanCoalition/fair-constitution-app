<?php

namespace Tests\Feature;

use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Services\Legislature\ChamberActService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric two-proposals-one-office): "the moment the second one
 * attempts to pass, there would be some sort of error where they'd have to change the name."
 *
 *   - two proposals for the same single office may both be open;
 *   - the first to pass is applied;
 *   - the second passes its vote and closes as not applied: no exception, the reason is on the
 *     act and on the public record, and it says to change the name or the kind;
 *   - a department of the kind "other" is not a single office.
 *
 * Runs on the sqlite fixture connection (Flows/Concerns/CivicFlowFixture).
 */
class TwoProposalsOneOfficeTest extends TestCase
{
    use CivicFlowFixture;

    private string $place;

    private string $legislature;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['chamber_vote_proposals', 'chamber_votes', 'departments']);
        $this->place = (string) Str::uuid();
        $this->legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $this->legislature, 'jurisdiction_id' => $this->place, 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    /** @return array{0: ChamberVoteProposal, 1: ChamberVote} an open proposal and its vote */
    private function proposal(string $kind, array $payload = []): array
    {
        $vote = (new ChamberVote)->forceFill(['id' => (string) Str::uuid()]);
        $proposal = ChamberVoteProposal::create(['legislature_id' => $this->legislature, 'proposal_kind' => $kind, 'vote_id' => $vote->id,
            'payload' => $payload, 'status' => ChamberVoteProposal::STATUS_OPEN]);
        $vote->forceFill(['votable_type' => 'chamber_vote_proposal', 'votable_id' => (string) $proposal->id]);

        return [$proposal, $vote];
    }

    public function test_the_second_administrative_office_act_passes_and_closes_as_not_applied(): void
    {
        [$first, $firstVote] = $this->proposal(ChamberVoteProposal::KIND_ADMIN_OFFICE_CREATION, ['nominees' => []]);
        [$second, $secondVote] = $this->proposal(ChamberVoteProposal::KIND_ADMIN_OFFICE_CREATION, ['nominees' => []]);
        $acts = app(ChamberActService::class);
        $this->assertNull($acts->singleOfficeTaken($first), 'both proposals stand while no office exists');
        $this->assertNull($acts->singleOfficeTaken($second));

        $acts->resolveProposalVote($firstVote, ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, $first->refresh()->status);
        $office = DB::table('admin_offices')->sole();

        // The second passes its vote. No exception: the act closes as not applied, with the reason.
        $acts->resolveProposalVote($secondVote, ChamberVote::OUTCOME_ADOPTED);
        $second->refresh();
        $this->assertSame(ChamberVoteProposal::STATUS_NOT_APPLIED, $second->status);
        $this->assertNotNull($second->decided_at);
        $this->assertNull($second->result_id);
        $why = $second->payload['not_applied'];
        $this->assertSame('admin_offices_one_live', $why['rule']);
        $this->assertSame((string) $office->id, $why['existing_id']);
        $this->assertSame((string) $secondVote->id, $why['vote_id']);
        $this->assertStringContainsString('has an administrative office already', $why['reason']);
        $this->assertSame(1, DB::table('admin_offices')->count());
        $record = DB::table('public_records')->where('subject_type', 'chamber_vote_proposals')->where('subject_id', $second->id)->sole();
        $this->assertSame('An act passed its vote and was not applied', $record->title);
        $this->assertSame($why['reason'], $record->body);

        // A closed act is not resolved a second time.
        $acts->resolveProposalVote($secondVote, ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame(1, DB::table('public_records')->where('subject_id', $second->id)->count());
    }

    public function test_the_second_department_of_one_kind_closes_as_not_applied_and_says_to_change_the_kind_or_name(): void
    {
        DB::table('departments')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'executive_id' => (string) Str::uuid(),
            'kind' => 'treasury', 'name' => 'Treasury of Riverton', 'charter_law_id' => (string) Str::uuid(), 'status' => 'operating']);
        $payload = ['kind' => 'treasury', 'name' => 'The Second Treasury', 'executive_id' => (string) Str::uuid(), 'owner_seats' => 5,
            'charter' => ['function_text' => 'Keeps the money.']];
        [$proposal, $vote] = $this->proposal(ChamberVoteProposal::KIND_DEPARTMENT_CREATION, $payload);
        $acts = app(ChamberActService::class);

        $acts->resolveProposalVote($vote, ChamberVote::OUTCOME_ADOPTED);

        $proposal->refresh();
        $this->assertSame(ChamberVoteProposal::STATUS_NOT_APPLIED, $proposal->status);
        $this->assertSame('departments_one_named_kind', $proposal->payload['not_applied']['rule']);
        $this->assertStringContainsString('Treasury of Riverton', $proposal->payload['not_applied']['reason']);
        $this->assertStringContainsString('Change the kind or the name and propose it again.', $proposal->payload['not_applied']['reason']);
        $this->assertSame('The Second Treasury', $proposal->payload['name'], 'the act keeps what was proposed');
        $this->assertSame(1, DB::table('departments')->count());

        // The kind "other" may repeat: nothing is in the way of such an act.
        [$other] = $this->proposal(ChamberVoteProposal::KIND_DEPARTMENT_CREATION, ['kind' => 'other', 'name' => 'Parks'] + $payload);
        $this->assertNull($acts->singleOfficeTaken($other));
        // Another kind is free too.
        [$defense] = $this->proposal(ChamberVoteProposal::KIND_DEPARTMENT_CREATION, ['kind' => 'defense'] + $payload);
        $this->assertNull($acts->singleOfficeTaken($defense));
    }
}
