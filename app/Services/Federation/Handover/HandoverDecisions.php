<?php

namespace App\Services\Federation\Handover;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\ChamberVoteService;
use App\Support\RealPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane authority-handover (W-0690): the decision on a request for write authority over a place.
 *
 *   F-LEG-049  The place has a seated legislature. A serving member opens the vote. It runs on
 *              the existing chamber vote engine under AuthorityHandovers::VOTE_TYPE
 *              (committee_create): a supermajority of all serving members, one lane per chamber,
 *              so a bicameral legislature passes it only when both chambers agree. The proposal
 *              and the vote are made the way ChamberActService::propose makes them. On adoption
 *              ChamberActService::applyProposalAdoption calls adoptFromChamber() in the same
 *              transaction as the closing cast; a failed vote calls rejectFromChamber().
 *   F-LEG-050  The place has no seated legislature. The operator board of this node decides,
 *              each operator once. The threshold is the scaling consent of the operator board
 *              (AuthorityHandovers::boardTally). A seated legislature always supersedes the board.
 */
class HandoverDecisions
{
    private const CITATION = 'Art. II §2 · a place grants its own write authority (W-0690)';

    public function __construct(
        private readonly ChamberVoteService $votes,
        private readonly AuthorityHandovers $handovers,
    ) {}

    /** @return array{proposal_id: string, vote_id: string, handover_id: string} */
    public function propose(Legislature $legislature, LegislatureMember $proposer, string $handoverId): array
    {
        $row = $this->deciding($handoverId);
        if ((string) $legislature->jurisdiction_id !== (string) $row->jurisdiction_id) {
            throw new ConstitutionalViolation(__('A legislature decides the requests for its own place only.'), self::CITATION);
        }
        if ($legislature->status !== Legislature::STATUS_ACTIVE) {
            throw new ConstitutionalViolation(__('Only a seated legislature can vote on this request.'), self::CITATION);
        }
        if ($row->proposal_id !== null && ChamberVoteProposal::query()->whereKey($row->proposal_id)->where('status', ChamberVoteProposal::STATUS_OPEN)->exists()) {
            throw new ConstitutionalViolation(__('A vote on this request is already open.'), self::CITATION);
        }
        $refusal = $this->handovers->holderRefusal((string) $row->jurisdiction_id);
        if ($refusal !== null) {
            throw new ConstitutionalViolation($refusal, self::CITATION);
        }

        $proposal = ChamberVoteProposal::create([
            'legislature_id' => (string) $legislature->id,
            'proposal_kind' => AuthorityHandovers::KIND,
            'payload' => [
                'handover_id' => (string) $row->id,
                'jurisdiction_id' => (string) $row->jurisdiction_id,
                'to_server_id' => (string) $row->peer_server_id,
                'to_node' => (string) $row->peer_name,
            ],
            'proposed_by_member_id' => (string) $proposer->id,
            'status' => ChamberVoteProposal::STATUS_OPEN,
        ]);

        $vote = $this->votes->open(
            bodyType: ChamberVote::BODY_LEGISLATURE,
            bodyId: (string) $legislature->id,
            voteType: AuthorityHandovers::VOTE_TYPE,
            votable: $proposal,
            stage: ChamberVote::STAGE_FLOOR,
            opener: $proposer,
        );

        $proposal->forceFill(['vote_id' => (string) $vote->id])->save();
        $this->handovers->noteVoteOpened((string) $row->id, (string) $legislature->id, (string) $proposal->id, (string) $vote->id);
        $this->handovers->publish((string) $row->jurisdiction_id, (string) $row->id, __('Vote on a write authority handover opened'),
            __('The legislature votes on handing write authority over :place to :node. It passes with a supermajority of all serving members in each chamber.', ['place' => $row->place_name, 'node' => $row->peer_name]));

        return ['proposal_id' => (string) $proposal->id, 'vote_id' => (string) $vote->id, 'handover_id' => (string) $row->id];
    }

    /**
     * The vote was adopted in every chamber lane. Returns the [result_type, result_id] pair the
     * adoption dispatch records on the proposal.
     *
     * @return array{0: string, 1: string}
     */
    public function adoptFromChamber(ChamberVoteProposal $proposal, ChamberVote $vote): array
    {
        $id = (string) (((array) $proposal->payload)['handover_id'] ?? '');
        $this->handovers->pass($id, 'legislature');

        return [AuthorityHandovers::TABLE, $id];
    }

    /** The vote failed. The request is refused and the other node is told. */
    public function rejectFromChamber(ChamberVoteProposal $proposal): void
    {
        $id = (string) (((array) $proposal->payload)['handover_id'] ?? '');
        $this->handovers->refuse($id, __('The legislature did not pass the handover.'), 'legislature');
    }

    /**
     * F-LEG-050: one operator of the board says yes or no. The request passes when the yes votes
     * reach the threshold, and is refused when the threshold can no longer be reached.
     *
     * @return array<string, mixed>
     */
    public function boardDecide(User $actor, string $handoverId, string $value): array
    {
        if (! in_array($value, ['yes', 'no'], true)) {
            throw new ConstitutionalViolation(__('Say yes or no.'), self::CITATION);
        }
        if (! (bool) ($actor->is_operator ?? false) || ! RealPeople::isReal((string) $actor->email)) {
            throw new ConstitutionalViolation(__('Only an operator of this node sits on its operator board.'), self::CITATION);
        }
        $row = $this->deciding($handoverId);
        if ($this->handovers->seatedLegislature((string) $row->jurisdiction_id) !== null) {
            throw new ConstitutionalViolation(__('This place has a seated legislature. Its legislature decides this request.'), self::CITATION);
        }
        $refusal = $this->handovers->holderRefusal((string) $row->jurisdiction_id);
        if ($refusal !== null) {
            throw new ConstitutionalViolation($refusal, self::CITATION);
        }
        $userId = (string) $actor->getKey();
        if (DB::table(AuthorityHandovers::BOARD_TABLE)->where('handover_id', $row->id)->where('user_id', $userId)->exists()) {
            throw new ConstitutionalViolation(__('You have already decided on this request.'), self::CITATION);
        }
        DB::table(AuthorityHandovers::BOARD_TABLE)->insert([
            'id' => (string) Str::uuid(), 'handover_id' => (string) $row->id, 'user_id' => $userId,
            'user_name' => mb_substr((string) ($actor->display_name ?? $actor->name ?? ''), 0, 160), 'value' => $value, 'decided_at' => now(),
        ]);
        DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->update(['decided_by' => 'board', 'updated_at' => now()]);

        $tally = $this->handovers->boardTally((string) $row->id);
        if ($tally['size'] > 0 && $tally['yes'] >= $tally['required']) {
            $this->handovers->pass((string) $row->id, 'board');
        } elseif ($tally['no'] > $tally['size'] - $tally['required']) {
            $this->handovers->refuse((string) $row->id, __('The operator board did not pass the handover.'), 'board');
        }

        return [
            'action' => 'authority_handover_board_decision',
            'handover_id' => (string) $row->id,
            'jurisdiction_id' => (string) $row->jurisdiction_id,
            'to_server_id' => (string) $row->peer_server_id,
            'decision' => $value,
            'status' => (string) DB::table(AuthorityHandovers::TABLE)->where('id', $row->id)->value('status'),
        ] + $tally;
    }

    /** The holder row of a request that waits for a decision, or a refusal. */
    private function deciding(string $handoverId): object
    {
        $row = $this->handovers->holderRow($handoverId);
        if ($row === null) {
            throw new ConstitutionalViolation(__('No request for write authority with this id waits on this node.'), self::CITATION);
        }
        if ($row->status !== 'deciding') {
            throw new ConstitutionalViolation(__('This request is not waiting for a decision.'), self::CITATION);
        }

        return $row;
    }
}
